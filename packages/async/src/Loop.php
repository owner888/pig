<?php

declare(strict_types=1);

namespace Pig\Async;

use Closure;
use Throwable;

/**
 * Single-threaded event loop: stream readiness, timers, deferred callbacks.
 *
 * Upstream pi has no counterpart to this file — JS ships an event loop, PHP does not.
 * Everything async in pig (LLM streaming, keyboard input, tool subprocesses) is a
 * watcher on this loop, so a single stream_select() can wait on the LLM socket and
 * STDIN at the same time. That is what makes Esc-to-interrupt and typing while the
 * model streams possible.
 *
 * Singleton on purpose: a CLI agent has exactly one loop, and threading a $loop
 * argument through every call site buys nothing.
 */
final class Loop implements Scheduler
{
    private static ?Scheduler $scheduler = null;

    /** @var array<string, array{stream: resource, callback: Closure}> */
    private array $readers = [];

    /** @var array<string, array{stream: resource, callback: Closure}> */
    private array $writers = [];

    /**
     * Native `Io\Poll\Context` on PHP 8.6+ (epoll on Linux, kqueue on macOS/BSD), null below 8.6
     * or on Windows where `WSAPoll` cannot poll pipes (`stream_select()` is used instead).
     */
    private ?object $pollContext = null;

    /** @var array<int, object> stream resource id => `Io\Poll\Watcher` */
    private array $pollWatchers = [];

    /**
     * Streams that `epoll`/`kqueue` refuse (`/dev/null`, `/dev/urandom`, regular files on Linux)
     * or that `kqueue` stops reporting at EOF (regular files on macOS/BSD): they never block and
     * are reported ready on every tick, matching `stream_select()`.
     *
     * @var array<int, true>
     */
    private array $alwaysReady = [];

    /** @var array<int, array<string, string>> stream resource id => reader watcher ids */
    private array $streamReaders = [];

    /** @var array<int, array<string, string>> stream resource id => writer watcher ids */
    private array $streamWriters = [];

    /** @var array<string, array{at: float, callback: Closure}> */
    private array $timers = [];

    /** @var list<Closure> */
    private array $queue = [];

    /**
     * Watcher ids are unique in the process, not per loop: a test drops the loop (`reset()`) and
     * the next starts afresh, and an id kept from the old one — a destructor that runs late, a
     * static that outlived its test — named whatever the new loop gave that number to, and
     * cancelling it took someone else's timer (a root coroutine's `delay()`, under PHP 8.5's GC).
     */
    private static int $nextId = 0;

    private bool $stopped = false;

    /** @var Closure(Throwable): void|null */
    private ?Closure $onError = null;

    /** @var Closure(float, string, ?string, ?string, array{gcRuns: int, gcSeconds: float, memory: int}): void|null `watchStalls()`'s reporter */
    private ?Closure $onStall = null;

    private float $stallThreshold = 0.3;

    /** Where a coroutine last suspended — `noteSuspend()`, while stalls are watched. */
    private ?string $lastSuspend = null;

    /**
     * Where each coroutine is suspended, so a callback that resumes one can say where *that one*
     * had stopped. The last suspension of any coroutine was reported before, which named whatever
     * else had been waiting — a coroutine's own start read as resumed from somebody else's await.
     *
     * @var \WeakMap<\Fiber, string>
     */
    private \WeakMap $suspendedAt;

    /** Where the first coroutine the running callback resumed had suspended; null when it resumed none. */
    private ?string $resumedFrom = null;

    private int $suspends = 0;

    /** @var array<string, Closure(float): void> `onSleep()`'s callbacks */
    private array $sleepers = [];

    /** The wall clock and the monotonic clock at the end of the last tick, to tell a sleep by. */
    private ?float $lastWall = null;

    private ?float $lastMonotonic = null;

    /** @var (Closure(): float)|null the monotonic clock in seconds, for tests; hrtime otherwise */
    private ?Closure $monotonic = null;

    /**
     * How far the wall clock may run ahead of the monotonic one in a tick before it counts as the
     * computer having slept. A tick lasts as long as the longest poll (`MAX_POLL`) plus whatever a
     * callback holds the loop for; an NTP correction is milliseconds. Ten seconds is neither.
     */
    private const float SLEEP_THRESHOLD = 10.0;

    /**
     * The longest one poll waits while a timer is pending, however far off it is.
     *
     * Timers are kept on the wall clock, which goes on while the computer sleeps; `select()`'s
     * timeout does not — on macOS, and for Linux's monotonic clock, a sleep is time that never
     * happened. A poll begun with five minutes to wait therefore waits five more minutes after the
     * lid is opened, with every timer long overdue and nothing yet noticing the sleep. Waking at
     * least this often bounds that to a few seconds.
     */
    private const float MAX_POLL = 5.0;

    public function __construct()
    {
        $this->suspendedAt = new \WeakMap();

        if (\PHP_VERSION_ID >= 80600 && \PHP_OS_FAMILY !== 'Windows' && class_exists(\Io\Poll\Context::class)) {
            $this->pollContext = new \Io\Poll\Context();
        }
    }

    /** The native loop, for standalone hosts that own the thread. */
    public static function get(): self
    {
        $scheduler = self::scheduler();
        if (!$scheduler instanceof self) {
            throw new AsyncError('The host scheduler owns this thread; there is no native loop to drive');
        }
        return $scheduler;
    }

    /** The scheduler used by sockets, futures and timers. Defaults to the native loop. */
    public static function scheduler(): Scheduler
    {
        return self::$scheduler ??= new self();
    }

    /** Install a host scheduler before the first async operation; never migrate live watchers. */
    public static function useScheduler(Scheduler $scheduler): void
    {
        if (self::$scheduler !== null && self::$scheduler !== $scheduler) {
            throw new AsyncError('The async scheduler has already been selected');
        }
        self::$scheduler = $scheduler;
    }

    /**
     * Drop the loop and every watcher on it.
     *
     * Test seam only — a process has one loop for its whole life.
     */
    public static function reset(): void
    {
        self::$scheduler = null;
    }

    /**
     * Invoke $callback whenever $stream has bytes to read.
     *
     * The watcher stays armed until cancel(); a callback that reads to EOF is
     * responsible for cancelling itself.
     *
     * @param resource $stream
     * @return string watcher id for cancel()
     */
    #[\Override]
    public function onReadable($stream, Closure $callback): string
    {
        $id = 'r' . self::$nextId++;
        $this->readers[$id] = ['stream' => $stream, 'callback' => $callback];

        if ($this->pollContext !== null && is_resource($stream)) {
            $streamId = (int) $stream;
            $this->streamReaders[$streamId][$id] = $id;
            $this->syncPoll($streamId, $stream);
        }

        return $id;
    }

    /**
     * Invoke $callback whenever $stream can accept bytes.
     *
     * Needed because fwrite() on a non-blocking socket short-writes: it returns the
     * count it managed, and the rest waits for the kernel buffer to drain.
     *
     * @param resource $stream
     * @return string watcher id for cancel()
     */
    #[\Override]
    public function onWritable($stream, Closure $callback): string
    {
        $id = 'w' . self::$nextId++;
        $this->writers[$id] = ['stream' => $stream, 'callback' => $callback];

        if ($this->pollContext !== null && is_resource($stream)) {
            $streamId = (int) $stream;
            $this->streamWriters[$streamId][$id] = $id;
            $this->syncPoll($streamId, $stream);
        }

        return $id;
    }

    /** Disarm a reader, a writer, a timer or a sleep callback. Unknown ids are a no-op. */
    #[\Override]
    public function cancel(string $id): void
    {
        $reader = $this->readers[$id] ?? null;
        $writer = $this->writers[$id] ?? null;
        unset($this->readers[$id], $this->writers[$id], $this->timers[$id], $this->sleepers[$id]);

        if ($this->pollContext !== null && ($reader !== null || $writer !== null)) {
            $stream = ($reader ?? $writer)['stream'];
            $streamId = (int) $stream;
            unset($this->streamReaders[$streamId][$id], $this->streamWriters[$streamId][$id]);
            if (($this->streamReaders[$streamId] ?? []) === []) {
                unset($this->streamReaders[$streamId]);
            }
            if (($this->streamWriters[$streamId] ?? []) === []) {
                unset($this->streamWriters[$streamId]);
            }
            $this->syncPoll($streamId, $stream);
        }
    }

    /**
     * Run $callback when the loop finds the computer has slept, with how long it slept.
     *
     * pig's own. A connection that was open when the lid closed is, on waking, very often dead
     * without saying so: the peer or a NAT on the way gave up on it, and no FIN reaches a machine
     * that is asleep. What waits on it — the model's stream, mostly — would sit there until its
     * idle timeout ran out, and on macOS that timeout's poll does not count the sleep at all: the
     * developer opened the lid on a run that stood still for up to five minutes. Told of the sleep,
     * a reader can give up at once, and the run's retry starts while it is still worth one.
     *
     * Not a watcher: it keeps nothing alive and the loop is idle without it.
     *
     * @param Closure(float): void $callback given the seconds slept
     * @return string id for cancel()
     */
    public function onSleep(Closure $callback): string
    {
        $id = 's' . self::$nextId++;
        $this->sleepers[$id] = $callback;

        return $id;
    }

    /**
     * The monotonic clock to tell a sleep by, in seconds. For tests, which cannot put the machine
     * to sleep but can make the monotonic clock fall behind the wall clock as a sleep does.
     *
     * @param (Closure(): float)|null $clock null for `hrtime()`
     * @internal
     */
    public function useMonotonicClock(?Closure $clock): void
    {
        $this->monotonic = $clock;
        $this->lastWall = null;
        $this->lastMonotonic = null;
    }

    /**
     * Run $callback on the next tick, before any I/O is polled.
     *
     * This is the only way a completed Future may resume a suspended Fiber:
     * resuming one that has not suspended yet raises FiberError.
     */
    #[\Override]
    public function defer(Closure $callback): void
    {
        $this->queue[] = $callback;
    }

    /** @return string watcher id for cancel() */
    #[\Override]
    public function delay(float $seconds, Closure $callback): string
    {
        $id = 't' . self::$nextId++;
        $this->timers[$id] = ['at' => microtime(true) + $seconds, 'callback' => $callback];

        return $id;
    }

    /**
     * Seconds until the next tick has something to run: 0 with a callback queued or a timer
     * overdue, null with no timer set at all. For a test settling the loop, which runs what is
     * about to happen and stops at what is far off — an animation's next frame — rather than
     * waiting it out.
     */
    public function nextTimerIn(): ?float
    {
        return $this->pollTimeout();
    }

    /** Whether a stream is watched: something outside the loop (a process, a socket) may still answer. */
    public function isWatchingStreams(): bool
    {
        return $this->readers !== [] || $this->writers !== [];
    }

    /** True when nothing is left to run — no queue, no watchers, no timers. */
    public function isIdle(): bool
    {
        return $this->queue === []
            && $this->readers === []
            && $this->writers === []
            && $this->timers === [];
    }

    /**
     * One iteration that does not wait: what is ready now runs, and it returns.
     *
     * For a host that owns the thread — a GUI's run loop driving this one from a timer of its own —
     * where `tick()`, which sleeps until the next timer or stream, would hold the window still.
     * `nextTimerIn()` and `isWatchingStreams()` say when the host should come back.
     */
    public function turn(): void
    {
        $this->runQueue();
        $this->poll(0.0);
        $this->noticeSleep();
        $this->runTimers();
    }

    /** One iteration: deferred callbacks, then I/O, then expired timers. */
    public function tick(): void
    {
        $this->runQueue();
        $this->poll($this->pollTimeout());
        $this->noticeSleep();
        $this->runTimers();
    }

    /**
     * Whether the computer slept since the last tick: the wall clock ran on, the monotonic clock
     * did not. Told before the timers run, so a reader that gives up on a sleep does it with its
     * own words rather than as an idle timeout that happened to be overdue.
     */
    private function noticeSleep(): void
    {
        $wall = microtime(true);
        $monotonic = $this->monotonic !== null ? ($this->monotonic)() : hrtime(true) / 1e9;

        if ($this->lastWall !== null && $this->lastMonotonic !== null) {
            $slept = ($wall - $this->lastWall) - ($monotonic - $this->lastMonotonic);

            if ($slept > self::SLEEP_THRESHOLD) {
                foreach ($this->sleepers as $id => $callback) {
                    // A callback may cancel the ones after it, as a reader settling does.
                    if (isset($this->sleepers[$id])) {
                        $this->safely($callback, $slept);
                    }
                }
            }
        }

        $this->lastWall = $wall;
        $this->lastMonotonic = $monotonic;
    }

    /** Tick until stop() is called or there is no work left. */
    public function run(): void
    {
        $this->stopped = false;

        while (!$this->stopped && !$this->isIdle()) {
            $this->tick();
        }
    }

    public function stop(): void
    {
        $this->stopped = true;
    }

    /**
     * Where a throw out of a callback goes, instead of out of `run()`.
     *
     * workerman's `setErrorHandler()`, and the reason pig wants it is written five times over in
     * the traps: "runs inside the loop's own input callback, so there is nothing above it to
     * catch" is why one byte that is not UTF-8 in a tool's output, a `/settings` hint one column
     * too wide, and a cursor left inside a character each ended **the whole session** rather than
     * one frame. Every one of those was fixed at its source; the class stayed open, because a
     * render is the one thing here that runs on every tick and is written by whoever added a
     * component.
     *
     * **With no handler set a throw still escapes**, which is the behaviour every test in this
     * suite was written against and the honest default: a library that swallows by itself is the
     * silent fallback this project forbids. An application that sets one is saying it has
     * somewhere to report to — `InteractiveMode` has a transcript — and that a drawn error beats
     * a stack trace over a half-drawn screen.
     *
     * Upstream has no counterpart: there is no `uncaughtException` handler anywhere in the four
     * ported packages, so a throw inside a render ends the process there too. This is pig's own
     * answer, taken from workerman rather than from pi.
     *
     * @param Closure(Throwable): void|null $handler null puts the rethrow back
     */
    public function setErrorHandler(?Closure $handler): void
    {
        $this->onError = $handler;
    }

    /**
     * Keep the next poll from blocking.
     *
     * A tick runs deferred callbacks and only then polls, so anything that finishes
     * during that first phase — a coroutine returning, for one — must say so, or the
     * poll settles in to wait on watchers whose work is already over. Single-threaded,
     * there is no way to interrupt a select() already under way; this makes sure the
     * next one returns at once instead.
     */
    public function wake(): void
    {
        $this->queue[] = static fn () => null;
    }

    /**
     * Report every callback that keeps the loop for longer than `$threshold` seconds — the
     * moments nothing is drawn and no key is read. pig's own, for `PIG_STALL_LOG`: the reporter is
     * given how long it took, where the callback was written, and — when it resumed a coroutine —
     * where that coroutine had suspended before (the slow code starts there) and where it
     * suspended after (it ends there) — and how much of the time PHP's cycle collector took, and
     * how much memory the process held, which a stall nothing in the code explains comes down to.
     * Null stops watching.
     *
     * @param Closure(float $seconds, string $callback, ?string $resumedFrom, ?string $suspendedAt, array{gcRuns: int, gcSeconds: float, memory: int} $runtime): void|null $report
     */
    public function watchStalls(?Closure $report, float $threshold = 0.3): void
    {
        $this->onStall = $report;
        $this->stallThreshold = $threshold;
        $this->lastSuspend = null;
        $this->resumedFrom = null;
        $this->suspendedAt = new \WeakMap();
    }

    /** @internal `Future::await()` says where a coroutine suspends, when stalls are watched. */
    public function noteSuspend(): void
    {
        if ($this->onStall === null) {
            return;
        }

        $this->suspends++;
        $this->lastSuspend = self::where(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12));
        $fiber = \Fiber::getCurrent();

        if ($fiber !== null) {
            $this->suspendedAt[$fiber] = $this->lastSuspend;
        }
    }

    /** @internal `Future::await()` says a coroutine is running again, when stalls are watched. */
    public function noteResume(): void
    {
        $fiber = \Fiber::getCurrent();

        if ($this->onStall === null || $fiber === null) {
            return;
        }

        $this->resumedFrom ??= $this->suspendedAt[$fiber] ?? null;
    }

    /**
     * The first frames outside this package, `file:line` joined by ` < `.
     *
     * @param list<array<string, mixed>> $trace
     */
    private static function where(array $trace): string
    {
        $frames = [];

        foreach ($trace as $frame) {
            $file = (string) ($frame['file'] ?? '');

            if ($file === '' || str_starts_with($file, __DIR__)) {
                continue;
            }

            $frames[] = basename($file) . ':' . ($frame['line'] ?? '?');

            if (count($frames) === 4) {
                break;
            }
        }

        return implode(' < ', $frames);
    }

    /**
     * Run one callback, and hand a throw to the error handler rather than out of the loop.
     *
     * Every callback the loop invokes goes through here — deferred, readable, writable, timer —
     * because a throw from any of them is the same accident with the same consequence, and a
     * wrapper on three of the four is the shape this document keeps calling *a rule present in
     * one place and absent in its sibling*.
     */
    private function safely(Closure $callback, mixed ...$arguments): void
    {
        if ($this->onStall !== null) {
            $this->timed($callback, $arguments);

            return;
        }

        $this->dispatch($callback, $arguments);
    }

    /** @param list<mixed> $arguments */
    private function timed(Closure $callback, array $arguments): void
    {
        $before = $this->suspends;
        // Named before it runs: a coroutine that finishes inside it can no longer say what it ran.
        $name = self::callbackName($callback);
        $this->resumedFrom = null;
        $gc = gc_status();
        $started = hrtime(true);

        try {
            $this->dispatch($callback, $arguments);
        } finally {
            $seconds = (hrtime(true) - $started) / 1e9;

            if ($this->onStall !== null && $seconds >= $this->stallThreshold) {
                $gcAfter = gc_status();
                ($this->onStall)(
                    $seconds,
                    $name,
                    $this->resumedFrom,
                    $this->suspends !== $before ? $this->lastSuspend : null,
                    [
                        'gcRuns' => $gcAfter['runs'] - $gc['runs'],
                        'gcSeconds' => (float) (($gcAfter['collector_time'] ?? 0.0) - ($gc['collector_time'] ?? 0.0)),
                        'memory' => memory_get_usage(true),
                    ],
                );
            }
        }
    }

    /**
     * Where a callback was written, `file:line`. A coroutine's first run is `Async::spawn()`'s
     * starter for every coroutine alike, so for one of those the closure the coroutine runs is
     * named after it: `Async.php:94 → ModelRefresh.php:120`.
     */
    private static function callbackName(Closure $callback): string
    {
        $name = static function (Closure $closure): string {
            $reflection = new \ReflectionFunction($closure);

            return basename((string) $reflection->getFileName()) . ':' . $reflection->getStartLine();
        };
        $described = $name($callback);

        foreach ((new \ReflectionFunction($callback))->getClosureUsedVariables() as $used) {
            if ($used instanceof \Fiber && !$used->isTerminated()) {
                $body = (new \ReflectionFiber($used))->getCallable();
                $fn = $body instanceof Closure ? ((new \ReflectionFunction($body))->getClosureUsedVariables()['fn'] ?? $body) : null;

                return $fn instanceof Closure ? "{$described} → {$name($fn)}" : $described;
            }
        }

        return $described;
    }

    /** @param list<mixed> $arguments */
    private function dispatch(Closure $callback, array $arguments): void
    {
        if ($this->onError === null) {
            $callback(...$arguments);

            return;
        }

        try {
            $callback(...$arguments);
        } catch (Throwable $error) {
            // Not caught: a handler that throws is the application's own bug, and there is
            // nowhere better for it to go than where an unhandled throw already went.
            ($this->onError)($error);
        }
    }

    private function runQueue(): void
    {
        // Snapshot: callbacks queued by these callbacks belong to the next tick,
        // otherwise a self-deferring callback starves I/O forever.
        $queue = $this->queue;
        $this->queue = [];

        foreach ($queue as $at => $callback) {
            try {
                $this->safely($callback);
            } catch (Throwable $error) {
                // A throw out of one callback — the root coroutine failing, with no error
                // handler installed — must not take the rest of the snapshot with it. What was
                // queued behind it goes back to the front, so a message another callback had
                // deferred for delivery still arrives on the next tick. A microtask that throws
                // in JavaScript does not cancel the ones after it either.
                $this->queue = [...array_slice($queue, $at + 1), ...$this->queue];

                throw $error;
            }
        }
    }

    /** Seconds to wait for I/O; null means block until a stream is ready. */
    private function pollTimeout(): ?float
    {
        if ($this->queue !== []) {
            return 0.0;
        }

        $next = null;
        foreach ($this->timers as $timer) {
            if ($next === null || $timer['at'] < $next) {
                $next = $timer['at'];
            }
        }

        if ($next === null) {
            return null;
        }

        // Floor at zero: an overdue timer yields a negative delay, and stream_select()
        // rejects a negative timeout. Zero means "poll once and move on", which is what
        // an overdue timer wants anyway.
        return min(self::MAX_POLL, max(0.0, $next - microtime(true)));
    }

    private function poll(?float $timeout): void
    {
        if ($this->readers === [] && $this->writers === []) {
            // Timers but no streams. stream_select() cannot wait on nothing — PHP 8 raises
            // ValueError("No stream arrays were passed") — so the wait is a sleep. Nothing
            // else can make progress here: with no watchers armed, no callback can fire.
            if ($timeout !== null && $timeout > 0.0) {
                usleep((int) ($timeout * 1_000_000));
            }

            return;
        }

        // A closed stream is dropped from the array by stream_select(), which then
        // reports "No stream arrays were passed" — pointing at the wrong thing entirely.
        // Name the watcher instead: closing a stream without cancelling its watcher is
        // the actual mistake, and it is an easy one to make when a socket hits EOF.
        $read = [];
        foreach ($this->readers as $id => $watcher) {
            if (!is_resource($watcher['stream'])) {
                throw new AsyncError("Reader {$id} watches a closed stream; cancel the watcher before closing it");
            }

            $read[$id] = $watcher['stream'];
        }

        $write = [];
        foreach ($this->writers as $id => $watcher) {
            if (!is_resource($watcher['stream'])) {
                throw new AsyncError("Writer {$id} watches a closed stream; cancel the watcher before closing it");
            }

            $write[$id] = $watcher['stream'];
        }

        [$readIds, $writeIds] = $this->pollContext !== null
            ? $this->waitPoll($timeout)
            : $this->waitSelect($read, $write, $timeout);

        foreach ($readIds as $id) {
            // A callback may have cancelled a later watcher in this same batch.
            if (isset($this->readers[$id])) {
                $this->safely($this->readers[$id]['callback'], $this->readers[$id]['stream']);
            }
        }

        foreach ($writeIds as $id) {
            if (isset($this->writers[$id])) {
                $this->safely($this->writers[$id]['callback'], $this->writers[$id]['stream']);
            }
        }
    }

    /**
     * Wait for readiness with `stream_select()` (PHP 8.3–8.5, and Windows).
     *
     * @param array<string, resource> $read
     * @param array<string, resource> $write
     * @return array{0: list<string>, 1: list<string>}
     */
    private function waitSelect(array $read, array $write, ?float $timeout): array
    {
        // On Windows, Winsock reports failed non-blocking connect() via $except rather than $write.
        $except = \PHP_OS_FAMILY === 'Windows' && $write !== [] ? $write : null;
        $seconds = $timeout === null ? null : (int) $timeout;
        $microseconds = $timeout === null ? 0 : (int) round(($timeout - (int) $timeout) * 1_000_000);

        // stream_select() preserves array keys, so the watcher id survives the call
        // and maps straight back to its callback.
        // stream_select() raises a warning as well as returning false. Capture it with a
        // handler rather than @-suppressing: the message carries the errno this method
        // has to branch on, and silencing it would throw that away.
        $warning = '';
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            $ready = stream_select($read, $write, $except, $seconds, $microseconds);
        } finally {
            restore_error_handler();
        }

        if ($ready === false) {
            $message = $warning !== '' ? $warning : 'unknown error';

            // EINTR (errno 4): a signal arrived while select() was blocked — SIGWINCH on
            // every terminal resize, once the TUI installs its handler. The handler has
            // already run; this is not a failure, and the next tick re-arms the watchers.
            // Matched on the errno rather than the text, which is locale-dependent.
            if (str_contains($message, 'Unable to select [4]')) {
                return [[], []];
            }

            throw new AsyncError("stream_select() failed: {$message}");
        }

        if ($ready === 0) {
            return [[], []];
        }

        $writeIds = array_keys($write);
        if (is_array($except) && $except !== []) {
            $writeIds = array_values(array_unique([...$writeIds, ...array_keys($except)]));
        }

        return [array_keys($read), $writeIds];
    }

    /**
     * Keep `$stream`'s `Io\Poll\Watcher` in line with `$this->streamReaders` and `$this->streamWriters`.
     */
    private function syncPoll(int $streamId, mixed $stream): void
    {
        if ($this->pollContext === null) {
            return;
        }

        $events = [];
        if (($this->streamReaders[$streamId] ?? []) !== []) {
            $events[] = \Io\Poll\Event::Read;
        }
        if (($this->streamWriters[$streamId] ?? []) !== []) {
            $events[] = \Io\Poll\Event::Write;
        }

        $watcher = $this->pollWatchers[$streamId] ?? null;

        if ($events === [] || !is_resource($stream)) {
            unset($this->alwaysReady[$streamId]);

            if ($watcher !== null) {
                unset($this->pollWatchers[$streamId]);

                // Removing the watcher of a closed stream crashes 8.6 builds before php/php-src#23791.
                if (is_resource($stream)) {
                    $watcher->remove();
                }
            }

            return;
        }

        if (isset($this->alwaysReady[$streamId])) {
            return;
        }

        if ($watcher !== null) {
            $watcher->modifyEvents($events);

            return;
        }

        // kqueue accepts regular files, but stops reporting them readable at EOF, so a reader
        // would never see the end (e.g. STDIN redirected from a file). On macOS and BSD, PHP only
        // sets seekable on regular files and directories.
        if ($this->pollContext->getBackend() === \Io\Poll\Backend::Kqueue && (stream_get_meta_data($stream)['seekable'] ?? false)) {
            $this->alwaysReady[$streamId] = true;

            return;
        }

        try {
            $this->pollWatchers[$streamId] = $this->pollContext->add(new \StreamPollHandle($stream), $events, $streamId);
        } catch (\Io\Poll\FailedHandleAddException $e) {
            // epoll reports EPERM as ERROR_NOSUPPORT and kqueue reports EINVAL as ERROR_INVALID
            // for handles that never block (/dev/null, /dev/urandom, regular files on Linux).
            if (in_array($e->getCode(), [
                \Io\Poll\FailedPollOperationException::ERROR_NOSUPPORT,
                \Io\Poll\FailedPollOperationException::ERROR_INVALID,
            ], true)) {
                $this->alwaysReady[$streamId] = true;

                return;
            }

            throw new AsyncError("Io\\Poll\\Context::add() failed: {$e->getMessage()}", previous: $e);
        } catch (\Io\Poll\PollException $e) {
            throw new AsyncError("Io\\Poll\\Context::add() failed: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * Wait for readiness with PHP 8.6's `Io\Poll\Context` (`epoll` / `kqueue`).
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function waitPoll(?float $timeout): array
    {
        if ($this->alwaysReady !== []) {
            $timeout = 0.0;
        }

        $watchers = [];
        if ($this->pollWatchers !== [] && $this->pollContext !== null) {
            if ($timeout === null) {
                $duration = null;
            } else {
                $seconds = (int) $timeout;
                $duration = \Time\Duration::fromSeconds($seconds, (int) (($timeout - $seconds) * 1_000_000_000));
            }

            try {
                $watchers = $this->pollContext->wait($duration);
            } catch (\Io\Poll\FailedPollWaitException $e) {
                if ($e->getCode() === \Io\Poll\FailedPollOperationException::ERROR_INTERRUPTED) {
                    return [[], []];
                }

                throw new AsyncError("Io\\Poll\\Context::wait() failed: {$e->getMessage()}", previous: $e);
            }
        }

        $readIds = [];
        $writeIds = [];

        foreach (array_keys($this->alwaysReady) as $streamId) {
            foreach ($this->streamReaders[$streamId] ?? [] as $id) {
                $readIds[$id] = $id;
            }
            foreach ($this->streamWriters[$streamId] ?? [] as $id) {
                $writeIds[$id] = $id;
            }
        }

        foreach ($watchers as $watcher) {
            /** @var int $streamId */
            $streamId = $watcher->getData();
            // Error and HangUp are reported whether requested or not; wake both sides so a
            // level-triggered backend does not report them again on every wait().
            $aborted = $watcher->hasTriggered(\Io\Poll\Event::Error) || $watcher->hasTriggered(\Io\Poll\Event::HangUp);

            if ($aborted || $watcher->hasTriggered(\Io\Poll\Event::Read)) {
                foreach ($this->streamReaders[$streamId] ?? [] as $id) {
                    $readIds[$id] = $id;
                }
            }

            if ($aborted || $watcher->hasTriggered(\Io\Poll\Event::Write)) {
                foreach ($this->streamWriters[$streamId] ?? [] as $id) {
                    $writeIds[$id] = $id;
                }
            }
        }

        return [array_values($readIds), array_values($writeIds)];
    }

    private function runTimers(): void
    {
        $now = microtime(true);

        foreach ($this->timers as $id => $timer) {
            if ($timer['at'] > $now) {
                continue;
            }

            unset($this->timers[$id]);
            $this->safely($timer['callback']);
        }
    }
}

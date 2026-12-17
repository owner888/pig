<?php

declare(strict_types=1);

namespace Pig\Tui;

use Closure;
use Fiber;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\Async\Loop;

/**
 * Run a command and take what it printed.
 *
 * For the small external tools a terminal program has to ask things of — what is on the
 * clipboard, what files are in this tree. The output may be binary, so it is handled as
 * bytes throughout; and the command may hang, so there is a deadline, because a paste
 * that never returns freezes the whole UI.
 */
final class Process
{
    /** How long to wait for a command by default. Long enough for a slow clipboard. */
    public const float DEFAULT_TIMEOUT = 2.0;

    /** How long to sleep between reads while waiting. */
    private const int POLL_MICROSECONDS = 5_000;

    /** Exit code for a command this killed rather than let finish. */
    public const int STOPPED = -1;

    /** How much to take off a pipe at a time, for the loop-driven reads. */
    private const int READ_CHUNK = 65536;

    /**
     * Kill a command and everything it started.
     *
     * Killing the shell alone is not enough. `npm test` is the shell's child and the test runner
     * is its grandchild; kill the shell and the runner keeps going, holding the port it bound and
     * writing to a terminal that has moved on. Upstream's stdio MCP transport has the same problem
     * with `npx` and `uvx` wrappers and solves it with a process group; PHP cannot make one
     * through `proc_open`, and macOS has no `setsid`, so the tree is walked from `ps` instead.
     *
     * Children are killed before their parents, so nothing gets a chance to start more. `$signal`
     * is 9 by default; a graceful shutdown passes 15 first and comes back with 9 later.
     */
    public static function killTree(int $pid, int $signal = 9): void
    {
        foreach (array_reverse(self::descendants($pid)) as $child) {
            self::kill($child, $signal);
        }

        // A command started with `setsid()` (`Run::start()`) leads its own process group (`-$pid`),
        // never pig's own, so signalling the group catches grandchildren that reparented to init.
        if (function_exists('posix_getpgid') && function_exists('posix_getpgrp')) {
            $pgid = posix_getpgid($pid);
            if ($pgid !== false && $pgid === $pid && $pgid !== posix_getpgrp()) {
                self::kill(-$pid, $signal);
            }
        }

        self::kill($pid, $signal);
    }

    /**
     * Every process below $pid, parents before children.
     *
     * @return list<int>
     */
    public static function descendants(int $pid): array
    {
        $children = self::childrenByParent();
        $found = [];
        $queue = [$pid];

        while ($queue !== []) {
            $current = array_shift($queue);

            foreach ($children[$current] ?? [] as $child) {
                $found[] = $child;
                $queue[] = $child;
            }
        }

        return $found;
    }

    /** @return array<int, list<int>> */
    private static function childrenByParent(): array
    {
        // One `ps` for the whole tree: asking per process would be a fork per node, and this
        // runs when someone has just pressed Escape and is waiting.
        $output = self::capture(['ps', '-eo', 'pid=,ppid='], 2.0);

        if ($output === null) {
            return [];
        }

        $children = [];

        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $line, $match) === 1) {
                $children[(int) $match[2]][] = (int) $match[1];
            }
        }

        return $children;
    }

    private static function kill(int $pid, int $signal): void
    {
        if (function_exists('posix_kill')) {
            posix_kill($pid, $signal);

            return;
        }

        self::capture(['kill', '-' . $signal, (string) $pid], 2.0);
    }

    /**
     * Wait for a process to be over, close it, and report what `$?` would have said.
     *
     * Two things about `proc_get_status()` decide the shape of this, and both were measured
     * rather than read — identically on 8.3 and 8.4:
     *
     * **A command finishes twice: its pipes close, and then it exits.** Waiting for the
     * first and then asking for the status is answered `running: true` about one time in
     * eight on a loaded machine, and a command that closes its own standard output first is
     * in that window for the whole of its remaining life. In that window `signaled` is false,
     * so a command something killed reads as one that chose its own exit code.
     *
     * **And the status is readable exactly once.** The first call that reports the process
     * gone carries `signaled: true, termsig: 15`; every later call says `signaled: false,
     * termsig: 0` and `exitcode: -1`, and `proc_close()` says -1 too, because that first
     * call is the one that reaped the child. So there is no asking again later: the answer
     * is kept from the read that carries it, and `proc_close()`'s own return is not used.
     *
     * Polled, because PHP offers no waiting that leaves the status readable afterwards —
     * `proc_close()` is the blocking wait and it is also the end of the resource. **On the
     * loop, so the wait is not a freeze**: by the time this is reached the pipes are shut,
     * so nothing else would wake the loop, and `proc_close()` would hold the one thread for
     * as long as the command had left. **With no fiber to suspend it sleeps**, for
     * `runAsync()`'s reason — blocking is correct where there is no loop being kept alive.
     *
     * There is no deadline here on purpose. Whoever is waiting has one — `Run::wait()`'s
     * timer and `runAsync()`'s are both still armed across this — and a second one
     * underneath would cut a command short on a rule nobody asked for.
     *
     * @param resource|null $process
     * @param array<string, mixed>|null $status the first status that reported it gone, if already read
     */
    public static function awaitFinish(mixed $process, ?array $status = null): int
    {
        if (!is_resource($process)) {
            return $status !== null ? self::codeOf($status) : 0;
        }

        while ($status === null || $status['running'] === true) {
            $status = proc_get_status($process);

            if ($status['running'] !== true) {
                break;
            }

            if (Fiber::getCurrent() === null) {
                usleep(self::POLL_MICROSECONDS);

                continue;
            }

            Async::delay(self::POLL_MICROSECONDS / 1_000_000);
        }

        $exit = self::codeOf($status);
        proc_close($process);

        return $exit;
    }

    /**
     * What `$?` would have said, read off the one status that carries it.
     *
     * A command something killed is reported by PHP as the **signal number** — 9 for a
     * SIGKILL — where every shell reports 128 + the signal. 137 is the number a model has
     * seen a thousand times and reads as "something killed this, probably for memory"; told
     * "code 9" it goes looking for an exit code the program chose. Upstream has the opposite
     * bug and it is worse: Node reports `code: null` there, which its
     * `code !== 0 && code !== null` guard treats as **success**, so a segfaulting build comes
     * back as a command that worked.
     *
     * One implementation, because the answer has to be the same whichever door a command came
     * in by. This translation used to be in `runAsync()` and in `Tools\Run::close()` and
     * nowhere else, so `run()` — which is what `runAsync()` becomes with no fiber — reported 9
     * for the very command `runAsync()` reported 137 for.
     *
     * @param array<string, mixed> $status the first `proc_get_status()` that reported it gone
     */
    private static function codeOf(array $status): int
    {
        if (($status['signaled'] ?? false) === true && ($status['termsig'] ?? 0) > 0) {
            return 128 + (int) $status['termsig'];
        }

        return (int) ($status['exitcode'] ?? -1);
    }

    /**
     * Standard output, or null when the command failed, was not found, or timed out.
     *
     * Null rather than an exception: every caller here is asking whether a capability is
     * present, and "this machine has no `wl-paste`" is an answer, not an error.
     *
     * A caller that needs to tell "it ran and said nothing" from "it did not run" wants
     * `run()` instead — conflating the two turns a broken command into an empty result.
     *
     * @param list<string> $command the program and its arguments, unquoted
     * @param string|null  $cwd     where to run it; null means wherever pig was started
     */
    public static function capture(array $command, float $timeout = self::DEFAULT_TIMEOUT, ?string $cwd = null): ?string
    {
        [$exit, $output] = self::run($command, $timeout, $cwd);

        return $exit === 0 ? $output : null;
    }

    /**
     * The same as `run()`, but it suspends the fiber instead of stopping the loop.
     *
     * `run()` polls with `usleep()`, which is right for the two-second probes it was written
     * for and wrong for anything a person waits through: while it sleeps there are no
     * keystrokes, no spinner and no escape, because the one thread is inside the sleep. A
     * hook that runs a linter is thirty seconds of a terminal that will not answer.
     *
     * So the pipes go on the loop — the same `select()` that waits on the model's socket —
     * and this parks on a `Deferred` until they close. Everything else is `run()`'s: the same
     * return shape, the same STOPPED for a timeout, the same single `proc_terminate()` that
     * kills the command and not its grandchildren (`Tools\Shell::killTree()` is the answer to
     * that and lives above this package).
     *
     * **With no fiber to suspend, this is `run()`.** Not a fallback papering over a failure:
     * blocking is the correct thing to do when there is no loop being kept alive — a hook
     * factory runs at startup, long before `Async::run()`, and a command there has nothing to
     * be polite to.
     *
     * **A signal kills it**, which is the other half of not freezing: the screen staying alive
     * is no use if escape then has nothing to stop. `STOPPED` covers both ends of that, since
     * "this was not allowed to finish" is what the caller acts on either way.
     *
     * **`$maxBuffer` caps stdout and stderr together**, upstream's `ExecOptions.maxBuffer`: the
     * bytes past it are not kept, the command is killed (STOPPED) and the fourth element is
     * true. A multi-byte character the cut went through is dropped rather than left half there.
     *
     * @param list<string>     $command
     * @param string|null      $cwd       where to run it; null means wherever pig was started
     * @param AbortSignal|null $signal    kills the command and returns STOPPED
     * @param int|null         $maxBuffer combined output byte limit; null for none
     * @return array{0: int, 1: string, 2: string, 3: bool} STOPPED as the code when it timed
     *         out, was aborted, went over $maxBuffer or could not be started; 128 + the signal
     *         when something killed it; whether the output was cut at $maxBuffer
     */
    public static function runAsync(
        array $command,
        float $timeout = self::DEFAULT_TIMEOUT,
        ?string $cwd = null,
        ?AbortSignal $signal = null,
        ?int $maxBuffer = null,
    ): array {
        if ($command === []) {
            throw new TuiError('Process::runAsync() needs a command');
        }

        self::checkMaxBuffer($maxBuffer);

        if (Fiber::getCurrent() === null) {
            return self::run($command, $timeout, $cwd, $maxBuffer);
        }

        $result = self::captureResult($command, $timeout, $cwd, $signal, $maxBuffer);
        // Existing host callers use STOPPED rather than the extension API's separate status fields.
        return [$result['killed'] || $result['failedToStart'] ? self::STOPPED : $result['code'],
            $result['stdout'], $result['failedToStart'] ? '' : $result['stderr'], $result['truncated']];
    }

    /**
     * Capture the same process with its actual exit status and a separate cancellation flag.
     * @param list<string> $command
     * @return array{code:int,stdout:string,stderr:string,killed:bool,truncated:bool,failedToStart:bool}
     * @internal used by the extension exec result and the legacy host capture tuple
     */
    public static function captureResult(
        array $command,
        float $timeout,
        ?string $cwd,
        ?AbortSignal $signal,
        ?int $maxBuffer,
        #[\SensitiveParameter] ?string $input = null,
    ): array
    {
        if ($command === []) {
            throw new TuiError('Process::captureResult() needs a command');
        }
        self::checkMaxBuffer($maxBuffer);
        if (Fiber::getCurrent() === null) {
            return Async::run(static fn (): array => self::captureResult($command, $timeout, $cwd, $signal, $maxBuffer, $input));
        }
        $collected = ['', ''];
        $truncated = false;

        [$exit, $stopped, $launchError] = self::pump(
            $command,
            $timeout,
            $cwd,
            $signal,
            static function (int $fd, string $chunk) use (&$collected, &$truncated, $maxBuffer): bool {
                $kept = self::withinCap($chunk, strlen($collected[0]) + strlen($collected[1]), $maxBuffer);
                $collected[$fd - 1] .= $kept;

                if ($kept !== $chunk) {
                    // False kills the command and stops reading both pipes, so a descendant
                    // still writing cannot keep this waiting.
                    $truncated = true;

                    return false;
                }

                return true;
            },
            $input,
        );

        if ($truncated) {
            $collected = array_map(self::withoutPartialCharacter(...), $collected);
        }

        return [
            'code' => $launchError !== null || $exit === self::STOPPED || ($stopped && $exit === 0) ? 1 : $exit,
            'stdout' => $collected[0],
            'stderr' => $launchError ?? $collected[1],
            'killed' => $stopped && $launchError === null,
            'truncated' => $truncated,
            'failedToStart' => $launchError !== null,
        ];
    }

    /** @throws TuiError for a negative limit, as upstream's RangeError rejects it before spawning */
    private static function checkMaxBuffer(?int $maxBuffer): void
    {
        if ($maxBuffer !== null && $maxBuffer < 0) {
            throw new TuiError("maxBuffer must be a nonnegative integer, got {$maxBuffer}");
        }
    }

    /** The part of $chunk that still fits under $maxBuffer once $taken bytes are kept. */
    private static function withinCap(string $chunk, int $taken, ?int $maxBuffer): string
    {
        if ($maxBuffer === null || strlen($chunk) <= $maxBuffer - $taken) {
            return $chunk;
        }

        return substr($chunk, 0, max(0, $maxBuffer - $taken));
    }

    /**
     * $bytes without a UTF-8 sequence the end cut short — upstream discards its decoders'
     * incomplete suffix on truncation rather than flush it into a replacement character.
     */
    private static function withoutPartialCharacter(string $bytes): string
    {
        $length = strlen($bytes);

        for ($back = 1; $back <= min(4, $length); $back++) {
            $byte = ord($bytes[$length - $back]);

            if (($byte & 0xC0) === 0x80) {
                continue;
            }

            $needs = match (true) {
                $byte >= 0xF0 => 4,
                $byte >= 0xE0 => 3,
                $byte >= 0xC0 => 2,
                default => 1,
            };

            return $needs > $back ? substr($bytes, 0, $length - $back) : $bytes;
        }

        return $bytes;
    }

    /**
     * Run a command on the loop and hand its output to $onLine as the lines arrive.
     *
     * `stream()` on the loop, and the pair is `run()`/`runAsync()` over again: a tool runs inside
     * the agent's fiber, so a poll with `usleep()` there stops the keyboard, the spinner and
     * escape for as long as the command takes. Measured on a command lasting half a second with a
     * 20ms timer armed: the blocking one let the loop tick **0** times and this one lets it tick
     * 24 of ~25.
     *
     * Upstream's `grep.ts` is an async `spawn`, so this is the shape the port was missing rather
     * than one pig invented — its `find.ts` is `spawnSync`, which is the opposite case and why
     * `FindTool` says what it says.
     *
     * With no fiber to suspend this is `stream()`, so a test calling a tool directly still gets
     * the blocking version and nothing outside a session changes.
     *
     * @param list<string>          $command
     * @param Closure(string): bool $onLine  false to stop reading and kill the command
     * @param string|null           $cwd     where to run it; null means wherever pig was started
     * @return array{0: int, 1: string} the exit code — STOPPED when $onLine asked to stop, when
     *         the deadline passed or when the signal was raised — and its standard error
     */
    public static function streamAsync(
        array $command,
        Closure $onLine,
        float $timeout = self::DEFAULT_TIMEOUT,
        ?AbortSignal $signal = null,
        ?string $cwd = null,
    ): array {
        if ($command === []) {
            throw new TuiError('Process::streamAsync() needs a command');
        }

        if (Fiber::getCurrent() === null) {
            return self::stream($command, $onLine, $timeout, $cwd);
        }

        $buffer = '';
        $errors = '';

        [$exit, $stopped] = self::pump(
            $command,
            $timeout,
            $cwd,
            $signal,
            static function (int $fd, string $chunk) use (&$buffer, &$errors, $onLine): bool {
                if ($fd === 2) {
                    // Kept, not just drained: a command that fails has said why on this pipe.
                    $errors .= $chunk;

                    return true;
                }

                $buffer .= $chunk;

                // Only whole lines are delivered; the tail of a half-read line waits for the
                // rest, because a caller parsing JSON per line cannot do anything with half.
                while (($newline = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $newline);
                    $buffer = substr($buffer, $newline + 1);

                    if (!$onLine($line)) {
                        return false;
                    }
                }

                return true;
            },
        );

        // A last line with no newline after it, which `stream()` delivers the same way.
        if (!$stopped && $buffer !== '') {
            $onLine($buffer);
        }

        return [$stopped ? self::STOPPED : $exit, $errors];
    }

    /**
     * The loop-side scaffolding `runAsync()` and `streamAsync()` share.
     *
     * A watcher per pipe, a timeout timer, an abort listener, and the wait for the **process**
     * rather than for its pipes — every one of those has a reason written on `runAsync()` or
     * `awaitFinish()`, and two copies of them would be two things that can come to disagree
     * about what killing a command means. Extracted from `runAsync()`, whose cases pass
     * unchanged, which is the evidence that it was an extraction and not a rewrite.
     *
     * @param list<string>               $command
     * @param Closure(int, string): bool $onChunk the fd and the bytes; false kills the command
     * @return array{0: int, 1: bool, 2: ?string} exit code, whether this stopped it, launch failure if any
     */
    private static function pump(
        array $command,
        float $timeout,
        ?string $cwd,
        ?AbortSignal $signal,
        Closure $onChunk,
        ?string $input = null,
    ): array {
        if ($signal?->aborted() ?? false) {
            return [self::STOPPED, true, null];
        }

        $launchError = null;
        set_error_handler(static function (int $severity, string $message) use (&$launchError): bool {
            $launchError = $message;
            return true;
        });

        try {
            $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            if ($input !== null) {
                $descriptors[0] = ['pipe', 'r'];
            }
            $process = proc_open($command, $descriptors, $pipes, $cwd);
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            return [self::STOPPED, true, $launchError ?? 'Could not start the command.'];
        }

        $open = count($pipes);
        $watchers = [];
        $finished = new Deferred();

        $close = static function (int $fd) use (&$watchers, &$pipes, &$open, $finished): void {
            // Cancelled before the close, or `stream_select()` drops a closed stream and then
            // fails with an error that names nothing.
            if (isset($watchers[$fd])) {
                Loop::get()->cancel($watchers[$fd]);
                unset($watchers[$fd]);
            }

            if (is_resource($pipes[$fd] ?? null)) {
                fclose($pipes[$fd]);
            }

            unset($pipes[$fd]);
            $open--;

            if ($open <= 0 && !$finished->future->isComplete()) {
                $finished->complete(null);
            }
        };

        $stopped = false;
        $kill = static function () use (&$stopped, $process, $finished): void {
            $stopped = true;

            if (is_resource($process)) {
                proc_terminate($process, 9);
            }

            // Stop waiting rather than waiting for the pipes to close, which is not the same
            // thing: `proc_terminate()` kills the command and not its children, so
            // `sh -c 'echo; sleep 5'` leaves `sleep` holding the pipe open and EOF never
            // comes. A command that was not allowed to finish has finished as far as the
            // caller is concerned, and what the watchers have already read is what there is.
            if (!$finished->future->isComplete()) {
                $finished->complete(null);
            }
        };

        // Feed stdin alongside both readers. A slow SSH upload must not stall every Web socket.
        if ($input === '') {
            $close(0);
        } elseif ($input !== null) {
            stream_set_blocking($pipes[0], false);
            $offset = 0;
            $watchers[0] = Loop::get()->onWritable($pipes[0], static function () use (&$pipes, $input, &$offset, $close, $kill): void {
                // A child that closes stdin early gives EPIPE, even if it exits successfully.
                set_error_handler(static fn (): bool => true);
                try {
                    $written = fwrite($pipes[0], substr($input, $offset, self::READ_CHUNK));
                } finally {
                    restore_error_handler();
                }
                if ($written === false) {
                    $kill();
                    return;
                }
                $offset += $written;
                if ($offset === strlen($input)) {
                    $close(0);
                }
            });
        }

        // After `$kill`, because a closure captures by value: a reader armed before it existed
        // would hold null, and a line asking to stop would call nothing.
        foreach ([1, 2] as $fd) {
            stream_set_blocking($pipes[$fd], false);
            $watchers[$fd] = Loop::get()->onReadable(
                $pipes[$fd],
                static function () use ($fd, &$pipes, $close, $onChunk, $kill): void {
                    $pipe = $pipes[$fd] ?? null;

                    if (!is_resource($pipe)) {
                        return;
                    }

                    $chunk = fread($pipe, self::READ_CHUNK);

                    if ($chunk === false || $chunk === '') {
                        if (feof($pipe)) {
                            $close($fd);
                        }

                        return;
                    }

                    if (!$onChunk($fd, $chunk)) {
                        $kill();
                    }
                },
            );
        }

        $listener = $signal?->onAbort($kill);
        $timer = $timeout > 0
            ? Loop::get()->delay($timeout, $kill)
            : null;

        $exit = 0;

        try {
            $finished->future->await();
            // The pipes closing is not the command exiting, and the code is a fact about the
            // process — see `awaitFinish()`. Inside the try, so the timeout and the abort above
            // still reach a command that shut its own output and carried on.
            $exit = self::awaitFinish($process);
        } finally {
            if ($timer !== null) {
                // A pending timer keeps the loop from ever going idle, so `bin/pig` would
                // not exit.
                Loop::get()->cancel($timer);
            }

            if ($listener !== null) {
                $signal?->removeListener($listener);
            }

            foreach (array_keys($watchers) as $fd) {
                $close($fd);
            }
        }

        return [$exit, $stopped, null];
    }

    /**
     * Exit code, standard output and standard error.
     *
     * Blocking: it polls with `usleep()`, so nothing else in this process runs while it
     * waits. Right for a two-second probe, wrong for anything a person waits through — see
     * `runAsync()`, which is the same thing on the loop.
     *
     * @param list<string> $command
     * @param string|null  $cwd       where to run it; null means wherever pig was started
     * @param int|null     $maxBuffer combined output byte limit, as `runAsync()`'s; null for none
     * @return array{0: int, 1: string, 2: string, 3: bool} STOPPED as the code when it timed
     *         out, went over $maxBuffer or could not be started; 128 + the signal when
     *         something killed it; whether the output was cut at $maxBuffer
     */
    public static function run(array $command, float $timeout = self::DEFAULT_TIMEOUT, ?string $cwd = null, ?int $maxBuffer = null): array
    {
        if ($command === []) {
            throw new TuiError('Process::run() needs a command');
        }

        self::checkMaxBuffer($maxBuffer);

        // The array form: PHP builds the argv itself, so an argument with a space in it
        // stays one argument and nothing has to be quoted.
        //
        // A missing program makes proc_open warn and return false. The warning is caught
        // rather than suppressed, because suppression would hide the other reasons it can
        // fail; the value is what decides, and here failure means "not on this machine".
        set_error_handler(static fn (): bool => true);

        try {
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            return [self::STOPPED, '', '', false];
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $errors = '';
        $deadline = microtime(true) + $timeout;
        $timedOut = false;
        $truncated = false;

        // At most one byte past the cap off a pipe, which is enough to know it was passed.
        $read = static function ($pipe, string &$into) use (&$output, &$errors, &$truncated, $maxBuffer): void {
            $taken = strlen($output) + strlen($errors);
            $chunk = (string) stream_get_contents($pipe, $maxBuffer === null ? null : max(0, $maxBuffer - $taken) + 1);
            $kept = self::withinCap($chunk, $taken, $maxBuffer);
            $into .= $kept;
            $truncated = $truncated || $kept !== $chunk;
        };

        while (true) {
            $read($pipes[1], $output);
            // Read stderr too, or a command that writes a lot to it fills the pipe and
            // blocks forever with nothing on stdout to show for it.
            $read($pipes[2], $errors);

            $status = proc_get_status($process);

            if (!$status['running']) {
                break;
            }

            if ($truncated || microtime(true) >= $deadline) {
                $timedOut = true;
                // 9 rather than SIGKILL: the constant comes from ext-pcntl, and a command runner
                // should not need an extension to give up on a command.
                proc_terminate($process, 9);

                break;
            }

            self::waitForOutput([$pipes[1], $pipes[2]], $deadline);
        }

        if (!$truncated) {
            $read($pipes[1], $output);
            $read($pipes[2], $errors);
        }

        fclose($pipes[1]);
        fclose($pipes[2]);

        // The status the loop already read is the answer: it is only carried by the one call
        // that found the process gone, and `proc_close()` after it reports -1 for a command
        // something killed. See `awaitFinish()`.
        $exit = self::codeOf($status);
        proc_close($process);

        if ($truncated) {
            return [self::STOPPED, self::withoutPartialCharacter($output), self::withoutPartialCharacter($errors), true];
        }

        return [$timedOut ? self::STOPPED : $exit, $output, $errors, false];
    }

    /**
     * `run()`'s wait between reads: until one of its pipes has something to read, for at most
     * `POLL_MICROSECONDS` and never past `$deadline`.
     *
     * It used to sleep the whole interval whatever was waiting, so a command that writes a lot was
     * read a pipe buffer per 5 ms sleep: 320 KB on stderr took 16–27 ms on Linux, and 3–5 ms woken on
     * data. Waking on data drains as fast as the command writes. A pipe at its end is left out, because
     * it reads as ready for ever and would spin the loop until the process is reaped; with both
     * there, the wait is the plain sleep, the gap between a command closing its output and exiting.
     *
     * @param list<resource> $pipes
     */
    private static function waitForOutput(array $pipes, float $deadline): void
    {
        $microseconds = (int) max(0, min(self::POLL_MICROSECONDS, ($deadline - microtime(true)) * 1_000_000));
        $open = array_values(array_filter($pipes, static fn ($pipe): bool => !feof($pipe)));

        if ($open === []) {
            usleep($microseconds);

            return;
        }

        $write = null;
        $except = null;
        // A signal landing during the wait makes `stream_select()` warn and return false; that is
        // only a shorter wait, and the loop reads and checks again.
        set_error_handler(static fn (): bool => true);

        try {
            stream_select($open, $write, $except, 0, $microseconds);
        } finally {
            restore_error_handler();
        }
    }

    /** @param list<string> $command */
    public static function feedAsync(array $command, string $input, float $timeout, ?int &$exitCode = null): bool
    {
        if ($command === []) {
            throw new TuiError('Process::feedAsync() needs a command');
        }
        if (Fiber::getCurrent() === null) {
            return self::feed($command, $input, $timeout, exitCode: $exitCode);
        }

        [$exit, $stopped] = self::pump($command, $timeout, null, null, static fn (): bool => true, $input);
        $exitCode = $stopped ? null : $exit;
        return $exitCode === 0;
    }

    /**
     * Run a command, give it $input on standard input, and wait for it to finish.
     *
     * For the programs that take their argument that way rather than on the command line
     * — `pbcopy`, `wl-copy`, `xclip` — where passing the text as an argument would put it
     * in the process list for anyone to read, if the length limit allowed it at all.
     *
     * The write is looped and the pipe is closed before waiting: a large clipboard fills
     * the pipe buffer, and a program that has not been told the input ended will not exit.
     *
     * `$detached` is upstream's `detached: process.platform !== "win32"` for the clipboard writers:
     * "Detach on POSIX so the daemon leaves pi's process group and Ctrl+Z suspend (SIGTSTP to the
     * group) does not stop the clipboard owner (#11179)" — `wl-copy`, `xclip` and `xsel` stay
     * behind to serve the clipboard, and a stopped one hangs every paste in the shell. PHP's
     * `proc_open()` cannot start a new session itself, so the command goes through `inNewSession()`:
     * `setsid` where there is one (util-linux), and on macOS, which has none, PHP's own
     * `posix_setsid()` before the exec — `pbcopy` was left in pig's group there, the one platform
     * upstream detaches everywhere and this did not.
     *
     * @param list<string> $command
     * @param string|null  $cwd     where to run it; null means wherever pig was started
     * @return bool whether it ran and exited cleanly
     */
    public static function feed(array $command, string $input, float $timeout = self::DEFAULT_TIMEOUT, bool $detached = false, ?string $cwd = null, ?int &$exitCode = null): bool
    {
        $exitCode = null;
        if ($command === []) {
            throw new TuiError('Process::feed() needs a command');
        }

        if ($detached) {
            $command = self::inNewSession($command);
        }

        // Same reason as run(): a missing program makes proc_open warn, and the value is
        // what decides rather than the warning.
        set_error_handler(static fn (): bool => true);

        try {
            $process = proc_open(
                $command,
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $cwd,
            );
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            return false;
        }

        $written = 0;
        $length = strlen($input);
        $deadline = microtime(true) + $timeout;

        while ($written < $length && microtime(true) < $deadline) {
            $count = fwrite($pipes[0], substr($input, $written));

            if ($count === false) {
                break;
            }

            $written += $count;

            if ($count === 0) {
                usleep(self::POLL_MICROSECONDS);
            }
        }

        // Closed before the wait, because that is what says the input has ended.
        fclose($pipes[0]);

        // The status is kept rather than asked for twice: only the call that finds the process
        // gone carries the real answer — see `awaitFinish()`.
        while (true) {
            $status = proc_get_status($process);

            if (!$status['running'] || microtime(true) >= $deadline) {
                break;
            }

            usleep(self::POLL_MICROSECONDS);
        }

        $timedOut = (bool) $status['running'];

        if ($timedOut) {
            proc_terminate($process, 9);
        }

        fclose($pipes[1]);
        fclose($pipes[2]);

        $exit = self::codeOf($status);
        proc_close($process);

        $exitCode = $timedOut ? null : $exit;
        return $written === $length && $exitCode === 0;
    }

    /**
     * How often to look at a program that has the terminal, when asked to wait politely.
     *
     * Fifty milliseconds is imperceptible to whoever is typing in it and cheap enough that
     * the polling does not show up anywhere.
     */
    private const float TTY_POLL = 0.05;

    /**
     * Hand the terminal to a program and wait for it to give it back.
     *
     * For a full-screen program the person is going to use — `vim`, `nano`, `code --wait`.
     * All three streams go to `/dev/tty` rather than to pipes, because the whole point is
     * that it talks to the terminal itself; nothing here reads its output.
     *
     * **The caller must stop the TUI first**, or two programs draw over each other and raw
     * mode is left on while the editor is trying to set its own.
     *
     * **There is no timeout, and that is deliberate** — the one method here without one.
     * Every other has one because a command that hangs must not hang pig; this one is a
     * person editing, and a timeout would kill their editor mid-sentence. (Upstream has no
     * timeout either: `spawnSync` takes one and `openExternalEditor()` does not pass it.)
     *
     * $yield is how a caller that has an event loop keeps it turning while the person
     * types: without it this blocks until the program exits, and a model streaming into an
     * unread socket eventually gives up. It is a closure rather than a call into
     * `Pig\Async` because that would point this package at one it does not depend on — and
     * because how to yield is the caller's business, not this method's.
     *
     * @param list<string>         $command the program and its arguments, unquoted
     * @param Closure(): void|null $yield   called repeatedly while the program runs
     * @return int the exit code, or STOPPED when it could not be started
     */
    /** The first executable called $name on `PATH`, or null. */
    /**
     * $command started in a session of its own — upstream's `spawn(..., { detached: true })`, which
     * calls `setsid()` in the child before the exec. `proc_open()` cannot, so it is `setsid` in front
     * where there is one, and otherwise this PHP calling `posix_setsid()` and `pcntl_exec()`ing the
     * command (macOS has no `setsid`). As it was where neither is there, and on Windows.
     *
     * @param list<string> $command
     * @return list<string>
     */
    public static function inNewSession(array $command): array
    {
        if (PHP_OS_FAMILY === 'Windows' || $command === []) {
            return $command;
        }

        if (($setsid = self::onPath('setsid')) !== null) {
            return [$setsid, ...$command];
        }

        // `pcntl_exec()` takes no PATH lookup: the program by its full path, or nothing changes.
        $program = str_contains($command[0], '/') ? $command[0] : self::onPath($command[0]);

        if ($program === null || !function_exists('posix_setsid') || !function_exists('pcntl_exec')) {
            return $command;
        }

        return [
            PHP_BINARY,
            '-r',
            'if (function_exists("posix_setsid")) { posix_setsid(); } pcntl_exec($argv[1], array_slice($argv, 2)); exit(127);',
            '--',
            $program,
            ...array_slice($command, 1),
        ];
    }

    private static function onPath(string $name): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $candidate = rtrim($dir, '/') . '/' . $name;

            if ($dir !== '' && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public static function interactive(array $command, ?Closure $yield = null): int
    {
        if ($command === []) {
            throw new TuiError('Process::interactive() needs a command');
        }

        $descriptors = [
            0 => ['file', '/dev/tty', 'r'],
            1 => ['file', '/dev/tty', 'w'],
            2 => ['file', '/dev/tty', 'w'],
        ];

        // Caught rather than suppressed, for the same reason as `run()`: a missing program
        // makes proc_open warn, and the value is what decides.
        set_error_handler(static fn (): bool => true);

        try {
            $process = proc_open($command, $descriptors, $pipes);
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            return self::STOPPED;
        }

        // Polled rather than waited on, when there is somewhere to yield to. `proc_close()`
        // waits, so reaching it once the program has already exited costs nothing.
        while ($yield !== null && proc_get_status($process)['running']) {
            $yield();
        }

        // The one exit code here that is not translated, and not an oversight: the caller asks
        // whether the person saved, so anything but 0 says the same thing. With a $yield the
        // loop above has already taken the status that carries the answer; without one there is
        // nothing to wait with, and `proc_close()` is the wait.
        return proc_close($process);
    }

    /** How long to wait between looks at a program that has the terminal. */
    public static function ttyPollSeconds(): float
    {
        return self::TTY_POLL;
    }

    /**
     * Run a command and hand its output to $onLine as the lines arrive.
     *
     * For a program that can produce far more than is wanted — a search across a large
     * repository — where waiting for it to finish means holding all of that in memory
     * for nothing. Returning false from $onLine kills it there and then.
     *
     * **Standard error comes back with the exit code**, as it does from `run()`, and for the
     * reason written on the `fd` trap: a command that failed has said why, and a caller left
     * with only a number reports "exited with code 2" where the program said `regex parse
     * error: …` and pointed at the character. It used to be read and dropped on the floor here
     * — read so the pipe could not fill and block, which is right, and dropped because nothing
     * asked for it, which is how `grep` came to tell the model a number.
     *
     * @param list<string>          $command
     * @param Closure(string): bool $onLine  false to stop reading and kill the command
     * @param string|null           $cwd     where to run it; null means wherever pig was started
     * @return array{0: int, 1: string} the exit code — STOPPED when $onLine asked to stop, and
     *         128 + the signal when something killed it — and whatever it wrote to standard error
     */
    public static function stream(array $command, Closure $onLine, float $timeout = self::DEFAULT_TIMEOUT, ?string $cwd = null): array
    {
        if ($command === []) {
            throw new TuiError('Process::stream() needs a command');
        }

        set_error_handler(static fn (): bool => true);

        try {
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            return [self::STOPPED, ''];
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $buffer = '';
        $errors = '';
        $stopped = false;
        $deadline = microtime(true) + $timeout;
        // The one status read that carries the answer, kept because every later one says
        // `signaled: false` — see `awaitFinish()`. This loop goes round again after the process
        // has gone when there is still output to take off the pipe, so it cannot be the last.
        $final = null;

        while (true) {
            $chunk = stream_get_contents($pipes[1]);
            // Kept, not just drained: a command that fails has said why on this pipe.
            $errors .= (string) stream_get_contents($pipes[2]);
            $buffer .= (string) $chunk;

            // Only whole lines are delivered; the tail of a half-read line waits for the
            // rest, because a caller parsing JSON per line cannot do anything with half.
            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $newline);
                $buffer = substr($buffer, $newline + 1);

                if (!$onLine($line)) {
                    $stopped = true;

                    break 2;
                }
            }

            $status = proc_get_status($process);

            if ($final === null && $status['running'] !== true) {
                $final = $status;
            }

            if (!$status['running'] && ($chunk === false || $chunk === '')) {
                break;
            }

            if (microtime(true) >= $deadline) {
                $stopped = true;

                break;
            }

            if ($status['running']) {
                usleep(self::POLL_MICROSECONDS);
            }
        }

        if ($stopped) {
            proc_terminate($process, 9);
        } elseif ($buffer !== '') {
            $onLine($buffer);
        }

        $errors .= (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        // Null only when this killed the command, which is reported as STOPPED either way.
        $exit = $final === null ? self::STOPPED : self::codeOf($final);
        proc_close($process);

        return [$stopped ? self::STOPPED : $exit, $errors];
    }
}

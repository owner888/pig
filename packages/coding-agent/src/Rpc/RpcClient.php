<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Rpc;

use Closure;
use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\Async\Loop;

/**
 * The other end of RPC mode: start `bin/pig --mode rpc` and drive it.
 *
 * Upstream's `modes/rpc/rpc-client.ts`. `RpcMode`'s docblock used to say this had no counterpart
 * because "a host writes JSON lines in whatever language it is in", and that is still true of a host
 * written in something else — but it left pig with **no test of the protocol as a protocol**.
 * `RpcModeTest` builds an `RpcMode` in process and hands it two streams, which tests the dispatch
 * and not the wire: not the binary starting, not a line crossing a pipe, not the framing when a
 * chunk boundary falls mid-line. This is what can test that, and a PHP host is the second reason.
 *
 * ```php
 * $client = new RpcClient(cwd: '/some/project');
 * Async::run(function () use ($client): void {
 *     $client->start();
 *     $client->onEvent(static fn (array $event) => print $event['type'] . "\n");
 *     $client->promptAndWait('what does bin/pig do?');
 *     $client->stop();
 * });
 * ```
 *
 * **Every method here suspends its fiber rather than returning a promise**, which is the whole
 * difference from upstream. `send()` parks on a `Deferred` while the loop keeps reading the child's
 * stdout, and the response line with the matching id resumes it — so a host reads like a program
 * that blocks, and nothing actually blocks. Upstream needs `await` on all twenty-odd methods and a
 * `collectEvents()` promise registered *before* the prompt is sent; here `promptAndWait()` is three
 * statements in a row.
 *
 * **The methods are upstream's**, name for name — `getState()`, `getAvailableModels()`,
 * `exportHtml()`, `getTree()` and the rest — over the same wire, plus `navigateTree()` for pig's
 * `navigate_tree` and `relay()` for a host that is a wire itself.
 */
final class RpcClient
{
    private const int CHUNK = 65_536;

    /** @var resource|null */
    private mixed $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    /** What is still to go to the child's standard input, in order (`write()`). */
    private string $outBuffer = '';

    /** The watcher that sends the rest of `$outBuffer` once the pipe has room again. */
    private ?string $writableWatcher = null;

    /** How much of `$outBuffer` has been written already. */
    private int $outOffset = 0;

    /**
     * The most queued behind what the child has not read yet. Commands are small — a prompt with
     * images is the big one, and that goes out whole when nothing is queued before it — so a queue
     * this deep is a child that has stopped reading, and it is told so rather than taking the
     * server's memory with it (measured: 230 MB queued, and the copy of it after each 8 KB a pipe
     * takes is what ran out).
     */
    public const int MAX_QUEUED = 8 * 1024 * 1024;

    /** @var array<int, string> loop watcher ids, by pipe */
    private array $watchers = [];

    /** Everything read from stdout and not yet split into a line. */
    private string $buffer = '';

    private string $stderr = '';

    /** @var array<string, Deferred> waiting commands, by id */
    private array $pending = [];

    /** @var array<int, Closure(array<string, mixed>): void> */
    private array $listeners = [];

    /** @var list<Closure(string): void> told once, with the reason, when the child is gone */
    private array $closeListeners = [];

    private bool $closed = false;

    private int $nextId = 0;

    private int $nextListener = 0;

    /**
     * @param string        $cwd         where the agent works, and where it is started
     * @param string|null   $binary      `bin/pig`, found relative to this package unless given
     * @param list<string>  $arguments   extra options, such as `--model` or `--no-extensions`
     * @param array<string, string> $environment added to this process's own
     * @param float         $timeout     seconds to wait for one response before giving up
     */
    public function __construct(
        private readonly string $cwd = '.',
        private readonly ?string $binary = null,
        private readonly array $arguments = [],
        private readonly array $environment = [],
        private readonly float $timeout = 30.0,
    ) {
    }

    /**
     * Wrap a command so the child starts with only its three standard streams.
     *
     * **PHP's `proc_open()` leaks every open descriptor into the child**, and PHP has no way to
     * say otherwise: no `FD_CLOEXEC`, no `SOCK_CLOEXEC`, no `closefrom()`. For a tool that runs
     * and exits that is a nuisance. For a child that lives as long as a conversation it is a bug
     * with a shape: the child holds a *duplicate* of every socket the parent had open at the
     * moment of the spawn — including the browser connection that asked for it. A TCP socket is
     * closed when its last descriptor is, so when that browser goes away the parent's `fread()`
     * never returns `''`: to the kernel the peer is still open, in the child.
     *
     * Measured, with `lsof` on a child: the listening socket, the accepted browser socket and
     * the test's own client end, all inherited. A tab closed and the server's connection count
     * stayed at 1 for as long as the child lived — so the idle reap never ran, and the child
     * never died either. The leak kept itself alive.
     *
     * The wrapper is `sh -c` closing 3..255 before `exec`. A shell is one more process for a
     * moment and then it *is* the child; the alternative is a native extension. `Tools\Run`
     * and `Process` do not do this and do not need to: their children exit, and a leaked
     * descriptor dies with them.
     *
     * **No `2>/dev/null` on the `exec`**, and the first draft had one, which cost three
     * `RpcClientTest` cases. macOS's `/bin/sh` is bash 3.2, and bash implements a redirect on
     * a builtin by saving the real fd on 10+ for the duration — so `exec 10>&- 2>/dev/null`
     * closes bash's own saved stderr, and the child's standard error was gone before it was
     * exec'd. Closing a descriptor that is not open is silent in bash anyway, so the redirect
     * was protecting against nothing.
     *
     * @param list<string> $command
     * @return list<string>
     */
    private static function withoutInheritedFds(array $command): array
    {
        $shell = is_executable('/bin/bash') ? '/bin/bash' : '/bin/sh';
        $maxFd = $shell === '/bin/bash' ? 255 : 9;

        return [
            $shell,
            '-c',
            'for fd in $(seq 3 ' . $maxFd . '); do eval "exec $fd>&-"; done; exec "$0" "$@"',
            ...$command,
        ];
    }

    /** Where `bin/pig` is, four directories up from this file. */
    public static function defaultBinary(): string
    {
        return dirname(__DIR__, 4) . '/bin/pig';
    }

    /**
     * Start the agent.
     *
     * **No sleep.** Upstream waits 100ms and then looks at the exit code, which is a race with a
     * number on it: a machine under load fails the check and a child that dies at 150ms passes it.
     * Nothing here needs the child to be ready — the first command waits for its own response, and
     * a child that died says so in that wait, with its standard error attached.
     */
    public function start(): void
    {
        if ($this->process !== null) {
            throw new RpcError('start', 'The client is already started');
        }

        $binary = $this->binary ?? self::defaultBinary();

        if (!is_file($binary)) {
            throw new RpcError('start', "No pig at {$binary}");
        }

        if (!is_dir($this->cwd)) {
            throw new RpcError('start', "Working directory does not exist: {$this->cwd}");
        }

        $command = self::withoutInheritedFds([PHP_BINARY, $binary, '--mode', 'rpc', ...$this->arguments]);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $warning = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$warning): bool {
            $warning = $errstr;
            return true;
        });

        try {
            $process = proc_open(
                $command,
                $descriptors,
                $pipes,
                $this->cwd,
                $this->environment === [] ? null : [...getenv(), ...$this->environment],
            );
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            $reason = $warning !== null ? ": {$warning}" : '';
            throw new RpcError('start', "Could not start {$binary}{$reason}");
        }

        $this->process = $process;
        $this->closed = false;
        $this->pipes = $pipes;

        foreach ([0, 1, 2] as $fd) {
            stream_set_blocking($pipes[$fd], false);
        }

        $this->watchers[1] = Loop::get()->onReadable($pipes[1], function (): void {
            $this->readOut();
        });

        $this->watchers[2] = Loop::get()->onReadable($pipes[2], function (): void {
            $chunk = fread($this->pipes[2], self::CHUNK);

            if (is_string($chunk)) {
                $this->stderr .= $chunk;
            }
        });
    }

    /**
     * Stop the agent, and wait for it.
     *
     * Closing standard input is the way: `RpcMode` sees the EOF, stops its loop and runs its
     * shutdown — the `session_shutdown` hook fires and the custom tools are notified. A SIGTERM
     * runs the same shutdown (exiting 143), so it is the nudge for a child that did not notice its
     * input closing, and SIGKILL the fallback to that.
     */
    public function stop(float $timeout = 5.0): void
    {
        if ($this->process === null) {
            return;
        }

        $this->disarmWritable();
        $this->outBuffer = '';
        $this->outOffset = 0;

        if (isset($this->pipes[0]) && is_resource($this->pipes[0])) {
            fclose($this->pipes[0]);
            unset($this->pipes[0]);
        }

        $deadline = microtime(true) + $timeout;
        $half = microtime(true) + $timeout / 2;
        $terminated = false;

        while (microtime(true) < $deadline) {
            $status = proc_get_status($this->process);

            if ($status === false || !$status['running']) {
                break;
            }

            // `Async::delay()` rather than `usleep()`: it parks this fiber on a timer and the loop
            // keeps polling, so the child's shutdown lines are read instead of lost. A sleep would
            // stop the reader that is meant to be draining them.
            Async::delay(0.02);

            // Halfway through, SIGTERM: `RpcMode` shuts down on it as on the end of input, and a
            // shutdown already under way is not cut short by it — the nudge for a child that did
            // not notice its input closing, not the normal path.
            if (!$terminated && microtime(true) > $half) {
                proc_terminate($this->process);
                $terminated = true;
            }
        }

        $status = proc_get_status($this->process);

        if ($status !== false && $status['running']) {
            proc_terminate($this->process, 9);
        }

        $this->cleanUp();
    }

    /**
     * Hear every line the agent sends that is not a response to a command.
     *
     * @param  Closure(array<string, mixed>): void $listener
     * @return Closure(): void call it to stop listening
     */
    public function onEvent(Closure $listener): Closure
    {
        $id = $this->nextListener++;
        $this->listeners[$id] = $listener;

        return function () use ($id): void {
            unset($this->listeners[$id]);
        };
    }

    /**
     * Hear that the child is gone — its output closed, or `stop()` was called. Once, with the
     * reason. A host that forwards events to a browser needs this as much as the events: a tab
     * whose agent died should say so rather than spin.
     *
     * @param Closure(string): void $listener
     */
    public function onClose(Closure $listener): void
    {
        $this->closeListeners[] = $listener;
    }

    /**
     * Send a command and do **not** wait for its answer: the response arrives as an event with
     * the id the caller put on it, exactly as it would reach a host that sent the line itself.
     *
     * This is what a relay needs. `HttpServer` forwards a browser's `rpc_command` whole — id and
     * all — and the browser matches the response; suspending here would serialise every tab's
     * commands through one fiber. The twenty-odd typed methods above are for a PHP host that
     * wants to read like a program; this is for a host that is a wire.
     *
     * @param array<string, mixed> $command as the browser sent it, id included
     */
    public function relay(array $command): void
    {
        if ($this->process === null) {
            throw new RpcError((string) ($command['type'] ?? '?'), 'The client is not started');
        }

        $line = json_encode($command, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($line === false) {
            throw new RpcError((string) ($command['type'] ?? '?'), 'The command could not be encoded');
        }

        $this->write($line . "\n");
    }

    /** Everything the agent wrote to standard error: warnings at startup, and why it died. */
    public function stderr(): string
    {
        return $this->stderr;
    }

    public function isRunning(): bool
    {
        if ($this->process === null) {
            return false;
        }

        $status = proc_get_status($this->process);

        return $status !== false && $status['running'];
    }

    // ---- the conversation ----------------------------------------------------------------------

    /**
     * Send a prompt, and answer what became of it — `started`, `queued` or `handled`. The turn
     * goes on after this returns; `onEvent()` hears it, and `agent_settled` ends it. A prompt
     * that was `handled` started no turn, so there is no `agent_settled` to wait for.
     *
     * @param list<array<string, mixed>> $images `{type: "image", data, mimeType}` each
     * @param 'steer'|'followUp'|null $streamingBehavior how to queue it while a turn runs
     * @param string|null $requestId pig's: sent again under the same id, it is answered `duplicate`
     *        and not taken twice (`AgentSession::prompt()`)
     */
    public function prompt(string $message, array $images = [], ?string $streamingBehavior = null, ?string $requestId = null): string
    {
        return $this->disposition($this->send(array_filter(
            ['type' => 'prompt', 'message' => $message, 'images' => $images === [] ? null : $images, 'streamingBehavior' => $streamingBehavior, 'requestId' => $requestId],
            static fn (mixed $v): bool => $v !== null,
        )));
    }

    /**
     * Interrupt the turn in flight with something to take into account.
     *
     * @param list<array<string, mixed>> $images
     * @return string `queued`, or `handled` when an `input` hook took it
     */
    public function steer(string $message, array $images = []): string
    {
        return $this->disposition($this->send(['type' => 'steer', 'message' => $message, ...($images === [] ? [] : ['images' => $images])]));
    }

    /**
     * Ask this once the turn in flight is done.
     *
     * @param list<array<string, mixed>> $images
     */
    public function followUp(string $message, array $images = []): string
    {
        return $this->disposition($this->send(['type' => 'follow_up', 'message' => $message, ...($images === [] ? [] : ['images' => $images])]));
    }

    public function abort(): void
    {
        $this->send(['type' => 'abort']);
    }

    /** @return array{steering: list<string>, followUp: list<string>} what was queued, now not */
    public function clearQueue(): array
    {
        return $this->send(['type' => 'clear_queue']) ?? ['steering' => [], 'followUp' => []];
    }

    /** @return array{cancelled: bool} cancelled when a hook refused to leave the conversation */
    public function newSession(?string $parentSession = null): array
    {
        return $this->send(['type' => 'new_session', ...($parentSession === null ? [] : ['parentSession' => $parentSession])]) ?? [];
    }

    /** @return array<string, mixed> upstream's `RpcSessionState`, and pig's fields after it */
    public function getState(): array
    {
        return $this->send(['type' => 'get_state']) ?? [];
    }

    // ---- the model -----------------------------------------------------------------------------

    /** @return array<string, mixed> the model, as `get_available_models` lists it */
    public function setModel(string $provider, string $modelId): array
    {
        return $this->send(['type' => 'set_model', 'provider' => $provider, 'modelId' => $modelId]) ?? [];
    }

    /**
     * The next model along, or null when only one has a key here.
     *
     * @return array<string, mixed>|null `{model, thinkingLevel, isScoped}`
     */
    public function cycleModel(): ?array
    {
        return $this->send(['type' => 'cycle_model']);
    }

    /** @return list<array<string, mixed>> */
    public function getAvailableModels(): array
    {
        $data = $this->send(['type' => 'get_available_models']) ?? [];

        return is_array($data['models'] ?? null) ? array_values($data['models']) : [];
    }

    public function setThinkingLevel(string $level): void
    {
        $this->send(['type' => 'set_thinking_level', 'level' => $level]);
    }

    public function setServiceTier(string $serviceTier): void
    {
        $this->send(['type' => 'set_service_tier', 'serviceTier' => $serviceTier]);
    }

    /** @return array{level: string}|null null when the model cannot think */
    public function cycleThinkingLevel(): ?array
    {
        return $this->send(['type' => 'cycle_thinking_level']);
    }

    /** @return list<string> `["off"]` for a model that cannot reason */
    public function getAvailableThinkingLevels(): array
    {
        $data = $this->send(['type' => 'get_available_thinking_levels']) ?? [];

        return is_array($data['levels'] ?? null) ? array_values($data['levels']) : [];
    }

    /** @param 'all'|'one-at-a-time' $mode */
    public function setSteeringMode(string $mode): void
    {
        $this->send(['type' => 'set_steering_mode', 'mode' => $mode]);
    }

    /** @param 'all'|'one-at-a-time' $mode */
    public function setFollowUpMode(string $mode): void
    {
        $this->send(['type' => 'set_follow_up_mode', 'mode' => $mode]);
    }

    // ---- context and retries -------------------------------------------------------------------

    /** @return array<string, mixed> upstream's `CompactionResult` */
    public function compact(?string $customInstructions = null): array
    {
        return $this->send(['type' => 'compact', ...($customInstructions === null ? [] : ['customInstructions' => $customInstructions])]) ?? [];
    }

    public function setAutoCompaction(bool $enabled): void
    {
        $this->send(['type' => 'set_auto_compaction', 'enabled' => $enabled]);
    }

    public function setAutoRetry(bool $enabled): void
    {
        $this->send(['type' => 'set_auto_retry', 'enabled' => $enabled]);
    }

    public function abortRetry(): void
    {
        $this->send(['type' => 'abort_retry']);
    }

    // ---- the shell -----------------------------------------------------------------------------

    /**
     * Run a command in the agent's own shell, the way `!` does in the terminal; `$excludeFromContext`
     * is `!!`, kept in the session and not shown to the model. Its output streams to `onEvent()` as
     * `bash_execution_update` events carrying this command's id.
     *
     * @return array<string, mixed> upstream's `BashResult`: `{output, exitCode?, cancelled, truncated, fullOutputPath?}`
     */
    public function bash(string $command, bool $excludeFromContext = false): array
    {
        return $this->send(['type' => 'bash', 'command' => $command, ...($excludeFromContext ? ['excludeFromContext' => true] : [])]) ?? [];
    }

    public function abortBash(): void
    {
        $this->send(['type' => 'abort_bash']);
    }

    // ---- the session ---------------------------------------------------------------------------

    /** @return array<string, mixed> upstream's `SessionStats` */
    public function getSessionStats(): array
    {
        return $this->send(['type' => 'get_session_stats']) ?? [];
    }

    /** @return array{path: string} */
    public function exportHtml(?string $outputPath = null): array
    {
        return $this->send(['type' => 'export_html', ...($outputPath === null ? [] : ['outputPath' => $outputPath])]) ?? [];
    }

    /** @return array{cancelled: bool} */
    public function switchSession(string $sessionPath): array
    {
        // `sessionPath`, not `path` — the wire's name, which is the only one that matters here. The
        // first draft of this said `path` and the command silently did nothing but complain about a
        // missing field, which is what the end-to-end test is for.
        return $this->send(['type' => 'switch_session', 'sessionPath' => $sessionPath]) ?? [];
    }

    /** @return array<string, mixed> `{text, cancelled}` — the forked-before message's words */
    public function fork(string $entryId): array
    {
        return $this->send(['type' => 'fork', 'entryId' => $entryId]) ?? [];
    }

    /** @return array{cancelled: bool} */
    public function clone(): array
    {
        return $this->send(['type' => 'clone']) ?? [];
    }

    /** @return list<array{entryId: string, text: string}> */
    public function getForkMessages(): array
    {
        $data = $this->send(['type' => 'get_fork_messages']) ?? [];

        return is_array($data['messages'] ?? null) ? array_values($data['messages']) : [];
    }

    /** @return array{entries: list<array<string, mixed>>, leafId: string|null} */
    public function getEntries(?string $since = null): array
    {
        return $this->send(['type' => 'get_entries', ...($since === null ? [] : ['since' => $since])]) ?? [];
    }

    /** @return array{tree: list<array<string, mixed>>, leafId: string|null} */
    public function getTree(): array
    {
        return $this->send(['type' => 'get_tree']) ?? [];
    }

    public function getLastAssistantText(): ?string
    {
        $data = $this->send(['type' => 'get_last_assistant_text']) ?? [];
        $text = $data['text'] ?? null;

        return is_string($text) ? $text : null;
    }

    public function setSessionName(string $name): void
    {
        $this->send(['type' => 'set_session_name', 'name' => $name]);
    }

    /** @return list<array<string, mixed>> */
    public function getMessages(): array
    {
        $data = $this->send(['type' => 'get_messages']) ?? [];

        return is_array($data['messages'] ?? null) ? array_values($data['messages']) : [];
    }

    /**
     * Carry on a run an earlier process did not finish (`AgentSession::continueRun()`). pig's own.
     *
     * @return string `continued`, or `finished` when the session file ends on a finished answer
     * @throws \RuntimeException with the child's reason when there is nothing safe to carry on
     */
    public function continueRun(): string
    {
        $data = $this->send(['type' => 'continue']) ?? [];

        return is_string($data['outcome'] ?? null) ? $data['outcome'] : 'continued';
    }

    /**
     * pig's `get_image`: one image `get_messages` with `images: "refs"` gave by `ref`.
     *
     * @return array{mimeType: string, data: string} the data base64, as messages hold it
     */
    public function getImage(string $ref, bool $thumbnail = false): array
    {
        $data = $this->send(['type' => 'get_image', 'ref' => $ref, 'thumbnail' => $thumbnail]) ?? [];

        return ['mimeType' => (string) ($data['mimeType'] ?? 'image/png'), 'data' => (string) ($data['data'] ?? '')];
    }

    /** @return list<array<string, mixed>> `{name, description?, source, sourceInfo}` each */
    public function getCommands(): array
    {
        $data = $this->send(['type' => 'get_commands']) ?? [];

        return is_array($data['commands'] ?? null) ? array_values($data['commands']) : [];
    }

    /**
     * pig's `navigate_tree`: upstream's `navigateTree()` over the wire.
     *
     * @return array<string, mixed> `{cancelled, aborted?, editorText?, summaryEntry?}`
     */
    public function navigateTree(
        string $targetId,
        bool $summarize = false,
        ?string $customInstructions = null,
        ?bool $replaceInstructions = null,
        ?string $label = null,
    ): array {
        return $this->send(array_filter([
            'type' => 'navigate_tree',
            'targetId' => $targetId,
            'summarize' => $summarize,
            'customInstructions' => $customInstructions,
            'replaceInstructions' => $replaceInstructions,
            'label' => $label,
        ], static fn (mixed $v): bool => $v !== null)) ?? [];
    }

    // ---- waiting -------------------------------------------------------------------------------

    /**
     * Suspend until the agent has settled — upstream's `waitForIdle()`, which waits for
     * `agent_settled`: `agent_end` is one run, and a retry, an overflow summary or a queued message
     * can follow it.
     *
     * No listener has to be registered in advance the way upstream's does, because this parks the
     * fiber that called it: there is no window between sending a prompt and starting to listen.
     */
    public function waitForIdle(float $timeout = 60.0): void
    {
        $this->until(static fn (array $event): bool => ($event['type'] ?? null) === 'agent_settled', $timeout);
    }

    /**
     * Every event up to and including `agent_settled`.
     *
     * @return list<array<string, mixed>>
     */
    public function collectEvents(float $timeout = 60.0): array
    {
        $seen = [];

        $this->until(static function (array $event) use (&$seen): bool {
            $seen[] = $event;

            return ($event['type'] ?? null) === 'agent_settled';
        }, $timeout);

        return $seen;
    }

    /**
     * Say it and wait for the answer, with everything that happened.
     *
     * @param  list<array<string, mixed>> $images
     * @return list<array<string, mixed>>
     */
    public function promptAndWait(string $message, array $images = [], float $timeout = 60.0): array
    {
        $seen = [];
        $settled = false;

        // Listening before the prompt goes, as upstream's `collectEvents()` is registered first: the
        // response and the turn's last line can arrive in one read, and the fiber waiting on the
        // response resumes only after both have been handed out.
        $collect = $this->onEvent(static function (array $event) use (&$seen, &$settled): void {
            $seen[] = $event;
            $settled = $settled || ($event['type'] ?? null) === 'agent_settled';
        });

        try {
            // A prompt a hook handled starts no turn, so there is no `agent_settled` to wait for.
            if ($this->prompt($message, $images) !== 'handled' && !$settled) {
                $this->waitForIdle($timeout);
            }
        } finally {
            $collect();
        }

        return $seen;
    }

    /** @param array<string, mixed>|null $data */
    private function disposition(?array $data): string
    {
        $disposition = $data['disposition'] ?? null;

        if (!is_string($disposition)) {
            throw new RpcError('prompt', 'The answer carried no disposition');
        }

        return $disposition;
    }

    // ---- the wire ------------------------------------------------------------------------------

    /**
     * Send a command and suspend until its response arrives.
     *
     * @param  array<string, mixed> $command without its id, which is added here
     * @return array<string, mixed>|null the response's data, when it carried any
     * @throws RpcError for a refusal, a timeout, or a child that is no longer there
     */
    private function send(array $command): ?array
    {
        $type = (string) ($command['type'] ?? '?');

        if ($this->process === null) {
            throw new RpcError($type, 'The client is not started');
        }

        $id = 'req_' . ++$this->nextId;
        $deferred = new Deferred();
        $this->pending[$id] = $deferred;

        $line = json_encode([...$command, 'id' => $id], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($line === false) {
            unset($this->pending[$id]);

            throw new RpcError($type, 'The command could not be encoded');
        }

        $timer = Loop::get()->delay($this->timeout, function () use ($id, $type): void {
            $pending = $this->pending[$id] ?? null;
            unset($this->pending[$id]);
            $pending?->error(new RpcError(
                $type,
                sprintf('No answer in %.1fs%s', $this->timeout, $this->trailer()),
            ));
        });

        try {
            $this->write($line . "\n");

            /** @var array<string, mixed> $response */
            $response = $deferred->future->await();
        } finally {
            Loop::get()->cancel($timer);
            unset($this->pending[$id]);
        }

        if (($response['success'] ?? false) !== true) {
            throw new RpcError($type, (string) ($response['error'] ?? 'refused with no reason given'));
        }

        $data = $response['data'] ?? null;

        return is_array($data) ? $data : null;
    }

    /**
     * Write to the child's standard input without waiting: what the pipe takes now goes now, the
     * rest is queued and sent, in order, as the pipe makes room.
     *
     * It used to suspend the caller until the pipe had room, which needs a fiber, and `relay()` is
     * called from `pig web`'s socket handler, which is not in one. A child busy writing a long
     * conversation back (`get_messages`, several of them as a page with many tabs reconnects)
     * stops reading for a moment, its input pipe fills, and the next command a page relayed threw
     * `Future::await() must be called inside a coroutine` back at it instead of being sent.
     * Queued, it also cannot be interleaved with another caller's line, which two fibers each
     * suspending halfway through a write could do.
     */
    private function write(string $data): void
    {
        if (!isset($this->pipes[0]) || !is_resource($this->pipes[0])) {
            throw new RpcError('write', 'The agent closed its standard input' . $this->trailer());
        }

        $queued = strlen($this->outBuffer) - $this->outOffset;

        if ($queued > 0 && $queued + strlen($data) > self::MAX_QUEUED) {
            throw new RpcError('write', 'The agent is not reading what it is sent' . $this->trailer());
        }

        $this->outBuffer .= $data;

        if ($this->writableWatcher === null && !$this->flush()) {
            throw new RpcError('write', 'Could not write to the agent' . $this->trailer());
        }
    }

    /**
     * Send as much of `$outBuffer` as the pipe takes; wait for room for the rest. False when the
     * pipe is broken — the child is gone, which `readOut()` reports when its output ends.
     */
    private function flush(): bool
    {
        while ($this->outBuffer !== '') {
            if (!isset($this->pipes[0]) || !is_resource($this->pipes[0])) {
                $this->outBuffer = '';
                $this->outOffset = 0;
                $this->disarmWritable();

                return false;
            }

            // A child that has died leaves a broken pipe, which warns as well as answering false.
            set_error_handler(static fn (): bool => true);
            try {
                $written = fwrite($this->pipes[0], substr($this->outBuffer, $this->outOffset, 1024 * 1024));
            } finally {
                restore_error_handler();
            }

            if ($written === false) {
                $this->outBuffer = '';
                $this->outOffset = 0;
                $this->disarmWritable();

                return false;
            }

            if ($written === 0) {
                $this->writableWatcher ??= Loop::get()->onWritable($this->pipes[0], function (): void {
                    $this->flush();
                });

                return true;
            }

            // From an offset, not a fresh copy of the rest after every write: a pipe takes a few
            // kilobytes at a time, and copying a big queue after each was quadratic.
            $this->outOffset += $written;

            if ($this->outOffset >= strlen($this->outBuffer)) {
                $this->outBuffer = '';
                $this->outOffset = 0;
            } elseif ($this->outOffset > 4 * 1024 * 1024) {
                $this->outBuffer = substr($this->outBuffer, $this->outOffset);
                $this->outOffset = 0;
            }
        }

        $this->disarmWritable();

        return true;
    }

    private function disarmWritable(): void
    {
        if ($this->writableWatcher !== null) {
            Loop::get()->cancel($this->writableWatcher);
            $this->writableWatcher = null;
        }
    }

    /** Read what is there, and dispatch whole lines. */
    private function readOut(): void
    {
        $chunk = fread($this->pipes[1], self::CHUNK);

        if ($chunk === false || ($chunk === '' && feof($this->pipes[1]))) {
            $this->fail('The agent closed its output' . $this->trailer());

            return;
        }

        // Like pi's attachJsonlLineReader: only the new bytes can contain LF. Searching
        // the whole growing buffer for each pipe read is quadratic on a long history reply.
        $start = 0;
        while (($break = strpos($chunk, "\n", $start)) !== false) {
            $this->buffer .= substr($chunk, $start, $break - $start);
            $line = $this->buffer;
            $this->buffer = '';
            $start = $break + 1;
            $this->dispatch(trim($line));
        }
        $this->buffer .= substr($chunk, $start);
    }

    private function dispatch(string $line): void
    {
        if ($line === '') {
            return;
        }

        $decoded = json_decode($line, true);

        if (!is_array($decoded)) {
            // Not ours. `bin/pig` writes its warnings to standard error, so a line here that is not
            // JSON came from something else in the process — a hook that printed, most likely — and
            // killing the host over it would be worse than ignoring it.
            return;
        }

        $id = $decoded['id'] ?? null;

        if (($decoded['type'] ?? null) === 'response' && is_string($id) && isset($this->pending[$id])) {
            $deferred = $this->pending[$id];
            unset($this->pending[$id]);
            $deferred->complete($decoded);

            return;
        }

        // Everything else is an event, including a response to a command this client did not send.
        foreach ($this->listeners as $listener) {
            $listener($decoded);
        }
    }

    /**
     * Suspend until $wanted says so, or until the agent stops.
     *
     * @param Closure(array<string, mixed>): bool $wanted
     */
    private function until(Closure $wanted, float $timeout): void
    {
        $deferred = new Deferred();
        $unsubscribe = $this->onEvent(static function (array $event) use ($wanted, $deferred): void {
            if (!$deferred->isComplete() && $wanted($event)) {
                $deferred->complete(null);
            }
        });

        $timer = Loop::get()->delay($timeout, function () use ($deferred, $timeout): void {
            if (!$deferred->isComplete()) {
                $deferred->error(new RpcError(
                    'wait',
                    sprintf('The agent was still working after %.1fs%s', $timeout, $this->trailer()),
                ));
            }
        });

        try {
            $deferred->future->await();
        } finally {
            Loop::get()->cancel($timer);
            $unsubscribe();
        }
    }

    /** Fail everything that is waiting, because nothing more is coming. */
    private function fail(string $because): void
    {
        $pending = $this->pending;
        $this->pending = [];
        $this->disarmWritable();
        $this->outBuffer = '';
        $this->outOffset = 0;

        if (!$this->closed) {
            $this->closed = true;

            // These are one-shot. Release their captures, including the host that owns
            // this client, even if one of the callbacks throws.
            $listeners = $this->closeListeners;
            $this->closeListeners = [];
            foreach ($listeners as $listener) {
                $listener($because);
            }
        }

        foreach ($pending as $deferred) {
            if (!$deferred->isComplete()) {
                $deferred->error(new RpcError('closed', $because));
            }
        }

        foreach ($this->watchers as $watcher) {
            Loop::get()->cancel($watcher);
        }

        $this->watchers = [];
    }

    /**
     * Standard error on the end of a message, because that is where the reason usually is.
     *
     * **Read here rather than trusted to the watcher**, and that is the whole of a flake that took
     * three appearances to pin down: a child that writes a complaint and exits leaves both pipes
     * readable in the same `stream_select()`, and the stdout watcher is registered first — so
     * `readOut()` sees EOF and words the failure while `$this->stderr` is still empty, one poll
     * before the watcher that would have filled it. What came out was
     * `The agent closed its output` with nothing after it: the sentence that exists to name the
     * reason, naming none. Every caller of this is already reporting a failure, so draining what
     * is there costs a read nobody is waiting on.
     */
    private function trailer(): string
    {
        $this->drainStderr();

        $stderr = trim($this->stderr);

        return $stderr === '' ? '' : ". The agent said: {$stderr}";
    }

    /**
     * Take whatever is on standard error now.
     *
     * The pipe is non-blocking, so this stops at the first read with nothing in it and does not
     * wait for the child to write more. It is called where the watcher may not have run yet, and
     * after `fail()` has cancelled the watchers, so it is the only reader left.
     */
    private function drainStderr(): void
    {
        if (!isset($this->pipes[2]) || !is_resource($this->pipes[2])) {
            return;
        }

        while (true) {
            $chunk = fread($this->pipes[2], self::CHUNK);

            if (!is_string($chunk) || $chunk === '') {
                return;
            }

            $this->stderr .= $chunk;
        }
    }

    private function cleanUp(): void
    {
        $this->fail('The client was stopped');

        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        $this->pipes = [];

        if ($this->process !== null) {
            proc_close($this->process);
            $this->process = null;
        }

        $this->buffer = '';
    }
}

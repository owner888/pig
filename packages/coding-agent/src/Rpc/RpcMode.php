<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Rpc;

use Closure;
use Pig\Agent\QueueMode;
use Pig\Agent\AgentEvent;
use Pig\Agent\ThinkingLevel;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\CodingAgent\ToolExecutionRenderer;
use Pig\Ai\AssistantMessage;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\Ai\Models;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\JsJson;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\Changelog;
use Pig\CodingAgent\GitCommit;
use Pig\CodingAgent\Memory\MemoryControls;
use Pig\CodingAgent\ModelRefresh;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Export\HtmlExport;
use Pig\CodingAgent\Extensions\Events\SessionShutdownEvent;
use Pig\CodingAgent\Extensions\Events\SessionStartEvent;
use Pig\CodingAgent\Extensions\ExtensionToolContext;
use Pig\CodingAgent\Extensions\ReloadPlan;
use Pig\CodingAgent\Extensions\ExtensionError;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Interactive\FooterComponent;
use Pig\CodingAgent\Interactive\TokenSpeed;
use Pig\CodingAgent\Config;
use Pig\CodingAgent\Extensions\ExtensionDiscovery;
use Pig\CodingAgent\Prompt\PromptTemplate;
use Pig\CodingAgent\Prompt\Skill;
use JsonException;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\BranchSummaryEntry;
use Pig\CodingAgent\Session\CompactionEndEvent;
use Pig\CodingAgent\Session\CompactionEntry;
use Pig\CodingAgent\Session\SessionCodec;
use Pig\CodingAgent\Session\SessionEntries;
use Pig\CodingAgent\Session\SessionSwitch;
use Pig\CodingAgent\Session\StoredMessage;
use Pig\CodingAgent\Session\TreeJump;
use Pig\CodingAgent\Settings;
use stdClass;
use Throwable;

/**
 * The second way in: JSON lines on standard input, JSON lines on standard output.
 *
 * For an editor, or anything else that wants the agent without a terminal. One command per
 * line in, and three kinds of line out: a `response` to a command, a session event as the agent
 * works (`RpcEvents`), and an `extension_ui_request` when a hook wants to ask something.
 *
 * ```
 *   {"id":"1","type":"prompt","message":"what does bin/pig do?"}
 *   {"id":"1","type":"response","command":"prompt","success":true,"data":{"disposition":"started"}}
 *   {"type":"message_start","message":{...}}
 *   {"type":"message_update","usage":{...},"assistantMessageEvent":{"type":"text_delta","contentIndex":0,"delta":"It "}}
 *   ...
 *   {"type":"agent_settled","aborted":false}
 * ```
 *
 * **The wire is upstream's** (`modes/rpc/rpc-types.ts`, `rpc-mode.ts`, `json-event.ts`): every command,
 * field, response and event name, so a client written against `pi --mode rpc` drives `pig --mode rpc`
 * unchanged. pig's own additions are additive and named as such — the extra `get_state` fields a web
 * tab draws, `navigate_tree`, the four commands the web shell needs from its child (`doctor`,
 * `diff`, `bug`, `export_markdown`), and `get_system_prompt`, its `/system-prompt`.
 *
 * `id` is the host's, echoed back on the response so replies can be matched to commands.
 * It is optional, and a command without one gets a response without one. **One response per
 * command, never two**: `prompt` answers once, when it is known what became of the prompt, and a
 * failure after that is the turn's to report, in its events.
 *
 * **Standard input goes on the same event loop as the model's socket**, through
 * `Loop::onReadable()`. That is what makes a hook's `confirm()` work over the wire: the
 * handler's fiber parks on a `Deferred`, the loop keeps reading, and the reply line resumes
 * it. `readline` would have blocked the loop it needs.
 *
 * `rpc-types.ts` has no PHP counterpart, as types: the shapes are this class's methods and
 * `RpcEvents`, which is where a field is named. `rpc-client.ts` is `Rpc\RpcClient`.
 *
 * **Not here from upstream:** `queue_message` is long gone upstream too, and nothing else is missing.
 */
final class RpcMode
{
    private ?ConversationHistory $history = null;

    private function history(): ConversationHistory
    {
        $history = $this->history ?? new ConversationHistory($this->session->store());
        return $this->history = $history->sync($this->session);
    }

    /** How much to take off standard input at a time. */
    private const int CHUNK = 65_536;

    /** Everything read and not yet split into a line. */
    private string $buffer = '';

    private ?string $watcher = null;

    private readonly RpcUi $ui;

    /** @var resource */
    private $in;

    /** @var resource */
    private $out;

    /** @var resource */
    private $err;

    /**
     * @param resource|null $in  standard input unless a test hands in a pipe
     * @param resource|null $out standard output, likewise
     * @param resource|null $err standard error, for what is neither a response nor an event
     * @param (Closure(string, \Pig\CodingAgent\Session\SessionManager, ?Closure): \Pig\CodingAgent\StartedSession)|null $createRuntime
     *        upstream's runtime factory: a session for another working directory, for
     *        `switch_session` to a conversation from another project (`AgentSession::switchTo()`)
     * @param list<string> $leftOutExtensions the extensions a `pig web` custom session left out, by
     *        the names its dialog sent (`PIG_WEB_DISABLED_EXTENSIONS`)
     */
    public function __construct(
        private AgentSession $session,
        private string $cwd,
        private ?ExtensionRunner $extensionRunner = null,
        private ?CustomToolSet $customTools = null,
        private ?Settings $settings = null,
        private readonly ?Auth $auth = null,
        $in = null,
        $out = null,
        $err = null,
        private readonly ?Closure $createRuntime = null,
        private readonly array $leftOutExtensions = [],
    ) {
        $this->in = $in ?? STDIN;
        $this->out = $out ?? STDOUT;
        $this->err = $err ?? STDERR;
        $this->ui = new RpcUi($this->send(...));
        $this->tokenSpeed = new TokenSpeed();
    }

    /** The `⚡` reading for the web page's telemetry line, measured as the terminal's footer does. */
    private readonly TokenSpeed $tokenSpeed;
    private ?ToolExecutionRenderer $toolExecutionRenderer = null;

    /** The latest reading and the session it was taken in: another session's speed is not this one's. */
    private ?string $speed = null;

    private ?string $speedFor = null;

    /** SIGTERM / SIGHUP received so far — upstream's `signalCount`. */
    private int $signals = 0;

    /** What the process exits with: 0 for the end of input, 128 + the signal for a signal. */
    private int $exitCode = 0;

    /**
     * Wire everything up and serve until standard input closes or a signal says stop.
     *
     * Blocking, like `InteractiveMode::run()`: it is the program.
     *
     * @return int the exit code: 0 when input ended, 143 for SIGTERM, 129 for SIGHUP
     */
    public function run(): int
    {
        $this->start();
        $this->handleSignals();

        try {
            Loop::get()->run();
        } finally {
            $this->stop();
        }

        return $this->exitCode;
    }

    /**
     * Upstream's RPC signal handlers (#11752): SIGTERM or SIGHUP shuts down as the end of input
     * does — `session_shutdown`, the session disposed — and exits 143 or
     * 129. They stay registered until exit, and a shutdown once started is not cut short by a
     * single signal: process managers close stdin and send SIGTERM together, so one is not a
     * request to skip cleanup (a pending MCP token refresh lost there revoked the grant). A second
     * signal exits at once. Without these, SIGTERM was PHP's default — gone, with no cleanup.
     */
    private function handleSignals(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);

        foreach ([SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, function (int $received): void {
                $this->signals++;

                if ($this->stopping) {
                    if ($this->signals > 1) {
                        exit(128 + $received);
                    }

                    return;
                }

                $this->exitCode = 128 + $received;
                // Only a flag: the handler runs between any two opcodes, so the shutdown itself
                // happens where `run()` returns from the loop.
                Loop::get()->stop();
            });
        }
    }

    /** @internal for tests, which drive the loop themselves */
    public function start(): void
    {
        stream_set_blocking($this->in, false);

        $this->bindSession();
        $this->warnModelFallback();

        // Upstream's `main()`: RPC refreshes every fetched catalog in the background, unless
        // `PIG_OFFLINE` says no network.
        if ($this->auth !== null && ModelRefresh::networkEnabled()) {
            ModelRefresh::inBackground($this->auth);
        }

        $this->watcher = Loop::get()->onReadable($this->in, $this->onReadable(...));

        // The web shell's page theme, said before `session_start` so an extension that colours or
        // switches the theme from there already finds the host's. A name this child cannot show
        // leaves the theme as it was; the page sends `set_theme` again once it is bound.
        $hostTheme = getenv('PIG_WEB_THEME');
        if (is_string($hostTheme) && $hostTheme !== '') {
            try {
                $this->ui->useHostTheme($hostTheme);
            } catch (\RuntimeException) {
            }
        }

        $this->extensionRunner?->emit(new SessionStartEvent());
        $this->session->discoverResources('startup');
    }

    /**
     * Upstream's `rebindSession()`: the session's events onto the wire, its mode and shutdown
     * request, and its hooks and custom tools onto this protocol's UI — at startup, and again for
     * the session a `switch_session` to another directory built (`rebind()`).
     */
    private function bindSession(): void
    {
        $this->session->subscribe($this->onAgentEvent(...));
        $this->session->enableCacheWarming();
        $this->session->enableAutoSessionName();
        $this->session->enableMemoryRecall();
        $this->session->enableMemoryExtraction();
        $this->session->enableAutoDream();
        $this->session->onMemorySaved($this->ui->notify(...));

        $this->session->setMode('rpc');
        $this->session->onShutdownRequest(function (): void {
            Loop::get()->defer(fn () => $this->stop());
        });

        $this->wireExtensions();
    }

    private function wireExtensions(): void
    {
        // Each mode wires its own UI; this one's is the protocol.
        $this->extensionRunner?->wire($this->session, $this->ui, $this->toolExecutionRenderer(...), [
            'newSession' => $this->session->startNew(...),
            'fork' => $this->forkSessionAt(...),
            'navigateTree' => $this->navigateSessionTree(...),
            'switchSession' => $this->switchSessionPath(...),
            'reload' => $this->reloadExtensions(...),
        ]);

        // Upstream's `extension_error`, with its three fields.
        $this->extensionRunner?->onError(function (ExtensionError $error): void {
            $this->send([
                'type' => 'extension_error',
                'extensionPath' => $error->path,
                'event' => $error->stage,
                'error' => $error->message,
            ]);
        });

        $this->customTools?->withContext(
            fn (string $id, ?\Pig\Async\AbortSignal $signal) => $this->extensionRunner?->toolContext($id, $signal) ?? new ExtensionToolContext($id, $signal, ['cwd' => $this->cwd, 'ui' => $this->ui, 'hasUi' => true]),
        );
    }

    private function memory(): MemoryControls
    {
        return new MemoryControls($this->session, $this->settings ?? throw new \LogicException('No session settings.'));
    }

    private function reloadExtensions(): string
    {
        if (!$this->session->isIdle() || $this->session->isCompacting()) {
            throw new \LogicException('Wait for the current response or compaction to finish before reloading.');
        }
        $plan = $this->session->reloadPlan() ?? throw new \LogicException('RPC reload needs the runtime startup resource plan.');
        if ($this->session->loadout() === null) {
            throw new \LogicException('RPC reload needs a tool loadout.');
        }
        $reloaded = $plan->prepare($this->session, $this->customTools);
        $this->ui->clearExtensionDecorations();
        $this->extensionRunner = $reloaded['runner'];
        $this->customTools = $reloaded['tools'];
        $this->wireExtensions();
        ReloadPlan::applyTools($this->session, $reloaded);
        foreach ($reloaded['extensionProblems'] as $problem) {
            $this->extensionRunner->emitError($problem);
        }
        foreach ([...$reloaded['warnings'], ...$reloaded['contextWarnings'], ...($reloaded['packageWarning'] === null ? [] : [$reloaded['packageWarning']])] as $warning) {
            fwrite($this->err, $warning . "\n");
        }
        $this->extensionRunner->emit(new SessionStartEvent('reload'));
        $this->session->discoverResources('reload');

        return self::NO_DATA;
    }

    /**
     * Carry on with the session `switchTo()`'s runtime factory built for another directory —
     * upstream's `runtimeHost.switchSession()` then `rebindSession()`, whose `session_start` is
     * `resume` with the file left. The old session is already shut down and disposed.
     */
    private function rebind(\Pig\CodingAgent\StartedSession $started, ?string $previous): void
    {
        $this->session = $started->session;
        $this->cwd = $started->session->cwd();
        $this->extensionRunner = $started->extensionRunner;
        $this->customTools = $started->customTools;
        $this->settings = $started->session->settings();
        $this->bindSession();

        foreach ($started->warnings as $warning) {
            fwrite($this->err, $warning . "\n");
        }

        $this->extensionRunner->emit(new SessionStartEvent('resume', $previous));
        $this->session->discoverResources('startup');
    }

    /**
     * Upstream #9126: a turn the shutdown interrupts is stopped and settled before the session is
     * told and disposed, so the stopped tool's result and the aborted answer are saved — disposed
     * first, the session file was let go with a tool call and no result for it. No time limit, as
     * upstream has none: a second signal is the way out of a tool that ignores the abort.
     */
    private function settleTheTurn(): void
    {
        if ($this->session->isIdle()) {
            return;
        }

        $settled = fn (): mixed => $this->session->abort()->await();
        \Fiber::getCurrent() !== null ? $settled() : Async::run($settled);
    }

    /** Whether the shutdown has begun — a signal from then on waits for it, and a second one does not. */
    private bool $stopping = false;

    /** Shut down once; a later call — the end of input after a signal, a hook's request — does nothing. */
    public function stop(): void
    {
        if ($this->stopping) {
            return;
        }

        $this->stopping = true;

        if ($this->watcher !== null) {
            Loop::get()->cancel($this->watcher);
            $this->watcher = null;
        }

        $this->settleTheTurn();
        $this->extensionRunner?->emit(new SessionShutdownEvent());
        $this->session->dispose();
    }

    // ---- reading -------------------------------------------------------------------------

    /**
     * Take whatever arrived and act on every whole line in it.
     *
     * Buffered because a read is bytes, not lines: a long prompt can arrive in pieces and a
     * fast host can send three commands in one. End of input ends the loop, which is how a
     * host says it is finished — it closes the pipe. Split on LF only, with a CR before it
     * stripped, as upstream's `attachJsonlLineReader()`: U+2028 inside a JSON string is not a
     * line break.
     */
    private function onReadable(): void
    {
        $chunk = fread($this->in, self::CHUNK);

        if ($chunk === false || ($chunk === '' && feof($this->in))) {
            Loop::get()->stop();

            return;
        }

        $this->buffer .= $chunk;

        while (($break = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $break);
            $this->buffer = substr($this->buffer, $break + 1);

            if (str_ends_with($line, "\r")) {
                $line = substr($line, 0, -1);
            }

            if (trim($line) !== '') {
                try {
                    $this->line($line);
                } catch (Throwable $e) {
                    $this->send([
                        'type' => 'response',
                        'command' => 'dispatch',
                        'success' => false,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * One line: a command, or a reply to a question a hook asked.
     *
     * Each command runs in a fiber of its own, because several of them suspend — `prompt`
     * runs a whole turn, `compact` and a summarising `navigate_tree` call the model, and anything
     * that reaches a hook may park on a dialog. Running them here would suspend the loop
     * that read the line.
     */
    private function line(string $line): void
    {
        try {
            $command = JsJson::parse($line);
        } catch (JsonException $error) {
            // Upstream's words, and V8's for the part after the colon.
            $this->send(['type' => 'response', 'command' => 'parse', 'success' => false, 'error' => "Failed to parse command: {$error->getMessage()}"]);

            return;
        }

        if (!is_array($command) || array_is_list($command) && $command !== []) {
            // JSON, but not an object: upstream reads `type` off it, finds nothing, and answers
            // the unknown command it is.
            $this->send(['type' => 'response', 'success' => false, 'error' => 'Unknown command: undefined']);

            return;
        }

        if (($command['type'] ?? null) === 'extension_ui_response') {
            $this->ui->answer($command);

            return;
        }

        $id = isset($command['id']) ? (string) $command['id'] : null;
        $type = (string) ($command['type'] ?? '');

        // `prompt` answers from inside the turn, once — see `prompt()`.
        if ($type === 'prompt' || $type === 'dream') {
            Async::spawn(fn () => $this->prompt($command, $id, $type));

            return;
        }

        // pig's own: carry on a run a process before this one did not finish. Answered as soon as
        // it is known whether there is a run, as `prompt` is, so the host does not wait it out.
        if ($type === 'continue') {
            Async::spawn(function () use ($id): void {
                $answered = false;

                try {
                    $this->session->continueRun(function (string $outcome) use (&$answered, $id): void {
                        $answered = true;
                        $this->respond($id, 'continue', ['outcome' => $outcome]);
                    });
                } catch (Throwable $error) {
                    $answered ? fwrite($this->err, "continue {$id}: {$error->getMessage()}\n") : $this->refuse($id, 'continue', $error->getMessage());
                }
            });

            return;
        }

        Async::spawn(function () use ($command, $id, $type): void {
            try {
                $data = $this->dispatch($type, $command);
            } catch (Throwable $error) {
                // Every failure is a response rather than a crash: a host asking for
                // something impossible should be told, not disconnected.
                $this->refuse($id, $type, $error->getMessage());

                return;
            }

            $this->respond($id, $type, $data);
        });
    }

    /**
     * Do what the command says, and answer with its data or nothing.
     *
     * `NO_DATA` is a success without `data`, as upstream's `success(id, command)` sends it; `null`
     * is `data: null`, which upstream sends for `cycle_model` with nothing to cycle to.
     *
     * @param array<string, mixed> $command
     * @return array<string, mixed>|stdClass|string|null
     * @throws \RuntimeException for anything a host got wrong
     */
    private function dispatch(string $type, array $command): array|stdClass|string|null
    {
        return match ($type) {
            'steer' => ['disposition' => $this->session->steer(self::text($command, 'message'), self::images($command), 'rpc')],
            'follow_up' => ['disposition' => $this->session->followUp(self::text($command, 'message'), self::images($command), 'rpc')],
            'abort' => $this->abort(),
            'clear_queue' => $this->clearQueue(),
            'new_session' => $this->newSession($command),

            'get_state' => $this->state(),

            // "Available" is upstream's word for "there is a key for it", not "pig knows of it":
            // a host drawing a model menu from this list would otherwise offer twenty models and
            // have nineteen of them fail. Without an `Auth` — which only a test builds this
            // without — every model there is, as before.
            'set_model' => $this->setModel($command),
            'cycle_model' => $this->cycleModel($command),
            'get_available_models' => [
                'models' => array_map(self::model(...), $this->auth?->availableModels() ?? Models::all()),
                // An external Agent is not a Provider: its own models are listed here, with the
                // agent's id as their `provider`, so a host draws both kinds in one list.
                'agents' => $this->externalAgentModels(),
            ],

            'set_thinking_level' => $this->setThinking($command),
            'cycle_thinking_level' => $this->cycleThinking(),
            'get_available_thinking_levels' => ['levels' => $this->thinkingLevels()],
            'set_service_tier' => $this->setServiceTier($command),

            'set_steering_mode' => $this->setQueueMode($command, $this->session->setSteeringMode(...)),
            'set_follow_up_mode' => $this->setQueueMode($command, $this->session->setFollowUpMode(...)),

            'compact' => $this->compact($command),
            'set_auto_compaction' => $this->setAutoCompaction($command),

            'set_auto_retry' => $this->setAutoRetry($command),
            'abort_retry' => $this->abortRetry(),

            'bash' => $this->bash($command),
            'abort_bash' => $this->abortBash(),

            'get_session_stats' => $this->stats(),
            'export_html' => $this->exportHtml($command),
            'switch_session' => $this->switchSession($command),
            'fork' => $this->fork($command),
            'clone' => $this->cloneSession(),
            'get_fork_messages' => ['messages' => $this->session->userMessagesForForking()],
            'get_entries' => $this->entries($command),
            'get_tree' => ($command['outline'] ?? false) === true ? $this->treeOutline() : $this->tree(),
            'get_last_assistant_text' => ['text' => $this->session->lastAssistantText()],
            'set_session_name' => $this->setSessionName($command),

            'get_messages' => $this->messagesPage($command),
            'get_conversation_index' => $this->history()->index($command),
            'get_image' => $this->image($command),

            // Web's /reload uses the same action as an extension command's ctx.reload().
            'reload' => $this->reloadExtensions(),
            'memory' => $this->memory()->handle($command, $this->ui),
            'get_commands' => ['commands' => $this->session->commandInfos()],
            'get_loaded_resources' => $this->loadedResources(),

            // pig's: upstream's `navigateTree()` as a command, which its RPC mode only offers to
            // extensions (`commandContextActions.navigateTree`).
            'navigate_tree' => $this->navigateTree($command),

            // pig's: the host draws in this theme — see `RpcUi::useHostTheme()`. The web shell
            // sends it when a tab binds and whenever the page changes theme.
            'set_theme' => $this->setTheme($command),

            // Four the web shell used to answer over HTTP from its one session and cannot now,
            // because it has none: they are the child's. Each is the terminal's slash command
            // made into a command, and `/diff --staged` is `{type: "diff", args: "--staged"}`.
            'doctor' => $this->doctor(),
            'diff' => $this->diff($command),
            'commit' => $this->commit($command),
            'get_changelog' => ['markdown' => Changelog::join(Changelog::parse())],
            'bug' => $this->bug($command),
            'export_markdown' => $this->exportMarkdown($command),
            'translate' => $this->translate($command),
            // pig's: the terminal's `/system-prompt` as a command, which the web shell shows in a dialog.
            'get_system_prompt' => $this->systemPromptReport(),

            default => throw new \RuntimeException("Unknown command: {$type}"),
        };
    }

    /**
     * What the model is given, as the next request would give it: the effective system prompt
     * (`AgentSession::systemPrompt()`, pending changes included), every registered tool with its
     * schema and whether it is offered, and every skill with whether its description is in the
     * prompt (one with `disable-model-invocation` is not).
     *
     * @return array{systemPrompt: string, tools: list<array{name: string, description: string, parameters: array<string, mixed>, active: bool}>, skills: list<array{name: string, description: string, path: string, inPrompt: bool}>}
     */
    private function systemPromptReport(): array
    {
        return [
            'systemPrompt' => $this->session->systemPrompt(),
            'tools' => $this->session->allTools(),
            'skills' => array_map(static fn (Skill $skill): array => [
                'name' => $skill->name,
                'description' => $skill->description,
                'path' => $skill->path,
                'inPrompt' => !$skill->disableModelInvocation,
            ], $this->session->skills()),
        ];
    }

    /** A success with no `data` key at all — upstream's `success(id, command)`. */
    private const string NO_DATA = "\0no-data";

    /** @param array<string, mixed>|stdClass|string|null $data */
    private function respond(?string $id, string $command, array|stdClass|string|null $data): void
    {
        $response = [
            ...($id === null ? [] : ['id' => $id]),
            'type' => 'response',
            'command' => $command,
            'success' => true,
        ];

        $this->send($data === self::NO_DATA ? $response : [...$response, 'data' => $data]);
    }

    private function refuse(?string $id, string $command, string $error): void
    {
        $this->send([
            ...($id === null ? [] : ['id' => $id]),
            'type' => 'response',
            'command' => $command,
            'success' => false,
            'error' => $error,
        ]);
    }

    // ---- prompting -----------------------------------------------------------------------

    /**
     * Upstream's `prompt` case: the turn starts at once, and the one response goes out from
     * `preflightResult` — `{disposition}` once the prompt is accepted, queued or handled.
     *
     * A failure before that is this command's `success: false`. A failure after it is not a
     * second response for the same id — pig used to send a success and then a failure when the
     * agent was busy, telling a host both that the prompt was accepted and that it was not.
     * After acceptance the turn reports its own trouble, in `message_end` and `agent_end`; what
     * escapes even that goes to standard error, which is where a host looks for a dying agent.
     *
     * @param array<string, mixed> $command
     */
    private function prompt(array $command, ?string $id, string $type): void
    {
        $accepted = false;

        // `auth.json` again, because under the web page this process is not the only one writing
        // it: the page's key panel stores a key in the server's process, and a conversation that
        // was opened before it would otherwise go on answering "no API key" until it was reopened.
        // An in-memory one (`--no-session`, tests) has no file to read, and reloading it would
        // only drop what was put in it.
        if ($this->auth?->path() !== null) {
            $this->auth->reload();
        }

        try {
            $behavior = isset($command['streamingBehavior']) ? (string) $command['streamingBehavior'] : null;
            // pig's: a prompt sent again under the same id is answered `duplicate` and not taken twice.
            $requestId = $command['requestId'] ?? null;

            if ($requestId !== null && (!is_string($requestId) || $requestId === '')) {
                throw new \RuntimeException("'requestId' must be a non-empty string.");
            }

            $this->session->prompt(
                $type === 'dream' ? $this->memory()->dreamPrompt() : self::text($command, 'message'),
                $type === 'dream' ? [] : self::images($command),
                'rpc',
                $behavior,
                function (string $disposition) use (&$accepted, $id, $type): void {
                    $accepted = true;
                    $this->respond($id, $type, ['disposition' => $disposition]);
                },
                $requestId,
            );
        } catch (Throwable $error) {
            if (!$accepted) {
                $this->refuse($id, $type, $error->getMessage());

                return;
            }

            fwrite($this->err, "{$type} {$id}: {$error->getMessage()}\n");
        }
    }

    /**
     * Upstream's `ImageContent[]`: `{type: "image", data, mimeType}` each.
     *
     * @param array<string, mixed> $command
     * @return list<ImageContent>
     */
    private static function images(array $command): array
    {
        $images = [];

        foreach ((array) ($command['images'] ?? []) as $at => $image) {
            if (!is_array($image) || !is_string($image['data'] ?? null) || !is_string($image['mimeType'] ?? null)) {
                throw new \RuntimeException("'images[{$at}]' must be {type: \"image\", data, mimeType}.");
            }

            $images[] = new ImageContent($image['data'], $image['mimeType']);
        }

        return $images;
    }

    private function abort(): string
    {
        // A turn an external Agent is running is not the session's: stopping it is the Agent's.
        $agent = $this->extensionRunner?->activeExternalAgent();

        if ($agent !== null && $agent['choice']->cancel !== null) {
            $ctx = $this->extensionRunner?->context();

            if ($ctx !== null) {
                ($agent['choice']->cancel)($ctx);
            }

            return self::NO_DATA;
        }

        $this->session->abort()->await();

        return self::NO_DATA;
    }

    /**
     * Upstream's `clear_queue`: both queues, as they were typed, then empty.
     *
     * @return array{steering: list<string>, followUp: list<string>}
     */
    private function clearQueue(): array
    {
        $queued = $this->session->queuedByKind();
        $this->session->clearQueue();

        return $queued;
    }

    // ---- state ---------------------------------------------------------------------------

    /**
     * The external Agent this conversation is on, for a host drawing the model bar: its id, the
     * label its own state answers, and the model it last reported.
     *
     * @return array<string, mixed>
     */
    private function externalAgentState(): array
    {
        $active = $this->extensionRunner?->activeExternalAgent();

        if ($active === null) {
            return [];
        }

        return ['externalAgent' => [
            'id' => $active['choice']->id,
            'label' => $active['state']['label'],
            'context' => $active['state']['context'] ?? null,
            'model' => $active['state']['model'] ?? null,
            'busy' => $active['state']['busy'] ?? null,
            ...($active['choice']->setThinking === null ? [] : [
                'thinkingLevel' => $active['state']['thinkingLevel'] ?? null,
                'thinkingLevels' => $active['state']['thinkingLevels'] ?? [],
            ]),
        ]];
    }

    /** @return list<array{provider: string, id: string, name: string, label: string, agent: bool, thinkingLevels?: list<string>}> */
    private function externalAgentModels(): array
    {
        $out = [];

        foreach ($this->extensionRunner?->externalAgents() ?? [] as $choice) {
            foreach ($this->extensionRunner->modelsOf($choice) as $model) {
                $out[] = ['provider' => $choice->id, 'id' => $model->id, 'name' => $model->label, 'label' => $choice->label, 'agent' => true,
                    ...($model->thinkingLevels === [] ? [] : ['thinkingLevels' => $model->thinkingLevels])];
            }
        }

        return $out;
    }

    /**
     * Upstream's `RpcSessionState`, and after it the fields pig's web tab draws.
     *
     * `model` and `sessionName` are left out when there is none, as `JSON.stringify` drops
     * an undefined field; `sessionFile` likewise. `sessionId` is the session file's id, or the
     * in-memory session's under `--no-session` (`AgentSession::sessionId()`), as upstream's is.
     *
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $model = $this->session->model();
        $store = $this->session->store();
        $name = $this->session->getSessionName();
        $compaction = $this->session->activeCompaction();

        return [
            ...($model === null ? [] : ['model' => self::model($model)]),
            ...($this->externalAgentState() ?? []),
            'thinkingLevel' => $this->session->thinkingLevel()->value,
            'serviceTier' => $this->session->serviceTier(),
            'isStreaming' => $this->session->isStreaming(),
            'isCompacting' => $this->session->isCompacting(),
            ...($compaction === null ? [] : ['compaction' => RpcEvents::encode($compaction)]),
            'steeringMode' => $this->session->steeringMode()->value,
            'followUpMode' => $this->session->followUpMode()->value,
            ...($store === null ? [] : ['sessionFile' => $store->path]),
            'sessionId' => $this->session->sessionId(),
            ...($name === null ? [] : ['sessionName' => $name]),
            // pig's own, only when true: a private session (`--incognito`), which the web page badges.
            ...($this->session->isIncognito() ? ['incognito' => true] : []),
            'autoCompactionEnabled' => $this->settings?->compactionEnabled() ?? true,
            'messageCount' => count($this->session->messages()),
            'pendingMessageCount' => count($this->session->queued()),

            // pig's, for the web shell: none of them is upstream's, and a pi client ignores them.
            'isBashRunning' => $this->session->isBashRunning(),
            'isPersisted' => $store?->isPersisted() ?? false,
            'contextTokens' => $this->session->contextTokens(),
            'autoRetryEnabled' => $this->settings?->retryEnabled() ?? true,
            // `hideThinkingBlock`, which the terminal draws as one collapsed line: the page's
            // thinking blocks start closed.
            'hideThinkingBlock' => $this->settings?->hideThinking() ?? false,
            'isRetrying' => $this->session->isRetrying(),
            // A conversation a stopped process left mid-run, which the page offers to `continue`.
            'isStoppedMidRun' => $this->session->isStoppedMidRun(),
            // Under a virtual model, where the latest response actually went — what the TUI's
            // footer draws after the arrow. Null under a physical selection.
            'routedModel' => ($routed = $this->session->routedModel()) === null ? null : [
                'provider' => $routed->model->provider,
                'id' => $routed->model->id,
                'thinkingLevel' => $routed->thinkingLevel?->value,
            ],
            // A tab is labelled by the session's name or its opening line, and grouped by
            // directory. Reading them off the file on the shell side would mean the shell
            // knowing the session format; the child already does.
            'cwd' => $this->session->cwd(),
            'opening' => $this->opening(),
            // The page's telemetry line, the terminal footer's text (`FooterComponent::usage()`)
            // so the two cannot drift: `parts` (`↑34k`, `R2.1k`, `CH80.0%`, `$0.069 (sub)`),
            // `context` (`3.3%/1.0M (auto)`) and its `level`, and the `⚡` reading or null.
            'footer' => [
                ...FooterComponent::usage($this->session, $this->settings, $this->auth),
                'tokenSpeed' => ($this->settings?->tokenSpeedEnabled() ?? true) && $this->speedFor === $this->session->sessionId() ? $this->speed : null,
            ],
        ];
    }

    /**
     * pig's own `get_loaded_resources`, with no upstream counterpart: what the terminal lists under
     * its header at startup (`InteractiveMode::showLoadedResources()`) — [Context], [Skills],
     * [Prompts], [Extensions] — for the web page to list under a new conversation. The same
     * things in the same order; a section with nothing in it is an empty list, which the page
     * leaves out as the terminal does.
     *
     * And `tools`, which the terminal does not list and the developer asked the page for: the
     * tools active in this conversation. [Extensions] cannot say whether `codemode` is on — it is
     * a built-in extension, loaded always and left out of that list, and its tool is active only
     * where `defaultTools` or the conversation's own record says so.
     *
     * And, for the page's "New custom session" dialog, what it offers to tick: `builtinTools`, the
     * built-in tools this machine can run (`powershell` only on Windows), and `loadedExtensions`,
     * every extension this conversation loaded by the name the loader knows it by — the built-ins
     * among them, each with its `builtin:` name — which is the name the dialog sends back for one
     * to leave out. And `leftOutExtensions`, the ones a custom session's dialog left unticked
     * (`PIG_WEB_DISABLED_EXTENSIONS`), so a dialog opened from it offers them again, ticked as
     * every dialog starts: the default, whatever the conversation it was opened from left out.
     *
     * @return array{context: list<array{name: string, path: string}>, skills: list<string>, prompts: list<string>, extensions: list<string>, tools: list<string>, builtinTools: list<string>, loadedExtensions: list<array{name: string, builtin: ?string}>, leftOutExtensions: list<array{name: string, builtin: ?string}>}
     */
    private function loadedResources(): array
    {
        $home = Config::userHome();
        $context = [];

        foreach ($this->session->contextFiles() as $file) {
            // The terminal's compact name and, expanded, its path with `~` for the home directory.
            $context[$file->path] = [
                'name' => basename($file->path),
                'path' => $home !== '' && str_starts_with($file->path, $home) ? '~' . substr($file->path, strlen($home)) : $file->path,
            ];
        }

        $prompts = array_map(static fn (PromptTemplate $template): string => "/{$template->name}", $this->session->fileCommands());
        sort($prompts);

        return [
            'context' => array_values($context),
            'skills' => array_map(static fn (Skill $skill): string => $skill->name, $this->session->skills()),
            'prompts' => $prompts,
            // Not the built-ins, which the terminal leaves out of [Extensions] too.
            'extensions' => ExtensionDiscovery::discover($this->extensionRunner?->paths() ?? [], ExtensionDiscovery::packageLabels($this->session->cwd(), $this->settings)),
            'tools' => $this->session->activeTools(),
            // `quietStartup` (`true` or `header`), under which the terminal lists none of the above
            // at startup — nor does the page under a new conversation. The lists stay, for the
            // custom session dialog.
            'quietStartup' => ($this->settings?->quietStartup() ?? false) !== false,
            'builtinTools' => array_values(array_filter(
                \Pig\CodingAgent\Tools\ToolSet::builtinNames(
                    $this->session->store() !== null && !$this->session->isIncognito() && $this->settings?->memoryEnabled() !== false,
                ),
                static fn (string $tool): bool => $tool !== 'powershell' || PHP_OS_FAMILY === 'Windows',
            )),
            'loadedExtensions' => array_map(
                static fn (string $path): array => [
                    'name' => \Pig\CodingAgent\Extensions\ExtensionLoader::nameOf($path),
                    'builtin' => \Pig\CodingAgent\Extensions\BuiltinExtensions::nameOf($path),
                ],
                $this->extensionRunner?->paths() ?? [],
            ),
            'leftOutExtensions' => array_map(
                static fn (string $name): array => [
                    'name' => $name,
                    'builtin' => ($builtin = array_search($name, \Pig\CodingAgent\Extensions\BuiltinExtensions::FOLDERS, true)) !== false ? (string) $builtin : null,
                ],
                $this->leftOutExtensions,
            ),
        ];
    }

    /** The first thing the person said, for a label — `SessionManager::describe()`'s rule. */
    private function opening(): string
    {
        foreach ($this->session->messages() as $message) {
            if ($message instanceof \Pig\Ai\UserMessage) {
                foreach ($message->content as $block) {
                    if ($block instanceof \Pig\Ai\TextContent && trim($block->text) !== '') {
                        return mb_substr((string) preg_replace('/\s+/u', ' ', trim($block->text)), 0, 60);
                    }
                }
            }
        }

        return '';
    }

    /**
     * Upstream's `SessionStats`: the counts, the tokens in one object, the cost, and the context
     * window's use — left out when there is no model or window to measure against.
     *
     * @return array<string, mixed>
     */
    private function stats(): array
    {
        $stats = $this->session->stats();
        $store = $this->session->store();
        $usage = $this->session->contextUsage();

        return [
            ...($store === null ? [] : ['sessionFile' => $store->path]),
            'sessionId' => $this->session->sessionId(),
            'userMessages' => $stats->userMessages,
            'assistantMessages' => $stats->assistantMessages,
            'toolCalls' => $stats->toolCalls,
            'toolResults' => $stats->toolResults,
            'totalMessages' => $stats->totalMessages,
            'tokens' => [
                'input' => $stats->input,
                'output' => $stats->output,
                'cacheRead' => $stats->cacheRead,
                'cacheWrite' => $stats->cacheWrite,
                'total' => $stats->totalTokens(),
            ],
            'cost' => $stats->cost,
            ...($usage === null ? [] : ['contextUsage' => [
                'tokens' => $usage->tokens,
                'contextWindow' => $usage->contextWindow,
                'percent' => $usage->percent,
            ]]),
        ];
    }

    // ---- the model -----------------------------------------------------------------------

    /** @param array<string, mixed> $command */
    private function setModel(array $command): array
    {
        $id = self::text($command, 'modelId');
        $provider = isset($command['provider']) && $command['provider'] !== '' ? (string) $command['provider'] : null;

        // A combined `provider/id` with no separate provider is the other spelling of the same
        // request, and a host sending it got "Model not found" for a model that exists.
        if ($provider === null && str_contains($id, '/')) {
            [$provider, $id] = explode('/', $id, 2);
        }

        // An external Agent's model is chosen through the Agent, never resolved as a Model.
        $agent = $provider === null ? null : ($this->extensionRunner?->externalAgents()[$provider] ?? null);

        if ($agent !== null) {
            $ctx = $this->extensionRunner?->context() ?? throw new \RuntimeException('No session context for the external Agent');
            ($agent->select)($ctx, $id);

            return ['provider' => $agent->id, 'id' => $id, 'name' => $id];
        }

        // **The provider used to be ignored here** — the same bug `HttpServer::resolveModel()`
        // records: `Models::get()` compares *bare* ids, so `"provider/id"` matched nothing and the
        // `?? Models::get($id)` fallback resolved the bare id to the direct provider by
        // `Models::RESOLD`. A host naming `antigravity` got Google's public model of the same
        // name, with `success: true`. Found when the web UI started going through this path.
        $model = $provider === null ? Models::get($id) : Models::find($provider, $id);

        if ($model === null) {
            throw new \RuntimeException('Model not found: ' . ($provider === null ? $id : "{$provider}/{$id}"));
        }

        $level = isset($command['thinkingLevel']) ? ThinkingLevel::tryFrom((string) $command['thinkingLevel']) : null;
        $this->session->setModel($model, $level);

        return self::model($model);
    }

    /**
     * The next model along, which is ctrl+p in the terminal — upstream's `{model, thinkingLevel,
     * isScoped}`, `isScoped` saying whether the rotation was `--models`' scope or every model with
     * a key. `null` for a machine with one usable model, or one model in the scope.
     *
     * The rotation, the key check and the thinking level a scope entry carries are all
     * `AgentSession::cycleModel()`'s. `direction: "backward"` is pig's, for shift+ctrl+p.
     *
     * @param array<string, mixed> $command
     * @return array<string, mixed>|null
     */
    private function cycleModel(array $command): ?array
    {
        $choice = $this->session->cycleModel(
            $this->auth?->availableModels() ?? Models::all(),
            isset($command['direction']) && $command['direction'] === 'backward',
        );

        if ($choice === null) {
            return null;
        }

        return [
            'model' => self::model($choice->model),
            'thinkingLevel' => $choice->thinking->value,
            'isScoped' => $this->session->modelScope() !== [],
        ];
    }

    /**
     * Upstream's `set_steering_mode` and `set_follow_up_mode`: whether messages typed mid-run are
     * handed over together or one at a time, one command per queue.
     *
     * @param array<string, mixed> $command
     * @param Closure(QueueMode): void $set
     */
    private function setQueueMode(array $command, Closure $set): string
    {
        $wanted = self::text($command, 'mode');

        $set(
            QueueMode::tryFrom($wanted)
                ?? throw new \RuntimeException("No such queue mode: '{$wanted}'. There is "
                    . implode(' and ', array_map(static fn (QueueMode $m): string => $m->value, QueueMode::cases())) . '.'),
        );

        return self::NO_DATA;
    }

    /**
     * Upstream's `set_thinking_level`: `session.setThinkingLevel(command.level)`, which clamps a
     * level the model does not offer to the nearest one it does — `AgentSession::setThinkingLevel()`
     * does the clamping, so the answer is the empty success either way and `get_state` says what
     * was set. A string that is not a thinking level at all is still refused: there is nothing to
     * clamp from.
     *
     * @param array<string, mixed> $command
     */
    private function setThinking(array $command): string
    {
        $level = self::text($command, 'level');
        if ($this->extensionRunner?->setExternalAgentThinking($level) === true) {
            return self::NO_DATA;
        }
        $wanted = ThinkingLevel::tryFrom($level)
            ?? throw new \RuntimeException('No such thinking level: ' . $level);

        $this->session->setThinkingLevel($wanted);

        return self::NO_DATA;
    }

    /** @param array<string, mixed> $command */
    private function setServiceTier(array $command): string
    {
        $tier = self::text($command, 'serviceTier');

        if (!in_array($tier, Settings::SERVICE_TIERS, true)) {
            throw new \RuntimeException('Invalid service tier: ' . $tier);
        }

        $this->session->setServiceTier($tier);

        return self::NO_DATA;
    }

    private function cycleThinking(): ?array
    {
        $active = $this->extensionRunner?->activeExternalAgent();
        if ($active !== null) {
            $levels = $active['choice']->setThinking === null ? [] : ($active['state']['thinkingLevels'] ?? []);
            if ($levels === []) {
                return null;
            }
            $index = array_search($active['state']['thinkingLevel'] ?? null, $levels, true);
            $next = $levels[$index === false ? 0 : ($index + 1) % count($levels)];
            $this->extensionRunner->setExternalAgentThinking($next);
            return ['level' => $next];
        }
        $level = $this->session->cycleThinkingLevel();
        return $level === null ? null : ['level' => $level->value];
    }

    /**
     * Upstream's `getAvailableThinkingLevels()`: `["off"]` for a model that cannot reason, which
     * `AgentSession::availableThinkingLevels()` answers as an empty list for its own callers.
     *
     * @return list<string>
     */
    private function thinkingLevels(): array
    {
        $active = $this->extensionRunner?->activeExternalAgent();
        if ($active !== null) {
            return $active['choice']->setThinking === null ? [] : ($active['state']['thinkingLevels'] ?? []);
        }
        $levels = $this->session->availableThinkingLevels();

        return $levels === [] ? [ThinkingLevel::Off->value] : array_map(static fn (ThinkingLevel $l): string => $l->value, $levels);
    }

    // ---- making room ---------------------------------------------------------------------

    /**
     * Upstream's `compact`, answering its `CompactionResult`.
     *
     * `AgentSession::compact()` returns the entry the terminal draws; the result is what its
     * `CompactionEndEvent` carries, which arrives while `compact()` runs — so it is caught on the
     * way past, matched to the entry by identity, rather than worked out a second time here.
     *
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function compact(array $command): array
    {
        $instructions = isset($command['customInstructions'])
            ? (string) $command['customInstructions']
            : null;

        $ended = [];
        $unsubscribe = $this->session->subscribe(static function (AgentEvent $event) use (&$ended): void {
            if ($event instanceof CompactionEndEvent) {
                $ended[] = $event;
            }
        });

        try {
            $summary = $this->session->compact($instructions === '' ? null : $instructions);
        } finally {
            $unsubscribe();
        }

        if ($summary === null) {
            // Upstream's `compact()` throws on a cancel; the summariser was stopped part-way.
            throw new \RuntimeException('Compaction cancelled');
        }

        foreach ($ended as $event) {
            if ($event->summary === $summary && $event->result !== null) {
                return RpcEvents::compactionResult($event->result);
            }
        }

        throw new \RuntimeException('The compaction finished without saying what it wrote.');
    }

    /** @param array<string, mixed> $command */
    private function setAutoCompaction(array $command): string
    {
        $this->settings?->set('compaction.enabled', (bool) ($command['enabled'] ?? true));

        return self::NO_DATA;
    }

    // ---- waiting out a provider -----------------------------------------------------------

    /** @param array<string, mixed> $command */
    private function setAutoRetry(array $command): string
    {
        $this->settings?->setRetryEnabled(($command['enabled'] ?? true) === true);

        return self::NO_DATA;
    }

    private function abortRetry(): string
    {
        $this->session->abortRetry();

        return self::NO_DATA;
    }

    // ---- bash ----------------------------------------------------------------------------

    /**
     * Upstream's `bash`: the command runs, its output streams as `bash_execution_update` events
     * carrying this command's id, and the answer is upstream's `BashResult` — `output`, `exitCode`
     * (left out for a command that was cancelled, as upstream's `undefined` is), `cancelled`,
     * `truncated`, and `fullOutputPath` when the output was too long to keep.
     *
     * `excludeFromContext` is `!!`: the command is kept in the session, out of the model's sight.
     *
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function bash(array $command): array
    {
        $execution = $this->session->executeBash(
            self::text($command, 'command'),
            ($command['excludeFromContext'] ?? false) === true,
            null,
            isset($command['id']) ? (string) $command['id'] : null,
        );

        return [
            'output' => $execution->output,
            ...($execution->exitCode === null ? [] : ['exitCode' => $execution->exitCode]),
            'cancelled' => $execution->cancelled,
            'truncated' => $execution->truncated,
            ...($execution->fullOutputPath === null ? [] : ['fullOutputPath' => $execution->fullOutputPath]),
            ...($execution->fullOutputError === null ? [] : ['fullOutputError' => $execution->fullOutputError]),
        ];
    }

    private function abortBash(): string
    {
        $this->session->abortBash();

        return self::NO_DATA;
    }

    // ---- the session ---------------------------------------------------------------------

    /**
     * Upstream's `get_entries`: every entry in append order, the header left out, and `since` as a
     * cursor — only the entries strictly after it. An id the file has not got is a refusal, as
     * upstream's is, rather than everything: a host that lost its place should know it.
     *
     * An entry pig cannot write back as a line — one a newer tool wrote, that pig carries as a
     * node holding nothing — is not in the list; its children still are, with their parent id.
     *
     * @param array<string, mixed> $command
     * @return array{entries: list<array<string, mixed>>, leafId: string|null}
     */
    private function entries(array $command): array
    {
        $store = $this->session->store();
        $since = isset($command['since']) ? (string) $command['since'] : null;
        if ($since !== null && $store?->historyEntry($since) === null) {
            throw new \RuntimeException("Entry not found: {$since}");
        }
        $encoded = [];

        foreach ($store?->iterateEntries($since) ?? [] as $entry) {
            $line = SessionEntries::encode($entry->message, $entry->id, $entry->parentId, $entry->timestamp);

            if ($line !== null) {
                $encoded[] = $line;
            }
        }

        return ['entries' => $encoded, 'leafId' => $store?->leaf()];
    }

    /**
     * Web's branch picker: don't send the full tree's base64 images, tool output or
     * hundreds of nested children. A hidden entry passes on its nearest visible parent.
     *
     * @return array{rows: list<array<string,mixed>>, leafId: ?string}
     */
    private function treeOutline(): array
    {
        $store = $this->session->store();
        $rows = [];
        $visible = [];
        foreach ($store?->iterateEntries(outline: true) ?? [] as $entry) {
            $id = $entry->id;
            $parent = $entry->parentId === null ? null : ($visible[$entry->parentId] ?? null);
            $visible[$id] = $parent;
            $label = $store->labelOf($id);
            $message = $entry->message;
            $role = match (true) {
                $message instanceof StoredMessage => $message->role === 'toolResult' ? null : $message->role,
                $message instanceof UserMessage => 'user',
                $message instanceof AssistantMessage => 'assistant',
                $message instanceof CompactionEntry => 'compaction',
                $message instanceof BranchSummaryEntry => 'summary',
                default => null,
            };
            if ($role === null && $label === null) {
                continue;
            }

            $text = '';
            if ($message instanceof StoredMessage) {
                $text = $message->outline;
            } elseif ($message instanceof UserMessage || $message instanceof AssistantMessage) {
                foreach ($message->content as $part) {
                    if ($part instanceof TextContent && trim($part->text) !== '') {
                        $text = $part->text;
                        break;
                    }
                }
            } elseif ($message instanceof CompactionEntry || $message instanceof BranchSummaryEntry) {
                $text = $message->summary;
            }
            if ($role === 'assistant' && $text === '' && $label === null) {
                continue;
            }
            $visible[$id] = $id;
            $rows[] = [
                'id' => $id,
                'parentId' => $parent,
                'label' => $label,
                'role' => $role,
                'text' => $message instanceof StoredMessage ? $text : mb_substr(trim($text), 0, StoredMessage::OUTLINE_CHARS, 'UTF-8'),
            ];
        }

        $leaf = $store?->leaf();
        return ['rows' => $rows, 'leafId' => $leaf === null ? null : ($visible[$leaf] ?? null)];
    }

    /**
     * Upstream's `get_tree`: `{entry, children, label?}` nodes, roots first, and the leaf.
     *
     * @return array{tree: list<array<string, mixed>>, leafId: string|null}
     */
    private function tree(): array
    {
        $store = $this->session->store();

        return ['tree' => $store === null ? [] : $this->treeNodes($store->tree(), $store), 'leafId' => $store?->leaf()];
    }

    /**
     * @param list<array{id: string, message: mixed, label: string|null, children: list<array<string, mixed>>}> $nodes
     * @return list<array<string, mixed>>
     */
    private function treeNodes(array $nodes, \Pig\CodingAgent\Session\SessionManager $store): array
    {
        $out = [];

        foreach ($nodes as $node) {
            $id = (string) $node['id'];
            $entry = SessionEntries::encode($node['message'], $id, $store->entry($id)['parent'] ?? null, $store->entry($id)['timestamp'] ?? null);

            if ($entry === null) {
                continue;
            }

            $out[] = [
                'entry' => $entry,
                'children' => $this->treeNodes($node['children'], $store),
                ...($node['label'] === null ? [] : ['label' => $node['label']]),
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $command */
    private function setSessionName(array $command): string
    {
        $name = trim(self::text($command, 'name'));

        if ($name === '') {
            throw new \RuntimeException('Session name cannot be empty');
        }

        $this->session->setSessionName($name);

        return self::NO_DATA;
    }

    /**
     * pig's `set_theme`: `{theme}` is what the host draws in, so `theme()` is that one and
     * extensions may list and switch themes. A theme this child cannot show fails, and the theme
     * stays as it was.
     *
     * @param array<string, mixed> $command
     */
    private function setTheme(array $command): string
    {
        $this->ui->useHostTheme(self::text($command, 'theme'));

        return self::NO_DATA;
    }

    /**
     * Upstream's `navigateTree(targetId, {summarize, customInstructions, replaceInstructions,
     * label})` as a command, answering its `{cancelled, aborted?, editorText?, summaryEntry?}`.
     *
     * Not an upstream RPC command — upstream offers it to extensions only — and pig's because the
     * web shell has the tree to offer. Going back to something somebody said goes back to *before*
     * it, and `editorText` is what they said, for the host's input box. `summaryEntry` is the
     * `branch_summary` entry written for the branch left behind, when one was asked for.
     *
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function navigateTree(array $command): array
    {
        $jump = $this->navigateSessionTree(self::text($command, 'targetId'), $command);

        $store = $this->session->store();
        $summaryId = $jump->summary === null ? null : $store?->entryOf($jump->summary);
        $summaryEntry = $summaryId === null ? null : SessionEntries::encode($jump->summary, $summaryId, $store?->entry($summaryId)['parent'] ?? null, $store?->entry($summaryId)['timestamp'] ?? null);

        return [
            'cancelled' => $jump->cancelled,
            ...($jump->aborted ? ['aborted' => true] : []),
            ...($jump->editorText === null ? [] : ['editorText' => $jump->editorText]),
            ...($summaryEntry === null ? [] : ['summaryEntry' => $summaryEntry]),
        ];
    }

    private function navigateSessionTree(string $targetId, array $options): TreeJump
    {
        $instructions = isset($options['customInstructions']) ? (string) $options['customInstructions'] : null;

        return $this->session->goTo(
            $targetId,
            ($options['summarize'] ?? false) === true,
            $instructions === '' ? null : $instructions,
            replaceInstructions: isset($options['replaceInstructions']) ? $options['replaceInstructions'] === true : null,
            label: isset($options['label']) ? (string) $options['label'] : null,
        );
    }

    /**
     * Throw this conversation away and start another — upstream's `new_session`, with its
     * `parentSession` written on the new file's header.
     *
     * The hook, the abort and the emptied queue are `AgentSession::startNew()`'s, not this
     * file's: they were missing here and present in the terminal, and one of the two having
     * them is how they went missing.
     *
     * @param array<string, mixed> $command
     * @return array{cancelled: bool}
     */
    private function newSession(array $command): array
    {
        $parent = isset($command['parentSession']) && $command['parentSession'] !== '' ? (string) $command['parentSession'] : null;
        $switch = $this->session->startNew($parent);

        if (!$switch->switched) {
            return ['cancelled' => true];
        }

        return ['cancelled' => false];
    }

    /**
     * Fork the conversation into a new session file from before one of the person's messages,
     * answering upstream's `{text, cancelled}` — the message's words, for the host to put in its
     * prompt.
     *
     * @param array<string, mixed> $command
     */
    private function fork(array $command): array
    {
        $fork = $this->forkSessionAt(self::text($command, 'entryId'), 'before');

        if (!$fork->switched) {
            return ['cancelled' => true];
        }

        return ['text' => $fork->editorText ?? '', 'cancelled' => false];
    }

    /** This conversation as it stands, in a new session file — upstream's `clone`. */
    private function cloneSession(): array
    {
        $leaf = $this->session->store()?->leaf();

        if ($leaf === null) {
            throw new \RuntimeException('Cannot clone session: no current entry selected');
        }

        $fork = $this->forkSessionAt($leaf, 'at');

        if (!$fork->switched) {
            return ['cancelled' => true];
        }

        return ['cancelled' => false];
    }

    private function forkSessionAt(string $entryId, string $position): SessionSwitch
    {
        $fork = $this->session->fork($entryId, $position);
        if ($fork->switched) {
            $this->warnModelFallback();
        }

        return $fork;
    }

    /**
     * Open another conversation and carry on in it.
     *
     * Three checks were missing here and present in the terminal — the hooks are asked
     * through `mayLeave()` there, and upstream aborts the turn in flight and empties the
     * queue. Over RPC none of that happened: a hook that refused to leave a conversation
     * worked for a person and was ignored for a host, and a switch during a turn left that
     * turn writing into the conversation it had just left. They live in
     * `AgentSession::switchTo()` now, which is what makes them true for both. See docs/dev/traps/rpc.md.
     *
     * @param array<string, mixed> $command
     */
    private function switchSession(array $command): array
    {
        $switch = $this->switchSessionPath(self::text($command, 'sessionPath'));
        return ['cancelled' => !$switch->switched];
    }

    private function switchSessionPath(string $path): SessionSwitch
    {
        // Upstream's: a session from another project carries on in its directory, in a runtime
        // built for it; one whose directory has gone is `MissingSessionCwdError`'s message, as an
        // error — nobody here to ask whether to carry on in this one.
        $createRuntime = $this->createRuntime;
        $switch = $this->session->switchTo(
            $path,
            relocate: $createRuntime === null ? null : static fn (string $cwd, \Pig\CodingAgent\Session\SessionManager $opened): \Pig\CodingAgent\StartedSession => $createRuntime($cwd, $opened, null),
        );

        if (!$switch->switched) {
            // `cancelled` rather than an error: a hook saying no is an answer, not a failure, and
            // upstream returns `false` from the same place.
            return $switch;
        }

        if ($switch->replacement !== null) {
            $this->rebind($switch->replacement, $switch->previous);
        }
        $this->warnModelFallback();

        return $switch;
    }

    /**
     * Upstream c8c456c8: a session opened on a model that is gone or has no key falls back to
     * another, and says so on standard error — stdout is the protocol's.
     */
    private function warnModelFallback(): void
    {
        $fallback = $this->session->takeModelFallback();

        if ($fallback !== null) {
            fwrite($this->err, "Warning: {$fallback}\n");
        }
    }

    /** @param array<string, mixed> $command */
    /** @return array<string, mixed> */
    private function doctor(): array
    {
        $report = \Pig\CodingAgent\Doctor\Doctor::inspect($this->session, $this->auth);

        return [
            'plain' => \Pig\CodingAgent\Doctor\Doctor::renderPlain($report),
            'report' => [
                'php' => $report->php,
                'binaries' => $report->binaries,
                'auth' => $report->auth,
                'proxy' => $report->proxy,
                'session' => $report->session,
            ],
        ];
    }

    /** @param array<string, mixed> $command  @return array{committed: bool, message: string} */
    private function commit(array $command): array
    {
        if (!$this->session->isIdle() || $this->session->isBashRunning() || $this->ui->isWaiting()) {
            throw new \RuntimeException('Wait for the current operation to finish before committing.');
        }

        $cwd = $this->session->cwd();
        $status = GitCommit::status($cwd);
        if ($status === '') {
            return ['committed' => false, 'message' => 'Nothing to commit (working tree clean).'];
        }
        $message = array_key_exists('message', $command) ? trim(self::text($command, 'message')) : '';
        if ($message === '') {
            $this->ui->notify('Reviewing changes to generate commit message…');
            $message = GitCommit::generate($this->session, $status);
        }

        // A browser can have several conversations open. Name the checkout and show the
        // scope of `git add -A` even when the person supplied the message.
        if (!$this->ui->confirm("Stage all changes and commit in {$cwd}?", "{$message}\n\n{$status}")) {
            return ['committed' => false, 'message' => 'Commit cancelled.'];
        }
        if (
            !$this->session->isIdle() || $this->session->isBashRunning()
            || $this->session->cwd() !== $cwd || GitCommit::status($cwd) !== $status
        ) {
            throw new \RuntimeException('The session or working tree changed. Review the changes and try again.');
        }

        return ['committed' => true, 'message' => GitCommit::execute($cwd, $message)];
    }

    /** @param array<string, mixed> $command  @return array<string, mixed> */
    private function diff(array $command): array
    {
        $args = isset($command['args']) ? trim((string) $command['args']) : '';
        $cmd = ['git', 'diff', ...($args === '' ? [] : (preg_split('/\s+/', $args, -1, PREG_SPLIT_NO_EMPTY) ?: []))];
        // Where the tools run: an account's folder may be another machine's, and a `.git/config` of
        // the account's must not run on the host (`ToolSet::run()`).
        [$code, $stdout, $stderr] = \Pig\CodingAgent\Tools\ToolSet::run($cmd, $this->session->cwd());

        if ($code !== 0) {
            throw new \RuntimeException('git diff failed: ' . ($stderr !== '' ? trim($stderr) : 'not a git repository'));
        }

        // The names `git diff` cannot show, for the page to list under the diff.
        return ['diff' => trim($stdout), 'untracked' => \Pig\CodingAgent\GitUntracked::files($this->session->cwd())];
    }

    /** @param array<string, mixed> $command  @return array<string, mixed> */
    private function bug(array $command): array
    {
        $hint = isset($command['hint']) ? trim((string) $command['hint']) : '';
        $includeTranscript = ($command['includeTranscript'] ?? false) === true;
        $report = \Pig\CodingAgent\BugReport::build($this->session, $this->auth, $hint, $includeTranscript);

        return [
            'path' => \Pig\CodingAgent\BugReport::write($report),
            'issueUrl' => \Pig\CodingAgent\BugReport::issueUrl($hint, $report),
            'report' => $report,
        ];
    }

    /**
     * The session as Markdown, or as a PR description when `format` is `pr` — the latter asks the
     * model, so it costs a turn's worth of tokens and is a `bash`-shaped command in that it can
     * take a while.
     *
     * @param array<string, mixed> $command  @return array<string, mixed>
     */
    private function exportMarkdown(array $command): array
    {
        $format = (string) ($command['format'] ?? 'md');

        if ($format === 'pr') {
            return ['format' => 'pr', 'markdown' => \Pig\CodingAgent\Export\MarkdownExport::generatePrDescription($this->session)];
        }

        $store = $this->session->store()
            ?? throw new \RuntimeException('This session is not being saved, so there is nothing to export.');

        return ['format' => 'md', 'markdown' => \Pig\CodingAgent\Export\MarkdownExport::render($store->messages(), $this->session->cwd())];
    }

    /**
     * pig's own, for the web page's "Translate messages" setting: `text` in `language`, or
     * `text: null` when it is already in one of `doNotTranslate`.
     *
     * @param array<string, mixed> $command
     * @return array{text: string|null}
     */
    private function translate(array $command): array
    {
        $doNotTranslate = $command['doNotTranslate'] ?? [];

        if (!is_array($doNotTranslate)) {
            throw new \RuntimeException("'doNotTranslate' must be a list of language names.");
        }

        return ['text' => $this->session->translate(
            self::text($command, 'text'),
            self::text($command, 'language'),
            array_values(array_filter($doNotTranslate, is_string(...))),
        )];
    }

    /**
     * Upstream's `export_html`, `outputPath` honoured — the session as one HTML file.
     *
     * @param array<string, mixed> $command
     * @return array{path: string}
     */
    private function exportHtml(array $command): array
    {
        $store = $this->session->store()
            ?? throw new \RuntimeException('This session is not being saved, so there is nothing to export.');

        $path = isset($command['outputPath']) ? (string) $command['outputPath'] : '';

        // `defaultPath()` rather than a convention of this file's own: where an export goes
        // when nobody said is a decision, and two places making it are two places to disagree.
        return ['path' => HtmlExport::write(
            $store,
            $path === '' ? HtmlExport::defaultPath($store, $this->cwd) : $path,
            systemPrompt: $this->session->systemPrompt(),
        )];
    }

    // ---- writing -------------------------------------------------------------------------

    private function toolExecutionRenderer(): ToolExecutionRenderer
    {
        return $this->toolExecutionRenderer ??= new RpcToolExecutionRenderer($this->send(...));
    }

    private function onAgentEvent(AgentEvent $event): void
    {
        // Before the event goes out: a page that asks for `get_state` on `message_start` or
        // `message_end` finds the reading that event set.
        if ($this->settings?->tokenSpeedEnabled() ?? true) {
            $shown = $this->tokenSpeed->observe($event, $this->session->sessionId());

            if ($shown !== null) {
                $this->speed = $shown;
                $this->speedFor = $this->session->sessionId();
            }
        }

        if ($event instanceof ToolExecutionStartEvent || $event instanceof ToolExecutionUpdateEvent || $event instanceof ToolExecutionEndEvent) {
            $renderer = $this->toolExecutionRenderer();
            match (true) {
                $event instanceof ToolExecutionStartEvent => $renderer->start($event),
                $event instanceof ToolExecutionUpdateEvent => $renderer->update($event),
                $event instanceof ToolExecutionEndEvent => $renderer->finish($event),
            };
            return;
        }

        $encoded = RpcEvents::encode($event);

        if ($encoded !== null) {
            if ($this->history !== null && $event instanceof \Pig\Agent\MessageEndEvent && is_array($encoded['message'] ?? null)) {
                $history = $this->history();
                $at = count($history->messages) - 1;
                if ($at >= 0 && $history->messages[$at] === $event->message) {
                    $encoded['message']['historyIndex'] = $at;
                }
            }
            $this->send($encoded);
        }
    }

    /**
     * One JSON object, one line.
     *
     * `JSON_UNESCAPED_UNICODE` and `JSON_UNESCAPED_SLASHES` for the same reason the session
     * file uses them: a host reading a path or a Chinese sentence out of this should find it
     * written as itself. `JSON_INVALID_UTF8_SUBSTITUTE` because a tool that read a binary
     * file must not be able to stop the protocol dead — a replacement character is a worse
     * answer than the bytes and a far better one than a line that never arrives.
     *
     * @param array<string, mixed> $object
     */
    private function send(array $object): void
    {
        $line = json_encode(
            $object,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        if ($line === false || !is_resource($this->out)) {
            return;
        }

        set_error_handler(static fn (): bool => true);
        try {
            fwrite($this->out, $line . "\n");
        } finally {
            restore_error_handler();
        }
    }

    /**
     * `get_messages`: every message, as upstream's — or, with `limit`, only the last of them, pig's
     * own and additive. `limit` asks for about that many, ending before index `before` (the end
     * when there is none), and the part starts at a user message so a tool call and its result
     * are never on two sides of the cut — the one before it, when it is no more than another `limit`
     * back; otherwise the nearest message that is not a tool result, so the call is still drawn with
     * its result. `total` and `start` say where it sits. Indices count the conversation's messages,
     * so `start` is the next part's `before`.
     *
     * The second rule is for one prompt followed by a long run — a thousand tool calls without the
     * person saying anything: walking back to the user message turned a page of 180 into the
     * whole run, 3,000 messages and 5MB for the page to wait for and draw before it showed
     * anything (measured), and the developer watched the empty welcome screen meanwhile.
     *
     * A page draws a long conversation from its end (`app.js`); the whole of it in one answer —
     * screenshots and all, hundreds of megabytes — was more than `pig web` could hold to pass on,
     * and it died of memory with every tab on it.
     *
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function messagesPage(array $command): array
    {
        $history = ($command['history'] ?? false) === true ? $this->history() : null;
        $all = $history?->messages ?? $this->session->messages();
        $limit = $command['limit'] ?? null;

        $refs = ($command['images'] ?? null) === 'refs';

        if (!is_int($limit) || $limit <= 0) {
            return ['messages' => $this->encoded($all, 0, $refs, $history)];
        }

        $total = count($all);
        $before = $command['before'] ?? null;
        $end = is_int($before) ? max(0, min($total, $before)) : $total;
        $start = max(0, $end - $limit);
        $at = $start;
        $floor = max(0, $start - $limit);

        while ($at > $floor && !self::userPrompt($all[$at])) {
            $at--;
        }

        if ($at === 0 || self::userPrompt($all[$at])) {
            $start = $at;
        } else {
            while ($start > 0 && ($all[$start] instanceof ToolResultMessage
                || ($all[$start] instanceof StoredMessage && $all[$start]->role === 'toolResult'))) {
                $start--;
            }
        }

        return [
            'messages' => $this->encoded(array_slice($all, $start, $end - $start), $start, $refs, $history),
            'total' => $total,
            'start' => $start,
        ];
    }

    private static function userPrompt(mixed $message): bool
    {
        return $message instanceof UserMessage || ($message instanceof StoredMessage && $message->role === 'user');
    }

    /**
     * pig's `get_image`: one image `get_messages` gave by `ref` (`images: "refs"`), as
     * `{mimeType, data}`. `ref` is the message index (or branch key) and the path inside it,
     * dotted — `12.content.3`.
     *
     * @param array<string, mixed> $command
     * @return array{mimeType: string, data: string}
     */
    private function image(array $command): array
    {
        $ref = (string) ($command['ref'] ?? '');
        $parts = explode('.', $ref);
        $index = array_shift($parts);
        if (preg_match('/^h(\d+)-[a-f0-9]+$/D', $index, $match)) {
            $history = $this->history();
            if (($history->keys[(int) $match[1]] ?? null) !== $index) {
                throw new \RuntimeException('Image no longer on this branch.');
            }
            $all = $history->messages;
            $index = $match[1];
        } else {
            $all = $this->session->messages();
        }

        if (!ctype_digit((string) $index) || !isset($all[(int) $index])) {
            throw new \RuntimeException("No message for the image {$ref}");
        }

        $node = SessionCodec::encode(StoredMessage::unwrap($all[(int) $index]));

        foreach ($parts as $key) {
            $node = is_array($node) && array_key_exists($key, $node) ? $node[$key] : null;
        }

        if (!is_array($node) || ($node['type'] ?? null) !== 'image' || !is_string($node['data'] ?? null)) {
            throw new \RuntimeException("No image at {$ref}");
        }

        $mime = (string) ($node['mimeType'] ?? 'image/png');
        if (($command['thumbnail'] ?? false) === true) {
            $bytes = base64_decode($node['data'], true);
            if ($bytes !== false && ($thumb = \Pig\CodingAgent\Utils\ImageProcess::thumbnail($bytes, $mime)) !== null) {
                return $thumb;
            }
        }
        return ['mimeType' => $mime, 'data' => $node['data']];
    }

    /**
     * Every image in `$node` given as a `ref` — where it is — in place of its data: a page asks for
     * it when it comes into view (`get_image`, through `pig web`'s `/api/session-image`). A
     * conversation of screenshots was megabytes for every part of its history a page fetched.
     * Opaque provider signatures (`thoughtSignature`, `thinkingSignature`, `textSignature`) are
     * stripped too: they are high-entropy encrypted blobs for the model's next turn, never drawn by
     * a page, and keeping them bloated `get_messages` by hundreds of kilobytes of uncompressible
     * base64.
     *
     * @param array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private static function imagesAsRefs(array $node, string $at): array
    {
        unset($node['thoughtSignature'], $node['thinkingSignature'], $node['textSignature']);

        if (($node['type'] ?? null) === 'image' && is_string($node['data'] ?? null)) {
            unset($node['data']);

            return [...$node, 'ref' => $at];
        }

        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = self::imagesAsRefs($value, "{$at}.{$key}");
            }
        }

        return $node;
    }

    /**
     * @param list<mixed> $messages
     * @param int $from the position of the first message on this page
     * @return list<array<string, mixed>>
     */
    private function encoded(array $messages, int $from, bool $refs, ?ConversationHistory $history): array
    {
        $out = [];

        foreach ($messages as $i => $message) {
            $one = SessionCodec::encode(StoredMessage::unwrap($message));

            if ($one !== null) {
                $at = $from + $i;
                if ($history !== null) {
                    $one['historyIndex'] = $at;
                }
                $out[] = $refs ? self::imagesAsRefs($one, $history->keys[$at] ?? (string) $at) : $one;
            }
        }

        return $out;
    }

    /**
     * Upstream's Model object, as `rpc-commands.md` lists it: the costs in dollars per million
     * tokens. `headers` stays out — a `models.json` entry may carry a key in one.
     *
     * @return array<string, mixed>
     */
    private static function model(\Pig\Ai\Model $model): array
    {
        return [
            'id' => $model->id,
            'name' => $model->name,
            'api' => $model->api->value,
            'provider' => $model->provider,
            'baseUrl' => $model->baseUrl,
            'reasoning' => $model->reasoning,
            'input' => $model->input,
            'contextWindow' => $model->contextWindow,
            'maxTokens' => $model->maxTokens,
            'cost' => [
                'input' => $model->pricing->input,
                'output' => $model->pricing->output,
                'cacheRead' => $model->pricing->cacheRead,
                'cacheWrite' => $model->pricing->cacheWrite,
            ],
        ];
    }

    /**
     * A string a command must carry.
     *
     * @param array<string, mixed> $command
     * @throws \RuntimeException when it is missing, which is a host's mistake and worth saying
     */
    private static function text(array $command, string $field): string
    {
        $value = $command[$field] ?? null;

        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new \RuntimeException("'{$field}' is required and must be a string.");
        }

        return (string) $value;
    }
}

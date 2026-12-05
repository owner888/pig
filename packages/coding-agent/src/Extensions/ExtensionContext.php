<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use Pig\Ai\Model;
use Pig\Agent\ThinkingLevel;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\CodingAgent\ModelRegistry;
use Pig\CodingAgent\Session\CompactionResult;
use Pig\CodingAgent\Session\ContextUsage;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\ReadonlySessionManager;
use Pig\CodingAgent\ToolExecutionRenderer;

/**
 * The session, as a handler is allowed to see it.
 *
 * Second argument to every handler. It is deliberately not the `AgentSession`: a hook
 * that could call `prompt()` from inside a `tool_call` would be re-entering the loop
 * that is waiting for it. What is here is what can be read at any moment, plus `abort()`,
 * which is safe because stopping is the one thing that is always allowed.
 *
 * `ui` is upstream's, and it is the interesting one: a handler can ask the person a
 * question and wait for the answer, which is what makes a `tool_call` guard more than a
 * yes-or-no rule. `hasUI` says whether asking will reach anybody — with no terminal the
 * answers are `NoUi`'s, and a hook that wants to behave differently rather than take them
 * can check first.
 */
readonly class ExtensionContext
{
    public readonly ExtensionUi $ui;
    public readonly ?ReadonlySessionManager $sessionManager;

    /**
     * Upstream's `ctx.modelRegistry`: the catalogue and the run's credentials — `find()`,
     * `findOfType()`, `classify()`, `streamSimple()`, `refresh()`, `getProviderAuth()` and the rest of
     * upstream's facade, with request-time authentication from the session's `Auth`.
     */
    public readonly ModelRegistry $modelRegistry;

    /**
     * @param Closure(): bool|null $isIdle            whether the agent is between runs
     * @param Closure(): void|null $abort             stop whatever is running
     * @param Closure(): bool|null $hasPendingMessages whether someone typed while it worked
     * @param ExtensionUi|null          $ui                `NoUi` when there is no terminal
     * @param AbortSignal|null     $signal            the turn in progress's, null between
     *        turns — what a handler's own waiting should park on, so escape cuts it short
     *        rather than the person waiting it out. `$pig->exec()` uses it without being told
     * @param Closure(bool): ?ToolExecutionRenderer|null $toolExecutionRenderer creates a display scope
     */
    public function __construct(
        public string $cwd,
        ?SessionManager $store = null,
        public ?Model $model = null,
        private ?Closure $isIdle = null,
        private ?Closure $abort = null,
        private ?Closure $hasPendingMessages = null,
        ?ExtensionUi $ui = null,
        public bool $hasUi = false,
        public ?AbortSignal $signal = null,
        protected ?AgentSession $session = null,
        private ?Closure $toolExecutionRenderer = null,
    ) {
        $this->ui = $ui ?? new NoUi();
        $this->sessionManager = $store === null ? null : new ReadonlySessionManager($store);
        $this->modelRegistry = new ModelRegistry($session?->auth);
    }

    /** A new display-only scope; optionally retain completed root calls for history replay. */
    public function toolExecutionRenderer(bool $persist = false): ?ToolExecutionRenderer
    {
        return $this->toolExecutionRenderer?->__invoke($persist);
    }

    public function isIdle(): bool
    {
        return $this->isIdle === null || ($this->isIdle)();
    }

    public function abort(): void
    {
        if ($this->abort !== null) {
            ($this->abort)();
        }
    }

    public function hasPendingMessages(): bool
    {
        return $this->hasPendingMessages !== null && ($this->hasPendingMessages)();
    }

    // ---- upstream's ExtensionContext, the parts that need the session -------------------
    //
    // Each answers the empty thing — null, `print`, true — when there is no session, which is a
    // hook file being read at startup or a test that built a context by hand. Not a fallback over
    // a failure: there is genuinely nothing to report yet.

    /** `tui`, `print`, `json`, `rpc` or `mcp`. Upstream's `ctx.mode`; `mcp` is pig's, for `--mode mcp`. */
    public function mode(): string
    {
        return $this->session?->mode() ?? 'print';
    }

    public function thinkingLevel(): ?ThinkingLevel
    {
        return $this->session?->thinkingLevel();
    }

    /**
     * Upstream's `scopedModels`: what `--models` narrowed this session to, each with the thinking
     * level its pattern named, or empty when nothing is scoped and every available model is usable.
     *
     * @return list<\Pig\CodingAgent\ModelChoice>
     */
    public function scopedModels(): array
    {
        return $this->session?->modelScope() ?? [];
    }

    /** Whether `<cwd>/.pig/` was allowed to load. */
    public function isProjectTrusted(): bool
    {
        return $this->session?->isProjectTrusted() ?? true;
    }

    /** How full the context window is; null with no model or no window. */
    public function getContextUsage(): ?ContextUsage
    {
        return $this->session?->contextUsage();
    }

    /** The system prompt the next request carries. */
    public function getSystemPrompt(): string
    {
        return $this->session?->systemPrompt() ?? '';
    }

    /**
     * Summarise the conversation, in the background. Upstream's `ctx.compact()`.
     *
     * Fire-and-forget, as upstream. Completion receives the actual CompactionResult; cancellation
     * and failures go to onError, not to onComplete with a null summary.
     *
     * @param array{customInstructions?:string,onComplete?:callable(CompactionResult):void,onError?:callable(\Throwable):void} $options
     */
    public function compact(array $options = []): void
    {
        $session = $this->session ?? throw new \LogicException('compact() needs a session.');
        $instructions = $options['customInstructions'] ?? null;
        $onComplete = $options['onComplete'] ?? null;
        $onError = $options['onError'] ?? null;
        if (($instructions !== null && !is_string($instructions)) || ($onComplete !== null && !is_callable($onComplete))
            || ($onError !== null && !is_callable($onError))) {
            throw new \InvalidArgumentException('Invalid compact options.');
        }
        Async::spawn(static function () use ($session, $instructions, $onComplete, $onError): void {
            try {
                $result = $session->compactForExtension($instructions);
                if ($onComplete !== null) {
                    $onComplete($result);
                }
            } catch (\Throwable $error) {
                if ($onError !== null) {
                    $onError($error);
                }
            }
        });
    }

    /** Ask pig to quit — now if idle, once the prompt settles otherwise. */
    public function shutdown(): void
    {
        $this->session?->requestShutdown();
    }

}

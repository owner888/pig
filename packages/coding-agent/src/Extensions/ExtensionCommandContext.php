<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use Pig\CodingAgent\Session\AgentSession;

/** Upstream's command-only context for a user-initiated extension slash command. */
readonly class ExtensionCommandContext extends ExtensionContext
{
    /** @internal the runner invalidates captured command contexts on session replacement */
    public function __construct(
        private Closure $isCurrent,
        array $contextArguments,
        private array $actions,
        private Closure $replacementContext,
    ) {
        parent::__construct(...$contextArguments);
    }

    protected function currentSession(): AgentSession
    {
        if (!(($this->isCurrent)())) {
            throw new \LogicException('This extension command context is stale after session replacement or reload.');
        }

        return $this->session ?? throw new \LogicException('A command context needs a session.');
    }

    /** @return array<string, mixed> Base system prompt construction options, not the current run's overrides. */
    public function getSystemPromptOptions(): array
    {
        $session = $this->currentSession();

        return $session->loadout()?->systemPromptOptions() ?? [
            'cwd' => $session->cwd(),
            'selectedTools' => $session->activeTools(),
            'contextFiles' => $session->contextFiles(),
            'skills' => $session->skills(),
        ];
    }

    /** Wait until the current run settles. Not available from event or tool contexts. */
    public function waitForIdle(): void
    {
        $this->currentSession()->waitForIdle();
        $this->currentSession();
    }

    /** @param array{parentSession?: string, setup?: Closure, withSession?: Closure} $options */
    public function newSession(array $options = []): array
    {
        $setup = $this->callback($options, 'setup');
        $withSession = $this->callback($options, 'withSession');
        $switch = ($this->action('newSession'))($options['parentSession'] ?? null, $setup);

        return $this->afterSwitch($switch, $withSession);
    }

    /** @param array{position?: 'before'|'at', withSession?: Closure} $options */
    public function fork(string $entryId, array $options = []): array
    {
        $position = $options['position'] ?? 'before';
        if (!in_array($position, ['before', 'at'], true)) {
            throw new \InvalidArgumentException('Fork position must be before or at.');
        }
        $withSession = $this->callback($options, 'withSession');
        $switch = ($this->action('fork'))($entryId, $position);

        return $this->afterSwitch($switch, $withSession);
    }

    /** @param array{withSession?: Closure} $options */
    public function switchSession(string $sessionPath, array $options = []): array
    {
        $withSession = $this->callback($options, 'withSession');
        $switch = ($this->action('switchSession'))($sessionPath);

        return $this->afterSwitch($switch, $withSession);
    }

    public function reload(): void
    {
        ($this->action('reload'))();
    }

    /** @param array{summarize?: bool, customInstructions?: string, replaceInstructions?: bool, label?: string} $options */
    public function navigateTree(string $targetId, array $options = []): array
    {
        $jump = ($this->action('navigateTree'))($targetId, $options);

        return ['cancelled' => $jump->cancelled || $jump->aborted];
    }

    private function action(string $name): Closure
    {
        $this->currentSession();

        return $this->actions[$name] ?? throw new \LogicException("{$name}() is not available in this mode.");
    }

    private function callback(array $options, string $name): ?Closure
    {
        $callback = $options[$name] ?? null;
        if ($callback !== null && !$callback instanceof Closure) {
            throw new \InvalidArgumentException("{$name} must be a closure.");
        }

        return $callback;
    }

    private function afterSwitch(\Pig\CodingAgent\Session\SessionSwitch $switch, ?Closure $withSession): array
    {
        if ($switch->switched && $withSession !== null) {
            $withSession(($this->replacementContext)($switch));
        }

        return ['cancelled' => !$switch->switched];
    }
}

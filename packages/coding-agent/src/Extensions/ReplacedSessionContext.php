<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use Pig\CodingAgent\Session\CustomMessage;

/** A fresh command context bound to the session created by a successful user command. */
final readonly class ReplacedSessionContext extends ExtensionCommandContext
{
    private ExtensionApi $api;

    /** @internal A replacement has its own sender, independent of the old extension's registration. */
    public function __construct(
        Closure $isCurrent,
        array $contextArguments,
        array $actions,
        Closure $replacementContext,
    ) {
        parent::__construct($isCurrent, $contextArguments, $actions, $replacementContext);
        $session = $this->currentSession();
        $this->api = new ExtensionApi($session->cwd());
        $this->api->withContext(fn () => $this, static fn () => $session);
        $this->api->writesTo(static fn (CustomMessage $message, ?bool $triggerTurn, ?string $deliverAs) => $session->sendHookMessage($message, $triggerTurn, $deliverAs), null);
    }

    public function sendMessage(string $customType, string|array $content, bool $display = true, mixed $details = null, ?bool $triggerTurn = null, ?string $deliverAs = null): void
    {
        $this->currentSession();
        $this->api->sendMessage($customType, $content, $display, $details, $triggerTurn, $deliverAs);
    }

    /**
     * @param string|list<\Pig\Ai\TextContent|\Pig\Ai\ImageContent> $content
     * @param array{deliverAs?: 'steer'|'followUp', expandPromptTemplates?: bool} $options
     */
    public function sendUserMessage(string|array $content, array $options = []): void
    {
        $this->currentSession();
        $this->api->sendUserMessage($content, $options);
    }
}

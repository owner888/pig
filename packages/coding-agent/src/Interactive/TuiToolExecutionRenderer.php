<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Closure;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;
use Pig\CodingAgent\ToolExecutionRenderer;

/** Native TUI card lifecycle. All drawing remains in ToolExecutionComponent. */
final readonly class TuiToolExecutionRenderer implements ToolExecutionRenderer
{
    /**
     * @param Closure(string): ?ToolExecutionComponent $find
     * @param Closure(string, string, array): ToolExecutionComponent $create
     * @param Closure(string): void $forget
     */
    public function __construct(private Closure $find, private Closure $create, private Closure $forget)
    {
    }

    #[\Override]
    public function start(ToolExecutionStartEvent $event): void
    {
        // Nested calls are rendered by the parent's existing tool renderer.
        if ($event->parentToolCallId === null && ($this->find)($event->toolCallId) === null) {
            ($this->create)($event->toolCallId, $event->toolName, $event->arguments);
        }
    }

    #[\Override]
    public function update(ToolExecutionUpdateEvent $event): void
    {
        ($this->find)($event->toolCallId)?->updateResult($event->partialResult, false, true);
    }

    #[\Override]
    public function finish(ToolExecutionEndEvent $event): void
    {
        $card = ($this->find)($event->toolCallId);
        if ($card === null) {
            return;
        }
        $card->updateResult($event->result, $event->isError, durationMs: $event->durationMs);
        ($this->forget)($event->toolCallId);
    }
}

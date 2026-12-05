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
     * @param Closure(): void $refresh
     */
    public function __construct(private Closure $find, private Closure $create, private Closure $forget, private Closure $refresh)
    {
    }

    /**
     * A standalone operation owns its pending cards, not the native model turn.
     * @param Closure(string, string, array): ToolExecutionComponent $create
     * @param Closure(): void $refresh
     */
    public static function standalone(Closure $create, Closure $refresh): self
    {
        $cards = [];
        return new self(
            function (string $id) use (&$cards): ?ToolExecutionComponent {
                return $cards[$id] ?? null;
            },
            function (string $id, string $name, array $args) use (&$cards, $create): ToolExecutionComponent {
                return $cards[$id] = $create($id, $name, $args);
            },
            function (string $id) use (&$cards): void {
                unset($cards[$id]);
            },
            $refresh,
        );
    }

    #[\Override]
    public function start(ToolExecutionStartEvent $event): void
    {
        // Nested calls are rendered by the parent's existing tool renderer.
        if ($event->parentToolCallId !== null) {
            return;
        }
        $card = ($this->find)($event->toolCallId);
        if ($card === null) {
            $card = ($this->create)($event->toolCallId, $event->toolName, $event->arguments);
        }
        $card->markExecutionStarted();
        ($this->refresh)();
    }

    #[\Override]
    public function update(ToolExecutionUpdateEvent $event): void
    {
        $card = ($this->find)($event->toolCallId);
        if ($card !== null) {
            $card->updateResult($event->partialResult, false, true);
            ($this->refresh)();
        }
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
        ($this->refresh)();
    }
}

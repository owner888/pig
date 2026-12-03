<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;
use Pig\CodingAgent\ToolExecutionRenderer;

/** An extension's display-only calls have their own IDs and cannot outlive their session. */
final readonly class ExtensionToolExecutionRenderer implements ToolExecutionRenderer
{
    private string $prefix;

    /** @param Closure(): bool $active */
    public function __construct(private ToolExecutionRenderer $renderer, private Closure $active)
    {
        $this->prefix = 'extension-display-' . bin2hex(random_bytes(8)) . ':';
    }

    #[\Override]
    public function start(ToolExecutionStartEvent $event): void
    {
        if (($this->active)()) {
            $this->renderer->start(new ToolExecutionStartEvent($this->prefix . $event->toolCallId, $event->toolName, $event->arguments, $this->parent($event->parentToolCallId)));
        }
    }

    #[\Override]
    public function update(ToolExecutionUpdateEvent $event): void
    {
        if (($this->active)()) {
            $this->renderer->update(new ToolExecutionUpdateEvent($this->prefix . $event->toolCallId, $event->toolName, $event->arguments, $event->partialResult, $this->parent($event->parentToolCallId)));
        }
    }

    #[\Override]
    public function finish(ToolExecutionEndEvent $event): void
    {
        if (($this->active)()) {
            $this->renderer->finish(new ToolExecutionEndEvent($this->prefix . $event->toolCallId, $event->toolName, $event->result, $event->isError, $event->durationMs, $this->parent($event->parentToolCallId)));
        }
    }

    private function parent(?string $id): ?string
    {
        return $id === null ? null : $this->prefix . $id;
    }
}

<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;
use Pig\CodingAgent\Session\ToolExecutionRecord;
use Pig\CodingAgent\ToolExecutionRenderer;

/** An extension's display-only calls have their own IDs and cannot outlive their session. */
final class ExtensionToolExecutionRenderer implements ToolExecutionRenderer
{
    private readonly string $prefix;

    /** @var array<string, ToolExecutionStartEvent> */
    private array $starts = [];

    /**
     * @param Closure(): bool $active
     * @param Closure(\Pig\CodingAgent\Session\CustomMessage): void|null $record
     */
    public function __construct(private readonly ToolExecutionRenderer $renderer, private readonly Closure $active, private readonly ?Closure $record = null)
    {
        $this->prefix = 'extension-display-' . bin2hex(random_bytes(8)) . ':';
    }

    #[\Override]
    public function start(ToolExecutionStartEvent $event): void
    {
        if (($this->active)()) {
            $start = new ToolExecutionStartEvent($this->prefix . $event->toolCallId, $event->toolName, $event->arguments, $this->parent($event->parentToolCallId));
            if ($this->record !== null && $event->parentToolCallId === null) {
                $this->starts[$event->toolCallId] = $start;
            }
            $this->renderer->start($start);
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
            $end = new ToolExecutionEndEvent($this->prefix . $event->toolCallId, $event->toolName, $event->result, $event->isError, $event->durationMs, $this->parent($event->parentToolCallId));
            $this->renderer->finish($end);
            $start = $this->starts[$event->toolCallId] ?? null;
            unset($this->starts[$event->toolCallId]);
            if ($this->record !== null && $start !== null) {
                ($this->record)(ToolExecutionRecord::message($start, $end));
            }
        }
    }

    private function parent(?string $id): ?string
    {
        return $id === null ? null : $this->prefix . $id;
    }
}

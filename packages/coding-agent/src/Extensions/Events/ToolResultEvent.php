<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions\Events;

use Pig\CodingAgent\Extensions\ExtensionEvent;

/**
 * A tool has run, and this is what it produced, before the model is shown it.
 *
 * A handler may replace a returned result's content, details, structured content and usage.
 * Fired for both returned and thrown failures, with `isError` set, retaining the result fields.
 *
 * Upstream splits this into one interface per tool so that TypeScript can narrow
 * `details` — `isBashToolResult(e)` and its six siblings. Nothing to narrow here:
 * `details` is `mixed` and a handler checks it with `instanceof` when it cares.
 */
final readonly class ToolResultEvent implements ExtensionEvent
{
    /**
     * @param array<string, mixed>      $input
     * @param list<\Pig\Ai\UserContent> $content what the model would be shown
     */
    public function __construct(
        public string $toolName,
        public string $toolCallId,
        public array $input,
        public array $content,
        public mixed $details = null,
        public bool $isError = false,
        /** Set when another tool (a codemode script) issued this call — see `ToolCallEvent`. */
        public readonly ?string $parentToolCallId = null,
        public mixed $structuredContent = null,
        public ?\Pig\Ai\Usage $usage = null,
    ) {
    }

    public function type(): string
    {
        return 'tool_result';
    }
}

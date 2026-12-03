<?php

declare(strict_types=1);

namespace Pig\Agent;

use Pig\Ai\ToolCall;

/** Upstream's final outcome of a tool call after hooks ran. */
final readonly class AgentToolCallOutcome
{
    public function __construct(
        public ToolCall $toolCall,
        public AgentToolResult $result,
        public bool $isError,
        public ?int $durationMs = null,
    ) {
    }
}

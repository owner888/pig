<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use Pig\Agent\AgentTool;
use Pig\Agent\AgentToolCallOutcome;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\Ai\ToolCall;
use Pig\Async\AbortSignal;

/** Upstream's tool-only context, bound to the call that is executing. */
final readonly class ExtensionToolContext extends ExtensionContext
{
    /** @var list<AgentTool> the callable tools when execution starts */
    public array $tools;

    /** @internal constructed by the runner, using the same base context arguments as events */
    public function __construct(
        private string $callerId,
        private ?AbortSignal $toolSignal,
        array $contextArguments,
    ) {
        parent::__construct(...$contextArguments);
        $this->tools = $this->session?->callableTools() ?? [];
    }

    /** Run a nested tool through the session pipeline; tool failures are returned, not thrown. */
    public function executeTool(string $name, array $arguments = [], ?AbortSignal $signal = null, ?Closure $onUpdate = null): AgentToolCallOutcome
    {
        if ($this->session === null) {
            return new AgentToolCallOutcome(
                new ToolCall("{$this->callerId}/?", $name, $arguments),
                new AgentToolResult([new TextContent('Nested tool calls need a session.')]),
                true,
            );
        }

        return $this->session->executeNestedTool($this->callerId, $name, $arguments, $signal ?? $this->toolSignal, $onUpdate);
    }
}

<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use Pig\Agent\AgentTool;
use Pig\Agent\AgentToolResult;
use Pig\Agent\ReplayableTool;
use Pig\Agent\ToolReplay;
use Pig\Ai\Tool;
use Pig\Async\AbortSignal;

/**
 * A custom tool, as the agent sees it.
 *
 * Upstream's `wrapper.ts`: the one thing it adds is the session context, which the agent
 * loop knows nothing about and cannot pass. Built fresh per call from a closure rather
 * than captured once, because the model changes mid-session and a tool asking which one
 * is answering should not be told about the one that was replaced.
 *
 * Nothing else is added. The definition (with its `constrainedSampling`), the label and the
 * progress callback pass through unchanged, so a custom tool and a built-in one are the same
 * thing to the loop — and to the hooks, which wrap this in turn.
 */
final readonly class WrappedCustomTool implements AgentTool, ReplayableTool
{
    /** @param Closure(string, ?AbortSignal): ExtensionContext $context */
    public function __construct(
        private ToolDefinition $tool,
        private Closure $context,
    ) {
    }

    /**
     * @param list<RegisteredTool>  $loaded
     * @param Closure(string, ?AbortSignal): ExtensionContext $context
     * @return list<AgentTool>
     */
    public static function wrap(array $loaded, Closure $context): array
    {
        return array_map(
            static fn (RegisteredTool $one): AgentTool => new self($one->tool, $context),
            $loaded,
        );
    }

    /** The declaration underneath, for a caller that needs the real thing. */
    public function inner(): ToolDefinition
    {
        return $this->tool;
    }

    /**
     * Upstream's `wrapToolDefinition()`: `constrainedSampling: definition.constrainedSampling`
     * travels with the name, description and schema. Dropping it — what this did — sent every
     * extension tool non-strict whatever it asked for, so a tool declared like the built-in four
     * never got strict sampling on any provider.
     */
    public function definition(): Tool
    {
        return new Tool(
            $this->tool->name,
            $this->tool->description,
            $this->tool->parameters,
            $this->tool->constrainedSampling,
            $this->tool->outputSchema,
        );
    }

    /** What the declaration says — `ToolDefinition::$replay`. */
    public function replay(): ToolReplay
    {
        return $this->tool->replay;
    }

    public function label(): string
    {
        return $this->tool->label;
    }

    public function execute(
        string $toolCallId,
        array $arguments,
        ?AbortSignal $signal = null,
        ?Closure $onUpdate = null,
    ): AgentToolResult {
        // Argument order is upstream's, not `AgentTool`'s: onUpdate and the context come
        // before the signal there, and a custom tool is written against the documented
        // shape rather than against pig's interface.
        return ($this->tool->execute)($toolCallId, $arguments, $onUpdate, ($this->context)($toolCallId, $signal), $signal);
    }
}

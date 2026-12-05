<?php

declare(strict_types=1);

namespace Pig\Agent;

use Closure;
use Pig\Async\AbortSignal;
use Pig\Async\Deferred;
use Throwable;

/** Upstream's executePreparedToolCall progress lifetime, shared by the execution paths. */
final class ToolExecution
{
    /** @param array<string,mixed> $arguments @param Closure(AgentToolResult):void|null $onUpdate */
    public static function run(AgentTool $tool, string $id, array $arguments, ?AbortSignal $signal, ?Closure $onUpdate): AgentToolResult
    {
        $accepting = true;
        $pending = 0;
        $drained = null;
        $update = $onUpdate === null ? null : static function (AgentToolResult $partial) use (&$accepting, &$pending, &$drained, $onUpdate): void {
            if (!$accepting) {
                return;
            }
            $pending++;
            try {
                $onUpdate($partial);
            } finally {
                if (--$pending === 0 && $drained !== null) {
                    $drained->complete(null);
                }
            }
        };
        $failure = null;
        try {
            $result = $tool->execute($id, $arguments, $signal, $update);
        } catch (Throwable $error) {
            $failure = $error;
        } finally {
            // Close even when PHP destroys a fiber. Never await from this finally block.
            $accepting = false;
        }
        // Upstream waits for the update events it has already accepted before finalization.
        // Usually PHP callbacks are synchronous; only a callback in another fiber can be in flight.
        if ($pending > 0) {
            $drained = new Deferred();
            $drained->future->await();
        }
        if ($failure !== null) {
            throw $failure;
        }
        return $result;
    }
}

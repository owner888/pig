<?php

declare(strict_types=1);

use Pig\CodingAgent\Extensions\Events\ToolCallEvent;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\Results\ToolCallEventResult;
use Pig\CodingAgent\Tools\ToolSet;

/**
 * `builtin:read-only` — the `tool_call` hook that keeps a run with no writing tool from writing.
 *
 * The system prompt is upstream's, and upstream has no read-only rule: a run without `bash`,
 * `edit` or `write` is left to infer the mode from what is missing. That holds for pig's own
 * tools, which are simply not declared — but an extension's or an MCP server's tool that writes
 * can be declared in the same run (`--tools read,mcp__db__drop`), and nothing about it is missing.
 *
 * So the one case a hook can decide is decided here, and only in that run: when no active tool is
 * `bash`, `powershell`, `edit` or `write`, a call to a tool that is not read-only is refused.
 * Read-only is `ToolSet::READ_ONLY`'s four names, or an extension tool's `readOnlyHint: true`; a
 * tool that says it is not (`readOnlyHint: false`, including a replaced `read`) is believed.
 *
 * `codemode` is let through by name: its script runs in a sandbox that cannot touch a file or run
 * a command (`CodemodeSandbox`), and each tool the script calls comes back through this hook as a
 * call of its own, so a read-only run keeps the MCP servers codemode reaches and still writes
 * nothing.
 *
 * The other case a prompt rule used to cover — `read` with `bash`, where the shell may write and
 * no hook can tell a read-only command from a write — is left as upstream leaves it: a run that
 * wants no writes does not declare `bash`.
 */
return static function (ExtensionApi $pig): void {
    $pig->on('tool_call', static function (ToolCallEvent $event) use ($pig): ?ToolCallEventResult {
        // The ordinary run, said first so it costs one array intersect and nothing else.
        if (array_intersect(['bash', 'powershell', 'edit', 'write'], $pig->getActiveTools()) !== []) {
            return null;
        }

        $annotations = null;

        foreach ($pig->getAllTools() as $tool) {
            if ($tool['name'] === $event->toolName) {
                $annotations = $tool['annotations'] ?? [];

                break;
            }
        }

        if ($event->toolName === 'codemode') {
            return null;
        }

        $hint = $annotations['readOnlyHint'] ?? null;

        if ($hint === true || ($hint === null && in_array($event->toolName, ToolSet::READ_ONLY, true))) {
            return null;
        }

        return new ToolCallEventResult(
            true,
            "This run has no tool that can change files or run commands, and \"{$event->toolName}\" is not read-only. "
                . 'Use read, grep, find or ls; to allow it, start pig with edit, write or bash.',
        );
    });
};

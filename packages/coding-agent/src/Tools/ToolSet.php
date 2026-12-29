<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Tools;

use Pig\Agent\AgentError;
use Pig\Agent\AgentTool;
use Pig\CodingAgent\Memory\SessionSearchTool;

/**
 * Which tools the agent has, by name.
 *
 * Not every run wants all of them. Reviewing a pull request needs to read and search and
 * nothing else, and a model that cannot write is a stronger guarantee than a model that
 * has been asked not to.
 */
final class ToolSet
{
    /**
     * The operations every built-in tool is made with, when not this machine's: a Docker account's
     * container or an SSH account's machine (`RemoteOperations`, docs/dev/design/storage.md phase
     * 4), set once by `bin/pig` for the whole run. Null for this machine, as upstream's tools
     * default to.
     */
    private static ?RemoteOperations $operations = null;

    public static function useOperations(?RemoteOperations $operations): void
    {
        self::$operations = $operations;
    }

    public static function operations(): ?RemoteOperations
    {
        return self::$operations;
    }

    /**
     * Run `$command` in `$cwd` where the tools run (`operations()`), or here: what pig runs in a
     * project besides the tools — `git` for `/diff`, the doctor, a PR description. Run here for an
     * account whose files are elsewhere, it would read the wrong ones; for a Docker account's
     * directory, a `.git/config` of the account's (`core.fsmonitor`) would run on the host.
     *
     * @param list<string> $command
     * @return array{0: int, 1: string, 2: string}
     */
    public static function run(array $command, string $cwd, float $timeout = 30.0): array
    {
        if (self::$operations !== null) {
            return self::$operations->run($command, cwd: $cwd);
        }

        [$exit, $out, $errors] = \Pig\Tui\Process::run($command, $timeout, $cwd);

        return [$exit, $out, $errors];
    }

    /**
     * Everything there is, in the order a prompt lists them — upstream's `allToolNames`, `powershell`
     * among them though no default names it and it runs only on native Windows.
     */
    public const array ALL = ['read', 'bash', 'powershell', 'edit', 'write', 'grep', 'find', 'ls'];

    /**
     * Use the same names for selection, the Web checkboxes and their complement.
     * A custom Web session starts with `--tools *`, so omitting a tool here enables it.
     *
     * @return list<string>
     */
    public static function builtinNames(bool $persistent = true): array
    {
        return $persistent && SessionSearchTool::available() ? [...self::ALL, 'session_search'] : self::ALL;
    }

    /** The default: enough to do work. */
    public const array CODING = ['read', 'bash', 'edit', 'write'];

    /** Enough to answer questions about a codebase and change none of it. */
    public const array READ_ONLY = ['read', 'grep', 'find', 'ls'];

    /** One line each, for the system prompt — upstream's `promptSnippet`s, verbatim. */
    private const array DESCRIPTIONS = [
        'read' => 'Read file contents',
        'bash' => 'Execute bash commands (ls, grep, find, etc.)',
        'powershell' => 'Execute PowerShell commands',
        'edit' => 'Make precise file edits with exact text replacement, including multiple disjoint edits in one call',
        'write' => 'Create or overwrite files',
        'grep' => 'Search file contents for patterns (respects .gitignore)',
        'find' => 'Find files by glob pattern (respects .gitignore)',
        'ls' => 'List directory contents',
        'session_search' => 'Search visible messages in earlier sessions in this folder',
    ];

    /**
     * Build the named tools, bound to $cwd.
     *
     * $options is upstream's `createAllToolDefinitions()` options, by tool: `read` takes
     * `autoResizeImages` and `resizeOptions` (a closure asked per read, since the model can change),
     * `bash` takes `commandPrefix`, and both shells take `sessionEnvironment` — the closure that
     * answers the session their `PIG_*` variables describe, asked as each command starts.
     * `session_search` is conditional on local SQLite memory and checks its session at call time.
     *
     * @param list<string> $names
     * @param array{read?: array{autoResizeImages?: bool, resizeOptions?: \Closure(): ?array<string, int>}, bash?: array{commandPrefix?: ?string, sessionEnvironment?: \Closure(): ?SessionEnvironment}, powershell?: array{sessionEnvironment?: \Closure(): ?SessionEnvironment}} $options
     * @return list<AgentTool>
     */
    public static function create(string $cwd, array $names = self::CODING, array $options = []): array
    {
        return array_map(static fn (string $name): AgentTool => self::one($cwd, $name, $options), array_values($names));
    }

    /** @param array{read?: array{autoResizeImages?: bool, resizeOptions?: \Closure(): ?array<string, int>}, bash?: array{commandPrefix?: ?string, sessionEnvironment?: \Closure(): ?SessionEnvironment}, powershell?: array{sessionEnvironment?: \Closure(): ?SessionEnvironment}} $options */
    public static function one(string $cwd, string $name, array $options = []): AgentTool
    {
        $operations = self::$operations;

        return match ($name) {
            'read' => new ReadTool($cwd, $options['read']['autoResizeImages'] ?? true, $options['read']['resizeOptions'] ?? null, operations: $operations),
            'bash' => new BashTool(
                $cwd,
                $options['bash']['commandPrefix'] ?? null,
                sessionEnvironment: $options['bash']['sessionEnvironment'] ?? null,
                operations: $operations,
            ),
            // PowerShell is Windows's, and a container is Linux: there is none there.
            'powershell' => $operations === null
                ? new PowerShellTool($cwd, sessionEnvironment: $options['powershell']['sessionEnvironment'] ?? null)
                : throw new AgentError('There is no PowerShell in the container this account works in.'),
            'edit' => new EditTool($cwd, $operations),
            'write' => new WriteTool($cwd, $operations),
            'grep' => new GrepTool($cwd, $operations),
            'find' => new FindTool($cwd, $operations),
            'ls' => new LsTool($cwd, $operations),
            'session_search' => new SessionSearchTool($cwd, $options['session_search']['current'] ?? null),
            default => throw new AgentError("Unknown tool '{$name}'. Available: " . implode(', ', self::ALL)),
        };
    }

    /** The built-in's own contribution, upstream's `promptGuidelines`. @return list<string> */
    public static function promptGuidelines(string $name): array
    {
        return match ($name) {
            'bash', 'powershell' => [BashTool::SESSION_ENVIRONMENT_GUIDELINE],
            'read' => ['Use read to examine files instead of cat or sed.'],
            'edit' => [
                'Use edit for targeted changes. Batch changes to one file in a single call.',
                'Each edits[].oldText must exactly and uniquely match the original file. Keep matches short '
                    . 'and non-overlapping; merge nearby changes without including large unchanged regions.',
            ],
            'write' => ['Use write only for new files or complete rewrites.'],
            default => [],
        };
    }

    /** The line the prompt gives this tool, or '' for one that has none to give. */
    public static function describe(string $name): string
    {
        return self::DESCRIPTIONS[$name] ?? '';
    }
}

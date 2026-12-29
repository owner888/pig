<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

use Closure;
use Pig\Agent\AgentError;
use Pig\Agent\AgentTool;
use Pig\Agent\AgentToolResult;
use Pig\Agent\PreparesArguments;
use Pig\Agent\ReplayableTool;
use Pig\Agent\ToolExecution;
use Pig\Agent\ToolReplay;
use Pig\Ai\Tool;
use Pig\Async\AbortSignal;
use Pig\CodingAgent\Tools\Paths;

/**
 * Tool permission wrapper for background memory subagents (`AutoDream`).
 *
 * Mirrors Claude Code's `createAutoMemCanUseTool`:
 * - `read`, `grep`, `find`, `ls`: unrestricted (read-only)
 * - `edit`, `write`: restricted to paths inside the global or project memory directories
 * - `bash`: restricted to read-only inspection commands (ls, find, grep, rg, cat, stat, wc, head,
 *   tail, sort, uniq, pwd, date) with no redirection, subshells, or write-capable flags
 * - everything else: denied
 */
final readonly class MemoryToolGuard implements AgentTool, ReplayableTool, PreparesArguments
{
    /** @var list<string> */
    private const array READ_ONLY_TOOLS = ['read', 'grep', 'find', 'ls'];

    /** @var list<string> */
    private const array READ_ONLY_COMMANDS = [
        'ls',
        'find',
        'grep',
        'egrep',
        'fgrep',
        'rg',
        'cat',
        'head',
        'tail',
        'stat',
        'wc',
        'sort',
        'uniq',
        'pwd',
        'date',
    ];

    public function __construct(
        private AgentTool $tool,
        private string $cwd,
        private ?string $home = null,
        private array $excluded = [],
    ) {
    }

    /**
     * @param list<AgentTool> $tools
     * @return list<AgentTool>
     */
    public static function wrap(array $tools, string $cwd, ?string $home = null, array $excluded = []): array
    {
        return array_map(
            static fn (AgentTool $tool): AgentTool => new self($tool, $cwd, $home, $excluded),
            $tools,
        );
    }

    #[\Override]
    public function definition(): Tool
    {
        return $this->tool->definition();
    }

    #[\Override]
    public function replay(): ToolReplay
    {
        return ToolReplay::of($this->tool);
    }

    #[\Override]
    public function prepareArguments(array $arguments): array
    {
        return $this->tool instanceof PreparesArguments ? $this->tool->prepareArguments($arguments) : $arguments;
    }

    #[\Override]
    public function label(): string
    {
        return $this->tool->label();
    }

    #[\Override]
    public function execute(
        string $toolCallId,
        array $arguments,
        ?AbortSignal $signal = null,
        ?Closure $onUpdate = null,
    ): AgentToolResult {
        $signal?->throwIfAborted();
        $name = $this->tool->definition()->name;

        if ($this->tool instanceof SessionSearchTool || in_array($name, self::READ_ONLY_TOOLS, true)) {
            return ToolExecution::run($this->tool, $toolCallId, $arguments, $signal, $onUpdate);
        }

        if ($name === 'bash') {
            $command = isset($arguments['command']) && is_string($arguments['command']) ? $arguments['command'] : '';

            if (!self::isReadOnlyBashCommand($command)) {
                throw new AgentError(
                    'Only read-only shell commands are permitted in this context (ls, find, grep, cat, stat, wc, head, tail, and similar)',
                );
            }

            return ToolExecution::run($this->tool, $toolCallId, $arguments, $signal, $onUpdate);
        }

        if ($name === 'edit' || $name === 'write') {
            $path = isset($arguments['path']) && is_string($arguments['path']) ? $arguments['path'] : '';

            if ($path !== '') {
                $absolute = Paths::resolve($path, $this->cwd);

                if (MemoryPaths::isWithinMemoryDir($absolute, $this->cwd, $this->home)) {
                    if (in_array(basename($absolute), [MemoryIndex::DELETIONS, '.writer-lock'], true)) {
                        throw new AgentError('Memory coordination files are not editable.');
                    }
                    if ($this->excluded !== []) {
                        $this->checkDeletion($absolute, $arguments);
                    }
                    return ToolExecution::run($this->tool, $toolCallId, $arguments, $signal, $onUpdate);
                }
            }

            $globalDir = MemoryPaths::globalDir($this->home);
            $projectDir = MemoryPaths::projectDir($this->cwd, $this->home);
            $scope = $projectDir !== null ? "{$globalDir} or {$projectDir}" : $globalDir;

            throw new AgentError("Tool {$name} is only permitted for paths inside {$scope}");
        }

        throw new AgentError(
            "Tool {$name} is not permitted during memory consolidation (only read, grep, find, ls, read-only bash, and edit/write within memory directories are allowed)",
        );
    }

    private function checkDeletion(string $path, array $arguments): void
    {
        if (isset($this->excluded[MemoryPaths::topicKey($path)])) {
            throw new AgentError('This topic was deleted during the batch. Do not recreate it.');
        }
        if (basename($path) === MemoryStore::ENTRYPOINT_NAME && MemoryIndex::restoresDeletedLink($path, $arguments, $this->excluded)) {
            throw new AgentError('Do not restore an index link to a deleted memory topic.');
        }
    }

    /**
     * Conservative read-only check for shell commands used during memory consolidation.
     * Allows single commands or simple read-only pipelines (e.g. `grep -rn ... | tail -50`), while
     * rejecting redirections, command substitutions, chaining (`;`, `&&`, `||`), and write flags.
     */
    public static function isReadOnlyBashCommand(string $command): bool
    {
        $trimmed = trim($command);

        if ($trimmed === '') {
            return false;
        }

        // Reject newlines, redirections, command substitutions, chaining, backgrounding.
        if (preg_match('/[\r\n<>`;&]|\$\(|\|\||&&/', $trimmed) === 1) {
            return false;
        }

        // Split on top-level pipes (respecting single/double quotes).
        $segments = self::splitPipes($trimmed);

        if ($segments === null || $segments === []) {
            return false;
        }

        foreach ($segments as $segment) {
            $tokens = self::tokenize($segment);

            if ($tokens === null || $tokens === []) {
                return false;
            }

            $bin = basename($tokens[0]);

            if (!in_array($bin, self::READ_ONLY_COMMANDS, true)) {
                return false;
            }

            // `find` can execute arbitrary commands or delete files via -exec / -execdir / -ok / -delete.
            if ($bin === 'find') {
                foreach (array_slice($tokens, 1) as $arg) {
                    if (in_array($arg, ['-exec', '-execdir', '-ok', '-okdir', '-delete', '-fprint', '-fprint0', '-fprintf', '-fls'], true)) {
                        return false;
                    }
                }
            }

            // `sort -o` writes to an output file.
            if ($bin === 'sort') {
                foreach (array_slice($tokens, 1) as $arg) {
                    if ($arg === '-o' || str_starts_with($arg, '-o') || str_starts_with($arg, '--output')) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /** @return list<string>|null */
    private static function splitPipes(string $command): ?array
    {
        $segments = [];
        $current = '';
        $quote = null;
        $escaped = false;
        $length = strlen($command);

        for ($i = 0; $i < $length; $i++) {
            $ch = $command[$i];

            if ($escaped) {
                $current .= $ch;
                $escaped = false;

                continue;
            }

            if ($ch === '\\' && $quote !== "'") {
                $current .= $ch;
                $escaped = true;

                continue;
            }

            if ($quote !== null) {
                $current .= $ch;

                if ($ch === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                $current .= $ch;

                continue;
            }

            if ($ch === '|') {
                $seg = trim($current);

                if ($seg === '') {
                    return null;
                }

                $segments[] = $seg;
                $current = '';

                continue;
            }

            $current .= $ch;
        }

        if ($quote !== null || $escaped) {
            return null;
        }

        $tail = trim($current);

        if ($tail === '') {
            return null;
        }

        $segments[] = $tail;

        return $segments;
    }

    /** @return list<string>|null */
    private static function tokenize(string $segment): ?array
    {
        $tokens = [];
        $current = '';
        $quote = null;
        $escaped = false;
        $inToken = false;
        $length = strlen($segment);

        for ($i = 0; $i < $length; $i++) {
            $ch = $segment[$i];

            if ($escaped) {
                $current .= $ch;
                $escaped = false;
                $inToken = true;

                continue;
            }

            if ($ch === '\\' && $quote !== "'") {
                $escaped = true;
                $inToken = true;

                continue;
            }

            if ($quote !== null) {
                if ($ch === $quote) {
                    $quote = null;
                } else {
                    $current .= $ch;
                }
                $inToken = true;

                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                $inToken = true;

                continue;
            }

            if (ctype_space($ch)) {
                if ($inToken) {
                    $tokens[] = $current;
                    $current = '';
                    $inToken = false;
                }

                continue;
            }

            $current .= $ch;
            $inToken = true;
        }

        if ($quote !== null || $escaped) {
            return null;
        }

        if ($inToken) {
            $tokens[] = $current;
        }

        return $tokens;
    }
}

<?php

declare(strict_types=1);

namespace PigCodemode;

use Pig\Codemode\Discovery;

/**
 * The model-facing description of the `codemode` tool — upstream's `describeScripts()` in
 * `extensions/codemode/tool.ts` (1.9.0): pi-codemode's `CODEMODE_DESCRIPTION` (`Discovery`), the
 * same in every conversation, and the host's extras. The tools scripts can call are no longer
 * listed here: they are in the `codemode` prompt section (`Discovery::section()`), which the
 * description refers to, and scripts look them up with `api()`.
 *
 * The prose is upstream's with JavaScript replaced by PHP: `tools.x(...)` is `$tools->x([...])`,
 * `await Promise.all` is `parallel([...])`, `exit()` is `exit_script()` (PHP's `exit` would end the
 * sandbox), `console.log` is `echo`.
 */
final class CodemodeDescription
{
    public const string TOOL_NAME = 'codemode';

    /**
     * Upstream's `DISCOVERY_GLOBALS`: "Script globals that list or look up tools and namespaces,
     * which the script may then call by any name" — pig's PHP spellings.
     */
    private const string DISCOVERY_GLOBALS = '/\b(api\s*\(|(search_tools|describe_namespace|describe_tool|ALL_TOOLS)\b)/';

    /**
     * Upstream's `getScriptReach()` — the tools a script may call (`ToolDefinition::$reachesTools`):
     * "every tool when it uses a discovery global, else the words of its source with dotted chains
     * joined by `__`, as the sandbox resolves them" — `->` chains here — so
     * `$tools->mcp__docs__search(...)`, `$tools->mcp->docs->search(...)` and
     * `$tools->{'mcp__docs__' . $name}` all name the `mcp__docs` namespace.
     *
     * @return 'all'|list<string>
     */
    public static function scriptReach(mixed $code): string|array
    {
        if (!is_string($code)) {
            return [];
        }

        if (preg_match(self::DISCOVERY_GLOBALS, $code) === 1) {
            return 'all';
        }

        preg_match_all('/\w+(?:\s*->\s*\w+)*/', $code, $words);

        return array_map(static fn (string $chain): string => (string) preg_replace('/\s*->\s*/', '__', $chain), $words[0]);
    }

    /**
     * Default of `codemode.inlineBudget`, in estimated tokens: upstream 1.9.0's 0, since the
     * `codemode` section lists tool names and namespaces and scripts look the rest up with `api()`.
     */
    public const int DEFAULT_INLINE_BUDGET = 0;

    public const string PROMPT_SNIPPET = 'Run PHP that calls other tools';

    public const string PROMPT_GUIDELINE = 'Use codemode to batch independent tool calls (parallel_settled), chain them, or filter large output, instead of many separate calls.';

    /** The reference for scripts, beside this file: globals, tool results, `store()`, and limits. */
    public const string DOCS_PATH = __DIR__ . '/CODEMODE.md';

    /**
     * pig's extras after upstream's description. The line on nowdocs is pig's own: models wrote
     * commands and edit text holding quotes inside '...' or "...", a shell's `'\''` and `$var` most
     * of all, and the errors alone did not stop them writing the next one the same way. The line
     * on results with pictures was in pig's description before, for pig's result shape.
     */
    private const string EXTRAS = <<<'TEXT'
        A result with pictures in it answers `['text' => ..., 'images' => [block, ...]]`; show one with `image($r['images'][0])`.
        Text a tool takes as written (`command`, `oldText`, `newText`) goes in a nowdoc, `<<<'TEXT'`: nothing in it is escaped or interpolated, so a shell's `$var` and `'\''` stay as written.
        `$models`: classifiers and image generation, described in the same file.
        TEXT;

    /** Upstream's `describeScripts()`: the description, the same for every conversation. */
    public static function description(): string
    {
        return Discovery::DESCRIPTION . "\n" . self::EXTRAS . "\nWhen a script does not work as described: " . self::DOCS_PATH . '.';
    }
}

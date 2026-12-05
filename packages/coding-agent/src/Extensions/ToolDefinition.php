<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use InvalidArgumentException;
use Pig\Agent\ToolReplay;

/**
 * A tool somebody wrote, as they declare it.
 *
 * Upstream's `ToolDefinition` is an object literal with five fields and three optional
 * callbacks; the PHP equivalent of an object literal is a value object built from
 * closures, so that is what this is. An extension registers one of these:
 *
 * ```php
 * <?php // ~/.pig/agent/extensions/wc.php
 *
 * use Pig\Agent\AgentToolResult;
 * use Pig\Ai\TextContent;
 * use Pig\CodingAgent\Extensions\ToolDefinition;
 * use Pig\CodingAgent\Extensions\ExtensionApi;
 *
 * return static function (ExtensionApi $pig): void {
 *     $pig->registerTool(new ToolDefinition(
 *         name: 'wc',
 *         label: 'Count lines',
 *         description: 'Count the lines in a file.',
 *         parameters: [
 *             'type' => 'object',
 *             'properties' => ['path' => ['type' => 'string', 'description' => 'the file']],
 *             'required' => ['path'],
 *         ],
 *         execute: function (string $id, array $params, ?\Pig\Async\AbortSignal $signal, ?Closure $onUpdate, $ctx) use ($pig) {
 *             $run = $pig->exec('wc', ['-l', $params['path']]);
 *
 *             return new AgentToolResult([new TextContent(trim($run->stdout))]);
 *         },
 *     ));
 * };
 * ```
 *
 * `execute` is given the same four things `AgentTool::execute()` is, plus the session as
 * an `ExtensionToolContext` — the event context plus the callable tools and nested execution.
 *
 * `renderCall` and `renderResult` are optional, and they are what makes a custom tool look
 * native rather than bolted on: without them the transcript shows the tool's name and its
 * text output, which is right for most tools and wrong for one whose result is a table.
 */
final readonly class ToolDefinition
{
    /** What a provider will accept as a tool name. */
    private const string NAME = '/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/';

    /**
     * Upstream's `ToolExposure`, "how the model reaches a tool": `direct` is declared to the model
     * and callable from other tools while active; `model-only` is declared and not callable from
     * them; `codemode` is not declared, callable from other tools (codemode scripts) whether active
     * or not, and findable by `tool_search`; `deferred` is like `codemode` but codemode does not list
     * it, and `tool_search` loads it; `hidden` is registered and unreachable.
     */
    public const array EXPOSURES = ['direct', 'model-only', 'codemode', 'deferred', 'hidden'];

    /** Upstream's ToolAnnotations: unverified hints, never authorization or replay policy. */
    public const array ANNOTATION_HINTS = ['readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint'];

    /**
     * @param array<string, mixed> $parameters JSON Schema for the arguments object
     * @param Closure(string, array<string, mixed>, ?\Pig\Async\AbortSignal, ?Closure, \Pig\CodingAgent\Extensions\ExtensionToolContext): \Pig\Agent\AgentToolResult $execute
     * @param Closure(array<string, mixed>, \Pig\CodingAgent\Theme\Theme, ToolRenderContext): \Pig\Tui\Component|null $renderCall
     *        the heading line, in place of the tool's name — given the arguments, which are
     *        still arriving and may be half a JSON object
     * @param Closure(\Pig\Agent\AgentToolResult, ToolRenderResultOptions, \Pig\CodingAgent\Theme\Theme, ToolRenderContext): \Pig\Tui\Component|null $renderResult
     *        what came back, in place of its text
     * @param string|null $promptSnippet one line for the system prompt's "Available tools" list —
     *        upstream's `promptSnippet`. Without one the tool reaches the model as a definition only,
     *        which is enough for most tools and not for one the model has to be told to prefer
     * @param list<string> $promptGuidelines rules for the system prompt's "Guidelines" while the
     *        tool is active — upstream's `promptGuidelines`
     * @param array<string, mixed>|false|null $constrainedSampling upstream's `ToolDefinition.constrainedSampling`
     *        (`false | ConstrainedSamplingConfig`): e.g. `['type' => 'json_schema', 'strict' => 'prefer']`
     *        asks for strict sampling where the provider has it, as the built-in bash, edit, read and
     *        write do. Null and false both mean no — see `Ai\Tool::$constrainedSampling`
     * @param Closure(\Pig\CodingAgent\Tools\LoadoutView): array{descriptions?: array<string, string>, hiddenDeclarations?: list<string>}|null $prepareLoadout
     *        upstream's `ToolDefinition.prepareLoadout`: asked by `ToolLoadout::apply()` with the
     *        loadout — the declared tools (the hooked ones, in the order the model is offered them),
     *        the callable ones, every registered one, and each one's exposure — it answers the
     *        descriptions to show in place of the tools' own, by name, and the names of tools to
     *        keep callable but not declare to the model. The codemode tool is what this exists for
     * @param bool $defaultActive upstream's `ToolDefinition.defaultActive`: whether registering the
     *        tool activates it. False keeps it registered but off the model until something names it
     *        — `--tools`, the `defaultTools` setting (or a `+name` modifier of either), or
     *        `setActiveTools()`. The codemode tool is registered this way (see `ToolLoadout`)
     * @param ToolReplay $replay pi-durable's `replay`: `Safe` when running a call twice does no more
     *        than running it once, so a call a stopped process left half done is run again on
     *        `continueRun()` rather than answered as interrupted
     * @param Closure(array<string, mixed>): ('all'|list<string>)|null $reachesTools upstream's
     *        `ToolDefinition.reachesTools`: "For tools that reach other tools (such as `codemode`,
     *        which calls them, and `tool_search`, which loads them): which tools a call with `input`
     *        may reach. `"all"`, or the words of the input that may name them, where a word refers to
     *        a tool or namespace whose name it contains, so words may over-match." The MCP extension
     *        waits from its `tool_call` handler for the servers a call may reach
     * @param 'direct'|'model-only'|'codemode'|'deferred'|'hidden' $exposure upstream's `ToolDefinition.exposure`,
     *        `EXPOSURES`. Only a `direct` or `model-only` tool is activated by registering it; the
     *        others are activated by naming them (`--tools`, `defaultTools`, `setActiveTools()`) or,
     *        `codemode` and `deferred` ones, by `tool_search`. The `toolExposure` setting overrides it
     *        except for an explicitly `hidden` definition (`ToolLoadout::exposure()`).
     * @param array{name: string, aliases?: list<string>, description?: ?string, instructions?: ?string}|null $namespace upstream's
     *        `ToolDefinition.namespace`, "group the tool belongs to, for example its MCP server" —
     *        what `tool_search` reads beside the tool's own description
     * @param array<string, mixed>|null $outputSchema upstream's `ToolDefinition.outputSchema`: "JSON
     *        Schema of `structuredContent` in successful results. Tools that declare it should always
     *        set `structuredContent`; codemode scripts then receive it instead of the text content."
     * @param (Closure(array<string,mixed>):array<string,mixed>)|null $prepareArguments upstream's compatibility normalization, before ordinary schema validation and guards
     * @throws InvalidArgumentException when the declaration could not work
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $description,
        public array $parameters,
        public Closure $execute,
        public ?Closure $renderCall = null,
        public ?Closure $renderResult = null,
        public ?string $promptSnippet = null,
        public array $promptGuidelines = [],
        public array|false|null $constrainedSampling = null,
        public ?Closure $prepareLoadout = null,
        public bool $defaultActive = true,
        public ToolReplay $replay = ToolReplay::Unsafe,
        public ?Closure $reachesTools = null,
        public string $exposure = 'direct',
        public ?array $namespace = null,
        public ?array $outputSchema = null,
        public ?Closure $prepareArguments = null,
        /** @var 'default'|'self' The standard shell, or framing supplied by the renderer. */
        public string $renderShell = 'default',
        /** @var array{readOnlyHint?:bool,destructiveHint?:bool,idempotentHint?:bool,openWorldHint?:bool}|null */
        public ?array $annotations = null,
    ) {
        foreach ($annotations ?? [] as $hint => $value) {
            if (!in_array($hint, self::ANNOTATION_HINTS, true) || !is_bool($value)) {
                throw new InvalidArgumentException("The tool '{$name}' has an invalid annotation '{$hint}': expected a boolean hint.");
            }
        }
        if ($namespace !== null) {
            if (!is_string($namespace['name'] ?? null) || trim($namespace['name']) === '') {
                throw new InvalidArgumentException("The tool '{$name}' needs a named namespace.");
            }
            if (array_key_exists('aliases', $namespace) && (!is_array($namespace['aliases']) || !array_is_list($namespace['aliases']))) {
                throw new InvalidArgumentException("The tool '{$name}' needs a list of namespace aliases.");
            }
            foreach ($namespace['aliases'] ?? [] as $alias) {
                if (!is_string($alias) || trim($alias) === '') {
                    throw new InvalidArgumentException("The tool '{$name}' needs non-empty string namespace aliases.");
                }
            }
        }
        if (!in_array($renderShell, ['default', 'self'], true)) {
            throw new InvalidArgumentException("The tool '{$name}' has an invalid renderShell: '{$renderShell}'.");
        }

        // Checked here rather than left to the provider: a tool with no description is
        // one the model will never choose, and a tool with a name the API rejects fails
        // the whole request rather than itself. The loader turns these into a complaint
        // naming the file, which is where the mistake is.
        if (preg_match(self::NAME, $name) !== 1) {
            throw new InvalidArgumentException(
                "'{$name}' cannot be a tool name: a letter first, then letters, digits, dashes or underscores, at most 64.",
            );
        }

        if (trim($description) === '') {
            throw new InvalidArgumentException("The tool '{$name}' needs a description — it is what the model chooses on.");
        }

        if (trim($label) === '') {
            throw new InvalidArgumentException("The tool '{$name}' needs a label — it is what the UI shows while it runs.");
        }

        if (!in_array($exposure, self::EXPOSURES, true)) {
            throw new InvalidArgumentException("The tool '{$name}' has exposure '{$exposure}': it is one of " . implode(', ', self::EXPOSURES) . '.');
        }

        if (($parameters['type'] ?? null) !== 'object') {
            throw new InvalidArgumentException(
                "The tool '{$name}' needs a JSON Schema object for its parameters: ['type' => 'object', 'properties' => [...]].",
            );
        }
    }
}

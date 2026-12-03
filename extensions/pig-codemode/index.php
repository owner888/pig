<?php

declare(strict_types=1);

use Pig\Agent\AgentError;
use Pig\Agent\AgentTool;
use Pig\Agent\AgentToolResult;
use Pig\Ai\AssistantImages;
use Pig\Ai\ClassifierBoolQuestion;
use Pig\Ai\ClassifierChoiceQuestion;
use Pig\Ai\ClassifierContext;
use Pig\Ai\ClassifierModel;
use Pig\Ai\ClassifierOptions;
use Pig\Ai\ClassifierResult;
use Pig\Ai\ClassifierScoreQuestion;
use Pig\Ai\ImageContent;
use Pig\Ai\ImageModel;
use Pig\Ai\ImagesContext;
use Pig\Ai\ImagesOptions;
use Pig\Ai\Model;
use Pig\Ai\Models;
use Pig\Ai\ModelType;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\Usage;
use Pig\Ai\Utils\MessageJson;
use Pig\Async\AbortSignal;
use Pig\Async\Deferred;
use Pig\Codemode\Declarations;
use Pig\Codemode\Identifier;
use Pig\Codemode\CodemodeSandbox;
use Pig\Codemode\Source;
use Pig\Codemode\SourceError;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Extensions\ToolRenderResultOptions;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Session\CustomEntry;
use Pig\CodingAgent\Theme\CodeHighlighter;
use Pig\CodingAgent\Theme\Theme;
use Pig\CodingAgent\Tools\Truncate;
use Pig\Tui\Components\Text;
use PigCodemode\CodemodeDescription;

require_once __DIR__ . '/CodemodeDescription.php';

/**
 * The `codemode` tool — upstream's `extensions/codemode`, with PHP where it has JavaScript and
 * a sandboxed `php` child where it has a QuickJS VM in a worker. See `Pig\Codemode\CodemodeSandbox` for
 * what the isolation is and is not.
 *
 * The model writes a script; the script calls nested tools as `$tools->name([...])`, fans out
 * with `parallel()`, filters what came back, and returns only what the model needs. Scripts call
 * the loadout's callable tools (`ToolLoadout::callable()`): the active `direct` ones and every
 * `codemode` or `deferred` one, active or not — upstream's `ctx.getCallableTools()`. Every call
 * goes through the session's nested-call pipeline, with the hooked tool, so the permission gate
 * reaches it.
 *
 * Registered **inactive** (`defaultActive: false`) and `model-only`, as upstream's
 * `createCodemodeExtension()` registers it: naming it in `--tools` or the `defaultTools` setting,
 * or `setActiveTools()`, activates it; the MCP extension does when MCP tools are only reachable
 * from scripts.
 * `store()`/`load()` persist across scripts as a `codemode-store` entry in the session file,
 * upstream's name, so a conversation moved to pi keeps its store.
 */
return static function (ExtensionApi $pig): void {
    $storeEntryType = 'codemode-store';
    $defaultMaxOutputTokens = 10_000;
    $charsPerToken = 4;
    $argsPreviewChars = 200;
    $errorPreviewChars = 500;
    // Every type the sandbox's `image()` detects, or a saved image has no extension to be given.
    $imageExtensions = ['image/png' => '.png', 'image/jpeg' => '.jpg', 'image/gif' => '.gif', 'image/webp' => '.webp'];
    $settings = null;
    // `models.classify()` and `models.generateImages()` calls one script may have in flight; a
    // `parallel()` over more queues the rest — upstream's `MAX_CONCURRENT_MODEL_CALLS`.
    $maxConcurrentModelCalls = 4;

    /**
     * The loadout `prepareLoadout` was last asked with — upstream's `ToolLoadout` there. Its
     * `callable` tools are what scripts reach: the active `direct` ones and every `codemode` or
     * `deferred` one, active or not. In `only` mode the direct ones are not on the agent at all,
     * so this is how a script still reaches them.
     */
    $view = null;

    /** `codemode.mode`: `on` (the default) or `only` — upstream's `CodemodeMode`. */
    $mode = static function () use (&$settings): string {
        return $settings?->get('codemode.mode') === 'only' ? 'only' : 'on';
    };

    /**
     * The loadout's callable tools, codemode itself left out — upstream's `getCodemodeCallableTools()`
     * — with their exposure and namespace. Before `prepareLoadout` has been asked (codemode not
     * active yet), the session's loadout answers; with neither, there is nothing to call.
     *
     * @return array<string, array{definition: \Pig\Ai\Tool, tool: AgentTool, exposure: string, namespace: ?array<string, mixed>}>
     */
    $agentTools = static function (?ExtensionContext $ctx) use (&$view): array {
        $loadout = $ctx?->session?->loadout();
        $tools = $view?->callable ?? $loadout?->callable() ?? [];
        $namespaces = [];

        if ($view === null) {
            foreach ($ctx?->session?->allTools() ?? [] as $tool) {
                $namespaces[$tool['name']] = $tool['namespace'] ?? null;
            }
        }

        $out = [];

        foreach ($tools as $tool) {
            $definition = $tool->definition();

            if ($definition->name === CodemodeDescription::TOOL_NAME) {
                continue;
            }

            $out[$definition->name] = [
                'definition' => $definition,
                'tool' => $tool,
                'exposure' => $view?->exposure($definition->name) ?? $loadout?->exposure($definition->name) ?? 'direct',
                'namespace' => $view !== null ? $view->namespace($definition->name) : ($namespaces[$definition->name] ?? null),
            ];
        }

        return $out;
    };

    $declarationOf = static fn (\Pig\Ai\Tool $definition): array => ['name' => $definition->name, 'description' => $definition->description, 'inputSchema' => $definition->parameters, ...($definition->outputSchema !== null ? ['outputSchema' => $definition->outputSchema] : [])];

    /** Every callable tool as a declaration, for `ALL_TOOLS` and the samples. */
    $declarations = static function (?ExtensionContext $ctx) use ($agentTools, $declarationOf): array {
        return array_values(array_map(static fn (array $one): array => $declarationOf($one['definition']), $agentTools($ctx)));
    };

    /** @return array<string, array<string, mixed>> tool name => its namespace, for the ones with one */
    $namespaces = static function (?ExtensionContext $ctx = null) use ($agentTools): array {
        return array_filter(array_map(static fn (array $one): ?array => $one['namespace'], $agentTools($ctx)), static fn (?array $namespace): bool => $namespace !== null);
    };

    /**
     * Upstream's `prepareCodemodeLoadout()` listing: in `on` mode the callable tools without
     * `direct` exposure — the model has the direct ones' schemas already — and in `only` mode
     * every callable tool, because their declarations are hidden from the request. "Listing by
     * exposure, not by the active set, keeps the codemode description unchanged when
     * `tool_search` loads a tool." A `deferred` tool is listed by its namespace only.
     */
    $describe = static function (string $mode, ?ExtensionContext $ctx = null) use ($agentTools, $declarationOf, &$settings): string {
        $listed = [];
        $namespaces = [];
        $deferred = [];

        foreach ($agentTools($ctx) as $name => $one) {
            if ($mode === 'on' && $one['exposure'] === 'direct') {
                continue;
            }

            $listed[] = $declarationOf($one['definition']);

            if ($one['namespace'] !== null) {
                $namespaces[$name] = $one['namespace'];
            }

            if ($one['exposure'] === 'deferred') {
                $deferred[$name] = true;
            }
        }

        $budget = $settings?->get('codemode.inlineBudget');

        return CodemodeDescription::build($listed, $namespaces, $deferred, is_int($budget) && $budget >= 0 ? $budget : CodemodeDescription::DEFAULT_INLINE_BUDGET);
    };

    /**
     * A declared tool's description followed by how a script calls it — upstream's
     * `describeScriptCall()`, the `on` mode's half: the model is told, on the tool it already
     * knows, that a script can call it too. The arguments are the tool's own parameters, so they
     * are not repeated; what a call resolves to is upstream's `describeOutput()` of the tool's
     * output schema — "a string" without one, the field list for an object (`bash`'s
     * `{ output, truncated, full_output_path?, full_output_error?, exit_code, wall_time_seconds }`), each variant's
     * fields for a union of objects, the type when it holds no object shape, and otherwise a pointer to
     * `describe_tool()`: the whole type of a large schema would go out with every request (#11501).
     */
    // Upstream's `followRef()` (#11850): the subschema a chain of local `$ref`s names in `$root`, so
    // an MCP output schema with its models in `$defs` still shows field names. A remote, missing or
    // cyclic reference stops at the schema holding it.
    $followRef = static function (mixed $schema, mixed $root): mixed {
        $seen = [];

        while (is_array($schema) && is_string($schema['$ref'] ?? null) && !isset($seen[$schema['$ref']])) {
            $target = Declarations::resolveSchemaRef($schema['$ref'], $root);

            if ($target === null) {
                break;
            }

            $seen[$schema['$ref']] = true;
            $schema = $target;
        }

        return $schema;
    };
    // Upstream's `describeFields()`: an object schema's field names, an object-typed field's own
    // `$depth` levels deep, and a `const` field's value (`{ action: "start", id }`); null otherwise.
    // Local `$ref`s resolve against `$root`.
    $describeFields = static function (mixed $schema, mixed $root, int $depth) use (&$describeFields, $followRef): ?string {
        $schema = $followRef($schema, $root);

        if (!is_array($schema) || ($schema['type'] ?? null) !== 'object' || !is_array($schema['properties'] ?? null)) {
            return null;
        }

        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $fields = [];

        foreach ($schema['properties'] as $name => $field) {
            $resolved = $followRef($field, $root);
            $nested = is_array($resolved) && array_key_exists('const', $resolved)
                ? json_encode($resolved['const'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                : ($depth > 0 ? $describeFields($field, $root, $depth - 1) : null);
            $fields[] = $name . (in_array((string) $name, $required, true) ? '' : '?') . ($nested !== null && $nested !== '' ? ": {$nested}" : '');
        }

        return '{ ' . implode(', ', $fields) . ' }';
    };
    // Upstream's `describeUnionFields()`: each variant's fields, when every variant of an
    // `anyOf` / `oneOf` is an object.
    $describeUnionFields = static function (mixed $schema, mixed $root) use ($describeFields, $followRef): ?string {
        $schema = $followRef($schema, $root);
        $variants = is_array($schema) ? ($schema['anyOf'] ?? $schema['oneOf'] ?? null) : null;

        if (!is_array($variants) || $variants === []) {
            return null;
        }

        $described = array_map(static fn (mixed $variant): ?string => $describeFields($variant, $root, 0), array_values($variants));

        return in_array(null, $described, true) ? null : implode(' | ', $described);
    };
    $describeOutput = static function (string $name, ?array $schema) use ($describeFields, $describeUnionFields): string {
        $type = $schema === null ? 'string' : Declarations::schemaToType($schema);

        if ($type === 'string') {
            return 'a string';
        }

        $fields = $describeFields($schema, $schema, 1) ?? $describeUnionFields($schema, $schema);

        if ($fields !== null) {
            return "`{$fields}`";
        }

        // Upstream inlines a type that renders on one line. pig's PHPDoc types are always one line,
        // so the line upstream draws is drawn where it falls: an object shape (`array{…}`) is what
        // TypeScript renders over several lines, with a line per field.
        if (!str_contains($type, 'array{')) {
            return "`{$type}`";
        }

        return 'a value; `describe_tool(' . json_encode($name, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . ')` shows its type';
    };
    $describeScriptCall = static fn (AgentTool $tool): string => trim($tool->definition()->description)
        . "\n\nCodemode: `\$tools->" . Identifier::of($tool->definition()->name) . '([...])` resolves to '
        . $describeOutput($tool->definition()->name, $tool->definition()->outputSchema) . '.';

    /**
     * Upstream's `isNamespaceName()` (24382bedd): "Whether `query` names the namespace: its name or one
     * of its aliases, as written or as the same script identifier (`dev-radius` and `dev_radius` are
     * both `dev_radius`)." Aliases replaced the rule that took the part after a name's last `__`.
     *
     * @param array{name: string, aliases?: list<string>} $namespace
     */
    $isNamespaceName = static function (array $namespace, string $query): bool {
        $queryId = Identifier::of($query);

        foreach ([$namespace['name'], ...($namespace['aliases'] ?? [])] as $name) {
            if ($name === $query || Identifier::of($name) === $queryId) {
                return true;
            }
        }

        return false;
    };

    // ---- running a script -----------------------------------------------------------------------

    // Upstream's `truncateText()` for the args and error previews of a call, cut where a character
    // ends (#7121): `substr()` cut a Chinese argument through a character, and the preview ended
    // in a replacement character.
    $truncate = static fn (string $text, int $max): string => strlen($text) > $max ? mb_strcut($text, 0, $max - 3, 'UTF-8') . '...' : $text;

    $execute = static function (string $toolCallId, array $params, ?Closure $onUpdate, ExtensionContext $ctx, ?AbortSignal $signal) use (
        $agentTools,
        $declarations,
        $namespaces,
        $isNamespaceName,
        $storeEntryType,
        $defaultMaxOutputTokens,
        $charsPerToken,
        $argsPreviewChars,
        $errorPreviewChars,
        $imageExtensions,
        $maxConcurrentModelCalls,
        $truncate,
        $pig,
    ): AgentToolResult {
        $startedAt = microtime(true);

        try {
            $source = Source::parse((string) ($params['code'] ?? ''));
        } catch (SourceError $error) {
            throw new AgentError($error->getMessage());
        }

        /** @var list<array{id: string, name: string, args: string, status: string, durationMs?: float, error?: string}> */
        $calls = [];
        $publish = static function () use (&$calls, $onUpdate): void {
            if ($onUpdate !== null) {
                $onUpdate(new AgentToolResult([], ['calls' => $calls]));
            }
        };

        $textOf = static fn (AgentToolResult $result): string => implode("\n", array_map(
            static fn ($b) => $b instanceof TextContent ? $b->text : '',
            array_values(array_filter($result->content, static fn ($b): bool => $b instanceof TextContent)),
        ));

        // What a script receives for a call, upstream's `toScriptValue()`: a tool with an output
        // schema (an MCP tool) gives its structured content when there is one, otherwise its text,
        // as one string. Not decoded when it looks like JSON: pig once did, and `read` of a
        // `myphp.json` handed the script an array where the description promised a string, and the
        // script failed on it (`$tools->read()` of any `.json`, a `cat package.json` alike).
        //
        // A result that carries **images** — `read` on a PNG, `generate_image` — answers an array
        // with the text under `text` and the pictures under `images`, each an MCP-shaped block
        // (`type`, `data`, `mimeType`) so `image($r['images'][0])` shows it as it is. Upstream's
        // `models.generateImages()` hands back the same block shape for the same reason; without
        // this the script got the sentence "Saved image to …" and had to `read` the file again to
        // show what it had just made.
        //
        // An agent tool with an output schema (`bash`) resolves to its `structuredContent`, also for
        // an error result that carries one — upstream's `toScriptValue()`: a command that exited
        // non-zero is still `{output, exit_code, …}` to the script.
        $scriptValue = static function (string $name, AgentToolResult $result, bool $isError) use ($textOf): mixed {
            if ($result->structuredContent !== null) {
                return $result->structuredContent;
            }

            if (isset($result->details['structuredContent'])) {
                return $result->details['structuredContent'];
            }

            $text = $textOf($result);

            if ($isError) {
                throw new RuntimeException($text !== '' ? $text : "Tool \"{$name}\" failed");
            }

            $images = [];

            foreach ($result->content as $block) {
                if ($block instanceof ImageContent) {
                    $images[] = ['type' => 'image', 'data' => $block->data, 'mimeType' => $block->mimeType];
                }
            }

            if ($images !== []) {
                return ['text' => $text, 'images' => $images];
            }

            return $text;
        };

        // A nested call's own id is `<codemode call id>/<n>`, upstream's `NestedToolCallRunner`
        // shape; the session counts them when there is one, so the id the hooks and the events
        // see is the session's.
        $nestedCount = 0;
        $nestedId = static function () use ($ctx, $toolCallId, &$nestedCount): string {
            $session = $ctx->session;

            return $session === null ? "{$toolCallId}/" . (++$nestedCount) : $session->nestedToolCallId($toolCallId);
        };
        $record = static function (string $name, array $args) use (&$calls, $publish, $truncate, $argsPreviewChars, $nestedId): int {
            $calls[] = ['id' => $nestedId(), 'name' => $name, 'args' => $truncate((string) json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $argsPreviewChars), 'status' => 'running'];
            $publish();

            return count($calls) - 1;
        };

        /** The usage of this script's `$models->*` calls and of the tools it called, for the result. */
        $modelUsage = null;
        $sandboxTools = [];
        $samples = [];

        foreach ($declarations($ctx) as $declaration) {
            $samples[$declaration['name']] = Declarations::sample($declaration);
        }

        // The agent's tools: through the session's nested-call pipeline — the arguments checked
        // against the schema, the hooked tool so a `tool_call` guard sees the call, and
        // `tool_execution_*` events with `parentToolCallId` for the hooks, the RPC port and the
        // TUI. Without a session (a bare `execute` in a test) the hooked tool is called as it is.
        foreach ($agentTools($ctx) as $name => $one) {
            $sandboxTools[] = ['name' => $name, 'description' => $samples[$name], 'execute' => static function (array $args, AbortSignal $callSignal) use ($name, $one, $ctx, $toolCallId, &$calls, $record, $publish, $scriptValue, $truncate, $errorPreviewChars, $textOf, &$modelUsage): mixed {
                $index = $record($name, $args);
                $at = microtime(true);
                $isError = false;
                $session = $ctx->session;

                if ($session !== null) {
                    [$result, $isError] = $session->executeNestedTool($one['tool'], $calls[$index]['id'], $toolCallId, $args, $callSignal);
                } else {
                    try {
                        $result = $one['tool']->execute($calls[$index]['id'], $args, $callSignal, null);
                    } catch (\Throwable $error) {
                        $isError = true;
                        $result = $error instanceof AgentError
                            ? new AgentToolResult([new TextContent($error->getMessage())], $error->details, $error->usage, $error->structuredContent)
                            : new AgentToolResult([new TextContent($error->getMessage())]);
                    }
                }

                // What the nested tool spent is not this result's: the session's recorder sums it
                // onto the codemode call's result *message*, as upstream's does, so a script's
                // `models.*` calls are all this result bills.

                $calls[$index]['durationMs'] = (microtime(true) - $at) * 1000;
                $calls[$index]['status'] = $isError ? ($callSignal->aborted() ? 'cancelled' : 'error') : 'ok';

                if ($isError) {
                    $calls[$index]['error'] = $truncate($textOf($result) ?: "Tool \"{$name}\" failed", $errorPreviewChars);
                }

                $publish();

                return $scriptValue($name, $result, $isError);
            }];
        }

        $entry = static fn (string $name): array => ['name' => Identifier::of($name), 'description' => $samples[$name] ?? ''];
        $allNames = array_keys($samples);

        // ---- `$models`: upstream's `createModelGlobals()` -------------------------------------

        $modelTypes = ['chat', 'image', 'classifier'];
        $toModelType = static function (mixed $value) use ($modelTypes): ModelType {
            if (is_string($value) && in_array($value, $modelTypes, true)) {
                return ModelType::from($value);
            }

            throw new RuntimeException('Unknown model type ' . json_encode($value) . '. Use "chat", "image", or "classifier".');
        };
        $toProvider = static function (mixed $value): ?string {
            if ($value === null) {
                return null;
            }

            if (!is_string($value)) {
                throw new RuntimeException('provider must be a string');
            }

            return $value;
        };
        // A script value in an error message: `null`, `a string`, `an array`, or its keys (`{ prompt }`).
        $describeValue = static function (mixed $value): string {
            if ($value === null) {
                return 'null';
            }

            if (is_array($value)) {
                if ($value === []) {
                    return 'an empty array';
                }

                if (array_is_list($value)) {
                    return 'an array';
                }

                $keys = array_keys($value);

                return '{ ' . implode(', ', array_slice($keys, 0, 6)) . (count($keys) > 6 ? ', ...' : '') . ' }';
            }

            // Upstream's `a ${typeof value}`: JavaScript has one number type, so an int and a float
            // are both "a number", as a bool is "a boolean".
            return match (true) {
                is_string($value) => 'a string',
                is_int($value), is_float($value) => 'a number',
                is_bool($value) => 'a boolean',
                default => 'a ' . get_debug_type($value),
            };
        };
        $withArticle = static fn (string $word): string => (preg_match('/^[aeiou]/', $word) === 1 ? 'an ' : 'a ') . $word;
        $isRecord = static fn (mixed $value): bool => is_array($value) && !array_is_list($value);
        // Catalogue entry for scripts. `headers` is dropped because models.json headers can carry
        // credentials; `pricing` goes out under upstream's name, `cost`.
        $modelInfo = static function (Model|ImageModel|ClassifierModel $model): array {
            $info = json_decode((string) json_encode($model, JSON_THROW_ON_ERROR), true);
            unset($info['headers']);

            if (array_key_exists('pricing', $info)) {
                $info['cost'] = $info['pricing'];
                unset($info['pricing']);
            }

            return $info;
        };
        $auth = $ctx->session?->auth ?? $pig->auth();
        $modelsOfType = static fn (ModelType $type, ?string $provider): array => array_values(array_filter(
            Models::allOfType($type),
            static fn (Model|ImageModel|ClassifierModel $m): bool => $provider === null || $m->provider === $provider,
        ));

        $classifierShape = '{ state: { ... }, questions: { <id>: { type: "choice", instructions, criteria: { <label>: <meaning> } } | { type: "score", instructions, criteria: [<lowest level>, ..., <highest level>] } | { type: "bool", instructions, criteria: { true: <meaning>, false: <meaning> } } }, images?: [{ type: "image", data: <base64>, mimeType }] }';
        // A script's classifier context, checked so a mistake fails with the expected shape
        // rather than a provider error — upstream's `checkClassifierContext()`. `images` is
        // the optional list of image blocks (`read` on a PNG answers them in that shape) a
        // model with image input looks at alongside the state; `Models::classify()` refuses
        // them for a model that cannot see.
        $checkClassifierContext = static function (mixed $context) use ($isRecord, $describeValue, $classifierShape): ClassifierContext {
            $fail = static fn (string $problem): RuntimeException => new RuntimeException("\$models->classify() {$problem}. Expected context: {$classifierShape}. See \"Classify\" in " . CodemodeDescription::DOCS_PATH . '.');

            if (!$isRecord($context)) {
                throw $fail('expects a context array as its second argument, got ' . $describeValue($context));
            }

            if (!is_array($context['state'] ?? null) || ($context['state'] !== [] && array_is_list($context['state']))) {
                throw $fail('context.state must be an array with keys, got ' . $describeValue($context['state'] ?? null));
            }

            $images = [];

            if (array_key_exists('images', $context)) {
                if (!is_array($context['images']) || !array_is_list($context['images'])) {
                    throw $fail('context.images must be a list of image blocks, got ' . $describeValue($context['images']));
                }

                foreach ($context['images'] as $index => $block) {
                    if (!$isRecord($block) || ($block['type'] ?? null) !== 'image' || !is_string($block['data'] ?? null) || !is_string($block['mimeType'] ?? null)) {
                        throw $fail("context.images[{$index}] must be an image block with base64 data and a mimeType, got " . $describeValue($block));
                    }

                    $images[] = new ImageContent($block['data'], $block['mimeType']);
                }
            }

            $questions = $context['questions'] ?? null;

            if (!$isRecord($questions)) {
                throw $fail('context.questions must map question IDs to questions, got ' . $describeValue($questions));
            }

            $isStrings = static fn (array $values): bool => $values !== [] && array_filter($values, static fn ($v): bool => !is_string($v)) === [];
            $built = [];

            foreach ($questions as $id => $question) {
                $at = "context.questions.{$id}";

                if (!$isRecord($question)) {
                    throw $fail("{$at} must be a question array, got " . $describeValue($question));
                }

                if (!is_string($question['instructions'] ?? null)) {
                    throw $fail("{$at}.instructions must be a string");
                }

                $criteria = $question['criteria'] ?? null;
                $type = $question['type'] ?? null;

                if ($type === 'choice') {
                    if (!$isRecord($criteria) || !$isStrings(array_values($criteria))) {
                        throw $fail("{$at} is a \"choice\" question, so criteria must map each label to its meaning");
                    }

                    $built[(string) $id] = new ClassifierChoiceQuestion($question['instructions'], $criteria);
                } elseif ($type === 'score') {
                    if (!is_array($criteria) || !array_is_list($criteria) || !$isStrings($criteria)) {
                        throw $fail("{$at} is a \"score\" question, so criteria must list the levels as strings, lowest first");
                    }

                    $built[(string) $id] = new ClassifierScoreQuestion($question['instructions'], $criteria);
                } elseif ($type === 'bool') {
                    if (!$isRecord($criteria) || !is_string($criteria['true'] ?? null) || !is_string($criteria['false'] ?? null)) {
                        throw $fail("{$at} is a \"bool\" question, so criteria must be ['true' => string, 'false' => string]");
                    }

                    $built[(string) $id] = new ClassifierBoolQuestion($question['instructions'], ['true' => $criteria['true'], 'false' => $criteria['false']]);
                } else {
                    throw $fail("{$at}.type must be \"choice\", \"score\", or \"bool\", got " . json_encode($type));
                }
            }

            return new ClassifierContext($context['state'], $built, $images);
        };
        // Upstream's `checkImagesContext()`.
        $checkImagesContext = static function (mixed $context) use ($isRecord, $describeValue): ImagesContext {
            $fail = static fn (string $problem): RuntimeException => new RuntimeException("\$models->generateImages() {$problem}. Expected context: ['input' => [['type' => 'text', 'text' => <prompt>], ...optional ['type' => 'image', 'data' => <base64>, 'mimeType' => ...] references]]. See \"Generate images\" in " . CodemodeDescription::DOCS_PATH . '.');

            if (!$isRecord($context)) {
                throw $fail('expects a context array as its second argument, got ' . $describeValue($context));
            }

            $input = $context['input'] ?? null;

            if (!is_array($input) || $input === [] || !array_is_list($input)) {
                throw $fail('context.input must be a non-empty list of blocks, got ' . $describeValue($input));
            }

            $blocks = [];

            foreach ($input as $index => $block) {
                if ($isRecord($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                    $blocks[] = new TextContent($block['text']);
                } elseif ($isRecord($block) && ($block['type'] ?? null) === 'image' && is_string($block['data'] ?? null) && is_string($block['mimeType'] ?? null)) {
                    $blocks[] = new ImageContent($block['data'], $block['mimeType']);
                } else {
                    throw $fail("context.input[{$index}] must be a text or image block, got " . $describeValue($block));
                }
            }

            return new ImagesContext($blocks);
        };
        // Upstream's `checkImagesOptions()`: the optional third argument, `aspectRatio` and `size`
        // only, so a typo or a request field such as `apiKey` never passes silently. `[]` is no
        // options: PHP writes an empty map and an empty list the same way.
        $checkImagesOptions = static function (mixed $options) use ($isRecord, $describeValue): array {
            $fail = static fn (string $problem): RuntimeException => new RuntimeException("\$models->generateImages() {$problem}. Expected options: ['aspectRatio' => ..., 'size' => ...], both optional. See \"Generate images\" in " . CodemodeDescription::DOCS_PATH . '.');

            if ($options === null || $options === []) {
                return [];
            }

            if (!$isRecord($options)) {
                throw $fail('expects an options array as its third argument, got ' . $describeValue($options));
            }

            foreach (array_keys($options) as $key) {
                if ($key !== 'aspectRatio' && $key !== 'size') {
                    throw $fail("does not accept options.{$key}");
                }
            }

            $checked = [];

            foreach ($options as $key => $value) {
                if ($value === null) {
                    continue;
                }

                if (!is_string($value) || trim($value) === '') {
                    throw $fail("options.{$key} must be a non-empty string, got " . $describeValue($value));
                }

                $checked[$key] = trim($value);
            }

            return $checked;
        };

        // At most four model calls at once, in call order — upstream's `createLimiter()`.
        $inFlight = 0;
        /** @var list<Deferred> */
        $waiting = [];
        $limit = static function (Closure $run) use (&$inFlight, &$waiting, $maxConcurrentModelCalls): mixed {
            if ($inFlight >= $maxConcurrentModelCalls) {
                $turn = new Deferred();
                $waiting[] = $turn;
                $turn->future->await();
            }

            $inFlight++;

            try {
                return $run();
            } finally {
                $inFlight--;

                if ($waiting !== []) {
                    array_shift($waiting)->complete(null);
                }
            }
        };

        /** Images `$models->generateImages()` returned, to notice a script that never shows them. */
        $generatedImages = 0;
        $modelCallCount = 0;

        /**
         * Resolve the script's model by provider and id only — a script-supplied baseUrl or
         * headers must never receive the credentials — check the context, then run the call as
         * a nested call row that shows only the model, never a prompt or image data.
         */
        $runModelCall = function (string $name, ModelType $type, array $args, Closure $checkContext, Closure $run) use (
            $isRecord, $describeValue, $withArticle, $modelTypes, $toolCallId, &$calls, $publish, $truncate, $errorPreviewChars, $limit, &$modelUsage, &$modelCallCount
        ): array {
            [$model, $context] = [$args[0] ?? null, $args[1] ?? null];
            $listHint = "List the {$type->value} models you can use with \$models->getAvailableOfType(\"{$type->value}\").";

            if (!$isRecord($model) || !is_string($model['provider'] ?? null) || !is_string($model['id'] ?? null)) {
                $nullHint = $model === null ? ' $models->getModelOfType() returns null for an unknown provider or id.' : '';

                throw new RuntimeException("{$name}() expects " . $withArticle($type->value) . ' model as its first argument, got ' . $describeValue($model) . ".{$nullHint} {$listHint}");
            }

            $ref = "{$model['provider']}/{$model['id']}";
            $resolved = Models::findOfType($type, $model['provider'], $model['id']);

            if ($resolved === null) {
                $actual = null;

                foreach ($modelTypes as $other) {
                    if ($other !== $type->value && Models::findOfType(ModelType::from($other), $model['provider'], $model['id']) !== null) {
                        $actual = $other;
                        break;
                    }
                }

                throw new RuntimeException($actual !== null
                    ? "\"{$ref}\" is " . $withArticle($actual) . ' model, not ' . $withArticle($type->value) . " model. {$listHint}"
                    : "Unknown {$type->value} model \"{$ref}\". {$listHint}");
            }

            $checked = $checkContext($context);
            $calls[] = ['id' => "{$toolCallId}/{$name}/" . (++$modelCallCount), 'name' => $name, 'args' => "{$resolved->provider}/{$resolved->id}", 'status' => 'running'];
            $index = count($calls) - 1;
            $publish();
            $at = microtime(true);
            /** @var ClassifierResult|AssistantImages $result */
            $result = $limit(static fn () => $run($resolved, $checked));
            $calls[$index]['durationMs'] = (microtime(true) - $at) * 1000;
            $calls[$index]['status'] = match ($result->stopReason) {
                StopReason::Stop => 'ok',
                StopReason::Aborted => 'cancelled',
                default => 'error',
            };

            if ($result->errorMessage !== null) {
                $calls[$index]['error'] = $truncate($result->errorMessage, $errorPreviewChars);
            }

            if ($result->usage !== null) {
                $calls[$index]['cost'] = $result->usage->cost->total;
                $modelUsage = $modelUsage === null ? $result->usage : $modelUsage->plus($result->usage);
            }

            $publish();

            $out = [
                'api' => $result->api->value,
                'provider' => $result->provider,
                'model' => $result->model,
                'stopReason' => $result->stopReason->value,
                'timestamp' => $result->timestamp,
                ...($result->usage !== null ? ['usage' => MessageJson::encodeUsage($result->usage)] : []),
                ...($result->errorMessage !== null ? ['errorMessage' => $result->errorMessage] : []),
            ];

            if ($result instanceof ClassifierResult) {
                $out['answers'] = json_decode((string) json_encode($result->answers, JSON_THROW_ON_ERROR), true);
            } else {
                $out['output'] = array_map(static fn (TextContent|ImageContent $block): array => $block instanceof ImageContent
                    ? ['type' => 'image', 'data' => $block->data, 'mimeType' => $block->mimeType]
                    : ['type' => 'text', 'text' => $block->text], $result->output);

                if ($result->responseId !== null) {
                    $out['responseId'] = $result->responseId;
                }
            }

            return $out;
        };

        $globals = [
            'search_tools' => static function (array $args) use ($allNames, $samples, $namespaces, $entry, $declarations, $ctx, $isNamespaceName): array {
                [$query, $options] = [$args[0] ?? null, is_array($args[1] ?? null) ? $args[1] : []];

                if (!is_string($query)) {
                    throw new RuntimeException('search_tools() expects a query string');
                }

                $limit = $options['limit'] ?? \Pig\Codemode\ToolSearch::DEFAULT_LIMIT;

                if (!is_int($limit) || $limit <= 0) {
                    throw new RuntimeException('search_tools() limit must be a positive integer');
                }

                $namespace = $options['namespace'] ?? null;

                if ($namespace !== null && !is_string($namespace)) {
                    throw new RuntimeException('search_tools() namespace must be a string');
                }

                $spaces = $namespaces($ctx);
                $documents = [];

                foreach ($declarations($ctx) as $declaration) {
                    $space = $spaces[$declaration['name']] ?? null;

                    if ($namespace !== null && ($space === null || !$isNamespaceName($space, $namespace))) {
                        continue;
                    }

                    $documents[] = \Pig\Codemode\ToolSearch::document($declaration['name'], $declaration, $space['name'] ?? null, $space['description'] ?? null);
                }

                return array_map(static fn (array $m): array => $entry($m['name']), \Pig\Codemode\ToolSearch::rank($query, $documents, $limit));
            },
            'describe_tool' => static function (array $args) use ($allNames, $samples): ?string {
                $name = $args[0] ?? null;

                if (!is_string($name)) {
                    throw new RuntimeException('describe_tool() expects a tool name');
                }

                foreach ($allNames as $candidate) {
                    if ($candidate === $name || Identifier::of($candidate) === $name) {
                        return $samples[$candidate];
                    }
                }

                return null;
            },
            // Upstream's `describeNamespace()`: the namespace, its description and instructions,
            // and the identifiers of its tools.
            'describe_namespace' => static function (array $args) use ($allNames, $namespaces, $isNamespaceName, $ctx): ?array {
                $name = $args[0] ?? null;

                if (!is_string($name)) {
                    throw new RuntimeException('describe_namespace() expects a namespace name');
                }

                $spaces = $namespaces($ctx);
                $found = null;
                $names = [];

                foreach ($allNames as $tool) {
                    $space = $spaces[$tool] ?? null;

                    if ($space === null || !$isNamespaceName($space, $name)) {
                        continue;
                    }

                    $found ??= $space;
                    $names[] = Identifier::of($tool);
                }

                if ($found === null) {
                    return null;
                }

                return [
                    'name' => $found['name'],
                    ...(isset($found['description']) && $found['description'] !== null && $found['description'] !== '' ? ['description' => $found['description']] : []),
                    ...(isset($found['instructions']) && $found['instructions'] !== null && $found['instructions'] !== '' ? ['instructions' => $found['instructions']] : []),
                    'tools' => $names,
                ];
            },
            'models.getModelsOfType' => static fn (array $args): array => array_map($modelInfo, $modelsOfType($toModelType($args[0] ?? null), $toProvider($args[1] ?? null))),
            'models.getAvailableOfType' => static fn (array $args): array => array_map($modelInfo, array_values(array_filter(
                $modelsOfType($toModelType($args[0] ?? null), $toProvider($args[1] ?? null)),
                static fn (Model|ImageModel|ClassifierModel $m): bool => $auth?->canUseModel($m) ?? false,
            ))),
            'models.getModelOfType' => static function (array $args) use ($toModelType, $modelInfo, $describeValue): ?array {
                [$type, $provider, $id] = [$args[0] ?? null, $args[1] ?? null, $args[2] ?? null];

                if (!is_string($provider) || !is_string($id)) {
                    throw new RuntimeException('$models->getModelOfType($type, $provider, $id) expects three strings, got (' . implode(', ', array_map($describeValue, $args)) . '). The provider and the id are separate arguments, for example $models->getModelOfType("classifier", "typesafe", "jev-latest").');
                }

                $model = Models::findOfType($toModelType($type), $provider, $id);

                return $model === null ? null : $modelInfo($model);
            },
            'models.classify' => static fn (array $args, AbortSignal $callSignal): array => $runModelCall(
                '$models->classify',
                ModelType::Classifier,
                $args,
                $checkClassifierContext,
                static fn (ClassifierModel $model, ClassifierContext $context): ClassifierResult => Models::classify($model, $context, new ClassifierOptions(signal: $callSignal, apiKey: $auth?->apiKey($model->provider))),
            ),
            'models.generateImages' => static fn (array $args, AbortSignal $callSignal): array => $runModelCall(
                '$models->generateImages',
                ModelType::Image,
                $args,
                // The context first, then the options, as upstream checks them.
                static fn (mixed $context): array => [$checkImagesContext($context), $checkImagesOptions($args[2] ?? null)],
                static function (ImageModel $model, array $checked) use (&$generatedImages, $callSignal, $auth): AssistantImages {
                    [$context, $options] = $checked;
                    $result = Models::generateImages($model, $context, new ImagesOptions(...[...$options, 'signal' => $callSignal, 'apiKey' => $auth?->apiKey($model->provider)]));
                    $generatedImages += count(array_filter($result->output, static fn ($block): bool => $block instanceof ImageContent));

                    return $result;
                },
            ),
        ];

        // `load()` sees the `codemode-store` entries on the branch, applied from the root.
        $store = [];

        foreach ($ctx->sessionManager?->getBranch() ?? [] as $entry) {
            $note = $entry->message;
            if (!$note instanceof CustomEntry || $note->customType !== $storeEntryType) {
                continue;
            }
            $data = $note->data;

            if (!is_array($data)) {
                continue;
            }

            foreach ($data['delete'] ?? [] as $key) {
                unset($store[$key]);
            }

            foreach ($data['set'] ?? [] as $key => $value) {
                $store[$key] = $value;
            }
        }

        $sandbox = new CodemodeSandbox($sandboxTools, $globals, isset($source->options['timeoutMs']) ? $source->options['timeoutMs'] / 1000 : null);
        $result = $sandbox->execute($source->code, $signal, $store);

        foreach ($calls as &$call) {
            if ($call['status'] === 'running') {
                $call['status'] = 'cancelled';
            }
        }

        unset($call);

        $scriptOutput = $result['output'];

        if ($result['ok']) {
            $writes = $result['storeWrites'];

            if ($writes['set'] !== [] || $writes['delete'] !== []) {
                $pig->appendEntry($storeEntryType, ['set' => $writes['set'], 'delete' => $writes['delete']]);
            }

            // A returned value is appended like `text()`.
            if (($result['value'] ?? null) !== null) {
                $value = $result['value'];
                $scriptOutput[] = ['type' => 'text', 'text' => is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
            }
        }

        // Upstream's `formatOutput()`: lay the output out so the model can tell items apart,
        // since providers join adjacent text blocks with a newline or with nothing. With more than
        // one text item (`text()` or the returned value) each starts with a `==> text N/M <==`
        // line, and what `echo` wrote follows everything else in one `<console_output>` block.
        $total = count(array_filter($scriptOutput, static fn (array $i): bool => $i['type'] === 'text' && !($i['console'] ?? false)));
        $items = [];
        $consoleLines = [];
        $index = 0;

        foreach ($scriptOutput as $item) {
            if ($item['type'] === 'image') {
                $items[] = $item;
            } elseif ($item['console'] ?? false) {
                $consoleLines[] = $item['text'];
            } else {
                $index++;
                $items[] = ['type' => 'text', 'text' => $total > 1 ? "==> text {$index}/{$total} <==\n{$item['text']}" : $item['text']];
            }
        }

        if ($consoleLines !== []) {
            $items[] = ['type' => 'text', 'text' => "<console_output>\n" . implode("\n", $consoleLines) . "\n</console_output>"];
        }

        if (!$result['ok']) {
            $error = $result['error'];
            $head = match ($error['kind'] ?? 'script') {
                'timeout' => "Script timed out: {$error['message']}",
                'aborted' => "Script aborted: {$error['message']}",
                'memory' => "Script ran out of memory: {$error['message']}",
                'sandbox' => "Script sandbox failed: {$error['message']}",
                default => $error['stack'] ?? (($error['name'] ?? 'Error') . ': ' . $error['message']),
            };
            $summary = $calls === []
                ? 'No tool calls were made.'
                : 'Tool calls made before the failure (they are not undone): ' . implode(', ', array_map(static fn (array $c): string => "{$c['name']} ({$c['status']})", $calls));
            $items[] = ['type' => 'text', 'text' => "Script error:\n{$head}\n\n{$summary}"];
        }

        if ($generatedImages > 0 && array_filter($items, static fn (array $i): bool => $i['type'] === 'image') === []) {
            $items[] = ['type' => 'text', 'text' => "Note: \$models->generateImages() returned {$generatedImages} image" . ($generatedImages === 1 ? '' : 's') . " that the script did not show. Show each image block of \$result['output'] with image(\$block)."];
        }

        // Upstream's `joinAdjacentText()`: adjacent text items become one, each part on its own line.
        // The separator check looks at the last non-empty part, not the joined text, and the parts
        // are joined once: rebuilding the growing text on every item is quadratic (#10678).
        $joinAdjacentText = static function (array $items): array {
            $joined = [];
            $parts = [];
            $lastPart = '';
            $flush = static function () use (&$joined, &$parts, &$lastPart): void {
                if ($parts !== []) {
                    $joined[] = ['type' => 'text', 'text' => implode('', $parts)];
                }

                $parts = [];
                $lastPart = '';
            };

            foreach ($items as $item) {
                if ($item['type'] !== 'text') {
                    $flush();
                    $joined[] = $item;

                    continue;
                }

                if ($lastPart !== '' && !str_ends_with($lastPart, "\n")) {
                    $parts[] = "\n";
                    $lastPart = "\n";
                }

                $parts[] = $item['text'];

                if ($item['text'] !== '') {
                    $lastPart = $item['text'];
                }
            }

            $flush();

            return $joined;
        };
        $items = $joinAdjacentText($items);

        // The token budget: when the text exceeds it, keep the start and the end and save the whole.
        $maxTokens = $source->options['maxOutputTokens'] ?? $defaultMaxOutputTokens;
        $texts = array_map(static fn (array $i): string => $i['text'], array_values(array_filter($items, static fn (array $i): bool => $i['type'] === 'text')));
        $combined = implode("\n", $texts);
        $budget = $maxTokens * $charsPerToken;
        $fullOutputPath = null;

        if ($texts !== [] && strlen($combined) > $budget) {
            [$cut, $removed] = \PigMcp\McpTools::truncateMiddle($combined, $budget);
            $text = 'Warning: truncated output (original token count: ' . (int) ceil(strlen($combined) / $charsPerToken) . ")\nTotal output lines: " . (substr_count($combined, "\n") + 1) . "\n\n{$cut}";

            try {
                $fullOutputPath = \PigMcp\McpTools::saveToTempFile($combined, '.txt');
                $text .= "\n\n[Full output: {$fullOutputPath} (read with offset/limit)]";
            } catch (\Throwable $error) {
                $text .= "\n\n[Could not save the full output: {$error->getMessage()}]";
            }

            $items = [['type' => 'text', 'text' => $text], ...array_values(array_filter($items, static fn (array $i): bool => $i['type'] === 'image'))];
        }

        // Every image the script showed is saved to a file, and a line naming the file goes in
        // front of it — upstream's `saveImages()`. The model sees the picture and has no other way
        // to reach its bytes: a script cannot write a file, and `write` takes text. After the
        // truncation, so a path is never cut. An image shown twice is saved once.
        $saved = [];
        $withPaths = [];

        foreach ($items as $item) {
            if ($item['type'] === 'image') {
                $bytes = base64_decode($item['data'], true);
                $kind = $item['mimeType'] . ', ' . Truncate::size($bytes === false ? 0 : strlen($bytes));
                $extension = $imageExtensions[$item['mimeType']] ?? null;

                if ($extension === null) {
                    throw new AgentError("No file extension for image type {$item['mimeType']}");
                }

                // A failed write (disk full, an unwritable temp dir) must not discard the result
                // of a script whose tool calls already ran, so it becomes the label.
                $saved[$item['data']] ??= (static function () use ($bytes, $extension, $kind): string {
                    $path = sys_get_temp_dir() . '/pig-codemode-' . bin2hex(random_bytes(8)) . $extension;
                    // `file_put_contents` warns as well as answering false, and the warning is the
                    // only place the reason appears.
                    $reason = null;
                    set_error_handler(static function (int $no, string $message) use (&$reason): bool {
                        $reason = $message;

                        return true;
                    });

                    try {
                        $written = $bytes !== false && file_put_contents($path, $bytes) !== false;
                    } finally {
                        restore_error_handler();
                    }

                    if (!$written) {
                        return "[Image ({$kind}) could not be saved: " . ($reason ?? "could not write {$path}") . ']';
                    }

                    chmod($path, 0600);

                    return "[Image saved to {$path} ({$kind})]";
                })();
                $withPaths[] = ['type' => 'text', 'text' => $saved[$item['data']]];
            }

            $withPaths[] = $item;
        }

        $items = $joinAdjacentText($withPaths);

        $content = [new TextContent(($result['ok'] ? 'Script completed' : 'Script failed') . "\nWall time " . number_format(microtime(true) - $startedAt, 1) . " seconds\nOutput:\n")];

        foreach ($items as $item) {
            $content[] = $item['type'] === 'image' ? new ImageContent($item['data'], $item['mimeType']) : new TextContent($item['text']);
        }

        $details = ['calls' => $calls];

        if ($fullOutputPath !== null) {
            $details['fullOutputPath'] = $fullOutputPath;
        }

        // The `models.*` usage, and what nested tools spent, goes on the result itself, where the
        // session bills it — upstream's `usage` on the result; the call rows carry each call's
        // cost for the renderer, and `details.usage` is the same sum for the RPC port.
        if ($modelUsage !== null) {
            $details['usage'] = MessageJson::encodeUsage($modelUsage);
        }

        if (!$result['ok']) {
            throw new AgentError(implode("\n", array_map(static fn ($b) => $b instanceof TextContent ? $b->text : '[image]', $content)), $details, usage: $modelUsage);
        }

        return new AgentToolResult($content, $details, $modelUsage);
    };

    // ---- drawing --------------------------------------------------------------------------------

    // Upstream's `extensions/codemode/renderer.ts`.
    $codePreviewLines = 10;
    $callPreviewCount = 8;
    $outputPreviewLines = 5;
    $expandKey = \Pig\CodingAgent\Keybindings::load()->keyText('app.tools.expand');
    $expandHint = static fn (Theme $theme, int $hidden, string $noun): string => $theme->fg('muted', "... ({$hidden} more {$noun},")
        . ' ' . $theme->fg('dim', $expandKey) . $theme->fg('muted', ' to expand)');
    // Cents for larger amounts, two significant digits for the fractions of a cent classifier calls cost.
    $formatCost = static fn (float $cost): string => '$' . ($cost >= 0.01 ? number_format($cost, 2, '.', '') : sprintf('%.' . max(0, 1 - (int) floor(log10($cost))) . 'f', $cost));

    // Progress, timer ticks and expanding redraw the call, so the script's highlighting is reused —
    // upstream's per-row `scriptHighlighter`; a renderer here has no per-row state, and the row that
    // redraws is the running one.
    $scriptHighlighter = new CodeHighlighter();

    // A collapsed preview is cut by *visual* lines — upstream's `VisualLinePreview`, `keep: "start"`
    // — because a script's output is often one long JSON line, which a logical-line cut would
    // let wrap across the whole screen. `BashOutputComponent` is that preview here.
    $preview = static fn (string $text, int $rows, Theme $theme): \Pig\CodingAgent\Interactive\BashOutputComponent => (static function () use ($text, $rows, $theme, $expandHint): \Pig\CodingAgent\Interactive\BashOutputComponent {
        $component = new \Pig\CodingAgent\Interactive\BashOutputComponent($rows, static fn (int $hidden): string => $expandHint($theme, $hidden, 'lines'), keep: 'start');
        $component->setText($text);

        return $component;
    })();

    $renderCall = static function (array $args, Theme $theme, ?ToolRenderResultOptions $options = null) use ($codePreviewLines, $scriptHighlighter, $preview): \Pig\Tui\Component {
        $code = $args['code'] ?? '';
        $title = $theme->fg('toolTitle', \Pig\Tui\Style::bold('codemode'));

        if (!is_string($code)) {
            return new Text($title . ' ' . $theme->fg('error', '[invalid arg]'), 0, 0);
        }

        $component = new \Pig\Tui\Container();
        $component->addChild(new Text($title, 0, 0));

        if ($code !== '') {
            $highlighted = implode("\n", $scriptHighlighter->highlight(str_replace("\t", '    ', rtrim(str_replace("\r", '', $code))), 'php'));
            $component->addChild(($options?->expanded ?? false) ? new Text($highlighted, 0, 0) : $preview($highlighted, $codePreviewLines, $theme));
        }

        return $component;
    };

    $renderResult = static function (AgentToolResult $result, ToolRenderResultOptions $options, Theme $theme) use ($callPreviewCount, $outputPreviewLines, $expandKey, $formatCost, $preview): \Pig\Tui\Component {
        // Each part with a blank line above it, as upstream's `Spacer(1)` before each.
        $component = new \Pig\Tui\Container();
        $sections = [];
        $calls = is_array($result->details['calls'] ?? null) ? $result->details['calls'] : [];

        if ($calls !== []) {
            $shown = $options->expanded ? $calls : array_slice($calls, -$callPreviewCount);
            $lines = [];

            foreach ($shown as $call) {
                $icon = match ($call['status']) {
                    'running' => $theme->fg('warning', '…'),
                    'ok' => $theme->fg('success', '✓'),
                    'error' => $theme->fg('error', '✗'),
                    default => $theme->fg('muted', '⊘'),
                };
                $args = !$options->expanded && mb_strlen($call['args']) > 80 ? mb_substr($call['args'], 0, 77) . '...' : $call['args'];
                $line = "{$icon} " . $theme->fg('toolTitle', $call['name']) . ($args !== '' ? ' ' . $theme->fg('muted', $args) : '');

                if (isset($call['durationMs'])) {
                    $line .= ' ' . $theme->fg('dim', $call['durationMs'] < 1000 ? round($call['durationMs']) . 'ms' : number_format($call['durationMs'] / 1000, 1) . 's');
                }

                if (!empty($call['cost'])) {
                    $line .= ' ' . $theme->fg('dim', $formatCost((float) $call['cost']));
                }

                if ($options->expanded && isset($call['error'])) {
                    $line .= "\n    " . $theme->fg('error', str_replace("\n", "\n    ", $call['error']));
                }

                $lines[] = $line;
            }

            if (count($shown) < count($calls)) {
                array_unshift($lines, $theme->fg('muted', '... (' . (count($calls) - count($shown)) . ' earlier calls,')
                    . ' ' . $theme->fg('dim', $expandKey) . $theme->fg('muted', ' to expand)'));
            }

            // Collapsed rows hide earlier calls, so the total covers every call.
            $priced = array_filter($calls, static fn (array $call): bool => !empty($call['cost']));

            if (count($priced) > 1) {
                $lines[] = $theme->fg('muted', 'Model calls: ' . $formatCost(array_sum(array_map(static fn (array $call): float => (float) $call['cost'], $priced))));
            }

            $sections[] = implode("\n", $lines);
        }

        if (!$options->partial) {
            $texts = [];

            foreach ($result->content as $index => $block) {
                // Drop the "Script completed\nWall time ...\nOutput:\n" header.
                if ($index === 0 && $block instanceof TextContent && preg_match('/^Script (completed|failed)\nWall time [\d.]+ seconds\nOutput:\n$/', $block->text) === 1) {
                    continue;
                }

                $texts[] = $block instanceof TextContent ? $block->text : '[image]';
            }

            $output = trim(implode("\n", $texts));

            if ($output !== '') {
                $colour = $options->isError ? 'error' : 'toolOutput';
                $styled = implode("\n", array_map(static fn (string $l): string => $theme->fg($colour, $l), explode("\n", str_replace("\t", '    ', $output))));

                if ($options->expanded) {
                    $sections[] = $styled;
                } else {
                    // Limit wrapped lines, not logical ones: script output is often one long JSON line.
                    $sections[] = $preview($styled, $outputPreviewLines, $theme);
                    // The collapsed preview hides the truncation notice at the end, so name the file here.
                    $fullOutputPath = $result->details['fullOutputPath'] ?? null;

                    if (is_string($fullOutputPath) && $fullOutputPath !== '') {
                        $sections[] = [$theme->fg('muted', "Full output: {$fullOutputPath}")];
                    }
                }
            }
        }

        if ($options->timer !== null) {
            $sections[] = $theme->fg('muted', $options->timer);
        }

        foreach ($sections as $section) {
            // A plain string is a part of its own, with the blank line above it; a one-element list is
            // a line that follows the part before it without one (upstream adds "Full output" straight
            // under the preview).
            if (is_array($section)) {
                $component->addChild(new Text($section[0], 0, 0));

                continue;
            }

            $component->addChild(new \Pig\Tui\Components\Spacer(1));
            $component->addChild($section instanceof \Pig\Tui\Component ? $section : new Text($section, 0, 0));
        }

        return $component;
    };

    // ---- registering ----------------------------------------------------------------------------

    /**
     * Upstream's `prepareCodemodeLoadout()`: in `on` mode the declared tools that are callable say
     * how a script calls them, and codemode lists the callable tools that are not `direct`; in
     * `only` mode codemode lists every callable tool and the declarations of the active `direct`
     * ones are hidden, so the model reaches them through scripts alone. The loadout is kept
     * here, which is how a hidden tool is still reachable.
     */
    $prepareLoadout = static function (\Pig\CodingAgent\Tools\LoadoutView $loadout) use (&$view, $mode, $describe, $describeScriptCall): array {
        $view = $loadout;
        $callable = [];

        foreach ($loadout->callable as $tool) {
            if ($tool->definition()->name !== CodemodeDescription::TOOL_NAME) {
                $callable[$tool->definition()->name] = true;
            }
        }

        $descriptions = [];
        $hidden = [];

        foreach ($loadout->declared as $tool) {
            $name = $tool->definition()->name;

            if (!isset($callable[$name])) {
                continue;
            }

            if ($mode() === 'on') {
                $descriptions[$name] = $describeScriptCall($tool);
            } elseif ($loadout->exposure($name) === 'direct') {
                $hidden[] = $name;
            }
        }

        $descriptions[CodemodeDescription::TOOL_NAME] = $describe($mode());

        return ['descriptions' => $descriptions, 'hiddenDeclarations' => $hidden];
    };

    $tool = new ToolDefinition(
        name: CodemodeDescription::TOOL_NAME,
        label: 'codemode',
        // Replaced through `prepareLoadout` with the declarations of the callable tools.
        description: CodemodeDescription::build([]),
        parameters: [
            'type' => 'object',
            'properties' => ['code' => ['type' => 'string', 'description' => 'Raw PHP source. Top-level return works. May start with a `// @options: {"max_output_tokens": 1000}` line.']],
            'required' => ['code'],
        ],
        execute: $execute,
        renderCall: $renderCall,
        renderResult: $renderResult,
        promptSnippet: CodemodeDescription::PROMPT_SNIPPET,
        promptGuidelines: [CodemodeDescription::PROMPT_GUIDELINE],
        // A capable model writes the script as raw text instead of a JSON-escaped string.
        constrainedSampling: ['type' => 'grammar', 'variants' => ['openai_lark' => Source::GRAMMAR]],
        prepareLoadout: $prepareLoadout,
        defaultActive: false,
        reachesTools: static fn (array $input): string|array => CodemodeDescription::scriptReach($input['code'] ?? null),
        // Scripts must not start other scripts.
        exposure: 'model-only',
    );
    $pig->registerTool($tool);

    // The settings (`codemode.mode`, `codemode.inlineBudget`) are the session's: registering the
    // tool again has the loadout applied again, so `prepareLoadout` answers with them. Codemode
    // does not activate itself; the MCP extension activates it when MCP tools are only reachable
    // from scripts, as upstream's does.
    $pig->on('session_start', static function ($event, ExtensionContext $ctx) use ($pig, $tool, &$settings): void {
        $settings = $ctx->session?->settings();

        if ($ctx->session !== null) {
            $pig->registerTool($tool);
        }
    });
};

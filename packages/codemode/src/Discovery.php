<?php

declare(strict_types=1);

namespace Pig\Codemode;

/**
 * Tool discovery for codemode — upstream's `discovery.ts` (pi-codemode 1.9.0): what the model is
 * told up front (the tool's description and the `codemode` prompt section listing namespaces),
 * and the answers of the discovery globals over one catalog of tools and namespaces. `api(...)` is
 * the one scripts are told about; `search_tools()`, `describe_tool()` and `describe_namespace()`
 * keep answering for scripts written against them.
 *
 * `api()` answers in the notation `Declarations` uses, PHP with PHPStan array shapes, where
 * upstream answers in compact TypeScript: one line per tool, parameter notes as `/* ... *\/`
 * comments, the first sentence of a description in lists and the whole description when a tool
 * is asked for by name. A namespace too large to show whole is shown as an index of its tool names.
 *
 * A catalog is `['tools' => [tool, ...], 'namespaces' => [namespace, ...]]`: a tool is a
 * declaration (`name`, `description`, `inputSchema`, `outputSchema`?) with the name of its
 * `namespace`, a namespace is `name` with `description`, `instructions` and `aliases`, all
 * optional.
 *
 * @phpstan-type CatalogTool array{name: string, description?: ?string, inputSchema?: mixed, outputSchema?: mixed, namespace?: ?string}
 * @phpstan-type CatalogNamespace array{name: string, description?: ?string, instructions?: ?string, aliases?: list<string>}
 * @phpstan-type Catalog array{tools: list<CatalogTool>, namespaces: list<CatalogNamespace>}
 */
final class Discovery
{
    /** The discovery globals `discover()` answers — upstream's `DISCOVERY_GLOBALS`, pig's spellings. */
    public const array GLOBALS = ['api', 'search_tools', 'describe_tool', 'describe_namespace'];

    /**
     * Upstream's `CODEMODE_DESCRIPTION`: the codemode tool's description, the same for every
     * conversation — the script environment and `api()`. The host adds its extras and lists the
     * tools in the `codemode` prompt section (`section()`).
     */
    public const string DESCRIPTION = <<<'TEXT'
        Run PHP in a sandbox: the input is the raw body of a function (no `<?php`, JSON or code fence). Tools are `$tools->name([...args])`: the tools you are offered, and the tools and namespaces in the `codemode` section. Calls answer arrays (JSON values), or a string for tools without an output type, and throw on failure, unless a tool with an output type answers with a value reporting it (check its fields). Only what you `return` or `text()` comes back, so filter, join and count inside the script.
        Before first use, `return api(...)` shows APIs: a namespace (signatures, or its tool names when it is large), tools by name (with their whole documentation), or `['query' => 'what you want to do', 'namespace' => ...]` to search. Ask for everything you need in one call; "…" marks text cut short.
        Also: `echo`, `image($dataUrlOrImageBlock)`, `exit_script()` (not `exit`), `parallel([fn () => ..., ...])` and `parallel_settled([...])` to run calls at once, `store($key, $value)`/`load($key)` across calls, an optional first line `// @options: {"max_output_tokens": 10000, "timeout_ms": 60000}`.
        TEXT;

    /** Results of `search_tools()` unless it says `limit`. */
    private const int DEFAULT_SEARCH_LIMIT = 8;

    /** Characters per token when estimating the cost of a declaration in the `codemode` section. */
    private const int CHARS_PER_TOKEN = 4;

    /**
     * Characters of the namespace lines together. "Descriptions shrink evenly to fit, as the coding
     * agent's MCP server list does, so hundreds of namespaces do not flood the prompt; names are
     * always listed."
     */
    private const int NAMESPACE_LINES_CHARS = 4096;

    /** "Tools a bare name may mean (`get_me` for `mcp__github__get_me`) are listed up to this many." */
    private const int MAX_NAME_MATCHES = 5;

    /** Results of an `api()` search unless it says `limit`. */
    public const int API_SEARCH_LIMIT = 6;

    /**
     * Answer a call of discovery global `$global` with the script's arguments. Throws
     * `\InvalidArgumentException` for invalid arguments.
     *
     * @param Catalog     $catalog
     * @param list<mixed> $args
     */
    public static function discover(array $catalog, string $global, array $args): mixed
    {
        return match ($global) {
            'api' => self::answerApi($catalog, self::flat($args)),
            'search_tools' => self::searchTools($catalog, $args),
            'describe_tool' => self::describeTool($catalog, $args[0] ?? null),
            'describe_namespace' => self::describeNamespace($catalog, $args[0] ?? null),
            default => throw new \InvalidArgumentException("{$global}() is not a discovery global"),
        };
    }

    /**
     * Upstream's `codemodeSection()`: the `codemode` prompt section — the names of the catalog's
     * tools without a namespace, then its namespaces by name, one line each with its description.
     * Declarations follow (tools without a namespace first, then each namespace's under its line)
     * as far as `$budget` (estimated tokens) allows, and always for the tools in `$inline`; a tool
     * shown with its declaration is not named. Null when the catalog is empty.
     *
     * @param Catalog            $catalog
     * @param array<string, true> $inline tool names shown with their declarations whatever the budget
     */
    public static function section(array $catalog, int $budget, array $inline = []): ?string
    {
        if ($catalog['tools'] === [] && $catalog['namespaces'] === []) {
            return null;
        }

        $namespaces = $catalog['namespaces'];
        usort($namespaces, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        $ungrouped = [];
        $groups = [];

        foreach ($namespaces as $namespace) {
            $groups[$namespace['name']] = [];
        }

        foreach ($catalog['tools'] as $tool) {
            $id = Identifier::of($tool['name']);
            $heading = $id === $tool['name'] ? "### `{$id}`" : "### `{$id}` (`{$tool['name']}`)";
            $text = $heading . "\n" . trim(Declarations::sample($tool));
            $entry = ['name' => $tool['name'], 'text' => $text, 'cost' => (int) ceil(strlen($text) / self::CHARS_PER_TOKEN)];
            $namespace = $tool['namespace'] ?? null;

            if ($namespace !== null && isset($groups[$namespace])) {
                $groups[$namespace][] = $entry;
            } else {
                $ungrouped[] = $entry;
            }
        }

        $budgeted = array_map(
            static fn (array $entries): array => array_values(array_filter($entries, static fn (array $e): bool => !isset($inline[$e['name']]))),
            [$ungrouped, ...array_values($groups)],
        );
        $shown = self::selectDeclarations($budgeted, $budget) + $inline;
        $declarations = static function (array $entries) use ($shown): array {
            $out = [];

            foreach ($entries as $entry) {
                if (isset($shown[$entry['name']])) {
                    $out[] = "\n{$entry['text']}\n";
                }
            }

            return $out;
        };

        $lines = $declarations($ungrouped);
        $unlisted = array_values(array_filter($ungrouped, static fn (array $e): bool => !isset($shown[$e['name']])));

        if ($unlisted !== []) {
            $lines[] = 'Tools scripts can call: ' . implode(', ', array_map(static fn (array $e): string => Identifier::of($e['name']), $unlisted));
        }

        if ($namespaces !== []) {
            $lines[] = 'Namespaces of tools scripts can call; a namespace is not a tool, api("<namespace>") shows its tools:';
        }

        // Each description also takes a ": " separator.
        $names = array_sum(array_map(static fn (array $namespace): int => strlen($namespace['name']) + 3, $namespaces));
        $perLine = intdiv(self::NAMESPACE_LINES_CHARS - $names, max(count($namespaces), 1)) - 2;

        foreach ($namespaces as $namespace) {
            $whole = trim((string) preg_replace('/\s+/u', ' ', trim((string) ($namespace['description'] ?? ''))));
            $summary = mb_strlen($whole) <= $perLine ? $whole : ($perLine > 1 ? rtrim(mb_substr($whole, 0, $perLine - 1)) . '…' : '');
            $lines[] = "- {$namespace['name']}" . ($summary !== '' ? ": {$summary}" : '');
            array_push($lines, ...$declarations($groups[$namespace['name']]));
        }

        return implode("\n", $lines);
    }

    /**
     * Upstream's `searchCatalog()`: the `$limit` best matches for `$query` among the catalog's
     * tools, best first (BM25 over names, descriptions, parameters and namespace text), among the
     * tools of `$within` when given. "Within one namespace its text is left out: every candidate
     * shares it, so its words would match every tool instead of telling them apart."
     *
     * @param Catalog                     $catalog
     * @param list<CatalogNamespace>|null $within
     * @return list<CatalogTool>
     */
    public static function searchCatalog(array $catalog, string $query, int $limit, ?array $within = null): array
    {
        $namespaces = array_column($catalog['namespaces'], null, 'name');
        $names = $within === null ? null : array_flip(array_column($within, 'name'));
        $pool = [];
        $documents = [];

        foreach ($catalog['tools'] as $tool) {
            $namespace = $tool['namespace'] ?? null;

            if ($names !== null && ($namespace === null || !isset($names[$namespace]))) {
                continue;
            }

            $pool[$tool['name']] = $tool;
            $space = $names === null && $namespace !== null ? ($namespaces[$namespace] ?? null) : null;
            $documents[] = ToolSearch::document(
                $tool['name'],
                $tool,
                $space['name'] ?? null,
                $space === null ? null : trim(($space['description'] ?? '') . ' ' . ($space['instructions'] ?? '')),
            );
        }

        return array_map(static fn (array $match): array => $pool[$match['name']], ToolSearch::rank($query, $documents, $limit));
    }

    /**
     * "A name as models write it: lowercase, `.` and `/` as `__`, other characters invalid in
     * identifiers as `_`, without a leading `mcp__`. `GitHub`, `mcp__github` and `github` are one
     * name; `github.get_me` is `github__get_me`." `->` is a separator too: a PHP script writes
     * `github->get_me`.
     */
    public static function looseName(string $name): string
    {
        $joined = (string) preg_replace('/->|[.\/]/', '__', trim($name));

        return (string) preg_replace('/^mcp__/', '', strtolower(Identifier::of($joined)));
    }

    /**
     * The namespaces `$name` names, in any spelling (see `looseName()`), by their name or an alias.
     *
     * @param Catalog $catalog
     * @return list<CatalogNamespace>
     */
    public static function findNamespaces(array $catalog, string $name): array
    {
        $wanted = self::looseName($name);

        return array_values(array_filter($catalog['namespaces'], static function (array $namespace) use ($wanted): bool {
            foreach ([$namespace['name'], ...($namespace['aliases'] ?? [])] as $alias) {
                if (self::looseName($alias) === $wanted) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * "The tools `name` names: the tool it names by its full name in any spelling (`notes.list`
     * for `notes__list`, the tool `tools.notes.list()` calls); else every tool it names with its
     * namespace in front (`billing.list_invoices` for `list_invoices` in namespace `billing`); else
     * tools whose name ends in `__<name>` (`get_me` for `mcp__github__get_me`), so a spelling that
     * fits several tools shows them all."
     *
     * @param Catalog $catalog
     * @return list<CatalogTool>
     */
    public static function findTools(array $catalog, string $name): array
    {
        $wanted = self::looseName($name);
        $named = array_values(array_filter($catalog['tools'], static fn (array $tool): bool => self::looseName($tool['name']) === $wanted));

        if ($named !== []) {
            return $named;
        }

        $prefixed = array_values(array_filter(
            $catalog['tools'],
            static fn (array $tool): bool => ($tool['namespace'] ?? null) !== null && $wanted === self::looseName($tool['namespace']) . '__' . self::looseName($tool['name']),
        ));

        if ($prefixed !== []) {
            return $prefixed;
        }

        return array_slice(array_values(array_filter($catalog['tools'], static fn (array $tool): bool => str_ends_with(self::looseName($tool['name']), "__{$wanted}"))), 0, self::MAX_NAME_MATCHES);
    }

    /**
     * @param Catalog $catalog
     * @return list<CatalogTool>
     */
    public static function toolsOf(array $catalog, string $namespace): array
    {
        return array_values(array_filter($catalog['tools'], static fn (array $tool): bool => ($tool['namespace'] ?? null) === $namespace));
    }

    public static function isRecord(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    /**
     * Upstream's `selectDeclarations()`: "in each round every group (tools without a namespace
     * first, then namespaces by name) places its cheapest remaining tool; a group whose next tool
     * does not fit drops out while the others continue. Every namespace is represented before any
     * namespace is complete."
     *
     * @param list<list<array{name: string, text: string, cost: int}>> $groups
     * @return array<string, true>
     */
    private static function selectDeclarations(array $groups, int $budget): array
    {
        $active = [];

        foreach ($groups as $entries) {
            usort($entries, static fn (array $a, array $b): int => $a['cost'] <=> $b['cost']);

            if ($entries !== []) {
                $active[] = $entries;
            }
        }

        $shown = [];
        $remaining = $budget;

        while ($active !== []) {
            $next = [];

            foreach ($active as $queue) {
                if ($queue[0]['cost'] > $remaining) {
                    continue;
                }

                $remaining -= $queue[0]['cost'];
                $shown[$queue[0]['name']] = true;
                array_shift($queue);

                if ($queue !== []) {
                    $next[] = $queue;
                }
            }

            $active = $next;
        }

        return $shown;
    }

    /**
     * Upstream's `args.flat()`: `api(['github', 'notes'])` is `api('github', 'notes')`.
     *
     * @param list<mixed> $args
     * @return list<mixed>
     */
    private static function flat(array $args): array
    {
        $out = [];

        foreach ($args as $arg) {
            if (is_array($arg) && $arg !== [] && array_is_list($arg)) {
                array_push($out, ...$arg);
            } else {
                $out[] = $arg;
            }
        }

        return $out;
    }

    /**
     * Upstream's `answerApi()`: "each argument is a namespace (its signatures, or an index of its
     * tools when large), a tool by name (its whole documentation), `{ query, namespace?, limit? }`
     * (a search), `{ namespace }` (the namespace), or a string that names nothing (a search for it)."
     *
     * @param Catalog     $catalog
     * @param list<mixed> $args
     */
    private static function answerApi(array $catalog, array $args): string
    {
        $answer = new DiscoveryAnswer($catalog);

        foreach ($args as $arg) {
            if (self::isRecord($arg)) {
                $query = is_string($arg['query'] ?? null) ? trim($arg['query']) : '';
                $namespace = is_string($arg['namespace'] ?? null) ? $arg['namespace'] : null;
                $limit = (is_int($arg['limit'] ?? null) || is_float($arg['limit'] ?? null)) && $arg['limit'] > 0 ? (int) ceil($arg['limit']) : self::API_SEARCH_LIMIT;

                if ($query !== '') {
                    $answer->search($query, $namespace, $limit);
                } elseif ($namespace !== null) {
                    $answer->namespace($namespace);
                } else {
                    $answer->line("// api() takes tool and namespace names, ['query' => ..., 'namespace' => ..., 'limit' => ...] and ['namespace' => ...]");
                }

                continue;
            }

            $name = is_string($arg) ? $arg : (string) json_encode($arg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $namespaces = self::findNamespaces($catalog, $name);

            if ($namespaces !== []) {
                foreach ($namespaces as $namespace) {
                    $answer->namespaceView($namespace);
                }

                continue;
            }

            $tools = self::findTools($catalog, $name);

            if ($tools !== []) {
                $answer->tools($tools);
            } else {
                $answer->line("// no namespace or tool named \"{$name}\"; searching instead");
                $answer->search($name, null, self::API_SEARCH_LIMIT);
            }
        }

        return $answer->text();
    }

    /**
     * `search_tools($query, ['limit' => 8, 'namespace' => ...])`: the best matches, each with its
     * declaration.
     *
     * @param Catalog     $catalog
     * @param list<mixed> $args
     * @return list<array{name: string, description: string}>
     */
    private static function searchTools(array $catalog, array $args): array
    {
        $query = $args[0] ?? null;
        $options = is_array($args[1] ?? null) ? $args[1] : [];

        if (!is_string($query)) {
            throw new \InvalidArgumentException('search_tools() expects a query string');
        }

        $limit = $options['limit'] ?? self::DEFAULT_SEARCH_LIMIT;

        if (!is_int($limit) || $limit <= 0) {
            throw new \InvalidArgumentException('search_tools() limit must be a positive integer');
        }

        $namespace = $options['namespace'] ?? null;

        if ($namespace !== null && !is_string($namespace)) {
            throw new \InvalidArgumentException('search_tools() namespace must be a string');
        }

        return array_map(
            static fn (array $tool): array => ['name' => Identifier::of($tool['name']), 'description' => Declarations::sample($tool)],
            self::searchCatalog($catalog, $query, $limit, $namespace !== null && $namespace !== '' ? self::findNamespaces($catalog, $namespace) : null),
        );
    }

    /** @param Catalog $catalog */
    private static function describeTool(array $catalog, mixed $name): ?string
    {
        if (!is_string($name)) {
            throw new \InvalidArgumentException('describe_tool() expects a tool name');
        }

        foreach ($catalog['tools'] as $tool) {
            if ($tool['name'] === $name || Identifier::of($tool['name']) === $name) {
                return Declarations::sample($tool);
            }
        }

        return null;
    }

    /**
     * The namespace with its instructions and the identifiers of its tools, or null.
     *
     * @param Catalog $catalog
     * @return array{name: string, description?: string, instructions?: string, tools: list<string>}|null
     */
    private static function describeNamespace(array $catalog, mixed $name): ?array
    {
        if (!is_string($name)) {
            throw new \InvalidArgumentException('describe_namespace() expects a namespace name');
        }

        $id = Identifier::of($name);

        foreach ($catalog['namespaces'] as $namespace) {
            foreach ([$namespace['name'], ...($namespace['aliases'] ?? [])] as $alias) {
                if ($alias !== $name && Identifier::of($alias) !== $id) {
                    continue;
                }

                return [
                    'name' => $namespace['name'],
                    ...(($namespace['description'] ?? '') !== '' ? ['description' => (string) $namespace['description']] : []),
                    ...(($namespace['instructions'] ?? '') !== '' ? ['instructions' => (string) $namespace['instructions']] : []),
                    'tools' => array_map(static fn (array $tool): string => Identifier::of($tool['name']), self::toolsOf($catalog, $namespace['name'])),
                ];
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Pig\Codemode;

/**
 * One `api()` answer — upstream's `Answer` in `discovery.ts`: its blocks, the namespace headers
 * already shown, and the named types it declares.
 *
 * @phpstan-import-type Catalog from Discovery
 * @phpstan-import-type CatalogTool from Discovery
 * @phpstan-import-type CatalogNamespace from Discovery
 */
final class DiscoveryAnswer
{
    /** "Search results after this many are one line each." */
    private const int FULL_SEARCH_HITS = 2;

    /** "A namespace whose signatures are longer than this many characters is shown as an index of its tool names." */
    private const int NAMESPACE_BUDGET = 6000;

    /** "Namespace instructions longer than this are not shown in answers." */
    private const int INSTRUCTIONS_CHARS = 400;

    /** "A search hit's description up to this many characters is shown whole." */
    private const int HIT_DESCRIPTION_CHARS = 600;

    /** @var list<string> */
    private array $blocks = [];

    /** @var array<string, true> */
    private array $headers = [];

    private DiscoveryTypes $types;

    /** @param Catalog $catalog */
    public function __construct(private readonly array $catalog)
    {
        $this->types = new DiscoveryTypes();
    }

    public function line(string $text): void
    {
        $this->blocks[] = $text;
    }

    public function namespace(string $name): void
    {
        $namespaces = Discovery::findNamespaces($this->catalog, $name);

        if ($namespaces === []) {
            $this->line("// no namespace named \"{$name}\"");
        }

        foreach ($namespaces as $namespace) {
            $this->namespaceView($namespace);
        }
    }

    /**
     * "A namespace: whole documentation when it fits the budget, else its signatures, else an
     * index of its tools."
     *
     * @param CatalogNamespace $namespace
     */
    public function namespaceView(array $namespace): void
    {
        if ($this->fitting($namespace, 'full') || $this->fitting($namespace, 'summary')) {
            return;
        }

        $tools = Discovery::toolsOf($this->catalog, $namespace['name']);
        $header = $this->header($namespace['name']);
        $prefix = "{$namespace['name']}__";
        $names = array_map(static fn (array $tool): string => str_starts_with($tool['name'], $prefix) ? substr($tool['name'], strlen($prefix)) : $tool['name'], $tools);
        // "Spelled out, since models read `api("x", ...)` as a namespace followed by a tool, or by arguments."
        $everyPrefixed = array_filter($tools, static fn (array $tool): bool => !str_starts_with($tool['name'], $prefix)) === [];
        $called = $everyPrefixed ? ', called as $tools->' . Identifier::of($prefix) . '<name>([...args])' : '';
        $examples = array_map(static fn (string $name): string => self::json($name), array_slice($names, 0, 2));
        $this->blocks[] = implode("\n", array_filter([
            $header,
            '// ' . count($tools) . " tools{$called}. Signatures, several names at once: api(" . implode(', ', $examples) . '); '
                . "search: api(['query' => 'what you want to do', 'namespace' => '{$namespace['name']}']).",
            implode(', ', $names),
        ], static fn (string $part): bool => $part !== ''));
    }

    /**
     * Tools asked for by name, with their whole documentation, under their namespaces' headers.
     *
     * @param list<CatalogTool> $tools
     */
    public function tools(array $tools): void
    {
        $this->blocks[] = implode("\n", array_map(
            fn (array $tool): string => implode("\n", array_filter([$this->header($tool['namespace'] ?? null), $this->signature($tool, 'full', $this->types)], static fn (string $part): bool => $part !== '')),
            $tools,
        ));
    }

    /**
     * "The best matches: the first few as signatures, the rest one line each. Within namespaces
     * small enough to show whole, the namespaces with their whole documentation instead: as cheap,
     * and a first sentence can leave out what a call must get right."
     */
    public function search(string $query, ?string $namespace, int $limit): void
    {
        $within = $namespace === null ? null : Discovery::findNamespaces($this->catalog, $namespace);

        if ($within !== null && $within !== []) {
            $trial = new self($this->catalog);

            if (array_filter($within, static fn (array $candidate): bool => !$trial->fitting($candidate, 'full')) === []) {
                foreach ($within as $candidate) {
                    $this->fitting($candidate, 'full');
                }

                return;
            }
        }

        $where = $namespace === null ? '' : " in {$namespace}";
        $found = $within === [] || $query === '' ? [] : Discovery::searchCatalog($this->catalog, $query, $limit, $within);

        if ($found === []) {
            $this->line($within === [] ? "// no namespace named \"{$namespace}\"" : "// nothing matches \"{$query}\"{$where}");

            return;
        }

        $lines = ["// best matches for \"{$query}\"{$where}"];

        foreach ($found as $index => $tool) {
            $header = $index < self::FULL_SEARCH_HITS ? $this->header($tool['namespace'] ?? null) : '';

            if ($header !== '') {
                $lines[] = $header;
            }

            $lines[] = $index < self::FULL_SEARCH_HITS ? $this->signature($tool, 'hit', $this->types) : self::brief($tool);
        }

        if (count($found) > self::FULL_SEARCH_HITS) {
            $lines[] = '// full signatures: api("<name>")';
        }

        $this->blocks[] = implode("\n", $lines);
    }

    public function text(): string
    {
        return implode("\n\n", [...$this->types->declarations(), ...$this->blocks]);
    }

    /**
     * Adds the namespace's tools at `$detail` when they fit the budget; whether they did.
     *
     * @param CatalogNamespace $namespace
     */
    private function fitting(array $namespace, string $detail): bool
    {
        $types = $this->types->fork();
        $shown = isset($this->headers[$namespace['name']]);
        $tools = array_map(fn (array $tool): string => $this->signature($tool, $detail, $types), Discovery::toolsOf($this->catalog, $namespace['name']));
        $text = implode("\n", array_filter([$this->header($namespace['name']), ...$tools], static fn (string $part): bool => $part !== ''));

        if (strlen($text) > self::NAMESPACE_BUDGET) {
            if (!$shown) {
                unset($this->headers[$namespace['name']]);
            }

            return false;
        }

        $this->types = $types;
        $this->blocks[] = $text;

        return true;
    }

    /**
     * "`// <namespace>` and its instructions, the first time the answer mentions the namespace;
     * else empty. Long instructions are left to `describeNamespace()`."
     */
    private function header(?string $name): string
    {
        if ($name === null || isset($this->headers[$name])) {
            return '';
        }

        $this->headers[$name] = true;
        $instructions = null;

        foreach ($this->catalog['namespaces'] as $namespace) {
            if ($namespace['name'] === $name) {
                $instructions = $namespace['instructions'] ?? null;
            }
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $instructions));

        if ($text === '') {
            return "// {$name}";
        }

        if (mb_strlen($text) > self::INSTRUCTIONS_CHARS) {
            return "// {$name} (instructions: describe_namespace(\"{$name}\"))";
        }

        return "// {$name}\n// " . self::comment($text);
    }

    /**
     * "A tool as `api()` shows it: its description as comments, then the call. A summary shows the
     * description's first sentence, marked `…` when there is more, and outputs two levels deep; a
     * hit shows a short description whole."
     *
     * @param CatalogTool $tool
     */
    private function signature(array $tool, string $detail, DiscoveryTypes $types): string
    {
        $description = trim((string) ($tool['description'] ?? ''));
        $first = self::firstSentence($description);
        $whole = $detail === 'full' || ($detail === 'hit' && mb_strlen($description) <= self::HIT_DESCRIPTION_CHARS);
        $lines = $whole ? (preg_split('/\r?\n/', $description) ?: []) : [mb_strlen($first) < mb_strlen($description) ? "{$first} …" : $first];
        $typeDetail = $detail === 'full' ? 'full' : 'summary';
        $input = array_key_exists('inputSchema', $tool) && $tool['inputSchema'] !== null ? $types->render($tool['inputSchema'], $typeDetail, 'input') : 'array';
        // A tool without an output schema answers its text.
        $output = isset($tool['outputSchema']) ? $types->render($tool['outputSchema'], $typeDetail, 'output') : 'string';
        $comments = array_map(static fn (string $line): string => '// ' . self::comment($line), array_values(array_filter($lines, static fn (string $line): bool => trim($line) !== '')));

        return implode("\n", [...$comments, '$tools->' . Identifier::of($tool['name']) . "({$input} \$input): {$output};"]);
    }

    /**
     * "A search hit past the first few: `name(a, b?) — summary`."
     *
     * @param CatalogTool $tool
     */
    private static function brief(array $tool): string
    {
        $schema = Discovery::isRecord($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : [];
        $required = array_flip(array_filter(is_array($schema['required'] ?? null) ? $schema['required'] : [], 'is_string'));
        $properties = Discovery::isRecord($schema['properties'] ?? null) ? array_map('strval', array_keys($schema['properties'])) : [];
        $params = array_map(static fn (string $name): string => isset($required[$name]) ? $name : "{$name}?", $properties);

        return Identifier::of($tool['name']) . '(' . implode(', ', $params) . ') — ' . self::firstSentence(trim((string) ($tool['description'] ?? '')));
    }

    /** "The first sentence: up to the first period followed by whitespace, or the first line. "e.g." does not end it." */
    public static function firstSentence(string $text): string
    {
        return preg_match('/^(?:[^.\n]|\.(?=\S))*\.?/u', $text, $match) === 1 ? trim($match[0]) : trim($text);
    }

    /** "Text that cannot end a comment it is put in." */
    public static function comment(string $text): string
    {
        return str_replace('*/', '*\/', $text);
    }

    private static function json(string $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

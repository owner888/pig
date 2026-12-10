<?php

declare(strict_types=1);

namespace Pig\Codemode\Test;

use PHPUnit\Framework\TestCase;
use Pig\Codemode\Discovery;

/** Upstream's `discovery.test.ts` (pi-codemode 1.9.0), in pig's notation. */
final class DiscoveryTest extends TestCase
{
    /** @return array{tools: list<array<string, mixed>>, namespaces: list<array<string, mixed>>} */
    private static function catalog(): array
    {
        $content = ['title' => 'McpContent', 'type' => 'object', 'properties' => ['type' => ['enum' => ['text', 'image']], 'text' => ['type' => 'string']], 'required' => ['type']];
        $result = static fn (array $structured): array => ['type' => 'object', 'properties' => ['content' => ['type' => 'array', 'items' => $content], 'structuredContent' => $structured], 'required' => ['content']];

        return [
            'namespaces' => [
                ['name' => 'mcp__github', 'description' => 'GitHub', 'instructions' => 'Repositories are owner/name.'],
                ['name' => 'billing', 'description' => 'Invoices', 'aliases' => ['money']],
            ],
            'tools' => [
                [
                    'name' => 'mcp__github__get_release',
                    'namespace' => 'mcp__github',
                    'description' => 'Get the latest release of a repository. Drafts are left out.',
                    'inputSchema' => ['type' => 'object', 'properties' => ['repo' => ['type' => 'string', 'description' => 'Repository, e.g. octo/cat.']], 'required' => ['repo']],
                    'outputSchema' => $result(['type' => 'object', 'properties' => ['tag' => ['type' => 'string'], 'author' => ['type' => 'object', 'properties' => ['login' => ['type' => 'string']]]]]),
                ],
                [
                    'name' => 'mcp__github__list_issues',
                    'namespace' => 'mcp__github',
                    'description' => 'List issues of a repository.',
                    'inputSchema' => ['type' => 'object', 'properties' => ['repo' => ['type' => 'string'], 'state' => ['enum' => ['open', 'closed']]]],
                    'outputSchema' => $result(['type' => 'object', 'properties' => []]),
                ],
                [
                    'name' => 'list_invoices',
                    'namespace' => 'billing',
                    'description' => "List invoices of an account.\nPages hold 10; pass next_cursor for the next page.",
                    'inputSchema' => ['type' => 'object', 'properties' => ['account' => ['type' => 'string', 'description' => 'Account slug']], 'required' => ['account']],
                    'outputSchema' => ['type' => 'object', 'properties' => ['amount' => ['type' => 'integer', 'description' => 'Cents']]],
                ],
                ['name' => 'read', 'description' => 'Read a file.', 'inputSchema' => ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]]],
            ],
        ];
    }

    private static function api(mixed ...$args): string
    {
        return Discovery::discover(self::catalog(), 'api', $args);
    }

    public function testASmallNamespaceIsShownWholeUnderItsHeaderInAnySpelling(): void
    {
        $text = self::api('GitHub');

        $this->assertSame(self::api('mcp__github'), $text);
        $this->assertStringContainsString("// mcp__github\n// Repositories are owner/name.", $text);
        $this->assertStringContainsString('// Get the latest release of a repository. Drafts are left out.', $text);
        $this->assertStringContainsString(
            '$tools->mcp__github__get_release(array{repo: string /* Repository, e.g. octo/cat */} $input): array{content: list<McpContent>, structuredContent?: array{tag?: string, author?: array{login?: string}}};',
            $text,
        );
        $this->assertSame(1, substr_count($text, '/** @phpstan-type McpContent '), 'a titled type is declared once per answer');
        $this->assertStringContainsString('$tools->list_invoices(', self::api('money'));
    }

    public function testALargeNamespaceIsAnIndexOfItsToolNames(): void
    {
        $many = ['namespaces' => [['name' => 'big']], 'tools' => array_map(static fn (int $i): array => [
            'name' => "big__tool_{$i}",
            'namespace' => 'big',
            'description' => "Tool number {$i} does a thing with a long description of what exactly it does.",
            'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]],
        ], range(0, 299))];

        $this->assertStringStartsWith(
            "// big\n// 300 tools, called as \$tools->big__<name>([...args]). Signatures, several names at once: api(\"tool_0\", \"tool_1\"); search: api(['query' => 'what you want to do', 'namespace' => 'big']).\ntool_0, tool_1, ",
            Discovery::discover($many, 'api', ['big']),
        );
        $this->assertSame("// api() takes tool and namespace names, ['query' => ..., 'namespace' => ..., 'limit' => ...] and ['namespace' => ...]", Discovery::discover($many, 'api', [['tool' => 'tool_7']]));
        $this->assertStringContainsString('$tools->big__tool_7(', Discovery::discover($many, 'api', ['tool_7']));
    }

    public function testAToolByNameHasItsWholeDescriptionAndFieldNotes(): void
    {
        $text = self::api('billing.list_invoices');

        $this->assertSame(self::api('list_invoices'), $text);
        $this->assertSame($text, self::api('billing->list_invoices'), 'a PHP script writes the arrow');
        $this->assertStringContainsString("// List invoices of an account.\n// Pages hold 10; pass next_cursor for the next page.", $text);
        $this->assertStringContainsString('): array{amount?: int /* Cents */};', $text);
    }

    public function testATitledTypeIsNeverShownWithLessDetailThanAUseAsksFor(): void
    {
        $note = "The item's name, " . str_repeat('long ', 40) . 'end.';
        $item = ['title' => 'Item', 'type' => 'object', 'properties' => ['name' => ['type' => 'string', 'description' => $note]]];
        $shop = ['namespaces' => [], 'tools' => [['name' => 'shop_create', 'description' => 'Create an item.', 'inputSchema' => ['type' => 'object', 'properties' => ['item' => $item]]]]];

        // The search hit shows short notes; the tool asked for by name in the same answer shows them whole.
        $this->assertStringContainsString(substr($note, 0, -1) . ' */', Discovery::discover($shop, 'api', [['query' => 'create item'], 'shop_create']));
    }

    public function testAToolIsFoundByItsNameWithinItsNamespaceAndEveryToolASpellingFits(): void
    {
        $tool = static fn (string $name, string $namespace = 'notes'): array => ['name' => $name, 'namespace' => $namespace, 'description' => "{$name}."];
        $notes = ['namespaces' => [['name' => 'notes']], 'tools' => [$tool('notes__list'), $tool('notes__read')]];

        foreach (['notes.list', 'Notes/list', 'notes__list', 'list'] as $name) {
            $this->assertSame("// notes\n// notes__list.\n\$tools->notes__list(array \$input): string;", Discovery::discover($notes, 'api', [$name]), $name);
        }

        // "The tool a spelling names by its full name wins: `tools.notes.list()` calls `notes__list`, not `list`."
        $withList = Discovery::discover(['namespaces' => $notes['namespaces'], 'tools' => [...$notes['tools'], ['name' => 'list', 'description' => 'list.']]], 'api', ['notes.list']);
        $this->assertStringContainsString('$tools->notes__list(', $withList);
        $this->assertStringNotContainsString('$tools->list(', $withList);

        $shelves = ['namespaces' => [...$notes['namespaces'], ['name' => 'books']], 'tools' => [...$notes['tools'], $tool('books__list', 'books')]];
        $both = Discovery::discover($shelves, 'api', ['list']);
        $this->assertStringContainsString('$tools->notes__list(', $both, 'a bare name that fits tools of several namespaces shows them all');
        $this->assertStringContainsString('$tools->books__list(', $both);

        // "`_` is no separator: `notes.list` does not name `notes_list`."
        $this->assertStringContainsString('// no namespace or tool named "notes.list"', Discovery::discover(['namespaces' => $notes['namespaces'], 'tools' => [$tool('notes_list')]], 'api', ['notes.list']));
    }

    public function testASearchShowsTheFirstHitsAsSignaturesAndTheRestOneLineEach(): void
    {
        $text = self::api(['query' => 'repository issues release invoices file']);

        $this->assertStringContainsString('// best matches for "repository issues release invoices file"', $text);
        $this->assertStringContainsString('// full signatures: api("<name>")', $text);
        $this->assertMatchesRegularExpression('/\n\w+\([a-z?, ]*\) — /u', $text);
        $this->assertStringContainsString('// no namespace or tool named "latest release"; searching instead', self::api('latest release'));
        $this->assertSame(self::api('billing'), self::api(['namespace' => 'billing']));
        $this->assertSame(self::api('billing'), self::api(['query' => 'invoices', 'namespace' => 'billing']), 'a search within a namespace small enough to show whole shows it whole');
        $this->assertSame('// no namespace named "nope"', self::api(['query' => 'x', 'namespace' => 'nope']));
        $this->assertStringContainsString("// List invoices of an account.\n// Pages hold 10; pass next_cursor for the next page.", self::api(['query' => 'invoices account', 'limit' => 1]), "a search hit's short description is shown whole");
        $this->assertStringContainsString('structuredContent?: array{tag?: string, author?: array{…}}', self::api(['query' => 'latest release', 'limit' => 1]), 'outputs in search hits are outlined');
    }

    public function testASearchWithinANamespaceLeavesItsOwnTextOut(): void
    {
        // Every github tool shares the word "repositories" of the instructions; within the namespace it decides nothing.
        $found = Discovery::discover(self::catalog(), 'search_tools', ['drafts', ['namespace' => 'github']]);

        $this->assertSame(['mcp__github__get_release'], array_column($found, 'name'));
        $this->assertSame([], Discovery::discover(self::catalog(), 'search_tools', ['owner name', ['namespace' => 'github']]));
    }

    public function testTheOlderGlobalsKeepAnswering(): void
    {
        $this->assertStringContainsString('codemode tool declaration:', (string) Discovery::discover(self::catalog(), 'describe_tool', ['read']));
        $this->assertNull(Discovery::discover(self::catalog(), 'describe_tool', ['nope']));
        $this->assertSame(['name' => 'billing', 'description' => 'Invoices', 'tools' => ['list_invoices']], Discovery::discover(self::catalog(), 'describe_namespace', ['money']));

        $this->expectExceptionMessage('search_tools() expects a query string');
        Discovery::discover(self::catalog(), 'search_tools', [1]);
    }

    // ---- the `codemode` section: upstream's `codemodeSection()` --------------------------------

    /** @return array{tools: list<array<string, mixed>>, namespaces: list<array<string, mixed>>} */
    private static function sectionCatalog(): array
    {
        $tool = static fn (string $name, string $description, ?string $namespace = null): array => [
            'name' => $name,
            'description' => $description,
            'inputSchema' => ['type' => 'object', 'properties' => []],
            ...($namespace === null ? [] : ['namespace' => $namespace]),
        ];

        return [
            'tools' => [
                $tool('read_notes', 'Read notes.'),
                ...array_map(static fn (string $s): array => $tool("mcp__github__{$s}", "GitHub {$s}.", 'mcp__github'), ['a', 'b', 'c']),
                $tool('mcp__docs__search', 'Search docs.', 'mcp__docs'),
                $tool('mcp__docs__long', str_repeat('Long ', 200), 'mcp__docs'),
            ],
            'namespaces' => [
                ['name' => 'mcp__github', 'description' => 'GitHub server', 'instructions' => 'Long usage guide.'],
                ['name' => 'mcp__docs'],
            ],
        ];
    }

    public function testWithAZeroBudgetTheSectionNamesToolsAndNamespacesWithoutInstructions(): void
    {
        $this->assertSame(
            "Tools scripts can call: read_notes\nNamespaces of tools scripts can call; a namespace is not a tool, api(\"<namespace>\") shows its tools:\n- mcp__docs\n- mcp__github: GitHub server",
            Discovery::section(self::sectionCatalog(), 0),
        );
    }

    public function testTheBudgetIsFilledRoundRobinCheapestFirst(): void
    {
        // One small declaration per group, then one more: enough for four small ones, not the long one.
        $section = (string) Discovery::section(self::sectionCatalog(), 4 * 30);

        $this->assertStringContainsString('### `read_notes`', $section);
        $this->assertStringNotContainsString('Tools scripts can call:', $section);
        $this->assertStringContainsString("- mcp__docs\n\n### `mcp__docs__search`", $section);
        $this->assertStringNotContainsString('### `mcp__docs__long`', $section);
        $this->assertStringContainsString("- mcp__github: GitHub server\n\n### `mcp__github", $section);
    }

    public function testNamespaceDescriptionsAreShortenedToFitKeepingEveryName(): void
    {
        $many = ['tools' => [], 'namespaces' => array_map(static fn (int $i): array => ['name' => "ns{$i}", 'description' => str_repeat('x', 400)], range(0, 99))];
        $lines = array_slice(explode("\n", (string) Discovery::section($many, 0)), 1);

        $this->assertCount(100, $lines);
        $this->assertLessThanOrEqual(4096, mb_strlen(implode("\n", $lines)));
        $this->assertMatchesRegularExpression('/^- ns99: x+…$/u', $lines[99]);
    }

    public function testInlineToolsAreShownWhateverTheBudgetAndAnEmptyCatalogIsNothing(): void
    {
        $section = (string) Discovery::section(self::sectionCatalog(), 0, ['mcp__docs__long' => true]);

        $this->assertStringContainsString("- mcp__docs\n\n### `mcp__docs__long`", $section);
        $this->assertStringNotContainsString('### `mcp__docs__search`', $section);
        $this->assertNull(Discovery::section(['tools' => [], 'namespaces' => []], 1000));
    }
}

<?php

declare(strict_types=1);

namespace Pig\Codemode\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pig\Async\AbortController;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Codemode\Declarations;
use Pig\Codemode\Identifier;
use Pig\Codemode\QuoteInString;
use Pig\Codemode\ShellPromptVariable;
use Pig\Codemode\ShellVariableInString;
use Pig\Codemode\UnclosedHeredoc;
use Pig\Codemode\CodemodeSandbox;
use Pig\Codemode\DisabledFunction;
use Pig\Codemode\Source;
use Pig\Codemode\SourceError;

final class CodemodeTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
    }

    // ---- source ---------------------------------------------------------------------------------

    public function testTheOptionsLineIsSplitOffAndChecked(): void
    {
        $plain = Source::parse("return 1;");
        $this->assertSame('return 1;', $plain->code);
        $this->assertSame([], $plain->options);

        $with = Source::parse("// @options: {\"max_output_tokens\": 500, \"timeout_ms\": 2000}\nreturn 1;");
        $this->assertSame("\nreturn 1;", $with->code, 'the line is taken off and the newline kept, so line numbers hold');
        $this->assertSame(['maxOutputTokens' => 500, 'timeoutMs' => 2000], $with->options);

        $this->assertSame("  // @options: {}\nx", "  // @options: {}\nx");
        $this->assertSame([], Source::parse("  // @options: {}\nreturn 1;")->options, 'leading whitespace is fine');
    }

    /** @return iterable<string, array{string, string}> */
    public static function badSources(): iterable
    {
        yield 'empty' => ['   ', 'Expected PHP source text (non-empty)'];
        yield 'options and nothing after' => ['// @options: {"timeout_ms": 1}', 'must be followed by PHP source'];
        yield 'options not json' => ["// @options: nope\nreturn 1;", 'must be valid JSON'];
        yield 'options not an object' => ["// @options: [1]\nreturn 1;", 'must be a JSON object'];
        yield 'unknown field' => ["// @options: {\"colour\": 1}\nreturn 1;", 'got `colour`'];
        yield 'negative tokens' => ["// @options: {\"max_output_tokens\": -1}\nreturn 1;", 'non-negative integer'];
        yield 'zero timeout' => ["// @options: {\"timeout_ms\": 0}\nreturn 1;", 'positive integer'];
        yield 'float timeout' => ["// @options: {\"timeout_ms\": 1.5}\nreturn 1;", 'positive integer'];
    }

    #[DataProvider('badSources')]
    public function testABadSourceIsRefusedByName(string $input, string $complaint): void
    {
        try {
            Source::parse($input);
            $this->fail('refused');
        } catch (SourceError $error) {
            $this->assertStringContainsString($complaint, $error->getMessage());
        }
    }

    // ---- identifiers and declarations -----------------------------------------------------------

    public function testAToolNameBecomesAPhpIdentifier(): void
    {
        $this->assertSame('mcp__docs__search', Identifier::of('mcp__docs__search'));
        $this->assertSame('my_tool', Identifier::of('my-tool'));
        $this->assertSame('_st', Identifier::of('1st'), "upstream's rule: a bad character is replaced, not prefixed");
        $this->assertSame('a_b', Identifier::of('a$b'), 'a dollar is not a method-name character');
        $this->assertSame('_', Identifier::of(''));
    }

    /**
     * `__call` sees only names `__CodemodeTools` has no method for, and method names ignore case:
     * a tool called `has` or `HAS` would run `has()`. Those identifiers get a trailing `_`.
     */
    public function testAToolNamedLikeAMethodOfToolsGetsATrailingUnderscore(): void
    {
        $this->assertSame('has_', Identifier::of('has'));
        $this->assertSame('HAS_', Identifier::of('HAS'));
        $this->assertSame('__call_', Identifier::of('__call'));
        $this->assertSame('__construct_', Identifier::of('__construct'));
        $this->assertSame('hash', Identifier::of('hash'), 'only a whole name is taken');
    }

    public function testTheReservedIdentifiersAreThePublicMethodsOfTools(): void
    {
        $child = (string) file_get_contents(dirname(__DIR__) . '/src/Runtime/child.php');
        $this->assertSame(1, preg_match('/^final class __CodemodeTools\n\{(.*?)^\}/ms', $child, $class), 'the class is in child.php');
        preg_match_all('/public function (\w+)\(/', $class[1], $methods);

        $actual = array_map(strtolower(...), $methods[1]);
        sort($actual);
        $reserved = Identifier::TOOLS_METHODS;
        sort($reserved);

        $this->assertSame($reserved, $actual, 'a public method added to __CodemodeTools hides a tool of that name: add it to Identifier::TOOLS_METHODS');
    }

    public function testASchemaIsRenderedAsAnArrayShape(): void
    {
        $this->assertSame('string', Declarations::schemaToType(['type' => 'string']));
        $this->assertSame('int', Declarations::schemaToType(['type' => 'integer']));
        $this->assertSame('float', Declarations::schemaToType(['type' => 'number']));
        $this->assertSame("'a'|'b'", Declarations::schemaToType(['enum' => ['a', 'b']]));
        $this->assertSame('42', Declarations::schemaToType(['const' => 42]));
        $this->assertSame('string|null', Declarations::schemaToType(['type' => ['string', 'null']]));
        $this->assertSame('list<int>', Declarations::schemaToType(['type' => 'array', 'items' => ['type' => 'integer']]));
        $this->assertSame('array{string, int}', Declarations::schemaToType(['type' => 'array', 'prefixItems' => [['type' => 'string'], ['type' => 'integer']]]));
        $this->assertSame('array<string, mixed>', Declarations::schemaToType(['type' => 'object']));
        $this->assertSame('array{a: int, b?: string}', Declarations::schemaToType(['type' => 'object', 'properties' => ['b' => ['type' => 'string'], 'a' => ['type' => 'integer']], 'required' => ['a']]));
        $this->assertSame('array{a: int, ...<string, bool>}', Declarations::schemaToType(['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a'], 'additionalProperties' => ['type' => 'boolean']]));
        $this->assertSame('mixed', Declarations::schemaToType(true));
        $this->assertSame('never', Declarations::schemaToType(false));
        $this->assertSame('(string|int)&array{x?: int}', Declarations::schemaToType(['allOf' => [['type' => ['string', 'integer']], ['type' => 'object', 'properties' => ['x' => ['type' => 'integer']]]]]));

        // Descriptions become comments, and a `$ref` is followed — once around a cycle.
        $described = Declarations::schemaToType(['type' => 'object', 'properties' => ['path' => ['type' => 'string', 'description' => 'Absolute path']], 'required' => ['path']]);
        $this->assertSame("array{\n  // Absolute path\n  path: string,\n}", $described);
        $cyclic = ['type' => 'object', 'properties' => ['next' => ['$ref' => '#']]];
        $this->assertSame('array{next?: array{next?: mixed}}', Declarations::schemaToType($cyclic), 'one expansion, then the guard');

        $tool = ['name' => 'read-file', 'description' => 'Read a file', 'inputSchema' => ['type' => 'object', 'properties' => ['path' => ['type' => 'string']], 'required' => ['path']]];
        $this->assertSame('$tools->read_file(array{path: string} $input): string', Declarations::signature($tool));
        $this->assertStringContainsString("Read a file\n\ncodemode tool declaration:\n```php\n\$tools->read_file(", Declarations::sample($tool));
    }

    public function testAHugeInputSchemaCollapsesToMixed(): void
    {
        $properties = [];

        for ($i = 0; $i < 2000; $i++) {
            $properties["property_number_{$i}"] = ['type' => 'string'];
        }

        $this->assertSame('mixed', Declarations::schemaToType(['type' => 'object', 'properties' => $properties], Declarations::DEFAULT_INPUT_SCHEMA_MAX_CHARS));
    }

    // ---- the sandbox ----------------------------------------------------------------------------

    /** @param list<array{name: string, description?: string, execute: \Closure}> $tools */
    private function script(string $code, array $tools = [], ?float $timeout = 10.0, array $store = [], ?AbortController $abort = null, int $memory = CodemodeSandbox::DEFAULT_MEMORY_LIMIT_BYTES, array $globals = []): array
    {
        $sandbox = new CodemodeSandbox($tools, [
            'search_tools' => static fn (array $args): array => [['name' => 'found_' . $args[0], 'description' => '']],
            'describe_tool' => static fn (array $args): ?string => $args[0] === 'known' ? 'the known tool' : null,
            ...$globals,
        ], $timeout, $memory);

        return Async::run(static fn () => $sandbox->execute($code, $abort?->signal, $store));
    }

    private static function texts(array $result): array
    {
        return array_map(static fn (array $o): string => $o['text'] ?? '[image]', $result['output']);
    }

    public function testAScriptRunsCallsToolsAndReturnsAValue(): void
    {
        $seen = [];
        $result = $this->script(
            '$a = $tools->echo(["text" => "one"]); $b = $tools->my_tool(["n" => 2]); text($a); echo "printed\n"; return [$a, $b["doubled"]];',
            [
                ['name' => 'echo', 'execute' => static function (array $args) use (&$seen): string { $seen[] = $args; return 'echo: ' . $args['text']; }],
                ['name' => 'my-tool', 'execute' => static fn (array $args): array => ['doubled' => $args['n'] * 2]],
            ],
        );

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(['echo: one', 4], $result['value']);
        $this->assertSame(['echo: one', 'printed'], self::texts($result), 'text() and echo both reach the output, in order');
        $this->assertSame([['text' => 'one']], $seen);
    }

    /**
     * A value JSON cannot carry, refused with the reason: written as it was, `NAN` went out as an
     * empty line, so a returned one ended the script as "the sandbox exited" and an argument left
     * the call waiting until the timeout (upstream 1.5.1, #11901, where `NaN` printed as `null`).
     */
    public function testANanReturnedOrPassedToAToolIsAScriptErrorThatSaysSo(): void
    {
        $returned = $this->script('return [1, NAN];');

        $this->assertFalse($returned['ok']);
        $this->assertSame("the script's returned value is not JSON-serializable: Inf and NaN cannot be JSON encoded", $returned['error']['message']);

        $called = false;
        $passed = $this->script("\$n = 1;\nreturn \$tools->read(['limit' => INF]);", [
            ['name' => 'read', 'execute' => static function () use (&$called): string { $called = true; return 'text'; }],
        ], 5.0);

        $this->assertFalse($passed['ok']);
        $this->assertSame('TypeError', $passed['error']['name']);
        $this->assertStringContainsString('the arguments of $tools->read() are not JSON-serializable: Inf and NaN cannot be JSON encoded in script line 2', $passed['error']['stack']);
        $this->assertFalse($called, 'the call never left the script');
    }

    public function testParallelRunsTheCallsAtOnceAndKeepsTheirOrder(): void
    {
        $order = [];
        $slow = ['name' => 'slow', 'execute' => static function (array $args) use (&$order): string {
            $order[] = "start {$args['n']}";
            Async::delay(0.2);
            $order[] = "end {$args['n']}";

            return "r{$args['n']}";
        }];

        $at = microtime(true);
        $result = $this->script(
            'return parallel([fn () => $tools->slow(["n" => 1]), fn () => $tools->slow(["n" => 2]), fn () => 42, fn () => $tools->slow(["n" => 3])]);',
            [$slow],
        );
        $elapsed = microtime(true) - $at;

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(['r1', 'r2', 42, 'r3'], $result['value']);
        $this->assertLessThan(0.5, $elapsed, 'three 0.2s calls took one 0.2s: ' . round($elapsed, 2));
        $this->assertSame(['start 1', 'start 2', 'start 3'], array_slice($order, 0, 3), 'all three started before any ended');
    }

    public function testParallelKeepsTheCallersKeys(): void
    {
        $result = $this->script(
            'return parallel(["b" => fn () => $tools->id(["v" => 2]), "a" => fn () => $tools->id(["v" => 1])]);',
            [['name' => 'id', 'execute' => static fn (array $a): int => $a['v']]],
        );

        $this->assertSame(['b' => 2, 'a' => 1], $result['value'], 'string keys, in the order they were given');
    }

    public function testParallelSettledKeepsGoingPastAFailureAndParallelDoesNot(): void
    {
        $tools = [
            ['name' => 'ok', 'execute' => static fn (): string => 'fine'],
            ['name' => 'bad', 'execute' => static function (): never { throw new \RuntimeException('nope'); }],
        ];

        $settled = $this->script('return parallel_settled([fn () => $tools->bad([]), fn () => $tools->ok([])]);', $tools);
        $this->assertSame([['ok' => false, 'error' => 'nope'], ['ok' => true, 'value' => 'fine']], $settled['value']);

        $strict = $this->script('return parallel([fn () => $tools->bad([]), fn () => $tools->ok([])]);', $tools);
        $this->assertFalse($strict['ok']);
        $this->assertSame('script', $strict['error']['kind']);
        $this->assertStringContainsString('nope', $strict['error']['message']);
    }

    /**
     * One arm of a strict `parallel()` fails, the script ends and the child exits while the
     * other arm's tool is still at work in the host. Its answer then has nowhere to go: that is
     * not a notice on the user's terminal ("fwrite(): Write of 101 bytes failed with errno=32
     * Broken pipe"), and the script's own failure is still what the run reports.
     */
    public function testAnAnswerForAScriptThatAlreadyEndedIsDroppedQuietly(): void
    {
        $tools = [
            ['name' => 'bad', 'execute' => static function (): never { throw new \RuntimeException('nope'); }],
            // Blocks the host, as a file tool does, long enough for the child to be gone.
            ['name' => 'busy', 'execute' => static function (): string { usleep(300_000); return str_repeat('x', 80); }],
        ];

        $notices = [];
        set_error_handler(static function (int $no, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        });

        try {
            $result = $this->script('return parallel([fn () => $tools->bad([]), fn () => $tools->busy([])]);', $tools);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $notices);
        $this->assertFalse($result['ok']);
        $this->assertSame('script', $result['error']['kind']);
        $this->assertStringContainsString('nope', $result['error']['message']);
    }

    /**
     * "Calls still running when the script ends are cancelled" is what the tool's description
     * tells the model, and upstream's sandbox does it. A call left running would go on changing
     * things after the model was told the script had failed.
     */
    public function testACallStillRunningWhenTheScriptEndsIsCancelled(): void
    {
        $seen = [];
        $waits = static function (string $label) use (&$seen): \Closure {
            return static function (array $args, \Pig\Async\AbortSignal $signal) use (&$seen, $label): string {
                $at = microtime(true);

                while (!$signal->aborted() && microtime(true) - $at < 3.0) {
                    Async::delay(0.02);
                }

                $seen[$label] = $signal->aborted() ? $signal->reason() : 'ran to the end';

                return 'late';
            };
        };
        $bad = ['name' => 'bad', 'execute' => static function (): never { throw new \RuntimeException('nope'); }];

        $at = microtime(true);
        $failed = $this->script('return parallel([fn () => $tools->bad([]), fn () => $tools->slow([])]);', [$bad, ['name' => 'slow', 'execute' => $waits('failed')]]);
        $timedOut = $this->script('return $tools->slow([]);', [['name' => 'slow', 'execute' => $waits('timeout')]], 0.3);
        $global = $this->script('return parallel([fn () => $tools->bad([]), fn () => search_tools("x")]);', [$bad], globals: ['search_tools' => static fn (array $args, \Pig\Async\AbortSignal $signal) => $waits('global')($args, $signal)]);

        // A cancelled call notices on its next turn of the loop, which a run of its own gives it.
        Async::run(static fn () => Async::delay(0.1));

        $this->assertFalse($failed['ok']);
        $this->assertSame('timeout', $timedOut['error']['kind']);
        $this->assertFalse($global['ok']);
        $this->assertSame(['failed' => 'The script ended', 'timeout' => 'The script ended', 'global' => 'The script ended'], $seen);
        $this->assertLessThan(2.5, microtime(true) - $at, 'nothing waited its three seconds out');
    }

    public function testAChainedCallInsideAnArmWorks(): void
    {
        $result = $this->script(
            'return parallel([fn () => $tools->add(["n" => $tools->add(["n" => 1])["n"]]), fn () => $tools->add(["n" => 10])])[0]["n"];',
            [['name' => 'add', 'execute' => static fn (array $a): array => ['n' => $a['n'] + 1]]],
        );

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(3, $result['value']);
    }

    public function testTheSandboxHasNoFilesShellNetworkOrEnvironment(): void
    {
        foreach ([
            'return file_get_contents("/etc/hosts");',
            'return shell_exec("id");',
            'return getenv("HOME");',
            '$f = "sys" . "tem"; return $f("id");',
            'return fsockopen("127.0.0.1", 1);',
            'return (new SplFileObject("/etc/hosts"))->fgets();',
            'return include "/etc/hosts";',
            'ini_set("open_basedir", ""); return 1;',
        ] as $code) {
            $result = $this->script($code);
            $this->assertFalse($result['ok'], "{$code} must not run");
            $this->assertSame('script', $result['error']['kind'], $code);
            $this->assertMatchesRegularExpression('/undefined function|open_basedir restriction/', $result['error']['message'], $code);
        }

        // And the ordinary language is all there.
        $result = $this->script('return [strtoupper("php"), array_sum(range(1, 4)), json_encode(["a" => 1]), preg_match("/x/", "x"), mb_strlen("中文")];');
        $this->assertTrue($result['ok'], 'script succeeded: ' . json_encode($result['error'] ?? null));
        $this->assertSame(['PHP', 10, '{"a":1}', 1, 2], $result['value'] ?? null);
    }

    public function testAScriptErrorNamesTheScriptLine(): void
    {
        $result = $this->script("\$a = 1;\n\$b = [];\nreturn \$b['missing'];");

        $this->assertFalse($result['ok']);
        $this->assertSame('script', $result['error']['kind']);
        $this->assertStringContainsString('Undefined array key "missing"', $result['error']['message']);
        $this->assertStringContainsString('in script line 3', $result['error']['stack']);

        $result = $this->script('return $tools->nope([]);');
        $this->assertStringContainsString('$tools->nope() does not exist', $result['error']['message']);
        $this->assertStringContainsString('in script line 1', $result['error']['stack'], 'an error the prelude raised on the script\'s behalf still points at the script');
    }

    public function testAToolThatDoesNotExistNamesTheCloseMatches(): void
    {
        // Upstream's `guard()`: an error that says how to recover, instead of a bare "unknown
        // tool" that sends the model back to the catalogue. Compared with case and punctuation
        // removed, so a name inside the one typed, or the other way round, is named.
        $tools = [
            ['name' => 'read_text_file', 'execute' => static fn (): string => ''],
            ['name' => 'write_file', 'execute' => static fn (): string => ''],
            ['name' => 'bash', 'execute' => static fn (): string => ''],
        ];

        $result = $this->script('return $tools->read([]);', $tools);
        $this->assertStringContainsString('$tools->read() does not exist. Did you mean $tools->read_text_file()?', $result['error']['message']);

        $result = $this->script('return $tools->file([]);', $tools);
        $this->assertStringContainsString('Did you mean $tools->read_text_file(), $tools->write_file()?', $result['error']['message'], 'a name inside two tools names both');

        $result = $this->script('return $tools->zzz([]);', $tools);
        $this->assertStringContainsString('Available: read_text_file, write_file, bash.', $result['error']['message'], 'nothing close and a short list: the list');
        $this->assertStringContainsString('api("zzz") shows the APIs it may mean', $result['error']['message']);
    }

    /**
     * Upstream 1.9.0: "A member that differs from exactly one member only in case and punctuation
     * is that member: `tools.Bash` calls `tools.bash`, as models trained on other harnesses write
     * it", and the same for `$models`.
     */
    public function testANameThatDiffersOnlyInCaseAndPunctuationCallsTheTool(): void
    {
        $tools = [
            ['name' => 'read_text_file', 'execute' => static fn (array $args): string => 'read ' . $args['path']],
            ['name' => 'bash', 'execute' => static fn (): string => 'ran'],
        ];

        $result = $this->script('return [$tools->readTextFile(["path" => "a"]), $tools->Bash([])];', $tools);

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(['read a', 'ran'], $result['value']);
    }

    /**
     * Upstream 1.9.0: "Scripts may write a namespace as a member: `tools.mcp__radius.members_list()`
     * and `tools.mcp.radius.members_list()` call `tools.mcp__radius__members_list()`. Namespaces are
     * not listed in `tools` or `ALL_TOOLS`; a wrong member throws with the namespace's members, and
     * calling a namespace throws with what to call instead."
     */
    public function testANamespaceWrittenAsAMemberReachesItsTools(): void
    {
        $tools = [
            ['name' => 'mcp__radius__members_list', 'execute' => static fn (): string => 'members'],
            ['name' => 'mcp__radius__invite', 'execute' => static fn (): string => 'invited'],
        ];

        $result = $this->script('return [$tools->mcp__radius->members_list([]), $tools->mcp->radius->Invite([]), count(ALL_TOOLS)];', $tools);
        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(['members', 'invited', 2], $result['value']);

        $wrong = $this->script('return $tools->mcp__radius->kick([]);', $tools);
        $this->assertStringContainsString('$tools->mcp->radius->kick() does not exist. Available: members_list, invite.', $wrong['error']['message']);

        $called = $this->script('return ($tools->mcp__radius)(["q" => 1]);', $tools);
        $this->assertStringContainsString('$tools->mcp->radius is a namespace, not a tool: call one of its tools, $tools->mcp->radius->members_list([...args]). api("mcp__radius") shows them.', $called['error']['message']);
    }

    /** `api(...)` crosses to the host with its arguments as a list; named arguments are one search. */
    public function testApiAsksTheHostWithItsArguments(): void
    {
        $result = $this->script('return [api("github", ["query" => "release"]), api(query: "x")];', [], globals: ['api' => static fn (array $args): string => (string) json_encode($args)]);

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(['["github",{"query":"release"}]', '[{"query":"x"}]'], $result['value']);
    }

    public function testAnOversizedStoreValueSaysWhatTheStoreIsFor(): void
    {
        $result = $this->script('store("blob", str_repeat("x", 300 * 1024));');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('store("blob") value has 307202 characters of JSON, more than the limit of 262144', $result['error']['message']);
        $this->assertStringContainsString('store() is for small state such as IDs or summaries', $result['error']['message']);
        $this->assertStringContainsString('Show images with image()', $result['error']['message']);
    }

    public function testTimeoutMemoryAndAbortAreEachNamed(): void
    {
        $result = $this->script('while (true) {}', timeout: 0.3);
        $this->assertSame('timeout', $result['error']['kind']);

        $result = $this->script('$x = str_repeat("x", 64 * 1024 * 1024); return strlen($x);', memory: 32 * 1024 * 1024);
        $this->assertSame('memory', $result['error']['kind']);
        $this->assertStringContainsString('Allowed memory size', $result['error']['message']);

        $abort = new AbortController();
        Loop::get()->delay(0.1, static fn () => $abort->abort('escape'));
        $result = $this->script('while (true) {}', timeout: 5.0, abort: $abort);
        $this->assertSame('aborted', $result['error']['kind']);
        $this->assertSame('escape', $result['error']['message']);

        Loop::get()->tick();
        $this->assertTrue(Loop::get()->isIdle(), 'a killed sandbox leaves nothing behind on the loop');
    }

    public function testOutputThatArrivedBeforeAFailureIsKept(): void
    {
        $result = $this->script('text("before"); throw new RuntimeException("mid");');

        $this->assertFalse($result['ok']);
        $this->assertSame(['before'], self::texts($result));
    }

    public function testExitScriptEndsSuccessfullyAndStoreWritesAreReported(): void
    {
        $result = $this->script('store("k", ["v" => 1]); store("gone", null); text(load("k")["v"]); text(load("old")); exit_script(); text("never");', store: ['old' => 'kept']);

        $this->assertTrue($result['ok']);
        $this->assertSame(['1', 'kept'], self::texts($result));
        $this->assertSame(['set' => ['k' => ['v' => 1]], 'delete' => ['gone']], $result['storeWrites']);

        // Writes of a failed script are still reported; the caller decides to drop them, as upstream's does.
        $failed = $this->script('store("k", 1); throw new RuntimeException("x");');
        $this->assertFalse($failed['ok']);
    }

    public function testImagesAndTheGlobalsReachTheOutput(): void
    {
        $png = base64_encode("\x89PNG\r\n\x1a\n" . str_repeat("\0", 8));
        $result = $this->script(
            'image("data:image/png;base64,' . $png . '"); image(["type" => "image", "data" => "' . $png . '", "mimeType" => "image/jpeg"]); text(search_tools("weather")); text(describe_tool("known")); text(describe_tool("unknown")); text(ALL_TOOLS); return null;',
            [['name' => 'a-tool', 'description' => 'the a tool', 'execute' => static fn (): string => '']],
        );

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(['type' => 'image', 'data' => $png, 'mimeType' => 'image/png'], $result['output'][0]);
        $this->assertSame('image/png', $result['output'][1]['mimeType'], 'the type comes from the bytes, not from what the block declared');
        $this->assertSame('[{"name":"found_weather","description":""}]', $result['output'][2]['text']);
        $this->assertSame('the known tool', $result['output'][3]['text']);
        $this->assertSame('null', $result['output'][4]['text']);
        $this->assertSame('[{"name":"a_tool","description":"the a tool"}]', $result['output'][5]['text'], 'ALL_TOOLS names the identifier, not the raw name');
    }

    /** @return iterable<string, array{string, string}> */
    public static function imagesThatAreNotOnes(): iterable
    {
        $png = base64_encode("\x89PNG\r\n\x1a\n" . str_repeat("\0", 8));

        yield 'a remote url' => ['"https://example/a.png"', 'remote image URLs are not supported'];
        yield 'a data url that is not base64' => ['"data:image/png,' . $png . '"', 'Pass a base64 data URI'];
        yield 'base64 with a character that is not' => ['"data:image/png;base64,' . substr($png, 0, 10) . '!' . substr($png, 11) . '"', 'not valid base64'];
        yield 'base64 of something that is no image' => ['"data:image/png;base64,' . base64_encode('hello world, not a picture') . '"', 'not a PNG, JPEG, GIF, or WebP'];
        yield 'an empty string' => ['""', 'image expects a non-empty image URL'];
        yield 'a list' => ['[1, 2]', 'image expects a non-empty image URL'];
        yield 'a block of another type' => ['["type" => "text", "text" => "x"]', 'image only accepts image blocks, got "text"'];
        yield 'a block with no data' => ['["type" => "image", "data" => ""]', 'image expected image block data'];
    }

    #[DataProvider('imagesThatAreNotOnes')]
    public function testAnImageThatIsNotOneIsRefusedByName(string $argument, string $complaint): void
    {
        $result = $this->script("image({$argument}); return 1;");

        $this->assertFalse($result['ok']);
        $this->assertSame('TypeError', $result['error']['name']);
        $this->assertStringContainsString($complaint, $result['error']['message']);
        $this->assertSame([], $result['output'], 'nothing reached the output');
    }

    public function testWrappedBase64IsStraightenedAndAJpegIsDetectedAsOne(): void
    {
        $jpeg = base64_encode("\xff\xd8\xff\xe0" . str_repeat("\0", 20));
        $wrapped = chunk_split($jpeg, 8, "\n");
        $result = $this->script('image("data:image/png;base64,' . addcslashes($wrapped, "\n") . '"); return 1;');

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(['type' => 'image', 'data' => $jpeg, 'mimeType' => 'image/jpeg'], $result['output'][0]);
    }

    public function testOutputPastTheLimitFailsTheScriptAndKeepsWhatCameBefore(): void
    {
        // Two texts of 9 MiB: the first is under the 16 MiB limit, the second takes the total past it.
        $result = $this->script('text(str_repeat("x", 9 * 1024 * 1024)); text("second"); text(str_repeat("y", 9 * 1024 * 1024)); text("never"); return 1;');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('script output exceeded the limit', $result['error']['message']);
        $this->assertSame([9 * 1024 * 1024, 6], array_map('strlen', self::texts($result)), 'what arrived before the limit is kept, nothing after it');

        // Catching it does not resume output: the failure was reported before the throw.
        $caught = $this->script('try { text(str_repeat("x", 17 * 1024 * 1024)); } catch (Throwable) {} text("b"); return 1;');
        $this->assertFalse($caught['ok'], 'a script that caught the limit and returned normally is still a failed one');
        $this->assertSame([], self::texts($caught), 'the oversized item never reaches the host, and nothing after it does either');
    }

    public function testWhatEchoWroteIsMarkedAsConsoleOutputAndTextIsNot(): void
    {
        $result = $this->script('echo "printed"; text("said"); print "more"; return null;');

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame([['type' => 'text', 'text' => 'printed', 'console' => true], ['type' => 'text', 'text' => 'said'], ['type' => 'text', 'text' => 'more', 'console' => true]], $result['output']);
    }

    public function testTheModelsNamespaceAndDescribeNamespaceReachTheHost(): void
    {
        $asked = [];
        $result = $this->script(
            'return [$models->getModelOfType("chat", "p", "m"), describe_namespace("ns")];',
            [],
            globals: [
                'models.getModelOfType' => static function (array $args) use (&$asked): array { $asked[] = $args; return ['id' => 'm']; },
                'describe_namespace' => static fn (array $args): array => ['name' => $args[0], 'tools' => []],
            ],
        );

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame([['id' => 'm'], ['name' => 'ns', 'tools' => []]], $result['value']);
        $this->assertSame([['chat', 'p', 'm']], $asked, 'the arguments cross as a list');

        $missing = $this->script('return $models->images();');
        $this->assertFalse($missing['ok']);
        $this->assertStringContainsString('$models->images() does not exist. Did you mean $models->generateImages()?', $missing['error']['message']);
    }

    public function testAToolIsReachableUnderItsRawNameToo(): void
    {
        $result = $this->script('return [$tools->{"my-tool"}([]), $tools->my_tool([])];', [['name' => 'my-tool', 'execute' => static fn (): string => 'hi']]);

        $this->assertSame(['hi', 'hi'], $result['value']);
    }

    public function testANowdocOpenerMissingAnAngleBracketGetsAHintWithoutRunningTools(): void
    {
        $code = <<<'SCRIPT'
            $runs = parallel_settled([
                fn () => $tools->bash(['command' => 'first']),
                fn () => $tools->bash(['command' => <<'SH'
            SH
                ]),
            ]);
            SCRIPT;
        $calls = 0;
        $result = $this->script($code, [['name' => 'bash', 'execute' => static function () use (&$calls): string {
            $calls++;
            return 'ran';
        }]]);

        $this->assertFalse($result['ok']);
        $this->assertSame(0, $calls);
        $this->assertSame('ParseError', $result['error']['name']);
        $this->assertStringContainsString('unexpected token "<<" in script line 3', $result['error']['stack']);
        $hint = "Line 3: the nowdoc opener is missing a `<`. Write `<<<'SH'`.";
        $this->assertStringContainsString($hint, $result['error']['stack']);
        $this->assertStringContainsString($hint, $result['error']['message']);
    }

    public function testOtherShiftTokensAndNowdocTextGetNoOpenerHint(): void
    {
        $body = <<<'SCRIPT'
            $literal = <<<'TEXT'
            ['command' => <<'SH'
            SH
            TEXT;
            SCRIPT;
        $result = $this->script($body . "\nreturn 1 << '2'\n;");
        $this->assertTrue($result['ok']);
        $this->assertSame(4, $result['value']);

        $result = $this->script($body . "\nreturn << 2;");
        $this->assertSame('ParseError', $result['error']['name']);
        $this->assertStringContainsString('unexpected token "<<"', $result['error']['stack']);
        $this->assertStringNotContainsString('nowdoc opener', $result['error']['stack']);

        $result = $this->script("<< 2; \$shift = 1 << 'SH'\n;");
        $this->assertSame('ParseError', $result['error']['name']);
        $this->assertStringNotContainsString('nowdoc opener', $result['error']['stack']);
    }

    /** The mistake from a real run: `newText`'s `<<<'NEW'` closed with `OLD,`. */
    public function testAParseErrorFromANowdocThatNeverClosesNamesItsOpeningLine(): void
    {
        $code = <<<'SCRIPT'
            $tools->edit([
                'edits' => [
                    [
                        'oldText' => <<<'OLD'
            a
            OLD,
                        'newText' => <<<'NEW'
            b
            OLD,
                    ],
                ],
            ]);
            return 1;
            SCRIPT;
        $result = $this->script($code, [['name' => 'edit', 'execute' => static fn (): string => 'edited']]);

        $this->assertFalse($result['ok']);
        $this->assertSame('ParseError', $result['error']['name']);
        $this->assertStringContainsString("Unclosed '['", $result['error']['stack'], "PHP's own words stay");
        $this->assertStringContainsString("The nowdoc <<<'NEW' opened on line 7 never closes: no line after it starts with NEW", $result['error']['stack']);
    }

    public function testOtherParseErrorsAndHeredocsThatCloseGetNoSuchHint(): void
    {
        $this->assertNull(UnclosedHeredoc::hint("\$a = <<<'X'\none\nX;\n\$b = <<<Y\ntwo\n  Y . 'z';\nreturn [\$a, \$b];"));
        $this->assertNull(UnclosedHeredoc::hint('$a = [1, 2'));
        $this->assertSame(
            'The heredoc <<<"Q" opened on line 2 never closes: no line after it starts with Q, so it takes in the rest of the script. Close it with a line that starts with Q.',
            UnclosedHeredoc::hint("<?php\n\$x = 1;\n\$s = <<<\"Q\"\nbody\nQUIT;"),
            'counted after the <?php the sandbox takes off; QUIT is not Q',
        );

        $result = $this->script('$a = [1, 2; return $a;');
        $this->assertSame('ParseError', $result['error']['name']);
        $this->assertStringNotContainsString('never closes', $result['error']['stack']);
    }

    /** The mistake from a real run: a script that starts with a variable, written as a shell prompt. */
    public function testAParseErrorFromAShellPromptDollarNamesTheVariable(): void
    {
        $result = $this->script("\$ dec_src = \$tools->read(['path' => 'a']);\nreturn \$dec_src;", [['name' => 'read', 'execute' => static fn (): string => 'text']]);

        $this->assertFalse($result['ok']);
        $this->assertSame('ParseError', $result['error']['name']);
        $this->assertStringContainsString('unexpected identifier "dec_src"', $result['error']['stack'], "PHP's own words stay");
        $this->assertStringContainsString('Line 1 starts with "$ dec_src", which is how a shell prompt looks, not PHP: a PHP variable has no space after $. Write $dec_src.', $result['error']['stack']);
    }

    public function testADollarInAStringOrAVariableVariableGetsNoShellPromptHint(): void
    {
        $this->assertNull(ShellPromptVariable::hint("\$a = '\$ ls';\n\$b = <<<T\n\$ git status\nT;\n\$\$a; \${'b'};\n\$c = [1, 2"));
        $this->assertNull(ShellPromptVariable::hint("\$\nname = 1;"), 'a newline after $ is no prompt');
        $this->assertSame(
            'Line 2 starts with "$ x", which is how a shell prompt looks, not PHP: a PHP variable has no space after $. Write $x.',
            ShellPromptVariable::hint("<?php\n\$y = 1;\n    \$ x = 2;"),
            'counted after the <?php the sandbox takes off; indented is still the start',
        );
        $this->assertSame(
            'Line 1 has "$ item": a PHP variable has no space after $. Write $item.',
            ShellPromptVariable::hint('foreach ($items as $ item) {}'),
            'mid-line is no prompt',
        );

        $result = $this->script('$a = [1, 2; return $a;');
        $this->assertSame('ParseError', $result['error']['name']);
        $this->assertStringNotContainsString('shell prompt', $result['error']['stack']);
    }

    /** The mistake from a real run: an edit's text holding `"`, written inside `"..."`. */
    public function testAParseErrorFromAQuoteInsideAStringNamesTheQuote(): void
    {
        $code = <<<'SCRIPT'
            $tools->edit([
                'edits' => [[
                    'oldText' => "check(str_contains(\$script, "s/#define HAVE_MEMFD_CREATE 1/"), 'x');",
                ]],
            ]);
            return 1;
            SCRIPT;
        $result = $this->script($code, [['name' => 'edit', 'execute' => static fn (): string => 'edited']]);

        $this->assertFalse($result['ok']);
        $this->assertSame('ParseError', $result['error']['name']);
        $this->assertStringContainsString('unexpected identifier "s"', $result['error']['stack'], "PHP's own words stay");
        $this->assertStringContainsString('Line 3: the string ends at the " before s — a " inside a "..." string closes it.', $result['error']['stack']);
        $this->assertStringNotContainsString('shell prompt', $result['error']['stack']);
    }

    /**
     * The mistake from two real runs in a row: a shell's `'\''` inside a PHP '...' string. PHP
     * stops at the `\` on the first line; the hint says that line, and names the habit.
     */
    public function testAShellQuoteEscapeInAStringIsNamedAtTheLinePhpStopsAt(): void
    {
        $code = <<<'SCRIPT'
            $r = $tools->bash(['command' => 'python3 -c '\''
            print("x")
            '\''', 'timeout' => 10]);
            return $r;
            SCRIPT;
        $result = $this->script($code, [['name' => 'bash', 'execute' => static fn (): string => 'ran']]);

        $this->assertFalse($result['ok']);
        $this->assertSame('ParseError', $result['error']['name']);
        $this->assertStringContainsString('unexpected token "\"', $result['error']['stack'], "PHP's own words stay");
        $this->assertStringContainsString(<<<'HINT'
            Line 1: the string ends at the ' before \ — a ' inside a '...' string closes it. '\'' is how a shell puts a ' inside '...'; PHP has no such escape.
            HINT, $result['error']['stack']);
    }

    public function testAStringRunIntoAnotherStringIsAQuoteThatClosedItEarly(): void
    {
        $hint = (string) QuoteInString::hint("\$a = 'a''b';");

        $this->assertStringStartsWith("Line 1: the string ends at the ' before 'b'", $hint);
        $this->assertStringNotContainsString('shell', $hint, 'no shell escape on the line, none named');
    }

    public function testStringsThatEndWhereTheyShouldGetNoQuoteHint(): void
    {
        $this->assertNull(QuoteInString::hint("\$a = \"x\" . \$b;\n\$d = \"a\" and \"b\";\nforeach (['a'] as \$v) {}\n\$e = \"it's \\\"ok\\\"\";\n\$c = [1, 2"));
        $this->assertSame(
            "Line 2: the string ends at the ' before s — a ' inside a '...' string closes it. Put text that holds quotes in a nowdoc (<<<'TEXT' on its own line, the text, then TEXT), which takes it exactly as written.",
            QuoteInString::hint("<?php\n\$y = 1;\n\$s = 'it's';"),
            'counted after the <?php the sandbox takes off',
        );
    }

    /**
     * The mistake from a real run: a shell's `rc=$?; ...; exit $rc` in a "..." command. PHP read
     * `$rc` as its own; left a warning, `exit ` would have reported a failing run as passed.
     */
    public function testAShellVariableInADoubleQuotedCommandIsNamedAsPhpsOwn(): void
    {
        $code = <<<'SCRIPT'
            text($tools->bash(["command" => "./gradlew test > /tmp/gate.log 2>&1; rc=$?; tail -15 /tmp/gate.log; exit $rc", "timeout" => 180]));
            SCRIPT;
        $result = $this->script($code, [['name' => 'bash', 'execute' => static fn (): string => 'ran']]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Undefined variable $rc', $result['error']['stack'], "PHP's own words stay");
        $this->assertStringContainsString('Line 1: PHP read $rc inside "..." or a heredoc as its own variable;', $result['error']['stack']);
    }

    public function testAVariableReadOnPurposeGetsNoShellVariableHint(): void
    {
        $message = 'Undefined variable $rc';

        $this->assertNull(ShellVariableInString::hint($message, "\$c = <<<'SH'\nexit \$rc\nSH;"), 'a nowdoc takes it as written');
        $this->assertNull(ShellVariableInString::hint($message, "\$c = \"exit {\$rc}\";"), '{$x} is PHP on purpose');
        $this->assertNull(ShellVariableInString::hint($message, "\$c = 'exit ' . \$rc;"), 'outside a string');
        $this->assertNull(ShellVariableInString::hint('Undefined variable $x', "\$c = \"exit \$rc\";"), 'another variable');
        $this->assertNull(ShellVariableInString::hint('Call to undefined function f()', "\$c = \"exit \$rc\";"));
        $this->assertSame(
            "Line 3: PHP read \$rc inside \"...\" or a heredoc as its own variable; a shell's \$rc goes in a nowdoc (<<<'TEXT' on its own line, the text, then TEXT).",
            ShellVariableInString::hint($message, "<?php\n\$a = 1;\n\$c = <<<SH\nexit \$rc\nSH;"),
            'a heredoc interpolates too; counted after the <?php the sandbox takes off',
        );
    }

    /** PHP's own advice for `${HOME}` in a string is `{$HOME}`, which for a shell's variable is wrong. */
    public function testAShellBraceVariableInADoubleQuotedCommandIsNamedAsPhpsOwn(): void
    {
        $result = $this->script('$c = "ls ${HOME}/x"; return $c;');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Using ${var} in strings is deprecated', $result['error']['stack'], "PHP's own words stay");
        $this->assertStringContainsString("Line 1: PHP read \${HOME} inside \"...\" or a heredoc as its own variable; a shell's \${HOME} goes in a nowdoc", $result['error']['stack']);
        $this->assertNull(ShellVariableInString::hint('Using ${var} in strings is deprecated, use {$var} instead', "\$c = <<<'SH'\nls \${HOME}\nSH;"), 'a nowdoc takes it as written');
    }

    /** The mistake from a real run: `file_get_contents()` for a file the script meant to edit. */
    public function testATurnedOffFunctionSaysSoAndNamesTheToolsThatDoItsJob(): void
    {
        $result = $this->script("\$content = file_get_contents('docs/manual-checks.md');\nreturn \$content;", [
            ['name' => 'read', 'execute' => static fn (): string => 'text'],
            ['name' => 'edit', 'execute' => static fn (): string => 'edited'],
            ['name' => 'bash', 'execute' => static fn (): string => 'ran'],
        ]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Call to undefined function file_get_contents()', $result['error']['stack'], "PHP's own words stay");
        $this->assertStringContainsString('file_get_contents() is turned off on purpose in codemode', $result['error']['stack']);
        $this->assertStringContainsString('Use $tools->read() or $tools->edit() instead.', $result['error']['stack'], 'only the file tools it was given');
    }

    public function testAFunctionThatIsNotTurnedOffGetsNoSuchHint(): void
    {
        $this->assertNull(DisabledFunction::hint('Call to undefined function file_get_contnets()', ['read']), 'misspelt');
        $this->assertNull(DisabledFunction::hint('Call to undefined method Foo::exec()', ['bash']));
        $this->assertSame(
            'exec() is turned off on purpose in codemode: a script reaches files, commands and the network only through $tools, so the session\'s sandbox, permission checks and history see them. Use $tools->bash() instead. ALL_TOOLS lists every tool.',
            DisabledFunction::hint('Call to undefined function exec()', ['read', 'bash']),
        );
        $this->assertSame(
            'getenv() is turned off on purpose in codemode: a script reaches files, commands and the network only through $tools, so the session\'s sandbox, permission checks and history see them. ALL_TOOLS lists every tool.',
            DisabledFunction::hint('Call to undefined function getenv()', ['read']),
            'no tool to name, none named',
        );
    }

    public function testTheGroupsAreTheWholeDisabledList(): void
    {
        $this->assertSame(
            [...CodemodeSandbox::PROCESS_FUNCTIONS, ...CodemodeSandbox::FILE_FUNCTIONS, ...CodemodeSandbox::NETWORK_FUNCTIONS, ...CodemodeSandbox::HOST_FUNCTIONS],
            CodemodeSandbox::DISABLED_FUNCTIONS,
        );
        $this->assertContains('file_get_contents', CodemodeSandbox::FILE_FUNCTIONS);
        $this->assertContains('exec', CodemodeSandbox::PROCESS_FUNCTIONS);
    }

    public function testAToolNamedHasIsCalledAsHasUnderscoreAndHasStillAnswers(): void
    {
        $result = $this->script(
            'return [$tools->has_(["q" => 1]), $tools->has("has"), $tools->has("nope")];',
            [['name' => 'has', 'execute' => static fn (array $args): string => 'called with ' . $args['q']]],
        );

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(['called with 1', true, false], $result['value']);
    }
}

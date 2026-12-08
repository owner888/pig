<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Extensions;

use Pig\CodingAgent\McpServerRegistry;
use Pig\CodingAgent\McpServers;
use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Test\GlobalThemeFixture;
use Pig\Agent\AgentError;
use Pig\Agent\AgentToolResult;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use Pig\CodingAgent\Extensions\Events\SessionShutdownEvent;
use Pig\CodingAgent\Extensions\Events\SessionStartEvent;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\LoadedExtension;
use PigMcp\McpConfig;
use PigMcp\McpServersSection;
use PigMcp\ServerConnection;
use PigMcp\ServerEntry;
use PigMcp\McpTools;
use Pig\Codemode\ToolSearch;

final class McpExtensionTest extends TestCase
{
    use GlobalThemeFixture;

    private string $root;

    private string $home;

    private string $cwd;

    #[\Override]
    protected function setUp(): void
    {
        $this->setUpGlobalTheme();
        Loop::reset();
        McpServerRegistry::reset();
        $this->root = sys_get_temp_dir() . '/pig-mcp-ext-' . bin2hex(random_bytes(4));
        $this->home = $this->root . '/home';
        $this->cwd = $this->root . '/project';
        mkdir($this->home, 0o700, true);
        mkdir($this->cwd, 0o755, true);
        putenv("PIG_CODING_AGENT_DIR={$this->home}");

        $repo = dirname(__DIR__, 4);

        foreach (['ServerEntry', 'McpConfig', 'ServerConnection', 'McpTools', 'McpResources', 'McpSignInCancelledError', 'McpOauth', 'McpServerLog', 'McpServersSection'] as $class) {
            if (!class_exists("PigMcp\\{$class}", false)) {
                require $repo . "/extensions/pig-mcp/{$class}.php";
            }
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->tearDownGlobalTheme();
        putenv('PIG_CODING_AGENT_DIR');
    }

    private static function fixtureServer(): string
    {
        return dirname(__DIR__, 4) . '/packages/mcp/test/fixtures/stdio-server.php';
    }

    // ---- config ---------------------------------------------------------------------------------

    public function testTheConfigIsReadFromBothFilesAndTheProjectWinsAName(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fs' => ['command' => 'npx', 'args' => ['-y', 'server-filesystem', '.']],
            'docs' => ['url' => 'https://example.com/mcp', 'headers' => ['Authorization' => 'Bearer ${DOCS}']],
        ]]));
        mkdir($this->cwd . '/.pig', 0o755, true);
        file_put_contents($this->cwd . '/.pig/mcp.json', json_encode(['mcpServers' => [
            'fs' => ['command' => 'uvx', 'args' => ['fs-mcp'], 'enabled' => false],
        ]]));

        $config = McpConfig::load($this->home, $this->cwd, projectTrusted: true);

        $this->assertSame([], $config->errors);
        $byName = array_combine(array_map(static fn ($e) => $e->name, $config->servers), $config->servers);
        $this->assertSame('project', $byName['fs']->scope, 'the project entry replaced the global one');
        $this->assertSame('uvx', $byName['fs']->config['command']);
        $this->assertFalse($byName['fs']->isEnabled());
        $this->assertSame('global', $byName['docs']->scope);
        $this->assertTrue($byName['docs']->isHttp());

        // Untrusted: the project file is not even opened.
        $gated = McpConfig::load($this->home, $this->cwd, projectTrusted: false);
        $this->assertSame('npx', array_combine(array_map(static fn ($e) => $e->name, $gated->servers), $gated->servers)['fs']->config['command']);
    }

    public function testAutoEnableCodemodeIsReadFromBothFilesAndTheProjectWins(): void
    {
        // Upstream's top-level `autoEnableCodemode`: unset by default, a boolean, the project's over the global one.
        $this->assertNull(McpConfig::load($this->home, $this->cwd, true)->autoEnableCodemode);

        file_put_contents($this->home . '/mcp.json', json_encode(['autoEnableCodemode' => false, 'mcpServers' => []]));
        $this->assertFalse(McpConfig::load($this->home, $this->cwd, true)->autoEnableCodemode);

        mkdir($this->cwd . '/.pig', 0o755, true);
        file_put_contents($this->cwd . '/.pig/mcp.json', json_encode(['autoEnableCodemode' => true, 'mcpServers' => []]));
        $this->assertTrue(McpConfig::load($this->home, $this->cwd, true)->autoEnableCodemode);
        $this->assertFalse(McpConfig::load($this->home, $this->cwd, false)->autoEnableCodemode, 'an untrusted project is not read');

        file_put_contents($this->cwd . '/.pig/mcp.json', json_encode(['autoEnableCodemode' => 'no', 'mcpServers' => []]));
        $config = McpConfig::load($this->home, $this->cwd, true);
        $this->assertFalse($config->autoEnableCodemode, 'a bad value is not a value');
        $this->assertSame([$this->cwd . '/.pig/mcp.json: autoEnableCodemode must be a boolean'], $config->errors);
    }

    public function testMcpConfigStdioPathsWithTildeAreExpandedToHome(): void
    {
        $home = \Pig\Tui\Env::home();
        $this->assertNotNull($home);

        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'demo' => [
                'command' => '~/bin/server',
                'args' => ['~/data/test.json'],
                'cwd' => '~/workspace',
            ],
        ]]));

        $config = McpConfig::load($this->home, $this->cwd, true);
        $entry = $config->servers[0];
        $transport = ServerConnection::defaultTransport($entry, $this->cwd);

        $this->assertInstanceOf(\Pig\Mcp\Transports\StdioTransport::class, $transport);

        $ref = new \ReflectionClass($transport);
        $this->assertSame($home . '/bin/server', $ref->getProperty('command')->getValue($transport));
        $this->assertSame([$home . '/data/test.json'], $ref->getProperty('args')->getValue($transport));
        $this->assertSame($home . '/workspace', $ref->getProperty('cwd')->getValue($transport));
    }

    /** @return iterable<string, array{array<string, mixed>|mixed, string}> */
    public static function badEntries(): iterable
    {
        yield 'not an object' => ['npx', 'must be an object'];
        yield 'neither command nor url' => [['args' => []], 'needs either "command" (stdio) or "url"'];
        yield 'sse' => [['type' => 'sse', 'url' => 'https://x/sse'], 'legacy SSE transport is not supported'];
        yield 'bad url' => [['url' => 'ftp://x'], 'url must be an http or https URL'];
        yield 'bad exposure' => [['command' => 'x', 'exposure' => 'loud'], 'exposure must be one of'];
        yield 'bad toolExposure' => [['command' => 'x', 'toolExposure' => ['a' => 'loud']], 'toolExposure "a" must be one of'];
        yield 'bad args' => [['command' => 'x', 'args' => 'y'], 'args must be an array of strings'];
        yield 'bad env' => [['command' => 'x', 'env' => ['A' => 1]], 'env must map names to strings'];
        yield 'bad timeout' => [['command' => 'x', 'timeout' => 0], 'timeout must be a positive number'];
        yield 'bad protocol' => [['command' => 'x', 'protocol' => 'legacy'], 'server "bad": protocol must be "auto" or "2026-07-28"'];
        yield 'protocol not a string' => [['command' => 'x', 'protocol' => 20260728], 'server "bad": protocol must be "auto" or "2026-07-28"'];
        yield 'bad headers' => [['url' => 'https://x/mcp', 'headers' => ['A' => 1]], 'headers must map names to strings'];
        yield 'bad callbackUrl' => [['url' => 'https://x/mcp', 'oauth' => ['callbackUrl' => 'https://evil/cb']], 'oauth.callbackUrl must be an http URI on localhost'];
        yield 'bad clientRegistration' => [['url' => 'https://x/mcp', 'oauth' => ['clientRegistration' => 'magic']], 'oauth.clientRegistration must be "auto", "dcr", or "cimd"'];
        yield 'cimd with a client' => [['url' => 'https://x/mcp', 'oauth' => ['clientRegistration' => 'cimd', 'clientId' => 'c']], 'cannot be combined with oauth.clientId or oauth.clientName'];
        yield 'cimd on another callback' => [['url' => 'https://x/mcp', 'oauth' => ['clientRegistration' => 'cimd', 'callbackUrl' => 'http://localhost/oauth/cb']], 'requires oauth.callbackUrl on localhost or 127.0.0.1 with path /callback'];
        yield 'empty clientName' => [['url' => 'https://x/mcp', 'oauth' => ['clientName' => ' ']], 'oauth.clientName must be a non-empty string'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badEntries')]
    public function testABadEntryIsNamedAndTheOthersStillLoad(mixed $entry, string $complaint): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'bad' => $entry,
            'good' => ['command' => 'echo'],
        ]]));

        $config = McpConfig::load($this->home, $this->cwd, true);

        $this->assertCount(1, $config->errors);
        $this->assertStringContainsString($complaint, $config->errors[0]);
        $this->assertSame(['good'], array_map(static fn ($e) => $e->name, $config->servers));
    }

    public function testAProjectMcpFileIsOneOfTheThingsTrustIsAskedAbout(): void
    {
        mkdir($this->cwd . '/.pig', 0o755, true);
        file_put_contents($this->cwd . '/.pig/mcp.json', '{}');

        $this->assertSame(['.pig/mcp.json'], \Pig\CodingAgent\ProjectTrust::resources($this->cwd));
    }

    public function testABadServerNameIsRefused(): void
    {
        $this->assertStringContainsString('invalid server name', McpServers::validate('my server', ['command' => 'x']));
        $this->assertIsArray(McpServers::validate('my-server_2', ['command' => 'x']));
    }

    public function testToolExposureExactWinsThenFirstPatternThenTheServers(): void
    {
        $config = ['exposure' => 'deferred', 'toolExposure' => ['search_code' => 'direct', 'get_*' => 'codemode', 'delete_*' => 'hidden', '*' => 'direct']];

        $this->assertSame('direct', McpConfig::toolExposure($config, 'search_code'));
        $this->assertSame('codemode', McpConfig::toolExposure($config, 'get_issue'));
        $this->assertSame('hidden', McpConfig::toolExposure($config, 'delete_repo'));
        $this->assertSame('direct', McpConfig::toolExposure($config, 'anything'), 'the first pattern in the object that matches');
        $this->assertSame('deferred', McpConfig::toolExposure(['exposure' => 'deferred'], 'x'));
        $this->assertSame('codemode', McpConfig::toolExposure([], 'x'), "upstream's default, before pig's mapping");

        // Upstream's four are read as written, its older `codemode-deferred` as `codemode`
        // (`MCP_EXPOSURE_ALIASES`), and a value from a newer pi lands on the default.
        foreach (['codemode', 'deferred', 'direct', 'hidden'] as $exposure) {
            $this->assertSame($exposure, McpConfig::here($exposure));
        }

        $this->assertSame('codemode', McpConfig::here('codemode-deferred'));

        $this->assertSame('codemode', McpConfig::here('something-newer'));
    }

    public function testEditingTheFileKeepsEverythingElseAndItsIndentation(): void
    {
        $path = $this->home . '/mcp.json';
        file_put_contents($path, "{\n\t\"autoEnableCodemode\": false,\n\t\"mcpServers\": {\n\t\t\"fs\": {\"command\": \"npx\"}\n\t}\n}\n");

        $this->assertFalse(McpConfig::add($path, 'docs', ['url' => 'https://x/mcp']));
        McpConfig::update($path, 'fs', ['enabled' => false, 'exposure' => 'direct']);
        $this->assertTrue(McpConfig::add($path, 'docs', ['url' => 'https://y/mcp']), 'replaced');

        $text = (string) file_get_contents($path);
        $parsed = json_decode($text, true);
        $this->assertFalse($parsed['autoEnableCodemode'], 'other content kept');
        $this->assertFalse($parsed['mcpServers']['fs']['enabled']);
        $this->assertSame('direct', $parsed['mcpServers']['fs']['exposure']);
        $this->assertSame('https://y/mcp', $parsed['mcpServers']['docs']['url']);
        $this->assertStringContainsString("\n\t\"mcpServers\"", $text, 'tabs stay tabs');

        $this->assertTrue(McpConfig::remove($path, 'docs'));
        $this->assertFalse(McpConfig::remove($path, 'docs'));
        $this->assertFalse(McpConfig::remove($this->home . '/nope.json', 'x'));

        // Enabling again and codemode exposure are the defaults, so the keys go rather than being written out.
        McpConfig::update($path, 'fs', ['enabled' => true, 'exposure' => 'codemode']);
        $this->assertSame(['command' => 'npx'], json_decode((string) file_get_contents($path), true)['mcpServers']['fs']);
    }

    // ---- tools ----------------------------------------------------------------------------------

    public function testToolNamesAreSanitizedShortenedAndKeptApart(): void
    {
        $this->assertSame('mcp__fs__read_file', McpTools::name('fs', 'read_file'));
        $this->assertSame('mcp__fs__a_b', McpTools::name('fs', 'a.b'));
        // Upstream's: everything but `[A-Za-z0-9_]` becomes `_`, `-` too, so the name is the
        // identifier a script calls it by.
        $this->assertSame('mcp__my_server__read_file', McpTools::name('my-server', 'read-file'));

        $long = McpTools::name('github', str_repeat('very_long_tool_name_', 5));
        $this->assertLessThanOrEqual(64, strlen($long));
        $this->assertMatchesRegularExpression('/_[0-9a-f]{8}$/', $long, 'a hash suffix tells it from its siblings');

        // `a.b` and `a_b` sanitise to one name; the second gets the hash.
        $taken = ['mcp__fs__a_b' => true];
        $second = McpTools::name('fs', 'a_b', static fn (string $n): bool => isset($taken[$n]));
        $this->assertNotSame('mcp__fs__a_b', $second);
        $this->assertStringStartsWith('mcp__fs__a_b_', $second);
    }

    public function testASchemaWithoutTypeOrPropertiesIsMadeAnObjectSchema(): void
    {
        $params = McpTools::parameters(['description' => 'no type']);
        $this->assertSame('object', $params['type']);
        $this->assertInstanceOf(\stdClass::class, $params['properties']);

        $params = McpTools::parameters(['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a']]);
        $this->assertSame(['a'], $params['required']);
    }

    public function testTheResultSchemaRelocatesTheServersLocalReferences(): void
    {
        // Upstream 24382bedd: the server's output schema sits at `#/properties/structuredContent` of
        // the result schema, so its `#/$defs/…` references are rewritten to keep resolving; data
        // keywords and property names are left as they are.
        $schema = McpTools::callToolResultSchema(['outputSchema' => [
            'type' => 'object',
            'properties' => [
                'items' => ['type' => 'array', 'items' => ['$ref' => '#/$defs/Item']],
                '$ref' => ['type' => 'string'],
                'self' => ['$ref' => '#'],
            ],
            'default' => ['$ref' => '#/kept'],
            '$defs' => ['Item' => ['type' => 'object', 'properties' => ['next' => ['$ref' => '#/$defs/Item']]]],
        ]]);

        $content = $schema['properties']['structuredContent'];
        $this->assertSame('#/properties/structuredContent/$defs/Item', $content['properties']['items']['items']['$ref']);
        $this->assertSame(['type' => 'string'], $content['properties']['$ref'], 'a property named $ref is a name');
        $this->assertSame('#/properties/structuredContent', $content['properties']['self']['$ref']);
        $this->assertSame(['$ref' => '#/kept'], $content['default'], 'data is not a schema');
        $this->assertSame('#/properties/structuredContent/$defs/Item', $content['$defs']['Item']['properties']['next']['$ref']);
        $this->assertArrayNotHasKey('_meta', $schema['properties'], 'scripts never see _meta');
        $this->assertTrue(McpTools::callToolResultSchema([])['properties']['structuredContent']);
    }

    public function testAResultsBlocksBecomeModelContentAndAnErrorResultKeepsItsBlocks(): void
    {
        $result = McpTools::convert('fs', 'read', ['content' => [
            ['type' => 'text', 'text' => 'hello'],
            ['type' => 'image', 'data' => 'AAAA', 'mimeType' => 'image/png'],
            ['type' => 'resource_link', 'uri' => 'file:///x.txt', 'name' => 'x', 'mimeType' => 'text/plain', 'size' => 2048],
            ['type' => 'resource', 'resource' => ['uri' => 'file:///y.json', 'mimeType' => 'application/json', 'blob' => base64_encode('{"a":1}')]],
            ['type' => 'audio', 'data' => '', 'mimeType' => 'audio/wav'],
        ]]);

        $texts = array_map(static fn ($b) => $b instanceof TextContent ? $b->text : '[image]', $result->content);
        $this->assertSame('hello', $texts[0]);
        $this->assertSame('[image]', $texts[1]);
        $this->assertSame('[Resource file:///x.txt "x" (text/plain, 2 KB)]', $texts[2]);
        $this->assertSame('{"a":1}', $texts[3], 'a JSON blob is text');
        $this->assertSame('[audio audio/wav omitted]', $texts[4]);
        $this->assertSame(['server' => 'fs', 'tool' => 'read'], $result->details);

        $failed = McpTools::convert('fs', 'write', ['content' => [
            ['type' => 'text', 'text' => 'disk full'], ['type' => 'image', 'data' => 'AAAA', 'mimeType' => 'image/png'],
        ], 'isError' => true]);
        $this->assertTrue($failed->isError);
        $this->assertSame('disk full', $failed->content[0]->text);
        $this->assertInstanceOf(\Pig\Ai\ImageContent::class, $failed->content[1]);
        $this->assertSame(['server' => 'fs', 'tool' => 'write'], $failed->details);
        $this->assertTrue($failed->structuredContent['isError']);
        $empty = McpTools::convert('fs', 'write', ['content' => [], 'isError' => true]);
        $this->assertTrue($empty->isError);
        $this->assertSame('MCP tool fs/write returned an error', $empty->content[0]->text);
    }

    public function testStructuredContentAloneBecomesJson(): void
    {
        $result = McpTools::convert('s', 't', ['content' => [], 'structuredContent' => ['answer' => 42]]);

        $this->assertStringContainsString('"answer": 42', $result->content[0]->text);
    }

    public function testLongTextIsCutInTheMiddleAndSavedWhole(): void
    {
        $text = implode("\n", array_map(static fn (int $n): string => "line {$n} " . str_repeat('x', 40), range(1, 1000)));
        $this->assertGreaterThan(McpTools::OUTPUT_MAX_BYTES, strlen($text));

        $result = McpTools::convert('s', 't', ['content' => [['type' => 'text', 'text' => $text], ['type' => 'image', 'data' => 'AA', 'mimeType' => 'image/png']]]);

        $this->assertCount(2, $result->content, 'one text block, and the image after it');
        $shown = $result->content[0]->text;
        $this->assertStringStartsWith('Warning: truncated output (original token count:', $shown);
        $this->assertStringContainsString('Total output lines: 1000', $shown);
        $this->assertStringContainsString('line 1 ', $shown, 'the start');
        $this->assertStringContainsString('line 1000 ', $shown, 'and the end');
        $this->assertMatchesRegularExpression('/…\d+ chars truncated…/', $shown);
        $this->assertInstanceOf(ImageContent::class, $result->content[1]);

        $path = $result->details['fullOutputPath'];
        $this->assertFileExists($path);
        $this->assertSame($text, file_get_contents($path));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4), 'only the user may read a result');
        unlink($path);
    }

    public function testTheMiddleCutLandsOnCharacterBoundaries(): void
    {
        // Four-byte characters, so any byte cut but a boundary one is a broken character.
        // 41 bytes of budget: 20 for the head (five whole characters), 21 for the tail, snapped
        // forward to a boundary — five more. Ninety go.
        [$cut, $removed] = McpTools::truncateMiddle(str_repeat('😀', 100), 41);

        $this->assertTrue(mb_check_encoding($cut, 'UTF-8'));
        $this->assertSame(90, $removed);
        $this->assertSame('😀😀😀😀😀…90 chars truncated…😀😀😀😀😀', $cut);
    }

    // ---- the extension end to end ---------------------------------------------------------------

    public function testTheExtensionConnectsAtSessionStartAndTheToolsReachTheAgent(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer(), '--annotations'], 'exposure' => 'direct'],
            'broken' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer(), '--exit-on', 'initialize']],
        ]]));

        $repo = dirname(__DIR__, 4);
        [$loaded, $errors] = ExtensionLoader::load($this->cwd, cliPaths: [$repo . '/extensions/pig-mcp/index.php'], home: $this->home);
        $this->assertSame([], $errors);
        $this->assertCount(1, $loaded);
        $ext = $loaded[0];

        $set = new CustomToolSet([]);
        $set->adopt($ext);
        $changes = 0;
        $set->onChange(static function () use (&$changes): void {
            $changes++;
        });

        $extensionRunner = new ExtensionRunner([new LoadedExtension($ext->path, $ext->resolved, \Pig\CodingAgent\Extensions\ExtensionLoader::nameOf($ext->path), $ext->api)], $this->cwd);
        $ui = new NoticingUi();
        $extensionRunner->initialize(static fn () => null, ui: $ui);

        Async::run(function () use ($extensionRunner): void {
            $extensionRunner->emit(new SessionStartEvent());
            // What the first prompt does: wait for the startup connections.
            $extensionRunner->emitBeforeAgentStart(['messageType' => 'user', 'prompt' => 'hi']);
        });

        $this->assertSame(['mcp__fixture__echo'], $set->names(), 'the connected server\'s tool, under its MCP name');
        $this->assertGreaterThanOrEqual(1, $changes, 'and the agent was told to pick it up');

        // The reachability warning may arrive before the failed connection's notice.
        $this->until(static fn (): bool => str_contains(implode("\n", $ui->notices), 'MCP servers need attention'));
        $problems = implode("\n", $ui->notices);
        $this->assertStringContainsString('MCP servers need attention', $problems);
        $this->assertStringContainsString('broken: failed:', $problems);
        $this->assertStringNotContainsString('fixture:', $problems, 'the one that connected is not a problem');

        // The tool runs through the connection.
        $tool = $set->find('mcp__fixture__echo');
        $this->assertNotNull($tool);
        $this->assertSame(['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false], $tool->annotations);
        $this->assertSame(\Pig\Agent\ToolReplay::Unsafe, $tool->replay);
        $result = Async::run(static fn () => ($tool->execute)('1', ['text' => 'round trip'], null, null, new \Pig\CodingAgent\Extensions\ExtensionContext('.')));
        $this->assertSame('echo: round trip', $result->content[0]->text);

        // `/mcp` names both, with the failure's first line.
        $command = $ext->api->commands()['mcp'] ?? null;
        $this->assertNotNull($command);
        // No terminal: `/mcp` prints the status rather than opening the manager.
        Async::run(function () use ($command, $ui): void {
            ($command->handler)('', new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: false));
        });
        $status = end($ui->notices);
        $this->assertStringContainsString('fixture: connected, 1 tools (direct)', $status);
        // `broken` names no exposure, so it has upstream's default, which is codemode.
        $this->assertStringContainsString('broken: failed (codemode)', $status);
        $this->assertStringContainsString('MCP connection closed', $status);

        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
        Loop::get()->tick();
        $this->assertTrue(Loop::get()->isIdle(), 'nothing left running after shutdown');
    }

    /**
     * Arguments arrive decoded into PHP arrays, where `{}` and `[]` are the same `[]`: the server's
     * own schema decides which each empty one goes out as (`JsonSchema::objects()`).
     */
    public function testAnEmptyObjectArgumentReachesTheServerAsAnObjectAndAnEmptyArrayAsAnArray(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer(), '--raw-arguments'], 'exposure' => 'direct'],
        ]]));

        $repo = dirname(__DIR__, 4);
        [$loaded, $errors] = ExtensionLoader::load($this->cwd, cliPaths: [$repo . '/extensions/pig-mcp/index.php'], home: $this->home);
        $this->assertSame([], $errors);
        $ext = $loaded[0];

        $set = new CustomToolSet([]);
        $set->adopt($ext);
        $extensionRunner = new ExtensionRunner([new LoadedExtension($ext->path, $ext->resolved, \Pig\CodingAgent\Extensions\ExtensionLoader::nameOf($ext->path), $ext->api)], $this->cwd);
        $extensionRunner->initialize(static fn () => null, ui: new NoticingUi());

        Async::run(function () use ($extensionRunner): void {
            $extensionRunner->emit(new SessionStartEvent());
            $extensionRunner->emitBeforeAgentStart(['messageType' => 'user', 'prompt' => 'hi']);
        });

        $tool = $set->find('mcp__fixture__echo');
        $this->assertNotNull($tool);
        $call = static fn (array $params) => Async::run(static fn () => ($tool->execute)('1', $params, null, null, new \Pig\CodingAgent\Extensions\ExtensionContext('.')))->content[0]->text;

        $this->assertSame('{"text":"x","filter":{},"tags":[]}', $call(['text' => 'x', 'filter' => [], 'tags' => []]));
        $this->assertSame('{"filter":{"a":1},"tags":["b"]}', $call(['filter' => ['a' => 1], 'tags' => ['b']]));
        $this->assertSame('{}', $call([]), 'no arguments is still an object');

        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
        Loop::get()->tick();
    }

    public function testAServerAnExtensionRegistersIsConnectedAndHiddenWhenItUnregisters(): void
    {
        // `mcp.json` names `fixture`, so the registered `fixture` is overridden and only `reg` connects.
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer()], 'exposure' => 'direct'],
        ]]));
        $fixture = var_export(self::fixtureServer(), true);
        $registrar = $this->root . '/registrar.php';
        file_put_contents($registrar, <<<PHP
        <?php
        use Pig\\CodingAgent\\Extensions\\ExtensionApi;
        return static function (ExtensionApi \$pig): void {
            \$pig->registerMcpServer('reg', ['command' => PHP_BINARY, 'args' => [{$fixture}], 'exposure' => 'direct']);
            \$pig->registerMcpServer('fixture', ['command' => PHP_BINARY, 'args' => [{$fixture}], 'exposure' => 'direct']);
            \$pig->registerCommand('unreg', ['handler' => static fn () => \$pig->unregisterMcpServer('reg')]);
            \$pig->registerCommand('rereg', ['handler' => static fn () => \$pig->registerMcpServer('late', ['command' => PHP_BINARY, 'args' => [{$fixture}], 'exposure' => 'direct'])]);
            \$pig->registerCommand('restore', ['handler' => static fn () => \$pig->registerMcpServer('reg', ['command' => PHP_BINARY, 'args' => [{$fixture}], 'exposure' => 'direct'])]);
        };
        PHP);

        $repo = dirname(__DIR__, 4);
        [$loaded, $errors] = ExtensionLoader::load($this->cwd, cliPaths: [$repo . '/extensions/pig-mcp/index.php', $registrar], home: $this->home);
        $this->assertSame([], $errors);
        $this->assertCount(2, $loaded);
        [$mcp, $reg] = $loaded;

        $set = new CustomToolSet([]);
        $set->adopt($mcp);
        $extensionRunner = new ExtensionRunner([new LoadedExtension($mcp->path, $mcp->resolved, \Pig\CodingAgent\Extensions\ExtensionLoader::nameOf($mcp->path), $mcp->api), new LoadedExtension($reg->path, $reg->resolved, \Pig\CodingAgent\Extensions\ExtensionLoader::nameOf($reg->path), $reg->api)], $this->cwd);
        $ui = new NoticingUi();
        $extensionRunner->initialize(static fn () => null, ui: $ui);

        Async::run(function () use ($extensionRunner): void {
            $extensionRunner->emit(new SessionStartEvent());
            $extensionRunner->emitBeforeAgentStart(['messageType' => 'user', 'prompt' => 'hi']);
        });

        $names = $set->names();
        sort($names);
        $this->assertSame(['mcp__fixture__echo', 'mcp__reg__echo'], $names, 'the file\'s server and the registered one, once each');

        // `/mcp` says whose the registered one is, and that the file won the other name.
        $command = $mcp->api->commands()['mcp'] ?? null;
        Async::run(function () use ($command, $ui): void {
            ($command->handler)('', new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: false));
        });
        $status = end($ui->notices);
        $this->assertStringContainsString('reg: connected, 1 tools (direct)', $status);
        $this->assertStringContainsString('"fixture" registered by ' . $registrar . ' is overridden by "fixture" in', $status);

        // Unregistered mid-session: the connection closes and its definition is hidden.
        $prepared = $set->find('mcp__reg__echo');
        $unreg = $reg->api->commands()['unreg'];
        Async::run(function () use ($unreg): void {
            ($unreg->handler)('', new \Pig\CodingAgent\Extensions\ExtensionContext('.'));
        });
        $this->turn();
        $this->assertSame('hidden', $set->find('mcp__reg__echo')?->exposure);
        $this->assertSame('direct', $set->find('mcp__fixture__echo')?->exposure);
        try {
            Async::run(static fn () => ($prepared->execute)('1', ['text' => 'stale'], null, null, new \Pig\CodingAgent\Extensions\ExtensionContext('.')));
            $this->fail('a prepared call cannot reach a withdrawn server');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('is disabled', $error->getMessage());
        }

        // Registered mid-session: connected right away.
        $rereg = $reg->api->commands()['rereg'];
        Async::run(function () use ($rereg): void {
            ($rereg->handler)('', new \Pig\CodingAgent\Extensions\ExtensionContext('.'));
        });
        $this->until(static fn (): bool => in_array('mcp__late__echo', $set->names(), true));
        $names = $set->names();
        sort($names);
        $this->assertSame(['mcp__fixture__echo', 'mcp__late__echo', 'mcp__reg__echo'], $names);
        $this->assertSame('hidden', $set->find('mcp__reg__echo')?->exposure);

        $restore = $reg->api->commands()['restore'];
        Async::run(static fn () => ($restore->handler)('', new \Pig\CodingAgent\Extensions\ExtensionContext('.')));
        $this->until(static fn (): bool => $set->find('mcp__reg__echo')?->exposure === 'direct');
        $result = Async::run(static fn () => ($prepared->execute)('2', ['text' => 'restored'], null, null, new \Pig\CodingAgent\Extensions\ExtensionContext('.')));
        $this->assertSame('echo: restored', $result->content[0]->text, 'prepared calls resolve the replacement connection');

        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
        Loop::get()->tick();
        $this->assertTrue(Loop::get()->isIdle(), 'nothing left running after shutdown');
    }

    public function testAWithdrawnToolIsHiddenOnListChanged(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer(), '--drop-tool'], 'exposure' => 'direct'],
        ]]));
        [$set, $runner, , $session] = $this->start();
        $name = 'mcp__fixture__echo';
        $prepared = $set->find($name);
        $this->assertSame('direct', $prepared?->exposure);
        $this->assertContains($name, $session->activeTools());

        try {
            $result = Async::run(static fn () => $session->executeTool($name, ['text' => 'last']));
            $this->assertSame('echo: last', $result->content[0]->text);
            $this->until(static fn (): bool => $set->find($name)?->exposure === 'hidden');
            $this->assertNotContains($name, $session->activeTools());
            $session->setActiveTools(['read', $name]);
            $this->assertNotContains($name, $session->activeTools());

            try {
                Async::run(static fn () => ($prepared->execute)('old', [], null, null, new \Pig\CodingAgent\Extensions\ExtensionContext('.')));
                $this->fail('a prepared call cannot reach a withdrawn tool');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('is no longer available', $error->getMessage());
            }
        } finally {
            Async::run(fn () => $runner->emit(new SessionShutdownEvent()));
        }
    }

    public function testAScriptReachesTheServersItNamesOrEveryOneWhenItSearches(): void
    {
        // Upstream's `getScriptReach()` and `reachesServer()`, which decide what a codemode call
        // waits for in the MCP extension's `tool_call` handler.
        require_once dirname(__DIR__, 4) . '/extensions/pig-codemode/CodemodeDescription.php';
        $reach = static fn (mixed $code): string|array => \PigCodemode\CodemodeDescription::scriptReach($code);

        $this->assertSame('all', $reach('return search_tools("echo");'));
        $this->assertSame('all', $reach('return count(ALL_TOOLS);'));
        $this->assertTrue(\Pig\CodingAgent\McpServers::reachesServer($reach('return $tools->mcp__fixture__echo(["text" => "x"]);'), 'fixture'));
        $this->assertTrue(\Pig\CodingAgent\McpServers::reachesServer($reach('return $tools->{"mcp__my_docs__" . $name}();'), 'my-docs'));
        $this->assertFalse(\Pig\CodingAgent\McpServers::reachesServer($reach('return 1 + 1;'), 'fixture'));
        $this->assertSame([], $reach(null));
    }

    public function testTheFirstPromptDoesNotWaitForACodemodeServer(): void
    {
        // Upstream's `waitForDirectServers()`: only a server with direct tools holds up the prompt.
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'slow' => ['command' => PHP_BINARY, 'args' => ['-r', 'sleep(30);']],
        ]]));

        [, $extensionRunner] = $this->load();
        $extensionRunner->initialize(static fn () => null, ui: new NoticingUi());
        $started = microtime(true);

        Async::run(function () use ($extensionRunner): void {
            $extensionRunner->emit(new SessionStartEvent());
            $extensionRunner->emitBeforeAgentStart(['messageType' => 'user', 'prompt' => 'hi']);
        });

        $this->assertLessThan(2.0, microtime(true) - $started);
        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
    }

    public function testACodemodeExposedToolIsRegisteredDeferredNotDeclaredAndCallableFromOtherTools(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer()]],   // upstream's default exposure: codemode
        ]]));

        [$set, $extensionRunner, $ui, $session] = $this->start();

        // Upstream's `toToolExposure()`: registered `deferred`, with its server as its namespace,
        // and not declared; nothing said about it.
        $all = array_column($session->allTools(), null, 'name');
        $this->assertSame('deferred', $all['mcp__fixture__echo']['exposure']);
        $this->assertFalse($all['mcp__fixture__echo']['active']);
        $this->assertSame(['name' => 'mcp__fixture', 'aliases' => ['fixture']], array_intersect_key($all['mcp__fixture__echo']['namespace'], ['name' => 1, 'aliases' => 1]), "upstream's: the namespace, the server's name an alias");
        $this->assertSame(['read'], $session->activeTools(), 'no codemode loaded here, so nothing to activate');
        // And upstream's warning says so, once.
        $warning = 'MCP tools are only reachable from the codemode or tool_search tool, but neither is active; they cannot be called.';
        $this->assertSame(1, count(array_keys($ui->notices, "[warning] {$warning}", true)), implode("\n", $ui->notices));

        // Callable from other tools (upstream's `ctx.executeTool()`), with the whole CallToolResult
        // as the structured result a codemode script receives.
        $result = Async::run(static fn () => $session->executeTool('mcp__fixture__echo', ['text' => 'via script']));
        $this->assertSame('echo: via script', $result->content[0]->text);
        $this->assertSame([['type' => 'text', 'text' => 'echo: via script']], $result->structuredContent['content']);

        // The status says so too.
        $this->assertStringContainsString('fixture: connected, 1 tools (codemode)', $this->mcpStatus());

        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
    }

    /**
     * Upstream 0.99.2: `-` becomes `_` in tool and namespace names, and every tool of a server whose
     * name then collides gets the hash suffix. pig kept `-`, so `read-file` and `read_file` were one
     * identifier and a script calling `$tools->mcp__s__read_file()` ran whichever came first.
     */
    public function testToolsWhoseNamesSanitizeAlikeAllGetAHashAndEachRunsItself(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fix-ture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer(), '--colliding'], 'exposure' => 'direct'],
        ]]));

        [$set, $extensionRunner, $ui, $session] = $this->start();
        $names = array_values(array_filter(array_column($session->allTools(), 'name'), static fn (string $n): bool => str_starts_with($n, 'mcp__fix_ture__')));

        $this->assertContains('mcp__fix_ture__echo', $names, 'a name that collides with nothing stays plain');
        $reads = array_values(array_filter($names, static fn (string $n): bool => str_starts_with($n, 'mcp__fix_ture__read_file')));
        $this->assertCount(2, $reads);
        $this->assertNotContains('mcp__fix_ture__read_file', $reads, 'neither keeps the plain name, whatever the order');

        $answers = array_map(static fn (string $n): string => Async::run(static fn () => $session->executeTool($n, []))->content[0]->text, $reads);
        sort($answers);
        $this->assertSame(['called read-file', 'called read_file'], $answers);

        $namespace = array_column($session->allTools(), null, 'name')['mcp__fix_ture__echo']['namespace'];
        $this->assertSame(['mcp__fix_ture', ['fix-ture']], [$namespace['name'], $namespace['aliases']]);

        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
    }

    /** Upstream's: "Names that differ only in `-` and `_` would share a namespace." */
    public function testAServerNameThatSharesAnothersNamespaceIsRejected(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'my-server' => ['command' => 'npx'],
            'my_server' => ['command' => 'uvx'],
        ]]));

        $config = McpConfig::load($this->home, $this->cwd, projectTrusted: true);

        $this->assertSame(['my-server'], array_map(static fn ($e) => $e->name, $config->servers));
        $this->assertSame([$this->home . '/mcp.json: server "my_server" conflicts with "my-server"'], $config->errors);
    }

    public function testADeferredToolIsDeclaredOnlyOnceToolSearchFindsIt(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer()], 'exposure' => 'deferred'],
        ]]));

        [$set, $extensionRunner, $ui, $session] = $this->start();

        // Upstream's `ensureDiscoveryActive()`: a `deferred` server activates `tool_search`; the tool waits.
        $this->assertSame(['read', 'tool_search'], $session->activeTools(), 'the deferred tool is not declared yet');
        $search = $set->find('tool_search');

        // `/mcp` says how many are waiting.
        $command = $this->extension->api->commands()['mcp'];
        Async::run(fn () => ($command->handler)('', new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: false)));
        $this->assertStringContainsString('fixture: connected, 1 tools (1 waiting for tool_search) (deferred)', end($ui->notices));

        // A query that matches nothing loads nothing.
        $ctx = new \Pig\CodingAgent\Extensions\ExtensionContext('.');
        $none = Async::run(static fn () => ($search->execute)('1', ['query' => 'weather forecast'], null, null, $ctx));
        $this->assertSame('No matching tools found.', $none->content[0]->text);
        $this->assertSame(['read', 'tool_search'], $session->activeTools());

        // One that matches declares it, and says so for the next call.
        $found = Async::run(static fn () => ($search->execute)('2', ['query' => 'echo some text'], null, null, $ctx));
        $this->assertStringStartsWith("Loaded 1 tool. They are available from your next call:\n- mcp__fixture__echo:", $found->content[0]->text);
        $this->assertSame(['loaded' => ['mcp__fixture__echo']], $found->details);
        $this->assertSame(['read', 'tool_search', 'mcp__fixture__echo'], $session->activeTools(), '`tool_search` stays, as upstream\'s stays active');

        // And the loaded tool works.
        $result = Async::run(static fn () => $session->executeTool('mcp__fixture__echo', ['text' => 'hi']));
        $this->assertSame('echo: hi', $result->content[0]->text);

        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
    }

    public function testADeferredToolAResumedTranscriptDeclaredIsRegisteredWhenItsServerConnects(): void
    {
        // Upstream's "declares tools tool_search loaded again on resume once their server connects":
        // the session restores its loadout before the server is there, and the tool arrives
        // declared rather than waiting for `tool_search` again.
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer()], 'exposure' => 'deferred'],
        ]]));

        [$set, $extensionRunner, $session] = $this->load();
        $extensionRunner->initialize(static fn () => null, ui: new NoticingUi());

        // What the transcript of the earlier session declared, `tool_search` having loaded the tool.
        $session->restore([new \Pig\Ai\SystemMessage('', ['cwd' => 'x'], [
            new \Pig\Ai\Tool('read', 'Read', []),
            new \Pig\Ai\Tool('tool_search', 'Search', []),
            new \Pig\Ai\Tool('mcp__fixture__echo', 'Echo', []),
        ])]);
        $this->assertTrue($session->isToolPending('mcp__fixture__echo'));

        Async::run(function () use ($extensionRunner): void {
            $extensionRunner->emit(new SessionStartEvent());
            $extensionRunner->emitBeforeAgentStart(['messageType' => 'user', 'prompt' => 'hi']);
        });
        $this->untilServersSettle();

        $this->assertSame(['read', 'tool_search', 'mcp__fixture__echo'], $session->activeTools());
        $this->assertFalse($session->isToolPending('mcp__fixture__echo'));

        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
    }

    public function testEveryPromptListsTheServersWhoseToolsAreNotDeclared(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer()], 'exposure' => 'deferred', 'description' => 'Echoes text.'],
        ]]));
        [, $extensionRunner] = $this->start();

        $options = new \Pig\CodingAgent\Prompt\SystemPromptOptions();
        Async::run(static fn () => $extensionRunner->emitBeforeAgentStart(['messageType' => 'user', 'prompt' => 'again'], $options));

        $this->assertSame([McpServersSection::NAME => "MCP servers whose tools are not declared to you. Load the tools of `tool_search` servers with `tool_search`.\n- mcp__fixture (tool_search): Echoes text."], $options->sections);

        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
    }

    // ---- the `mcp_servers` section: upstream's "MCP servers section" ----------------------------

    /** @return array{entry: ServerEntry, instructions?: string} */
    private static function listing(string $name, ?string $description = null, ?string $exposure = null, ?string $instructions = null): array
    {
        $config = ['command' => 'x', ...($description !== null ? ['description' => $description] : []), ...($exposure !== null ? ['exposure' => $exposure] : [])];

        return ['entry' => new ServerEntry($name, $config, 'test', 'global'), ...($instructions !== null ? ['instructions' => $instructions] : [])];
    }

    public function testTheSectionListsServersWithHowTheirToolsAreReachedAndTheFirstLineOfTheirDescription(): void
    {
        $section = McpServersSection::render([
            self::listing('docs', "Docs search.\nMore."),
            self::listing('later', null, 'deferred'),
            self::listing('direct', 'Declared.', 'direct'),
            self::listing('plain', null, null, 'From instructions.'),
        ]);

        $this->assertSame([
            '- mcp__docs (codemode): Docs search.',
            '- mcp__later (tool_search)',
            '- mcp__plain (codemode): From instructions.',
        ], array_slice(explode("\n", (string) $section), 1));
        $this->assertNull(McpServersSection::render([self::listing('direct', 'Declared.', 'direct')]));
    }

    public function testTheSectionShortensDescriptionsToFitTheSizeLimit(): void
    {
        $servers = array_map(static fn (int $index): array => self::listing("server{$index}", str_repeat('x', 400)), range(0, 39));
        $section = (string) McpServersSection::render($servers);

        $this->assertLessThanOrEqual(McpServersSection::MAX_SERVERS_SECTION_CHARS, mb_strlen($section));
        $this->assertCount(41, explode("\n", $section));
        $this->assertStringContainsString('- mcp__server39 (codemode): x', $section);
    }

    public function testTheSectionLeavesOutTheLastServersWhenTheirNamesAloneDoNotFit(): void
    {
        $servers = array_map(static fn (int $index): array => self::listing("server-with-a-long-name-{$index}", 'desc'), range(0, 199));
        $section = (string) McpServersSection::render($servers);

        $this->assertLessThanOrEqual(McpServersSection::MAX_SERVERS_SECTION_CHARS, mb_strlen($section));
        $lines = explode("\n", $section);
        $this->assertMatchesRegularExpression('/^- … \d+ more servers; find their tools with search_tools\(\)$/u', end($lines));
        preg_match('/(\d+) more/', end($lines), $match);
        $this->assertSame(200, count($lines) - 2 + (int) $match[1]);
    }

    // ---- the manager ----------------------------------------------------------------------------

    public function testTheManagerListsServersAndDisablingOneWritesTheFileAndTakesItsToolsAway(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer()], 'exposure' => 'direct'],
            'broken' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer(), '--exit-on', 'initialize']],
        ]]));

        [$set, $extensionRunner, , $session] = $this->start();
        [$terminal, $tui, $ui] = $this->terminal();
        $this->assertSame(['read', 'mcp__fixture__echo'], $session->activeTools());

        $command = $this->extension->api->commands()['mcp'];
        $ctx = new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: true);
        $open = Async::spawn(static fn () => ($command->handler)('', $ctx));
        $this->turn();

        // The list: the failed server first, because it needs the user, and every row says its state.
        $screen = $this->screenOf($tui);
        $this->assertStringContainsString('MCP servers', $screen);
        $this->assertMatchesRegularExpression('/broken.*failed: MCP connection closed.*codemode.*global/', $screen);
        $this->assertMatchesRegularExpression('/fixture.*connected · 1 tool · direct · global/', $screen);
        $this->assertLessThan(strpos($screen, 'fixture'), strpos($screen, 'broken'), 'the one that needs attention first');

        // Down to `fixture`, Enter: its menu — the transport, the state, and the actions.
        $terminal->type("\e[B");
        $terminal->type("\r");
        $this->turn();
        $screen = $this->screenOf($tui);
        $this->assertStringContainsString('MCP server fixture', $screen);
        // The path is one line of text the view wraps at 100 columns; where the checkout lives
        // decides whether it fits, so it is compared with the wrap taken out.
        $this->assertStringContainsString(self::fixtureServer(), implode('', array_map(trim(...), explode("\n", $screen))));
        $this->assertStringContainsString('State: connected · 1 tool', $screen);
        $this->assertMatchesRegularExpression('/Tools\s+1 offered/', $screen);
        $this->assertMatchesRegularExpression('/Disable\s+saved to the global mcp.json/', $screen);

        // Tools: the one tool, with its name.
        $terminal->type("\r");
        $this->turn();
        $screen = $this->screenOf($tui);
        $this->assertStringContainsString('Tools of fixture', $screen);
        $this->assertStringContainsString('Exposure direct: declared to the model like built-in tools', $screen);
        $this->assertStringContainsString('echo', $screen);
        $terminal->type("\e");
        $this->turn();

        // Down to Disable (Tools, Reconnect, Exposure, Disable), Enter.
        $terminal->type("\e[B");
        $terminal->type("\e[B");
        $terminal->type("\e[B");
        $terminal->type("\r");
        $this->until(fn (): bool => str_contains($this->screenOf($tui), 'State: disabled'));

        $this->assertSame(['read'], $session->activeTools(), 'its tool is gone from the agent');
        $this->assertSame('hidden', $set->find('mcp__fixture__echo')?->exposure);
        $this->assertSame('hidden', array_column($session->allTools(), 'exposure', 'name')['mcp__fixture__echo']);
        $this->assertFalse(json_decode((string) file_get_contents($this->home . '/mcp.json'), true)['mcpServers']['fixture']['enabled'], 'and the file says so');
        $screen = $this->screenOf($tui);
        $this->assertStringContainsString('State: disabled', $screen);
        $this->assertMatchesRegularExpression('/Enable\s+saved to the global mcp.json/', $screen, 'the menu offers the way back');

        // Enable again: the connection comes back and so does the tool.
        $terminal->type("\r");
        // The tool is back the moment the connection is, which is *before* the menu is redrawn —
        // a key typed in that window lands on the status screen, which takes none. Wait for the menu.
        $this->until(fn (): bool => str_contains($this->screenOf($tui), 'State: connected'));
        $this->assertSame(['read', 'mcp__fixture__echo'], $session->activeTools());
        $this->assertArrayNotHasKey('enabled', json_decode((string) file_get_contents($this->home . '/mcp.json'), true)['mcpServers']['fixture'], 'the default is not written out');

        // Esc back to the list, Esc closes the manager.
        $terminal->type("\e");
        $this->turn();
        $this->assertStringContainsString('MCP servers', $this->screenOf($tui));
        $terminal->type("\e");
        $this->turn();
        $this->assertTrue($open->isComplete(), 'the command returned');
        $this->assertStringNotContainsString('MCP servers', $this->screenOf($tui), 'and the overlay is empty');

        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
    }

    public function testChangingTheExposureInTheManagerIsSavedAndReRegistersTheTools(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer()], 'exposure' => 'direct'],
        ]]));

        [$set, $extensionRunner, , $session] = $this->start();
        [$terminal, $tui, $ui] = $this->terminal();
        $this->assertSame(['read', 'mcp__fixture__echo'], $session->activeTools());

        $command = $this->extension->api->commands()['mcp'];
        Async::spawn(static fn () => ($command->handler)('', new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: true)));
        $this->turn();
        $terminal->type("\r");                 // fixture
        $this->turn();
        $terminal->type("\e[B");               // Tools → Reconnect
        $terminal->type("\e[B");               // → Exposure
        $terminal->type("\r");
        $this->turn();

        $screen = $this->screenOf($tui);
        $this->assertStringContainsString('Exposure of fixture', $screen);
        $this->assertStringContainsString('✓ direct', $screen);

        // Up from `direct` is `deferred`.
        $terminal->type("\e[A");
        $terminal->type("\r");
        $this->turn();

        $this->assertSame('deferred', json_decode((string) file_get_contents($this->home . '/mcp.json'), true)['mcpServers']['fixture']['exposure']);
        $this->assertSame(['read', 'tool_search'], $session->activeTools(), 'the tool went behind tool_search, which upstream\'s `ensureDiscoveryActive()` then activates; the one that was declared is gone');
        $this->assertSame('deferred', array_column($session->allTools(), 'exposure', 'name')['mcp__fixture__echo']);
        $this->assertStringContainsString('Exposure', $this->screenOf($tui));

        $terminal->type("\e");
        $terminal->type("\e");
        $this->turn();
        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
    }

    public function testTheListRedrawsWhileAServerIsStillConnecting(): void
    {
        // A server that sleeps before reading anything: the manager is opened before it is connected
        // and its row has to change from `connecting…` to `connected` without anybody pressing a key.
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'slow' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer(), '--slow-start'], 'exposure' => 'direct'],
        ]]));

        $repo = dirname(__DIR__, 4);
        [$loaded] = ExtensionLoader::load($this->cwd, cliPaths: [$repo . '/extensions/pig-mcp/index.php'], home: $this->home);
        $this->extension = $loaded[0];
        $set = new CustomToolSet([]);
        $set->adopt($this->extension);
        $extensionRunner = new ExtensionRunner([new LoadedExtension($this->extension->path, $this->extension->resolved, $this->extension->name, $this->extension->api)], $this->cwd);
        [$terminal, $tui, $ui] = $this->terminal();
        $extensionRunner->initialize(static fn () => null, ui: $ui);

        Async::spawn(fn () => $extensionRunner->emit(new SessionStartEvent()));
        $this->turn(3);

        $command = $this->extension->api->commands()['mcp'];
        Async::spawn(static fn () => ($command->handler)('', new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: true)));
        $this->turn(3);
        $this->assertMatchesRegularExpression('/slow.*(connecting…|starting)/', $this->screenOf($tui));

        $this->until(fn (): bool => str_contains($this->screenOf($tui), 'connected'));

        $this->assertMatchesRegularExpression('/slow.*connected · 1 tool/', $this->screenOf($tui), 'the row changed by itself');

        $terminal->type("\e");
        $this->turn();
        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
    }

    // ---- resources ------------------------------------------------------------------------------

    public function testAServerWithResourcesBringsTheThreeResourceToolsAndTheyWork(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'docs' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer(), '--resources'], 'exposure' => 'direct'],
            'plain' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer()], 'exposure' => 'direct'],
        ]]));

        [$set, $extensionRunner, , $session] = $this->start();

        $names = $session->activeTools();
        sort($names);
        $this->assertSame(
            ['list_mcp_resource_templates', 'list_mcp_resources', 'mcp__docs__echo', 'mcp__plain__echo', 'read', 'read_mcp_resource'],
            $names,
            'the resource tools once, not per server, and declared because a server with resources is direct',
        );

        $ctx = new \Pig\CodingAgent\Extensions\ExtensionContext('.');
        $call = static fn (string $tool, array $params) => Async::run(static fn () => ($set->find($tool)->execute)('1', $params, null, null, $ctx));
        $json = static fn (AgentToolResult $result): array => json_decode($result->content[0]->text, true);

        // Every page of every server with resources; icons, _meta and the MCP App resource left out.
        $all = $json($call('list_mcp_resources', []));
        $this->assertSame([
            ['server' => 'docs', 'uri' => 'file:///readme.md', 'name' => 'readme', 'mimeType' => 'text/markdown'],
            ['server' => 'docs', 'uri' => 'file:///notes.txt', 'name' => 'notes', 'mimeType' => 'text/plain', 'size' => 5],
        ], $all['resources']);
        $this->assertArrayNotHasKey('server', $all);
        $this->assertArrayNotHasKey('errors', $all);

        // One server: one page, and the cursor continues it.
        $first = $json($call('list_mcp_resources', ['server' => 'docs']));
        $this->assertSame('docs', $first['server']);
        $this->assertCount(1, $first['resources']);
        $this->assertSame('page2', $first['nextCursor']);
        $second = $json($call('list_mcp_resources', ['server' => 'docs', 'cursor' => 'page2']));
        $this->assertSame('notes', $second['resources'][0]['name']);
        $this->assertArrayNotHasKey('nextCursor', $second);

        $templates = $json($call('list_mcp_resource_templates', []));
        $this->assertSame([['server' => 'docs', 'uriTemplate' => 'file:///{path}', 'name' => 'any file']], $templates['resourceTemplates']);

        // Reading: text as text, several contents labelled, a binary one saved to a file, an empty one said so.
        $this->assertSame('# Hello', $call('read_mcp_resource', ['server' => 'docs', 'uri' => 'file:///readme.md'])->content[0]->text);
        $dir = $call('read_mcp_resource', ['server' => 'docs', 'uri' => 'file:///dir']);
        $texts = array_map(static fn ($b) => $b instanceof TextContent ? $b->text : '[image]', $dir->content);
        $this->assertSame(['file:///dir/a:', 'A', 'file:///dir/b.png:', '[image]'], $texts, 'a png resource reaches the model as an image');
        $this->assertSame('Resource file:///empty is empty.', $call('read_mcp_resource', ['server' => 'docs', 'uri' => 'file:///empty'])->content[0]->text);
        $this->assertSame(['server' => 'docs', 'tool' => 'read_mcp_resource'], $call('read_mcp_resource', ['server' => 'docs', 'uri' => 'file:///readme.md'])->details);

        // The refusals name what was wrong.
        foreach ([
            [['server' => 'plain'], 'MCP server "plain" has no resources. Servers with resources: docs'],
            [['cursor' => 'page2'], 'cursor can only be used when a server is specified'],
            [['server' => 7], 'server must be a string'],
        ] as [$params, $complaint]) {
            try {
                $call('list_mcp_resources', $params);
                $this->fail('refused: ' . json_encode($params));
            } catch (AgentError $error) {
                $this->assertSame($complaint, $error->getMessage());
            }
        }

        try {
            $call('read_mcp_resource', ['server' => 'docs']);
            $this->fail('uri required');
        } catch (AgentError $error) {
            $this->assertSame('uri must be provided', $error->getMessage());
        }

        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
    }

    public function testTheResourceToolsTakeTheWidestExposureAndGoWhenNoServerHasResources(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'docs' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer(), '--resources'], 'exposure' => 'deferred'],
        ]]));

        [$set, $extensionRunner, , $session] = $this->start();

        // A deferred server's resources: the tools wait behind tool_search, with the server's tool.
        $this->assertSame(['read', 'tool_search'], $session->activeTools());
        $this->assertSame('deferred', array_column($session->allTools(), 'exposure', 'name')['list_mcp_resources']);
        $search = $set->find('tool_search');
        $ctx = new \Pig\CodingAgent\Extensions\ExtensionContext('.');
        $found = Async::run(static fn () => ($search->execute)('1', ['query' => 'list resources'], null, null, $ctx));
        $this->assertStringContainsString('list_mcp_resources', $found->content[0]->text);
        $this->assertContains('list_mcp_resources', $session->activeTools(), 'loaded like any deferred tool');

        // Disabling the only server with resources takes them away, loaded or not.
        $command = $this->extension->api->commands()['mcp'];
        [$terminal, $tui, $ui] = $this->terminal();
        Async::spawn(static fn () => ($command->handler)('', new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: true)));
        $this->turn();
        $terminal->type("\r");                               // docs
        $this->turn();
        $terminal->type("\e[B");                             // Tools → Reconnect
        $terminal->type("\e[B");                             // → Exposure
        $terminal->type("\e[B");                             // → Disable
        $terminal->type("\r");
        $this->until(fn (): bool => str_contains($this->screenOf($tui), 'State: disabled'));
        $this->assertSame(['read', 'tool_search'], $session->activeTools(), 'no server with resources, no resource tools; tool_search stays, as upstream\'s does');
        $this->assertSame('hidden', array_column($session->allTools(), 'exposure', 'name')['list_mcp_resources']);

        $terminal->type("\e");
        $terminal->type("\e");
        $this->turn();
        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
    }

    public function testAResourceLinkNamesTheReaderOnlyWhileItReachesTheServersResources(): void
    {
        $withTools = McpTools::convert('docs', 't', ['content' => [['type' => 'resource_link', 'uri' => 'file:///x', 'name' => 'x']]], readableResources: true);
        $without = McpTools::convert('docs', 't', ['content' => [['type' => 'resource_link', 'uri' => 'file:///x', 'name' => 'x']]]);

        $this->assertSame('[Resource file:///x "x". Read it with read_mcp_resource (server "docs")]', $withTools->content[0]->text);
        $this->assertSame('[Resource file:///x "x"]', $without->content[0]->text);
    }

    // ---- the log --------------------------------------------------------------------------------

    public function testWhatAServerLogsGoesToMcpLogWithContinuationLinesIndented(): void
    {
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'fixture' => ['command' => PHP_BINARY, 'args' => [self::fixtureServer(), '--log-on-call'], 'exposure' => 'direct'],
        ]]));

        [$set, $extensionRunner] = $this->start();
        $tool = $set->find('mcp__fixture__echo');
        Async::run(static fn () => ($tool->execute)('1', ['text' => 'hi'], null, null, new \Pig\CodingAgent\Extensions\ExtensionContext('.')));
        // The notification arrived before the reply, so the log is already written; a bare
        // `tick()` here would block in `select` on the server's pipes with nothing to read.

        $log = (string) file_get_contents($this->home . '/mcp.log');
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z \[fixture\] warning echo: called with\n    \{"text":"hi"\}\n$/', $log);

        Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
    }

    public function testTheLogFormatsAnyShapeAndRotatesPastTheLimit(): void
    {
        $this->assertSame("1970-01-01T00:00:01.500Z [s] info plain\n", \PigMcp\McpServerLog::format('s', 'plain', 1.5));
        $this->assertSame("1970-01-01T00:00:00.000Z [s] info {\"a\":1}\n", \PigMcp\McpServerLog::format('s', ['data' => ['a' => 1]], 0.0), 'structured data is JSON');
        $this->assertSame("1970-01-01T00:00:00.000Z [s] info null\n", \PigMcp\McpServerLog::format('s', ['a' => 1], 0.0), "an object is the message record, as upstream reads it: no data is null");
        $this->assertSame("1970-01-01T00:00:00.000Z [s] error db: boom\n", \PigMcp\McpServerLog::format('s', ['level' => 'error', 'logger' => 'db', 'data' => 'boom'], 0.0));

        $path = $this->home . '/deep/mcp.log';
        $log = new \PigMcp\McpServerLog($path);
        $log->write('s', 'first');
        $this->assertFileExists($path, 'the directory is made');

        // Past the limit: the next write rotates first.
        file_put_contents($path, str_repeat('x', \PigMcp\McpServerLog::MAX_LOG_BYTES + 1));
        $log = new \PigMcp\McpServerLog($path);
        $log->write('s', 'after');
        $this->assertFileExists($path . '.1');
        $this->assertSame(\PigMcp\McpServerLog::MAX_LOG_BYTES + 1, filesize($path . '.1'));
        $this->assertStringEndsWith("[s] info after\n", (string) file_get_contents($path));

        // An unwritable path is not a failure.
        (new \PigMcp\McpServerLog('/dev/null/nope/mcp.log'))->write('s', 'lost');
        $this->addToAssertionCount(1);
    }

    // ---- OAuth ----------------------------------------------------------------------------------

    public function testAnHttpServerThatAnswers401IsNeedsAuthAndLoginSignsInThroughTheBrowser(): void
    {
        $server = new \Pig\Mcp\Test\FakeHttpMcpServer();
        $server->oauth = true;
        $server->requireToken = 'nothing-yet';
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'remote' => ['url' => $server->url(), 'exposure' => 'direct'],
        ]]));

        try {
            [$set, $extensionRunner, $ui, $session] = $this->start();

            // Not failed: waiting for a sign-in, and the report says how.
            $this->assertSame(['read'], $session->activeTools());
            $this->assertStringContainsString('remote: needs sign-in, run /mcp login remote', implode("\n", $ui->notices));
            $this->assertStringContainsString('remote: needs sign-in, run /mcp login remote (direct)', $this->mcpStatus());

            // `/mcp login`: the authorization URL is printed (and the browser opened, which a test
            // cannot see); the browser is played by hitting the callback with a code the fake
            // authorization server minted for the PKCE challenge in that URL.
            $command = $this->extension->api->commands()['mcp'];
            $ctx = new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: true);
            $before = count($ui->notices);

            Async::run(function () use ($command, $ctx, $server, $ui, $before): void {
                $login = Async::spawn(static fn () => ($command->handler)('login remote', $ctx));
                $shown = null;

                // Wait for the authorization URL to be shown, then play the browser.
                while ($shown === null && !$login->isComplete()) {
                    Async::delay(0.02);

                    foreach (array_slice($ui->notices, $before) as $notice) {
                        if (preg_match('#in your browser:\n(\S+)#', $notice, $m) === 1) {
                            $shown = $m[1];
                        }
                    }
                }

                $this->assertNotNull($shown, 'the browser was sent somewhere');
                parse_str((string) parse_url($shown, PHP_URL_QUERY), $query);
                $code = $server->issueCode($query['code_challenge']);
                $redirect = $query['redirect_uri'] . '?code=' . urlencode($code) . '&state=' . urlencode($query['state']);
                $this->assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+/callback\?#', $redirect);
                (new \Pig\Ai\Http\HttpClient(timeout: 5.0))->send(new \Pig\Ai\Http\Request('GET', $redirect))->body->close();

                $login->await();
            });

            $this->assertStringContainsString('remote: connected, 1 tools (direct)', $this->mcpStatus());
            $this->assertSame(['read', 'mcp__remote__echo'], $session->activeTools(), 'signed in, connected, and the tool is on the model');
            $this->assertStringContainsString('Signed in to MCP server "remote" (1 tools).', end($ui->notices));

            // The credentials file holds the tokens, keyed by URL, and is private.
            $auth = json_decode((string) file_get_contents($this->home . '/mcp-auth.json'), true);
            $this->assertSame($server->requireToken, $auth['mcp__remote|' . $server->url()]['tokens']['access_token'], 'stored under the server\'s own key, name and URL');
            $this->assertSame('0600', substr(sprintf('%o', fileperms($this->home . '/mcp-auth.json')), -4));

            // The pasted-URL prompt was asked and then abandoned when the callback won: the UI's
            // `input()` answers null here, which must not be read as a cancellation after the fact.
            $this->assertStringNotContainsString('cancelled', implode("\n", $ui->notices));

            // `/mcp logout` forgets them and the server goes back to waiting.
            Async::run(fn () => ($command->handler)('logout remote', $ctx));
            $this->assertStringContainsString('Signed out of MCP server "remote".', end($ui->notices));
            $this->assertArrayNotHasKey($server->url(), json_decode((string) file_get_contents($this->home . '/mcp-auth.json'), true));
            $this->assertStringContainsString('remote: needs sign-in', $this->mcpStatus());
            $this->assertSame(['read'], $session->activeTools(), 'and its tool is off the model');

            Async::run(fn () => $extensionRunner->emit(new SessionShutdownEvent()));
        } finally {
            $server->stop();
        }
    }

    public function testAnExpiringTokenIsRefreshedBeforeItIsSentAndARejectedOneAfter(): void
    {
        $server = new \Pig\Mcp\Test\FakeHttpMcpServer();
        $server->oauth = true;
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'remote' => ['url' => $server->url(), 'exposure' => 'direct'],
        ]]));

        // Stored tokens from an earlier sign-in, about to expire. The fake server knows the refresh token.
        $server->refreshTokens[] = 'refresh-old';
        $server->requireToken = 'access-old';
        file_put_contents($this->home . '/mcp-auth.json', json_encode([$server->url() => [
            'serverUrl' => $server->url(),
            'clientInformation' => ['client_id' => 'client-1', 'redirect_uris' => ['http://127.0.0.1:1/callback']],
            'tokens' => ['access_token' => 'access-old', 'token_type' => 'Bearer', 'refresh_token' => 'refresh-old'],
            'tokensExpireAt' => (int) (microtime(true) * 1000) + 1_000,   // inside the 30s skew
        ]]));

        try {
            [$set, , , $session] = $this->start();

            $this->assertSame(['read', 'mcp__remote__echo'], $session->activeTools());
            $this->assertSame('refresh_token', $server->tokenRequests[0]['grant_type'], 'refreshed before the first request');
            $this->assertSame('refresh-old', $server->tokenRequests[0]['refresh_token']);
            $auth = json_decode((string) file_get_contents($this->home . '/mcp-auth.json'), true);
            // The seed above is the legacy shape, keyed by URL alone; the first server to load it
            // takes it over under its own key, so a second server at the same URL signs in by itself.
            $this->assertArrayNotHasKey($server->url(), $auth, 'the legacy entry was moved, not copied');
            $this->assertSame($server->requireToken, $auth['mcp__remote|' . $server->url()]['tokens']['access_token'], 'the new token is stored');
            $this->assertNotSame('refresh-old', $auth['mcp__remote|' . $server->url()]['tokens']['refresh_token'], 'and the rotated refresh token with it');

            // Now the server revokes the token out from under us: the next call gets a 401, the
            // provider refreshes, and the call is retried — the model sees one answer.
            $server->requireToken = 'revoked-elsewhere';
            $tool = $set->find('mcp__remote__echo');
            $result = Async::run(static fn () => ($tool->execute)('1', ['text' => 'still here'], null, null, new \Pig\CodingAgent\Extensions\ExtensionContext('.')));
            $this->assertSame('echo: still here', $result->content[0]->text);
            $this->assertSame(2, count($server->tokenRequests), 'one more refresh');
        } finally {
            $server->stop();
        }
    }

    public function testAStepUpSignInAsksForTheGrantedScopeAsWellAsTheMissingOne(): void
    {
        // A server answering `insufficient_scope` may name only what it is missing. Asking for
        // just that gets a token that has lost what the old one had, the server asks again, and
        // the sign-ins never end. The new request carries both — and takes the browser route,
        // because a refresh keeps the granted scope and cannot widen it.
        $server = new \Pig\Mcp\Test\FakeHttpMcpServer();
        $server->oauth = true;
        $server->requireToken = 'access-old';
        $credentials = new \PigMcp\McpOauth($this->home . '/mcp-auth.json');
        file_put_contents($this->home . '/mcp-auth.json', json_encode(['mcp__remote|' . $server->url() => [
            'serverUrl' => $server->url(),
            'clientInformation' => ['client_id' => 'client-1', 'redirect_uris' => ['http://127.0.0.1:1/callback']],
            'tokens' => ['access_token' => 'access-old', 'token_type' => 'Bearer', 'refresh_token' => 'refresh-old', 'scope' => 'mcp:tools'],
        ]]));
        $server->refreshTokens[] = 'refresh-old';

        try {
            $asked = null;

            Async::run(function () use ($server, $credentials, &$asked): void {
                $credentials->signIn('remote', $server->url(), [], [
                    'resourceMetadataUrl' => null, 'scope' => 'mcp:files', 'error' => 'insufficient_scope', 'errorDescription' => null,
                ], [
                    'showAuthorizationUrl' => function (string $url) use ($server, &$asked): void {
                        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                        $asked = $query['scope'];
                        $redirect = $query['redirect_uri'] . '?code=' . urlencode($server->issueCode($query['code_challenge'])) . '&state=' . urlencode($query['state']);
                        Async::spawn(static fn () => (new \Pig\Ai\Http\HttpClient(timeout: 5.0))->send(new \Pig\Ai\Http\Request('GET', $redirect))->body->close());
                    },
                    'promptForRedirectUrl' => static function (\Pig\Async\AbortSignal $signal): ?string {
                        $parked = new \Pig\Async\Deferred();
                        $signal->onAbort(static fn () => $parked->isComplete() || $parked->complete(null));

                        return $parked->future->await();
                    },
                ], timeout: 5.0);
            });

            $this->assertSame('mcp:tools mcp:files', $asked, 'granted plus missing');
            $this->assertSame(['authorization_code'], array_column($server->tokenRequests, 'grant_type'), 'no refresh was tried: it cannot widen the scope');
            $auth = json_decode((string) file_get_contents($this->home . '/mcp-auth.json'), true);
            $this->assertSame($server->requireToken, $auth['mcp__remote|' . $server->url()]['tokens']['access_token']);
        } finally {
            $server->stop();
        }
    }

    public function testASignInIdentifiesAsPigsClientMetadataDocumentWhereTheServerTakesOne(): void
    {
        // Upstream 908aa7b7: no client is registered with an authorization server that takes Client
        // ID Metadata Documents; pig's document URL is the client id. It sends `iss`, so the plain
        // document and the plain callback do.
        $server = new \Pig\Mcp\Test\FakeHttpMcpServer();
        $server->oauth = true;
        $server->issSupported = true;
        $server->clientMetadataDocuments = true;

        try {
            $query = $this->signInThroughTheBrowser($server, []);

            $this->assertSame('https://pigagent.dev/oauth/client.json', $query['client_id']);
            $this->assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+/callback$#', $query['redirect_uri']);
            $this->assertNull($server->registration, 'nothing was registered');
            $this->assertSame('https://pigagent.dev/oauth/client.json', $server->tokenRequests[0]['client_id']);
            $state = json_decode((string) file_get_contents($this->home . '/mcp-auth.json'), true)['mcp__remote|' . $server->url()];
            $this->assertArrayNotHasKey('clientInformation', $state, 'a document is not stored');
            $this->assertSame($server->requireToken, $state['tokens']['access_token']);

            // The refresh identifies as the document too, and still registers nothing.
            $state['tokensExpireAt'] = 1;
            file_put_contents($this->home . '/mcp-auth.json', json_encode(['mcp__remote|' . $server->url() => $state]));
            $provider = (new \PigMcp\McpOauth($this->home . '/mcp-auth.json'))->authProvider('remote', $server->url(), static fn (): array => [], static function (): void {
            });
            $token = Async::run(static fn (): ?string => $provider->token());
            $this->assertSame($server->requireToken, $token);
            $this->assertSame(['refresh_token', 'https://pigagent.dev/oauth/client.json'], [$server->tokenRequests[1]['grant_type'], $server->tokenRequests[1]['client_id']]);
            $this->assertNull($server->registration);
        } finally {
            $server->stop();
        }
    }

    public function testWithoutIssTheDocumentAndTheCallbackAreTheServersOwn(): void
    {
        // RFC 9700 section 4.4.2.2: with no `iss` to tell two authorization servers' responses
        // apart, the redirect URI is, `/callback/<callback ID>`, and the document that lists it.
        $server = new \Pig\Mcp\Test\FakeHttpMcpServer();
        $server->oauth = true;
        $server->clientMetadataDocuments = true;
        $id = \Pig\Mcp\Oauth\McpClientMetadataDocuments::callbackId($server->url());

        try {
            $query = $this->signInThroughTheBrowser($server, []);

            $this->assertSame("https://pigagent.dev/oauth/{$id}/client.json", $query['client_id']);
            $this->assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+/callback/' . preg_quote($id, '#') . '$#', $query['redirect_uri']);
            $this->assertSame($query['redirect_uri'], $server->tokenRequests[0]['redirect_uri'], 'the exchange uses the same redirect URI');
            $this->assertNull($server->registration);
        } finally {
            $server->stop();
        }
    }

    public function testDcrRegistersEvenWhereTheServerTakesDocuments(): void
    {
        $server = new \Pig\Mcp\Test\FakeHttpMcpServer();
        $server->oauth = true;
        $server->clientMetadataDocuments = true;

        try {
            $query = $this->signInThroughTheBrowser($server, ['clientRegistration' => 'dcr', 'clientName' => 'my-pig']);

            $this->assertSame('client-1', $query['client_id']);
            $this->assertSame('my-pig', $server->registration['client_name']);
        } finally {
            $server->stop();
        }
    }

    public function testCimdFailsWhereTheServerTakesNoDocuments(): void
    {
        $server = new \Pig\Mcp\Test\FakeHttpMcpServer();
        $server->oauth = true;

        try {
            $this->expectExceptionMessage('does not support Client ID Metadata Documents for public clients');
            $this->signInThroughTheBrowser($server, ['clientRegistration' => 'cimd']);
        } finally {
            $server->stop();
        }
    }

    /**
     * `McpOauth::signIn()` with the browser played: the code is minted for the authorization URL's
     * PKCE challenge and brought back to its redirect URI.
     *
     * @param array<string, mixed> $settings
     * @return array<string, string> the authorization URL's query
     */
    private function signInThroughTheBrowser(\Pig\Mcp\Test\FakeHttpMcpServer $server, array $settings): array
    {
        $credentials = new \PigMcp\McpOauth($this->home . '/mcp-auth.json');
        $asked = [];

        Async::run(static function () use ($server, $credentials, $settings, &$asked): void {
            $credentials->signIn('remote', $server->url(), $settings, null, [
                'showAuthorizationUrl' => static function (string $url) use ($server, &$asked): void {
                    parse_str((string) parse_url($url, PHP_URL_QUERY), $asked);
                    $redirect = $asked['redirect_uri'] . '?code=' . urlencode($server->issueCode($asked['code_challenge'])) . '&state=' . urlencode($asked['state'])
                        . ($server->issSupported ? '&iss=' . urlencode('http://' . parse_url($server->url(), PHP_URL_HOST) . ':' . parse_url($server->url(), PHP_URL_PORT)) : '');
                    Async::spawn(static fn () => (new \Pig\Ai\Http\HttpClient(timeout: 5.0))->send(new \Pig\Ai\Http\Request('GET', $redirect))->body->close());
                },
                'promptForRedirectUrl' => static function (\Pig\Async\AbortSignal $signal): ?string {
                    $parked = new \Pig\Async\Deferred();
                    $signal->onAbort(static fn () => $parked->isComplete() || $parked->complete(null));

                    return $parked->future->await();
                },
            ], timeout: 5.0);
        });

        return $asked;
    }

    public function testAServerWithItsOwnAuthorizationHeaderDoesNotUseOauth(): void
    {
        $server = new \Pig\Mcp\Test\FakeHttpMcpServer();
        $server->requireToken = 'static';
        file_put_contents($this->home . '/mcp.json', json_encode(['mcpServers' => [
            'bearer' => ['url' => $server->url(), 'headers' => ['Authorization' => 'Bearer wrong']],
        ]]));

        try {
            [, , $ui] = $this->start();
            $status = $this->mcpStatus();
            $this->assertStringContainsString('bearer: failed', $status, 'a 401 with a header of its own is a wrong header, not a sign-in');
            $this->assertStringContainsString('check the Authorization header', $status);

            $command = $this->extension->api->commands()['mcp'];
            Async::run(fn () => ($command->handler)('login bearer', new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: true)));
            $this->assertStringContainsString('No enabled MCP server uses OAuth', end($ui->notices));
        } finally {
            $server->stop();
        }
    }

    /** What `/mcp` prints with no terminal — the status, which is the extension's public face. */
    private function mcpStatus(): string
    {
        $command = $this->extension->api->commands()['mcp'];
        $ui = new NoticingUi();
        Async::run(fn () => ($command->handler)('', new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: false)));

        return (string) end($ui->notices);
    }

    // ---- the ranker -----------------------------------------------------------------------------

    public function testTokenizingSplitsCamelCaseDropsStopWordsAndSingularises(): void
    {
        // `GitHub` is two words to this tokenizer, as it is to upstream's: the split is at every
        // lower-to-upper boundary. A query saying `github` finds the `gh` server by its name instead.
        $this->assertSame(['list', 'git', 'hub', 'issue'], ToolSearch::tokenize('listGitHubIssues'));
        $this->assertSame(['search', 'code', 'repository'], ToolSearch::tokenize('Search the code in a repository'));
        $this->assertSame(['box', 'glass', 'query', 'ss'], ToolSearch::tokenize('boxes glasses queries ss'));
    }

    public function testADocumentFollowsLocalRefsOnceAndLeavesUnreferencedDefinitionsOut(): void
    {
        // Upstream #11850: Pydantic and FastMCP put nested models in `$defs`; a word only there
        // could not be found. A recursive definition is read once, an unused one not at all.
        $document = ToolSearch::document('inspect', [
            'description' => 'Inspect records',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['options' => ['$ref' => '#/$defs/options'], 'again' => ['$ref' => '#/$defs/options']],
                '$defs' => [
                    'options' => ['properties' => ['mode' => ['description' => 'reconciliation'], 'child' => ['$ref' => '#/$defs/options']]],
                    'unused' => ['description' => 'orphaned'],
                ],
            ],
        ]);

        $this->assertSame('Inspect records options mode reconciliation child again', $document['text']);
    }

    public function testBm25RanksTheDocumentThatSaysItMostAndKeepsOrderOnTies(): void
    {
        $documents = [
            ['name' => 'a', 'text' => 'read a file from disk'],
            ['name' => 'b', 'text' => 'list github issues and pull requests'],
            ['name' => 'c', 'text' => 'create a github issue'],
            ['name' => 'd', 'text' => 'nothing relevant here'],
        ];

        $ranked = ToolSearch::rank('github issue', $documents, 8);
        $this->assertSame(['c', 'b'], array_column($ranked, 'name'), 'the shorter document saying both terms wins');
        $this->assertSame(['c'], array_column(ToolSearch::rank('github issue', $documents, 1), 'name'));

        $this->assertSame([], ToolSearch::rank('the and of', $documents, 8), 'a query of stop words is no query');
        $this->assertSame(['a', 'b'], array_column(ToolSearch::rank('github', [['name' => 'a', 'text' => 'github'], ['name' => 'b', 'text' => 'github']], 8), 'name'));
    }

    public function testAQueryThatNamesAToolRanksItFirst(): void
    {
        // Upstream #11331: BM25's length normalization put the short description sharing the
        // name's words first, so asking for `thread_read` by name found `queue_read`.
        $documents = [
            ToolSearch::document('mcp__app__queue_read', ['description' => 'Read a queued message of this thread.']),
            ToolSearch::document('mcp__dev-app__thread_read', ['description' => 'Read durable state and a paginated timeline from any thread. The default view returns user messages, assistant messages and plans. Continue with afterPosition until hasMore is false.']),
        ];

        foreach (['thread_read', 'dev_app__thread_read', 'mcp__dev-app__thread_read', 'Thread_Read', 'thread read'] as $query) {
            $this->assertSame(['mcp__dev-app__thread_read'], array_column(ToolSearch::rank($query, $documents, 1), 'name'), $query);
        }

        // Part of a name is no name: that still ranks by BM25.
        $this->assertSame(['mcp__app__queue_read'], array_column(ToolSearch::rank('read', $documents, 1), 'name'));
        $this->assertSame(['name', 'score'], array_keys(ToolSearch::rank('thread_read', $documents, 1)[0]));
    }

    public function testASearchDocumentCarriesTheSchemaAndTheServer(): void
    {
        $document = ToolSearch::document('mcp__gh__get_issue', [
            'name' => 'get_issue',
            'description' => 'Fetch one issue',
            'inputSchema' => ['type' => 'object', 'properties' => ['owner' => ['type' => 'string', 'description' => 'Repository owner'], 'number' => ['type' => 'integer']]],
        ], 'gh', 'GitHub tools');

        // Upstream's fields: the name is read from `name`, the server apart from the tool's own text.
        $this->assertSame('mcp__gh__get_issue', $document['name']);
        $this->assertSame('Fetch one issue owner Repository owner number', $document['text']);
        $this->assertSame('gh GitHub tools', $document['namespaceText']);
    }

    /** Upstream ae823bc / cc44fa2: a query term in the name outweighs mentions in a description. */
    public function testANameMatchRanksAboveMentionsInDescriptions(): void
    {
        $documents = [
            ToolSearch::document('mcp__ci__status', ['description' => 'Deploy status: last deploy, deploy log, deploy errors.']),
            ToolSearch::document('mcp__ci__deploy_release', ['description' => 'Start a release of the current branch to an environment, run the migrations, switch traffic over, and wait until the new version is live and healthy.']),
        ];

        $this->assertSame(['mcp__ci__deploy_release'], array_column(ToolSearch::rank('deploy', $documents, 1), 'name'));
    }

    public function testAToolWhoseWholeNameIsInTheQueryRanksFirst(): void
    {
        $peekaboo = static fn (string $name, string $description): array => ToolSearch::document($name, ['description' => $description], 'mcp__peekaboo', 'Peekaboo controls macOS apps by app name.');
        $documents = [
            $peekaboo('mcp__peekaboo__see', 'Capture the app window of the peekaboo app and describe the app.'),
            $peekaboo('mcp__peekaboo__menu', 'Click a menu item of an app.'),
            $peekaboo('mcp__peekaboo__app', 'Launch, quit, relaunch, focus, hide, or switch applications. Targets an application by name, bundle identifier, or process ID, and can wait until it is ready.'),
            ToolSearch::document('mcp__app__queue_read', ['description' => 'Read a queued message of this thread.']),
            ToolSearch::document('mcp__dev-app__thread_read', ['description' => 'Read durable state and a paginated timeline from any thread. The default view returns user messages, assistant messages and plans.']),
        ];
        $first = static fn (string $query): array => array_column(ToolSearch::rank($query, $documents, 1), 'name');

        $this->assertSame(['mcp__peekaboo__app'], $first('peekaboo app'));
        $this->assertSame(['mcp__peekaboo__app'], $first('open the peekaboo app tool'));
        $this->assertSame(['mcp__dev-app__thread_read'], $first('read thread_read state'));
        $this->assertSame(['mcp__peekaboo__see'], $first('describe window'), 'without the whole name, mentions decide');
    }

    /** Upstream e033f25: coverage of the query's terms comes before the score. */
    public function testAToolMatchingMoreQueryTermsRanksFirstWhateverTheScores(): void
    {
        $documents = [
            ToolSearch::document('mcp__peekaboo__app', ['description' => 'Launch, quit, focus, or switch applications by name or bundle identifier.']),
            ToolSearch::document('mcp__peekaboo__see', ['description' => 'Capture the app window and describe the UI elements of the app.']),
            ToolSearch::document('mcp__peekaboo__window', ['description' => 'Move, resize, or close a window of an app.']),
            ToolSearch::document('mcp__peekaboo__image', ['description' => 'Take a screenshot of the screen, an app, or a window.']),
        ];
        $first = static fn (string $query): array => array_column(ToolSearch::rank($query, $documents, 1), 'name');

        $this->assertSame(['mcp__peekaboo__image'], $first('screenshot window'));
        $this->assertSame(['mcp__peekaboo__see'], $first('describe app'));
        $this->assertSame(['mcp__peekaboo__window'], $first('window'), 'an exact name still ranks first');
    }

    /** Upstream 79006f0: words in any script, NFC, and no punctuation or emoji. */
    public function testTokenizingSegmentsUnicodeWords(): void
    {
        $this->assertSame(['repo', 'issue', 'search', 'query'], ToolSearch::tokenize('repo.issues/search:queries'));
        $this->assertSame(['поиск', 'документов'], ToolSearch::tokenize('Поиск документов'));
        $this->assertSame(['éléments', 'cafés'], ToolSearch::tokenize('Éléments cafés'));
        $this->assertSame([], ToolSearch::tokenize(" \t，。!? 😀 "));

        if (!class_exists(\IntlBreakIterator::class)) {
            $this->markTestSkipped('ext-intl segments text written without spaces, and normalizes to NFC');
        }

        $this->assertSame(['搜索', '仓库', '问题'], ToolSearch::tokenize('搜索仓库问题'));
        $this->assertSame(['文書', 'を', '検索'], ToolSearch::tokenize('文書を検索'));
        $this->assertSame(['ค้นหา', 'เอกสาร'], ToolSearch::tokenize('ค้นหาเอกสาร'));
        $this->assertSame(['搜索', 'git', 'hub', 'repo', 'issue', 'résumé', 'cafés'], ToolSearch::tokenize('搜索GitHub_repoIssues résumé cafés'));
        $this->assertSame(['café', 'café'], ToolSearch::tokenize("CAFÉ cafe\u{301}"));

        $documents = [ToolSearch::document('a', ['description' => 'read a file']), ToolSearch::document('localized', ['description' => '搜索仓库问题'])];
        $this->assertSame(['localized'], array_column(ToolSearch::rank('问题', $documents, 8), 'name'));
    }

    // ---- harness --------------------------------------------------------------------------------

    /**
     * A terminal UI over a fake terminal, started, so what is typed reaches the overlay.
     *
     * @return array{\Pig\Tui\Test\FakeTerminal, \Pig\Tui\TUI, \Pig\CodingAgent\Interactive\TerminalUi}
     */
    private function terminal(): array
    {
        $terminal = new \Pig\Tui\Test\FakeTerminal(100, 30);
        $tui = new \Pig\Tui\TuiMainScreen($terminal);
        $chat = new \Pig\Tui\Container();
        $overlay = new \Pig\Tui\Container();
        $editor = new \Pig\CodingAgent\Interactive\CustomEditor(new \Pig\Tui\Components\Editor(\Pig\CodingAgent\Theme\Themes::getEditorTheme()));
        $tui->addChild($chat);
        $tui->addChild($overlay);
        $tui->addChild($editor);
        $tui->setFocus($editor);

        $ui = new \Pig\CodingAgent\Interactive\TerminalUi(
            $tui,
            $chat,
            $overlay,
            static fn () => $editor,
            new \Pig\CodingAgent\Interactive\FooterComponent(
                new \Pig\CodingAgent\Session\AgentSession(new \Pig\Agent\Agent(new \Pig\Agent\AgentOptions()), sys_get_temp_dir()),
                sys_get_temp_dir(),
            ),
        );
        $tui->start();

        return [$terminal, $tui, $ui];
    }

    private function screenOf(\Pig\Tui\TUI $tui): string
    {
        return implode("\n", array_map(\Pig\Tui\Ansi::strip(...), $tui->render(100)));
    }

    /** Turn the loop until `$done` says so, or five seconds — the subprocess steps take real time. */
    private function until(\Closure $done): void
    {
        $deadline = microtime(true) + 5;

        while (microtime(true) < $deadline && !$done()) {
            Loop::get()->delay(0.02, static fn () => null);
            Loop::get()->tick();
        }

        $this->assertTrue($done(), 'what was waited for did not happen within five seconds');
    }

    /** Turn the loop a few times so keys and spawned work land, without waiting for it to go idle. */
    private function turn(int $ticks = 6): void
    {
        for ($tick = 0; $tick < $ticks; $tick++) {
            Loop::get()->delay(0.0, static fn () => null);
            Loop::get()->tick();
        }
    }

    private \Pig\CodingAgent\Extensions\LoadedExtension $extension;

    /**
     * Load the extension from the repository, start a session on it and wait as the first prompt would.
     *
     * @return array{CustomToolSet, ExtensionRunner, NoticingUi}
     */
    /** @return array{0: CustomToolSet, 1: ExtensionRunner, 2: NoticingUi, 3: \Pig\CodingAgent\Session\AgentSession} */
    private function start(): array
    {
        [$set, $extensionRunner, $session] = $this->load();
        $ui = new NoticingUi();
        $extensionRunner->initialize(static fn () => null, ui: $ui);

        Async::run(function () use ($extensionRunner): void {
            $extensionRunner->emit(new SessionStartEvent());
            $extensionRunner->emitBeforeAgentStart(['messageType' => 'user', 'prompt' => 'hi']);
        });
        $this->untilServersSettle();

        return [$set, $extensionRunner, $ui, $session];
    }

    /**
     * The first prompt waits only for servers with direct tools (upstream's `waitForDirectServers()`);
     * a codemode or deferred server is waited for by the call that reaches it. A test that looks at
     * one waits for it to settle, as that call would.
     */
    private function untilServersSettle(float $timeout = 15.0): void
    {
        $command = $this->extension->api->commands()['mcp'];
        $deadline = microtime(true) + $timeout;

        Async::run(static function () use ($command, $deadline): void {
            do {
                $ui = new NoticingUi();
                ($command->handler)('', new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: false));
                $status = (string) end($ui->notices);

                if (!str_contains($status, 'starting') && !str_contains($status, 'connecting')) {
                    return;
                }

                Async::delay(0.05);
            } while (microtime(true) < $deadline);
        });
    }

    /**
     * Load the MCP extension and the `tool_search` one beside it, as `bin/pig` loads them, with one
     * tool set adopting both — `tool_search` is `pig-tool-search`'s, the deferred tools pig-mcp's.
     *
     * @return array{CustomToolSet, ExtensionRunner}
     */
    /**
     * The MCP and tool-search extensions as startup loads them: the tools registered while loading
     * are the set's to begin with, and a session's loadout declares them — `activeTools()` is
     * what the model is offered.
     *
     * @return array{0: CustomToolSet, 1: ExtensionRunner, 2: \Pig\CodingAgent\Session\AgentSession}
     */
    private function load(): array
    {
        $repo = dirname(__DIR__, 4);
        [$loaded, $errors] = ExtensionLoader::load($this->cwd, cliPaths: [$repo . '/extensions/pig-mcp/index.php', $repo . '/extensions/pig-tool-search/index.php'], home: $this->home);
        $this->assertSame([], $errors);
        $this->assertCount(2, $loaded);
        $this->extension = $loaded[0];
        $set = new CustomToolSet(array_merge(...array_map(
            static fn ($extension): array => array_map(static fn ($tool) => new \Pig\CodingAgent\Extensions\RegisteredTool($extension->path, $extension->resolved, $tool), $extension->api->tools()),
            $loaded,
        )));
        $extensionRunner = [];

        foreach ($loaded as $extension) {
            $set->adopt($extension);
            $extensionRunner[] = new LoadedExtension($extension->path, $extension->resolved, \Pig\CodingAgent\Extensions\ExtensionLoader::nameOf($extension->path), $extension->api);
        }

        $runner = new ExtensionRunner($extensionRunner, $this->cwd);
        $agent = new \Pig\Agent\Agent(new \Pig\Agent\AgentOptions());
        $loadout = new \Pig\CodingAgent\Tools\ToolLoadout($agent, $this->cwd, ['read'], $set, $runner, [], []);
        $set->onChange(static fn () => $loadout->refresh());
        $loadout->apply();

        return [$set, $runner, new \Pig\CodingAgent\Session\AgentSession($agent, $this->cwd, extensionRunner: $runner, loadout: $loadout)];
    }
}

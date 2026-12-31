<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Http\HttpClient;
use Pig\Ai\Http\InflatedBody;
use Pig\Ai\Http\Request;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Rpc\RpcClient;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\SqlSessionStore;
use Pig\CodingAgent\Web\HttpServer;
use Pig\CodingAgent\Web\PanelSessions;
use Pig\CodingAgent\Web\Schedule\ScheduleClient;
use Pig\CodingAgent\Web\Schedule\ScheduleManager;
use Pig\CodingAgent\Web\Schedule\ScheduleTool;
use Pig\CodingAgent\Web\Push\Base64Url;
use Pig\CodingAgent\Web\Push\P256;
use Pig\CodingAgent\Web\Push\PushStore;
use Pig\CodingAgent\Web\Push\WebPush;
use Pig\CodingAgent\Web\WebLogin;
use Pig\CodingAgent\Web\WebMode;
use Pig\CodingAgent\Web\WebToolPresentation;

/**
 * The web shell against the fake rpc agent: the page and the lists over HTTP, and the bind /
 * relay protocol over a WebSocket, with one child per conversation behind it.
 *
 * Every test here used to build an `AgentSession` and hand it to the server; none of them
 * could, now, because the server holds none. What they test instead is what pi-web's
 * `server.js` does — and the old per-session HTTP endpoints (`/api/state`, `/api/model`,
 * `/api/session/switch`) are gone with the reason on `HttpServer`'s docblock.
 */
final class WebModeTest extends TestCase
{
    use \Pig\Test\WithoutProviderKeys;

    private const string FAKE = __DIR__ . '/fixtures/fake-rpc-agent.php';

    private string $cwd;

    /** @var list<string|null> the theme each child was started in, in order */
    private array $spawnedThemes = [];
    private string $home;

    private string|false $previousHome = false;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        $this->cwd = sys_get_temp_dir() . '/pig-web-test-' . bin2hex(random_bytes(6));
        $this->home = $this->cwd . '/home';
        mkdir($this->home, 0700, true);
        $this->forgetProviderKeys();
        // The shell loads the extensions on `start()`, from `~/.pig/agent/extensions` among other
        // places — and the machine this runs on has real ones there. An empty home instead.
        $this->previousHome = getenv('PIG_CODING_AGENT_DIR');
        putenv('PIG_CODING_AGENT_DIR=' . $this->home);
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv($this->previousHome === false ? 'PIG_CODING_AGENT_DIR' : 'PIG_CODING_AGENT_DIR=' . $this->previousHome);
        $this->restoreProviderKeys();
        if (is_dir($this->cwd)) {
            $this->rmrf($this->cwd);
        }
    }

    private function rmrf(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $p = $dir . '/' . $file;
            is_dir($p) ? $this->rmrf($p) : unlink($p);
        }
        rmdir($dir);
    }

    /**
     * A server whose children are the fake agent, and whose idle reaping is quick — with no login
     * unless one is given: the login has tests of its own below.
     */
    private function server(int $port, ?Auth $auth = null, ?WebLogin $login = null, ?WebPush $push = null): HttpServer
    {
        return new HttpServer(
            $this->cwd,
            $port,
            auth: $auth ?? Auth::inMemory(),
            spawn: function (string $cwd, ?string $file, ?string $theme = null): RpcClient {
                $this->spawnedThemes[] = $theme;

                return new RpcClient(
                    cwd: $cwd,
                    binary: self::FAKE,
                    arguments: $file !== null ? ['--session', $file] : [],
                    timeout: 5.0,
                );
            },
            idleTtl: 0.2,
            login: $login ?? WebLogin::off(),
            push: $push,
        );
    }

    // ---- a WebSocket client small enough to live in the test --------------------------------

    /** @return resource */
    private function wsConnect(int $port)
    {
        $client = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
        $this->assertIsResource($client);
        stream_set_blocking($client, false);

        fwrite($client, "GET /ws HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Key: " . base64_encode(random_bytes(16)) . "\r\nSec-WebSocket-Version: 13\r\n\r\n");

        $resp = '';
        for ($i = 0; $i < 50 && !str_contains($resp, "\r\n\r\n"); $i++) {
            Async::delay(0.01);
            $resp .= (string) fread($client, 4096);
        }
        $this->assertStringContainsString('101 Switching Protocols', $resp);

        return $client;
    }

    /** @param resource $client */
    private function wsSend($client, array $message): void
    {
        $payload = json_encode($message);
        $mask = random_bytes(4);
        $masked = '';
        for ($j = 0; $j < strlen($payload); $j++) {
            $masked .= $payload[$j] ^ $mask[$j % 4];
        }
        $len = strlen($payload);
        $head = $len < 126 ? chr(0x80 | $len) : (chr(0x80 | 126) . pack('n', $len));
        fwrite($client, "\x81" . $head . $mask . $masked);
    }

    /**
     * Read server frames until `$until` is satisfied or `$timeout` passes; returns every
     * decoded message seen, in order.
     *
     * @param resource $client
     * @param callable(array): bool $until
     * @return list<array<string, mixed>>
     */
    private function wsCollect($client, callable $until, float $timeout = 3.0): array
    {
        $buffer = '';
        $seen = [];
        $deadline = microtime(true) + $timeout;

        while (microtime(true) < $deadline) {
            Async::delay(0.01);
            $buffer .= (string) fread($client, 65536);

            while (strlen($buffer) >= 2) {
                $len = ord($buffer[1]) & 0x7F;
                $offset = 2;
                if ($len === 126) {
                    if (strlen($buffer) < 4) {
                        break;
                    }
                    $len = unpack('n', substr($buffer, 2, 2))[1];
                    $offset = 4;
                } elseif ($len === 127) {
                    if (strlen($buffer) < 10) {
                        break;
                    }
                    $len = unpack('J', substr($buffer, 2, 8))[1];
                    $offset = 10;
                }
                if (strlen($buffer) < $offset + $len) {
                    break;
                }
                $opcode = ord($buffer[0]) & 0x0F;
                $payload = substr($buffer, $offset, $len);
                $buffer = substr($buffer, $offset + $len);

                if ($opcode === 0x9) {
                    // A ping: answer it, as a browser would.
                    fwrite($client, "\x8A" . chr(0x80 | strlen($payload)) . "\0\0\0\0" . $payload);
                    continue;
                }
                if ($opcode !== 0x1) {
                    continue;
                }
                $decoded = json_decode($payload, true);
                if (is_array($decoded)) {
                    $seen[] = $decoded;
                    if ($until($decoded)) {
                        return $seen;
                    }
                }
            }
        }

        return $seen;
    }

    // ---- HTTP: the page and what needs no session ------------------------------------------

    public function testServesThePageTheFaviconTheModelsAndTheListsWithoutASession(): void
    {
        $port = 28089;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $http = new HttpClient(2.0);

            $index = $http->follow(new Request('GET', "http://127.0.0.1:{$port}/"));
            $this->assertSame(200, $index->status);
            $this->assertStringContainsString('<!DOCTYPE html>', $index->body->all());

            $icon = $http->follow(new Request('GET', "http://127.0.0.1:{$port}/favicon.ico"));
            $this->assertSame('image/svg+xml; charset=utf-8', $icon->header('content-type'));

            $models = json_decode($http->follow(new Request('GET', "http://127.0.0.1:{$port}/api/models"))->body->all(), true);
            $this->assertIsArray($models);

            $folders = json_decode($http->follow(new Request('GET', "http://127.0.0.1:{$port}/api/folders"))->body->all(), true);
            $this->assertSame($this->cwd, $folders['currentCwd']);

            $running = json_decode($http->follow(new Request('GET', "http://127.0.0.1:{$port}/api/running"))->body->all(), true);
            $this->assertSame([], $running['sessions'], 'no child until a browser asks for one');

            // The per-session endpoints are gone, deliberately.
            $this->assertSame(404, $http->follow(new Request('GET', "http://127.0.0.1:{$port}/api/state"))->status);
            $this->assertSame(404, $http->follow(new Request('POST', "http://127.0.0.1:{$port}/api/model", body: '{}'))->status);

            $server->stop();
        });
    }

    /**
     * The page's model list is the terminal's: the saved catalogs laid as `bin/pig` lays them, read
     * on each ask. The shell runs none of the refreshes that write them, so it listed the shipped
     * catalog — every OpenCode Go model, where the key's workspace has two.
     */
    public function testTheModelListHasTheSavedCatalogsTheTerminalHas(): void
    {
        $port = 28144;
        $file = $this->home . '/auth.json';
        file_put_contents($file, (string) json_encode(['opencode-go' => ['type' => 'api_key', 'key' => 'sk-go']]));
        $go = array_values(array_filter(\Pig\Ai\Models::all(), static fn ($m): bool => $m->provider === 'opencode-go'));
        $this->assertGreaterThan(2, count($go));
        $server = $this->server($port, Auth::discover($file));

        try {
            Async::run(function () use ($server, $port, $go) {
                $server->start();
                $http = new HttpClient(2.0);
                $listed = fn (): array => array_column(array_values(array_filter(
                    json_decode($http->follow(new Request('GET', "http://127.0.0.1:{$port}/api/models"))->body->all(), true),
                    static fn (array $m): bool => $m['provider'] === 'opencode-go',
                )), 'id');

                $this->assertCount(count($go), $listed(), 'nothing saved yet: the shipped catalog');

                // A conversation's (or the terminal's) refresh saves the key's list meanwhile.
                file_put_contents($this->home . '/models-store.json', (string) json_encode(['opencode-go' => [
                    'models' => [\Pig\Ai\ModelJson::encode($go[1])],
                    'checkedAt' => 1,
                ]]));
                $this->assertSame([$go[1]->id], $listed());

                $server->stop();
            });
        } finally {
            \Pig\Ai\Models::useProviderCatalog('opencode-go', null);
        }
    }

    /**
     * The page offers the scope, as `/model` in the terminal does: `enabledModels` (which
     * `/scoped-models` writes) keeps the models someone uses — `gpt-6*`, not every GPT since 4 —
     * read again on each ask. A scope matching nothing offers everything.
     */
    public function testTheModelListIsTheScopeWhenThereIsOne(): void
    {
        $port = 28145;
        $file = $this->home . '/auth.json';
        file_put_contents($file, (string) json_encode(['openai' => ['type' => 'api_key', 'key' => 'sk-test']]));
        $server = $this->server($port, Auth::discover($file, \Pig\CodingAgent\Settings::load($this->cwd)));

        Async::run(function () use ($server, $port) {
            $server->start();
            $http = new HttpClient(2.0);
            $ids = fn (): array => array_column(json_decode($http->follow(new Request('GET', "http://127.0.0.1:{$port}/api/models"))->body->all(), true), 'id');

            $all = $ids();
            $this->assertContains('gpt-4.1', $all);

            file_put_contents($this->home . '/settings.json', (string) json_encode(['enabledModels' => ['openai/gpt-6*', 'openai/gpt-6.2-sol:high', 'openai/gpt-6.2-sol:low']]));
            $scoped = $ids();
            $this->assertNotContains('gpt-4.1', $scoped);
            $this->assertNotSame([], $scoped);
            $this->assertSame([], array_values(array_filter($scoped, static fn (string $id): bool => !str_starts_with($id, 'gpt-6'))));
            $this->assertSame(count($scoped), count(array_unique($scoped)), 'one row a model, at however many levels');

            file_put_contents($this->home . '/settings.json', (string) json_encode(['enabledModels' => ['nothing-like-this*']]));
            $this->assertSame($all, $ids());

            // `hiddenModels` names only what goes, every other model staying.
            file_put_contents($this->home . '/settings.json', (string) json_encode(['hiddenModels' => ['openai/gpt-[1-5]*', 'openai/o*']]));
            $hidden = $ids();
            $this->assertNotContains('gpt-4.1', $hidden);
            $this->assertContains('gpt-6.2-sol', $hidden);
            $this->assertSame(array_values(array_filter($all, static fn (string $id): bool => !preg_match('/^(gpt-[1-5]|o)/i', $id))), $hidden);

            $server->stop();
        });
    }

    /**
     * Two settings the terminal draws by, drawn by the page too: `hideThinkingBlock` starts a
     * thinking block closed, and `quietStartup` lists nothing under a new conversation.
     */
    public function testThePageDrawsByTheSettingsTheTerminalDrawsBy(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the components');
        }

        $root = realpath(__DIR__ . '/../src/Web/assets/js');
        $script = <<<'JS'
        import assert from "node:assert/strict";
        const mk = () => ({
          className: "", innerHTML: "", textContent: "", open: false, dataset: {}, style: {},
          classList: { add() {}, remove() {}, toggle() { return false; }, contains() { return false; } },
          querySelector() { return null; }, querySelectorAll() { return []; }, appendChild(c) { return c; }, addEventListener() {},
        });
        globalThis.document = { createElement: () => mk(), getElementById: () => null };
        globalThis.window = globalThis; globalThis.localStorage = { getItem: () => "en", setItem() {} };
        Object.defineProperty(globalThis, "navigator", { value: { language: "en" }, configurable: true });
        const { ThinkingBlock } = await import(process.argv[2] + "/components/ThinkingBlock.js");
        const { EmptyState } = await import(process.argv[2] + "/components/EmptyState.js");

        assert.equal(new ThinkingBlock("").element.open, true, "open while it thinks, by default");
        assert.equal(new ThinkingBlock("", { hidden: true }).element.open, false, "hideThinkingBlock: closed from the start");

        const empty = new EmptyState(() => {});
        const resources = { context: [], skills: ["deploy"], prompts: ["/review"], extensions: [], tools: ["read"] };
        empty.resources = resources;
        assert.match(empty.resourcesHtml(), /deploy/);
        empty.resources = { ...resources, quietStartup: true };
        assert.equal(empty.resourcesHtml(), "", "quietStartup: nothing listed");
        console.log("settings drawn");
        process.exit(0); // the thinking blocks' timers would keep node running
        JS;

        $file = tempnam(sys_get_temp_dir(), 'pig-sd-') . '.mjs';
        file_put_contents($file, $script);
        try {
            $out = [];
            $code = 0;
            exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($root) . ' 2>&1', $out, $code);
            $this->assertSame(0, $code, implode("\n", $out));
            $this->assertStringContainsString('settings drawn', implode("\n", $out));
        } finally {
            unlink($file);
        }
    }

    public function testTheKeyPanelStoresAndRemovesAKeyAndTheModelsFollow(): void
    {
        $port = 28143;
        $file = $this->home . '/auth.json';
        $server = $this->server($port, Auth::discover($file));

        Async::run(function () use ($server, $port, $file) {
            $server->start();
            $http = new HttpClient(2.0);
            $get = fn (string $path): array => json_decode($http->follow(new Request('GET', "http://127.0.0.1:{$port}{$path}"))->body->all(), true);
            $post = fn (string $path, array $body) => $http->follow(new Request('POST', "http://127.0.0.1:{$port}{$path}", ['content-type' => 'application/json'], (string) json_encode($body)));
            $row = static fn (array $providers, string $id): ?array => array_values(array_filter($providers, static fn (array $p): bool => $p['id'] === $id))[0] ?? null;

            // Nothing anywhere: no model, which is what makes the page open the panel by itself.
            $this->assertSame([], $get('/api/models'));
            $providers = $get('/api/keys')['providers'];
            $this->assertSame(['id' => 'openai', 'env' => ['OPENAI_API_KEY'], 'state' => 'none'], $row($providers, 'openai'));
            $this->assertNull($row($providers, 'amazon-bedrock'), 'AWS credentials are not a key to type in');

            $stored = $post('/api/keys/set', ['provider' => 'openai', 'key' => '  sk-test-1  ']);
            $this->assertSame(200, $stored->status);
            $answer = $stored->body->all();
            $this->assertStringNotContainsString('sk-test-1', $answer, 'the key is never sent back');
            $this->assertSame('stored', $row(json_decode($answer, true)['providers'], 'openai')['state']);
            $this->assertSame(['type' => 'api_key', 'key' => 'sk-test-1'], json_decode((string) file_get_contents($file), true)['openai']);
            $this->assertContains('openai', array_column($get('/api/models'), 'provider'));

            $this->assertSame(400, $post('/api/keys/set', ['provider' => 'openai', 'key' => ' '])->status);
            $this->assertSame(400, $post('/api/keys/set', ['provider' => 'nobody', 'key' => 'k'])->status);
            $this->assertSame(405, $http->follow(new Request('GET', "http://127.0.0.1:{$port}/api/keys/set"))->status);

            $this->assertSame(200, $post('/api/keys/remove', ['provider' => 'openai'])->status);
            $this->assertSame([], $get('/api/models'));

            // A subscription signed in from the terminal — written by another process, so read
            // again — is neither overwritten nor removed from here.
            file_put_contents($file, (string) json_encode(['anthropic' => ['type' => 'oauth', 'refresh' => 'r', 'access' => 'a', 'expires' => 0]]));
            $this->assertSame('oauth', $row($get('/api/keys')['providers'], 'anthropic')['state']);
            $this->assertSame(400, $post('/api/keys/set', ['provider' => 'anthropic', 'key' => 'k'])->status);
            $this->assertSame(400, $post('/api/keys/remove', ['provider' => 'anthropic'])->status);
            $this->assertSame('oauth', json_decode((string) file_get_contents($file), true)['anthropic']['type']);

            $server->stop();
        });
    }

    // ---- WebSocket: bind, relay, fan-out -----------------------------------------------------

    public function testACommandBeforeBindingIsRefusedByName(): void
    {
        $port = 28090;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $ws = $this->wsConnect($port);

            $this->wsSend($ws, ['type' => 'rpc_command', 'command' => ['type' => 'get_state', 'id' => 'q1']]);
            $seen = $this->wsCollect($ws, static fn (array $m) => $m['type'] === 'error');

            $this->assertSame('no active session', $seen[0]['message'] ?? null);
            $this->assertSame('q1', $seen[0]['id'] ?? null, 'the id travels back so the page can fail that one request');

            fclose($ws);
            $server->stop();
        });
    }

    /** The page's "New custom session": the built-ins ticked and the extensions not, as names only. */
    public function testACustomSessionStartsItsChildWithTheToolsAndExtensionsChosen(): void
    {
        $port = 28205;
        $spawned = [];
        $server = new HttpServer(
            $this->cwd,
            $port,
            auth: Auth::inMemory(),
            spawn: function (string $cwd, ?string $file, ?string $theme = null, bool $incognito = false, ?string $owner = null, array $environment = []) use (&$spawned): RpcClient {
                $spawned[] = [$incognito, $environment];

                return new RpcClient(cwd: $cwd, binary: self::FAKE, timeout: 5.0);
            },
            idleTtl: 0.2,
            login: WebLogin::off(),
        );

        Async::run(function () use ($server, $port, &$spawned): void {
            $server->start();
            $ws = $this->wsConnect($port);

            // What is not a built-in tool, or not a name, is dropped: the page narrows and never widens.
            $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd, 'tabId' => 'tab-1', 'incognito' => true, 'custom' => [
                'tools' => ['read', 'bash', 'edit', 'write', 'grep', 'not-a-tool', ['x']],
                'disabledExtensions' => ['pig-mcp', 'pig-antigravity', '../elsewhere', 'a b', 7],
            ]]);
            $this->wsCollect($ws, static fn (array $m): bool => in_array($m['type'] ?? '', ['error', 'session_bound'], true));
            $this->assertSame([true, ['PIG_WEB_EXCLUDE_TOOLS' => 'powershell,find,ls', 'PIG_WEB_DISABLED_EXTENSIONS' => 'pig-mcp,pig-antigravity']], $spawned[0] ?? null);

            // A session that is not a custom one is started as before.
            $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd, 'tabId' => 'tab-2']);
            $this->wsCollect($ws, static fn (array $m): bool => in_array($m['type'] ?? '', ['error', 'session_bound'], true));
            $this->assertSame([false, []], $spawned[1] ?? null);

            fclose($ws);
            $server->stop();
        });

        $this->assertSame([], HttpServer::customToolArguments(null));
        $this->assertSame(['--tools', '*'], HttpServer::customToolArguments(''));
        $this->assertSame(['--tools', '*', '--exclude-tools', 'grep,ls'], HttpServer::customToolArguments('grep,ls'));
    }

    public function testStartSessionSpawnsAChildAndRpcCommandIsRelayedWithItsIdIntact(): void
    {
        $port = 28091;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $ws = $this->wsConnect($port);

            $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'one.jsonl']);
            $seen = $this->wsCollect($ws, static fn (array $m) => $m['type'] === 'session_bound');
            $this->assertSame('one.jsonl', end($seen)['sessionFile']);
            $this->assertFalse(end($seen)['shared']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', end($seen)['assetVersion'] ?? '');
            $this->assertCount(1, $server->pool()->all(), 'one child');

            $this->wsSend($ws, ['type' => 'rpc_command', 'command' => ['type' => 'get_state', 'id' => 'q7']]);
            $seen = $this->wsCollect($ws, static fn (array $m) => $m['type'] === 'rpc_event' && ($m['event']['id'] ?? null) === 'q7');
            $response = end($seen)['event'];

            $this->assertSame('response', $response['type']);
            $this->assertSame('get_state', $response['command']);
            $this->assertTrue($response['success']);
            $this->assertStringEndsWith('one.jsonl', $response['data']['sessionFile'], 'the child was started on the file the page named');

            fclose($ws);
            $server->stop();
        });
    }

    public function testATurnInOneTabIsNotDrawnInAnother(): void
    {
        $port = 28092;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $a = $this->wsConnect($port);
            $b = $this->wsConnect($port);

            $this->wsSend($a, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'a.jsonl']);
            $this->wsSend($b, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'b.jsonl']);
            $this->wsCollect($a, static fn (array $m) => $m['type'] === 'session_bound');
            $this->wsCollect($b, static fn (array $m) => $m['type'] === 'session_bound');
            $this->assertCount(2, $server->pool()->all(), 'two conversations, two children');

            $this->wsSend($a, ['type' => 'rpc_command', 'command' => ['type' => 'prompt', 'message' => 'only a', 'id' => 'p1']]);
            $onA = $this->wsCollect($a, static fn (array $m) => ($m['event']['type'] ?? null) === 'agent_end');
            $typesA = array_map(static fn ($m) => $m['event']['type'] ?? $m['type'], $onA);
            $this->assertContains('agent_start', $typesA);
            // The fixture speaks the real wire: a streamed answer is `message_update` with the
            // delta inside, not a bare `text_delta` — which is what the page is written to.
            $this->assertContains('message_update', $typesA);

            $onB = $this->wsCollect($b, static fn () => false, timeout: 0.3);
            $this->assertSame([], $onB, 'tab B heard nothing of tab A\'s turn');

            fclose($a);
            fclose($b);
            $server->stop();
        });
    }

    public function testAfterForkTheOriginalFileNoLongerBindsToTheCopy(): void
    {
        $pool = new \Pig\CodingAgent\Web\SessionPool(
            fn () => new RpcClient(cwd: $this->cwd, binary: self::FAKE),
            static fn () => null,
        );
        Async::run(function () use ($pool): void {
            try {
                $tab = $pool->bind(1, $this->cwd, 'original.jsonl', 'a');
                $pool->remember($tab, '/sessions/copy.jsonl');
                $this->assertNull($pool->find($this->cwd, 'original.jsonl'));
                $this->assertSame($tab, $pool->find($this->cwd, 'copy.jsonl'));
                $this->assertNotSame($tab, $pool->bind(2, $this->cwd, 'original.jsonl', 'b'));
            } finally {
                $pool->shutdown();
            }
        });
    }

    public function testTwoTabsOnOneFileShareTheChildAndBothHearIt(): void
    {
        $port = 28093;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $a = $this->wsConnect($port);
            $b = $this->wsConnect($port);

            $this->wsSend($a, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'shared.jsonl']);
            $this->wsCollect($a, static fn (array $m) => $m['type'] === 'session_bound');
            $this->wsSend($b, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'shared.jsonl']);
            $bound = $this->wsCollect($b, static fn (array $m) => $m['type'] === 'session_bound');
            $this->assertTrue(end($bound)['shared'], 'the second tab is told it joined');
            $this->assertCount(1, $server->pool()->all());

            $this->wsSend($a, ['type' => 'rpc_command', 'command' => ['type' => 'prompt', 'message' => 'both', 'id' => 'p1']]);
            $onB = $this->wsCollect($b, static fn (array $m) => ($m['event']['type'] ?? null) === 'agent_end');
            $this->assertContains('agent_start', array_map(static fn ($m) => $m['event']['type'] ?? '', $onB), 'tab B saw tab A\'s turn on the shared conversation');

            fclose($a);
            fclose($b);
            $server->stop();
        });
    }

    public function testAPageThatReconnectsFindsItsUnsavedConversationAgain(): void
    {
        $port = 28197;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $pageId = str_repeat('ab', 16);
            $first = $this->wsConnect($port);
            $this->wsSend($first, ['type' => 'start_session', 'cwd' => $this->cwd, 'tabId' => 'tab-1', 'pageId' => $pageId]);
            $this->wsCollect($first, static fn (array $m) => $m['type'] === 'session_bound');
            fclose($first);

            // The same page on a new connection: the conversation nothing has saved yet is the one
            // it had, not a new one — so a prompt sent again under its `requestId` lands there.
            $again = $this->wsConnect($port);
            $this->wsSend($again, ['type' => 'start_session', 'cwd' => $this->cwd, 'tabId' => 'tab-1', 'pageId' => $pageId]);
            $this->wsCollect($again, static fn (array $m) => $m['type'] === 'session_bound');
            $this->assertCount(1, $server->pool()->all());

            // Another page is another conversation.
            $other = $this->wsConnect($port);
            $this->wsSend($other, ['type' => 'start_session', 'cwd' => $this->cwd, 'tabId' => 'tab-1', 'pageId' => str_repeat('cd', 16)]);
            $this->wsCollect($other, static fn (array $m) => $m['type'] === 'session_bound');
            $this->assertCount(2, $server->pool()->all());

            fclose($again);
            fclose($other);
            $server->stop();
        });
    }

    public function testATabThatJoinsLaterIsShownWhatTheExtensionsLeftOnScreen(): void
    {
        $port = 28094;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $a = $this->wsConnect($port);
            $this->wsSend($a, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'shown.jsonl']);
            $this->wsCollect($a, static fn (array $m) => $m['type'] === 'session_bound');
            $this->wsSend($a, ['type' => 'rpc_command', 'command' => ['type' => 'prompt', 'message' => 'show: it', 'id' => 'p1']]);
            $this->wsCollect($a, static fn (array $m) => ($m['event']['type'] ?? null) === 'agent_end');

            // A reload, or a second window: the widget, the statuses and the title as they stand
            // now — the latest of each, a clear included — and not the notification, which was said once.
            $b = $this->wsConnect($port);
            $this->wsSend($b, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'shown.jsonl']);
            $seen = $this->wsCollect($b, static fn (array $m) => ($m['event']['method'] ?? null) === 'setTitle');
            $replayed = array_values(array_filter(array_map(static fn (array $m) => $m['event'] ?? null, $seen), static fn ($e) => ($e['type'] ?? null) === 'extension_ui_request'));

            $this->assertSame(['t1', 't2', 't4', 't6', 't7'], array_column($replayed, 'id'));
            $this->assertSame(['latest'], $replayed[0]['widgetLines']);
            $this->assertArrayNotHasKey('statusText', $replayed[2], 'the cleared status is cleared on the new page too');
            $this->assertSame('workspace', $replayed[3]['widgetPlacement']);
            $this->assertSame('Tasks', $replayed[3]['widgetTitle']);
            $this->assertSame(['latest task'], $replayed[3]['widgetLines']);

            fclose($a);
            fclose($b);
            $server->stop();
        });
    }

    public function testAChildIsStartedInThePagesThemeAndAJoiningPageDoesNotRestartIt(): void
    {
        $port = 28104;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $a = $this->wsConnect($port);
            $this->wsSend($a, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'themed.jsonl', 'theme' => 'light']);
            $this->wsCollect($a, static fn (array $m) => $m['type'] === 'session_bound');

            // Another window in another theme joins the same child; it tells it with `set_theme`.
            $b = $this->wsConnect($port);
            $this->wsSend($b, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'themed.jsonl', 'theme' => 'dark']);
            $this->wsCollect($b, static fn (array $m) => $m['type'] === 'session_bound');

            $c = $this->wsConnect($port);
            $this->wsSend($c, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'plain.jsonl']);
            $this->wsCollect($c, static fn (array $m) => $m['type'] === 'session_bound');

            $this->assertSame(['light', null], $this->spawnedThemes);

            fclose($a);
            fclose($b);
            fclose($c);
            $server->stop();
        });
    }

    public function testAChildThatDiesTellsItsTabAndTheNextBindRestartsIt(): void
    {
        $port = 28094;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $ws = $this->wsConnect($port);

            $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'dies.jsonl']);
            $this->wsCollect($ws, static fn (array $m) => $m['type'] === 'session_bound');

            $this->wsSend($ws, ['type' => 'rpc_command', 'command' => ['type' => 'die', 'id' => 'x']]);
            $seen = $this->wsCollect($ws, static fn (array $m) => $m['type'] === 'session_ended');
            $this->assertSame('session_ended', end($seen)['type'], 'the tab is told, not left spinning');
            $this->assertSame([], $server->pool()->all(), 'and the child is unregistered');

            $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'dies.jsonl']);
            $this->wsCollect($ws, static fn (array $m) => $m['type'] === 'session_bound');
            $this->assertCount(1, $server->pool()->all(), 'a fresh child, on the browser\'s say-so');

            fclose($ws);
            $server->stop();
        });
    }

    public function testClosingTheSocketDetachesAndTheChildIsReapedAfterTheTtl(): void
    {
        $port = 28095;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $ws = $this->wsConnect($port);
            $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'r.jsonl']);
            $collected = $this->wsCollect($ws, static fn (array $m) => $m['type'] === 'session_bound');
            $all = $server->pool()->all();
            $this->assertNotEmpty($all, 'child session is bound in pool: ' . json_encode($collected));
            $child = $all[0];

            fclose($ws);
            Async::delay(0.1);
            $this->assertTrue($child->client->isRunning(), 'not reaped at once: a reload is a disconnect and a reconnect');

            Async::delay(0.4);
            $this->assertFalse($child->client->isRunning(), 'reaped after the TTL with nobody looking');

            $server->stop();
        });
    }

    public function testAChildThatCannotStartIsAnErrorForThatTabAndNotAServerCrash(): void
    {
        $port = 28096;
        $server = new HttpServer(
            $this->cwd,
            $port,
            auth: Auth::inMemory(),
            spawn: static fn (string $cwd, ?string $file): RpcClient => new RpcClient(cwd: $cwd, binary: '/nowhere/pig'),
            login: WebLogin::off(),
        );

        Async::run(function () use ($server, $port) {
            $server->start();
            $ws = $this->wsConnect($port);

            $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd]);
            $seen = $this->wsCollect($ws, static fn (array $m) => $m['type'] === 'error');
            $this->assertStringContainsString('Could not start the session', end($seen)['message']);
            $this->assertStringContainsString('/nowhere/pig', end($seen)['message']);

            // The server is still answering.
            $this->wsSend($ws, ['type' => 'are_you_there']);
            $seen = $this->wsCollect($ws, static fn (array $m) => str_contains($m['message'] ?? '', 'are_you_there'));
            $this->assertStringContainsString("unknown message type 'are_you_there'", end($seen)['message']);

            fclose($ws);
            $server->stop();
        });
    }

    public function testStopWindsEveryChildDownAndLeavesTheLoopClean(): void
    {
        $port = 28097;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $a = $this->wsConnect($port);
            $b = $this->wsConnect($port);
            $this->wsSend($a, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'a.jsonl']);
            $this->wsSend($b, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'b.jsonl']);
            $this->wsCollect($a, static fn (array $m) => $m['type'] === 'session_bound');
            $this->wsCollect($b, static fn (array $m) => $m['type'] === 'session_bound');
            $children = $server->pool()->all();
            $this->assertCount(2, $children);

            $server->stop();

            foreach ($children as $child) {
                $this->assertFalse($child->client->isRunning());
            }
            $this->assertFalse($server->isRunning());
        });

        $loop = new \ReflectionClass(Loop::class);
        foreach (['timers', 'readers', 'writers'] as $kind) {
            $this->assertSame([], $loop->getProperty($kind)->getValue(Loop::get()), "no {$kind} left behind");
        }
    }

    public function testWebModeHoldsNoSessionOfItsOwn(): void
    {
        $mode = new WebMode($this->cwd, 28098, auth: Auth::inMemory(), openBrowser: false);
        $this->assertSame($this->cwd, $mode->cwd);
        $this->assertFalse(property_exists($mode, 'session'), 'the conversations are in the children');
    }

    public function testSingleWebSocketMultiplexesMultipleTabsWithTabIdTagging(): void
    {
        $port = 28099;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            // A single physical WebSocket connection for the browser
            $ws = $this->wsConnect($port);

            // Subscribe tab-1
            $this->wsSend($ws, ['type' => 'start_session', 'tabId' => 'tab-1', 'cwd' => $this->cwd, 'sessionFile' => 'tab1.jsonl']);
            $bound1 = $this->wsCollect($ws, static fn (array $m) => ($m['type'] ?? '') === 'session_bound' && ($m['tabId'] ?? '') === 'tab-1');
            $this->assertSame('tab-1', $bound1[0]['tabId']);

            // Subscribe tab-2 over the same connection
            $this->wsSend($ws, ['type' => 'start_session', 'tabId' => 'tab-2', 'cwd' => $this->cwd, 'sessionFile' => 'tab2.jsonl']);
            $bound2 = $this->wsCollect($ws, static fn (array $m) => ($m['type'] ?? '') === 'session_bound' && ($m['tabId'] ?? '') === 'tab-2');
            $this->assertSame('tab-2', $bound2[0]['tabId']);

            $this->assertCount(2, $server->pool()->all(), 'two tabs on one socket are two independent rpc children');

            // Send prompt to tab-1
            $this->wsSend($ws, ['type' => 'rpc_command', 'tabId' => 'tab-1', 'command' => ['type' => 'prompt', 'message' => 'hi tab1', 'id' => 'p1']]);
            $events = $this->wsCollect($ws, static fn (array $m) => ($m['tabId'] ?? '') === 'tab-1' && ($m['event']['type'] ?? '') === 'agent_end');

            $types = array_map(static fn (array $m) => $m['event']['type'], array_filter($events, static fn ($m) => isset($m['event']['type'])));
            $this->assertContains('agent_start', $types);
            $this->assertContains('agent_end', $types);

            foreach ($events as $msg) {
                $this->assertSame('tab-1', $msg['tabId'], 'every event over the shared socket carried tab-1');
            }

            fclose($ws);
            $server->stop();
        });
    }

    public function testUnknownApiRoutesAreNotServed(): void
    {
        $port = 28100;
        $server = $this->server($port);

        Async::run(function () use ($server, $port): void {
            $server->start();
            try {
                $http = new HttpClient();
                foreach (['/api/probe', '/api/accounts/usage'] as $path) {
                    $res = $http->send(new Request('GET', "http://127.0.0.1:{$port}{$path}"));
                    $this->assertSame(404, $res->status, $path);
                }
            } finally {
                $server->stop();
            }
        });
    }

    public function testAnExtensionsPanelIsServedFromAFiberInThePagesLanguage(): void
    {
        // `ExtensionApi::registerWebPanel()` through the server: the list the sidebar draws, the
        // panel's blocks (from a fiber — a lazy section may make a network call), and an action
        // followed by the panel drawn again.
        $port = 28105;
        $server = $this->server($port);
        $done = [];

        (new ExtensionApi($this->cwd, 'probe.php'))->registerWebPanel(
            'probe.panel',
            ['en' => 'Probe', 'zh-CN' => '探针'],
            static function (array $request): array {
                if ($request['section'] === 'slow') {
                    \Pig\Async\Async::delay(0.02);
                }

                return [['type' => 'text', 'text' => "{$request['locale']}:" . ($request['section'] ?? 'main')]];
            },
            static function (string $action, array $args) use (&$done): ?string {
                $done[] = [$action, $args];

                return $action === 'go' ? null : 'no';
            },
            commands: ['probe'],
        );

        try {
            Async::run(function () use ($server, $port, &$done): void {
                $server->start();
                $http = new HttpClient();
                $get = fn (string $path): array => json_decode($http->send(new Request('GET', "http://127.0.0.1:{$port}{$path}"))->body->all(), true);

                // The extension's, and pig's own Packages panel, which the server adds as it starts.
                $panels = array_column($get('/api/panels?locale=zh-CN')['panels'], null, 'id');
                $this->assertSame(['id' => 'probe.panel', 'title' => '探针', 'label' => '探针', 'icon' => '', 'commands' => ['probe'], 'placement' => 'sidebar'], $panels['probe.panel']);
                $this->assertSame(['id' => 'packages', 'title' => '插件', 'label' => '插件', 'icon' => '🧩', 'commands' => ['packages'], 'placement' => 'header'], $panels['packages']);
                $this->assertSame(['id' => 'provider-accounts', 'title' => '模型账号', 'label' => '模型账号', 'icon' => '👤', 'commands' => ['accounts'], 'placement' => 'header'], $panels['provider-accounts']);
                $this->assertSame([['type' => 'text', 'text' => 'zh-CN:main']], $get('/api/panels/probe.panel?locale=zh-CN')['blocks']);
                $this->assertSame([['type' => 'text', 'text' => 'en:slow']], $get('/api/panels/probe.panel?locale=en&section=slow')['blocks']);

                $res = $http->send(new Request('POST', "http://127.0.0.1:{$port}/api/panels/probe.panel", ['Content-Type' => 'application/json'], json_encode(['action' => 'go', 'args' => ['n' => 1], 'locale' => 'en'])));
                $this->assertSame(200, $res->status);
                $this->assertSame(['ok' => true, 'blocks' => [['type' => 'text', 'text' => 'en:main']]], json_decode($res->body->all(), true));
                $this->assertSame([['go', ['n' => 1]]], $done);

                $this->assertSame(404, $http->send(new Request('GET', "http://127.0.0.1:{$port}/api/panels/nobody"))->status);

                $server->stop();
            });
        } finally {
            ExtensionApi::forgetWebPanels();
        }
    }

    public function testPanelConversationsAreBoundToTheAccountAndDirectory(): void
    {
        $store = SqlSessionStore::open('sqlite:' . $this->home . '/test.sqlite');
        $cwd = realpath($this->cwd);
        $pool = $this->server(28183)->pool();
        SessionManager::withSessionStore($store, function () use ($store, $cwd, $pool): void {
            $mine = new PanelSessions($pool, 'one', static fn () => true);
            $other = new PanelSessions($pool, 'two', static fn () => true);
            $file = $mine->create($cwd, 'My conversation');
            $this->assertSame('one', $store->ownerOf($file));
            $this->assertTrue($mine->exists($cwd, $file));
            $this->assertFalse($mine->exists(realpath($this->home), $file));
            $this->assertFalse($other->exists($cwd, $file));
            $this->expectException(\RuntimeException::class);
            $other->open($cwd, $file, 'Must not be sent');
        });
    }

    public function testPanelOpensAndReusesANamedConversationOnTheCallingPage(): void
    {
        $port = 28183;
        $server = $this->server($port);
        $cwd = realpath($this->cwd);
        $file = null;
        $accepted = [];
        (new ExtensionApi($cwd, 'probe.php'))->registerWebPanel(
            'probe.chat',
            'Chat',
            static fn (array $request): array => [],
            static function (string $action, array $args, array $request) use ($cwd, &$file, &$accepted): ?string {
                $sessions = $request['sessions'] ?? null;
                if ($sessions === null) {
                    return 'No interactive page';
                }
                $file ??= $sessions->create($cwd, 'Review');
                $accepted[] = $sessions->open($cwd, $file, 'ask: Review this change');

                return null;
            },
        );
        try {
            Async::run(function () use ($server, $port, $cwd, &$file, &$accepted): void {
                $server->start();
                $ws = $this->wsConnect($port);
                $action = ['type' => 'panel_action', 'panel' => 'probe.chat', 'action' => 'open', 'args' => ['sessions' => 'forged']];
                $res = (new HttpClient())->send(new Request('POST', "http://127.0.0.1:{$port}/api/panels/probe.chat", ['Content-Type' => 'application/json'], json_encode($action)));
                $this->assertNull($file);
                $this->assertSame('No interactive page', json_decode($res->body->all(), true)['error']);
                foreach (['first', 'again'] as $requestId) {
                    $this->wsSend($ws, ['requestId' => $requestId] + $action);
                    $lines = $this->wsCollect($ws, static fn (array $m) => ($m['type'] ?? null) === 'panel_result');
                    $reply = end($lines);
                    $this->assertTrue($reply['ok'], $reply['error'] ?? '');
                    $this->assertSame(['cwd' => $cwd, 'sessionFile' => basename($file)], $reply['conversation']);
                }
                $this->assertSame([true, false], $accepted);
                $this->wsSend($ws, ['type' => 'start_session', 'tabId' => 'chat'] + $reply['conversation']);
                $lines = $this->wsCollect($ws, static fn (array $m) => ($m['event']['method'] ?? null) === 'confirm');
                $this->assertSame('chat', end($lines)['tabId']);
                $this->assertCount(1, $server->pool()->all());
                fclose($ws);
                $server->stop();
            });
        } finally {
            ExtensionApi::forgetWebPanels();
        }
    }

    public function testAPanelsActionAsksThePageThatPressedTheButton(): void
    {
        // An action's `$ui` is `$ctx->ui` for a panel: what it asks goes to the page that pressed
        // the button as `panel_ui`, the answer comes back as `panel_ui_response`, a `notify()` is
        // told on the way, and the outcome is `panel_result` with the panel drawn again. A page that
        // closes while it is being asked is a cancel, and the action still finishes.
        $port = 28106;
        $server = $this->server($port);
        $heard = [];

        (new ExtensionApi($this->cwd, 'probe.php'))->registerWebPanel(
            'probe.ask',
            'Ask',
            static fn (array $request): array => [['type' => 'text', 'text' => 'drawn']],
            static function (string $action, array $args, array $request, \Pig\CodingAgent\Extensions\ExtensionUi $ui) use (&$heard): ?string {
                $name = $ui->input('Name?', 'a name');
                $heard[] = $name;
                if ($name === null) {
                    return 'nobody answered';
                }
                $ui->notify("hello {$name}", 'info');

                return $ui->confirm('Sure?', "Call it {$name}?") ? null : 'not sure';
            },
        );

        try {
            Async::run(function () use ($server, $port, &$heard): void {
                $server->start();
                $ws = $this->wsConnect($port);
                $this->wsSend($ws, ['type' => 'panel_action', 'requestId' => 'r1', 'panel' => 'probe.ask', 'action' => 'go', 'args' => [], 'locale' => 'en']);

                $asked = $this->wsCollect($ws, static fn (array $m) => ($m['type'] ?? null) === 'panel_ui');
                $input = end($asked);
                $this->assertSame('r1', $input['requestId']);
                $this->assertSame(['extension_ui_request', 'input', 'Name?', 'a name'], [$input['request']['type'], $input['request']['method'], $input['request']['title'], $input['request']['placeholder']]);

                $this->wsSend($ws, ['type' => 'panel_ui_response', 'requestId' => 'r1', 'reply' => ['id' => $input['request']['id'], 'value' => 'pig']]);
                $next = $this->wsCollect($ws, static fn (array $m) => ($m['request']['method'] ?? null) === 'confirm');
                $methods = array_map(static fn (array $m) => $m['request']['method'] ?? null, array_filter($next, static fn (array $m) => ($m['type'] ?? null) === 'panel_ui'));
                $this->assertSame(['notify', 'confirm'], array_values($methods));
                $this->assertSame('hello pig', array_values(array_filter($next, static fn (array $m) => ($m['request']['method'] ?? null) === 'notify'))[0]['request']['message']);

                $confirm = end($next);
                $this->wsSend($ws, ['type' => 'panel_ui_response', 'requestId' => 'r1', 'reply' => ['id' => $confirm['request']['id'], 'confirmed' => true]]);
                $done = $this->wsCollect($ws, static fn (array $m) => ($m['type'] ?? null) === 'panel_result');
                $this->assertSame(['type' => 'panel_result', 'requestId' => 'r1', 'ok' => true, 'blocks' => [['type' => 'text', 'text' => 'drawn']]], end($done));

                // Asked again, and the page goes away mid-question.
                $this->wsSend($ws, ['type' => 'panel_action', 'requestId' => 'r2', 'panel' => 'probe.ask', 'action' => 'go']);
                $this->wsCollect($ws, static fn (array $m) => ($m['type'] ?? null) === 'panel_ui');
                fclose($ws);
                \Pig\Async\Async::delay(0.2);
                $this->assertSame(['pig', null], $heard, 'the page closed: a cancel, and the action finished');

                $server->stop();
            });
        } finally {
            ExtensionApi::forgetWebPanels();
        }
    }

    /** The status line of a WebSocket handshake sent with `$headers`. */
    /**
     * A WebSocket opened with these headers and left open — the resource, after the 101.
     *
     * @param array<string, string> $headers
     * @return resource
     */
    private function wsOpen(int $port, array $headers = [])
    {
        $client = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
        $this->assertIsResource($client);
        stream_set_blocking($client, false);
        $extra = implode('', array_map(static fn (string $k, string $v): string => "{$k}: {$v}\r\n", array_keys($headers), $headers));
        fwrite($client, "GET /ws HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . 'Sec-WebSocket-Key: ' . base64_encode(random_bytes(16)) . "\r\nSec-WebSocket-Version: 13\r\n{$extra}\r\n");

        $resp = '';
        for ($i = 0; $i < 50 && !str_contains($resp, "\r\n\r\n"); $i++) {
            Async::delay(0.01);
            $resp .= (string) fread($client, 4096);
        }
        $this->assertStringContainsString('101 Switching Protocols', $resp);

        return $client;
    }

    /** Whether the server closed this WebSocket within a moment: end of stream on a read. @param resource $client */
    private function wsClosedBy($client): bool
    {
        for ($i = 0; $i < 50; $i++) {
            Async::delay(0.01);
            fread($client, 4096);
            if (feof($client)) {
                return true;
            }
        }

        return false;
    }

    private function wsStatus(int $port, array $headers = []): string
    {
        $client = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
        $this->assertIsResource($client);
        stream_set_blocking($client, false);
        $extra = implode('', array_map(static fn (string $k, string $v): string => "{$k}: {$v}\r\n", array_keys($headers), $headers));
        fwrite($client, "GET /ws HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . 'Sec-WebSocket-Key: ' . base64_encode(random_bytes(16)) . "\r\nSec-WebSocket-Version: 13\r\n{$extra}\r\n");

        $resp = '';
        for ($i = 0; $i < 50 && !str_contains($resp, "\r\n"); $i++) {
            Async::delay(0.01);
            $resp .= (string) fread($client, 4096);
        }
        fclose($client);

        return strtok($resp, "\r\n") ?: '';
    }

    public function testConcurrentFirstVisitsKeepOneAdminAndLetTheLoopRun(): void
    {
        $port = 28246;
        $login = WebLogin::at($this->home);
        $server = $this->server($port, login: $login);
        Async::run(function () use ($server, $port, $login): void {
            $server->start();
            $ticks = 0;
            $timer = Loop::get()->repeat(0.002, static function () use (&$ticks): void {
                ++$ticks;
            });
            $setup = static function (string $name) use ($port): int {
                $response = (new HttpClient())->send(new Request(
                    'POST',
                    "http://127.0.0.1:{$port}/api/login/setup",
                    body: json_encode(['name' => $name, 'password' => 'long enough'], JSON_THROW_ON_ERROR),
                ));
                $response->body->all();
                return $response->status;
            };
            $first = Async::spawn(static fn () => $setup('ada'));
            $second = Async::spawn(static fn () => $setup('bob'));
            $statuses = [$first->await(), $second->await()];
            sort($statuses);
            Loop::get()->cancel($timer);
            $server->stop();
            self::assertSame([200, 401], $statuses);
            self::assertCount(1, $login->accounts()->users());
            self::assertGreaterThan(2, $ticks);
        });
    }

    public function testNothingButTheLoginPageWithoutLoggingIn(): void
    {
        // `WebLogin` behind `LoginMiddleware` and `SameOriginMiddleware`, through the server: the
        // page sends you to /login, the API and the WebSocket say 401, the first account is made in
        // the page, and the session cookie it sets opens everything — but not to another site.
        $port = 28107;
        $home = $this->cwd . '/login-home';
        $login = WebLogin::at($home);
        $server = $this->server($port, login: $login);

        Async::run(function () use ($server, $port): void {
            $server->start();
            $http = new HttpClient();
            $url = "http://127.0.0.1:{$port}";
            $post = fn (string $path, array $body, array $headers = []): \Pig\Ai\Http\Response => $http->send(new Request('POST', $url . $path, ['Content-Type' => 'application/json', ...$headers], json_encode($body)));

            $page = $http->send(new Request('GET', "{$url}/"));
            $this->assertSame([302, '/login'], [$page->status, $page->header('location')]);
            $signIn = $http->send(new Request('GET', "{$url}/login"));
            $this->assertSame(200, $signIn->status);
            $this->assertMatchesRegularExpression('/<form\b[^>]*\bhidden\b/', $signIn->body->all(), 'wait for the same-origin session check before showing the form');
            $this->assertSame("frame-ancestors 'none'; base-uri 'none'; object-src 'none'; form-action 'self'; script-src 'self'", $signIn->header('content-security-policy'));
            $this->assertSame(200, $http->send(new Request('GET', "{$url}/assets/js/login.js"))->status, 'what the login page needs');
            $this->assertSame(401, $http->send(new Request('GET', "{$url}/assets/js/app.js"))->status, 'but not the rest');
            // An extension that rewrites Origin, port gone, on a stylesheet Chrome marks same-origin.
            $this->assertSame(200, $http->send(new Request('GET', "{$url}/theme.css", ['Origin' => 'http://127.0.0.1', 'Sec-Fetch-Site' => 'same-origin']))->status);
            $this->assertSame(403, $http->send(new Request('GET', "{$url}/theme.css", ['Origin' => "http://127.0.0.1:{$port}", 'Sec-Fetch-Site' => 'cross-site']))->status);
            $this->assertSame(401, $http->send(new Request('GET', "{$url}/api/models"))->status);
            $this->assertSame(['loggedIn' => false, 'setup' => true, 'accounts' => false, 'user' => null], json_decode($http->send(new Request('GET', "{$url}/api/login/state"))->body->all(), true));
            $this->assertStringContainsString('401', $this->wsStatus($port), 'no conversation, no terminal');

            $this->assertSame(401, $post('/api/login/setup', ['name' => 'ada', 'password' => 'short'])->status);
            $set = $post('/api/login/setup', ['name' => 'ada', 'password' => 'long enough']);
            $this->assertSame(200, $set->status);
            $cookie = (string) $set->header('set-cookie');
            $this->assertStringContainsString('HttpOnly; SameSite=Strict', $cookie);
            $session = ['Cookie' => strtok($cookie, ';')];

            $this->assertSame(200, $http->send(new Request('GET', "{$url}/api/models", $session))->status);
            $bookmark = $http->send(new Request('GET', "{$url}/login", $session));
            $this->assertSame([302, '/', 'no-store'], [$bookmark->status, $bookmark->header('location'), $bookmark->header('cache-control')]);
            $this->assertSame('', $bookmark->body->all(), 'no login HTML for a live session');
            $signedIn = $http->send(new Request('GET', "{$url}/", $session));
            $this->assertSame(200, $signedIn->status);
            $this->assertSame("frame-ancestors 'none'; base-uri 'none'; object-src 'none'; form-action 'self'; script-src 'self'", $signedIn->header('content-security-policy'));
            $this->assertStringContainsString('101', $this->wsStatus($port, $session));
            $this->assertNull($http->send(new Request('GET', "{$url}/api/models", $session))->header('access-control-allow-origin'), 'no other site may read it');

            // Another site's page, with the cookie the browser would attach: refused at the door.
            $this->assertSame(403, $post('/api/terminal/exec', ['command' => 'id'], [...$session, 'Origin' => 'http://evil.example'])->status);
            $this->assertStringContainsString('403', $this->wsStatus($port, [...$session, 'Origin' => 'http://evil.example']));
            $this->assertStringContainsString('101', $this->wsStatus($port, [...$session, 'Origin' => "http://127.0.0.1:{$port}"]));

            $this->assertSame(401, $post('/api/login/setup', ['name' => 'eve', 'password' => 'long enough'])->status, 'made once');
            $this->assertSame(401, $post('/api/login', ['name' => 'ada', 'password' => 'wrong one'])->status);
            $again = $post('/api/login', ['name' => 'ada', 'password' => 'long enough']);
            $this->assertSame(200, $again->status);

            // A page open on the session — its WebSocket — goes with the session when it is logged
            // out, rather than living on until its first fetch comes back 401. A page on another
            // session (the second login above) is not touched.
            $open = $this->wsOpen($port, $session);
            $other = $this->wsOpen($port, ['Cookie' => strtok((string) $again->header('set-cookie'), ';')]);
            $this->wsSend($open, ['type' => 'terminal_create', 'terminalId' => 'private-shell', 'command' => 'printf ready; read line']);
            $this->wsCollect($open, static fn (array $m) => $m['type'] === 'terminal_output');
            $this->wsSend($other, ['type' => 'terminal_attach', 'terminalId' => 'private-shell']);
            $this->wsSend($other, ['type' => 'terminal_list']);
            $seen = $this->wsCollect($other, static fn (array $m) => $m['type'] === 'terminal_list');
            $this->assertSame([['type' => 'terminal_list', 'terminals' => []]], $seen, 'separate logins, even for one user');
            $this->assertSame(405, $http->send(new Request('GET', "{$url}/api/logout", $session))->status);
            $this->assertSame(200, $http->send(new Request('GET', "{$url}/api/models", $session))->status);
            $this->assertSame(200, $post('/api/logout', [], $session)->status);
            $this->wsSend($other, ['type' => 'terminal_attach', 'terminalId' => 'private-shell']);
            $gone = $this->wsCollect($other, static fn (array $m) => $m['type'] === 'terminal_exit');
            $this->assertSame('private-shell', end($gone)['terminalId']);
            $this->assertSame(401, $http->send(new Request('GET', "{$url}/api/models", $session))->status, 'logged out');
            $this->assertSame(200, $http->send(new Request('GET', "{$url}/login", $session))->status, 'a revoked cookie must not cause a redirect loop');
            $this->assertTrue($this->wsClosedBy($open), 'the logged-out session\'s WebSocket is closed by the server');
            $this->assertFalse($this->wsClosedBy($other), 'another session\'s WebSocket stays');
            fclose($other);

            $server->stop();
        });
    }

    public function testWithAccountsEachSeesOnlyTheirOwnConversationsTheAdminToo(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('needs pdo_sqlite');
        }

        // Sessions in a database with two accounts (docs/dev/design/storage.md, phase 4): ada the
        // admin, bob not. Each conversation is somebody's; one from before accounts is nobody's.
        $port = 28200;
        $store = \Pig\CodingAgent\Session\SqlSessionStore::open('sqlite:' . $this->cwd . '/pig.db');
        $login = WebLogin::at($this->cwd . '/login-home', database: $store->database());
        $ada = $login->accounts()->add('ada', 'correct horse', true);
        $bob = $login->accounts()->add('bob', 'battery staple', false);

        $write = function (?string $owner, string $id) use ($store): string {
            $location = $store->locationFor($this->cwd, "2026-01-01T00-00-00-000Z_{$id}");
            $store->withOwner($owner)->append($location, json_encode(['type' => 'session', 'version' => 3, 'id' => $id, 'timestamp' => '2026-01-01T00:00:00.000Z', 'cwd' => $this->cwd]) . "\n");

            return $location;
        };
        $adas = $write($ada->id, 'aaaaaaaa-0000-4000-8000-000000000001');
        $bobs = $write($bob->id, 'bbbbbbbb-0000-4000-8000-000000000002');
        $nobodys = $write(null, 'cccccccc-0000-4000-8000-000000000003');
        foreach ([$adas, $bobs, $nobodys] as $path) {
            $store->append($path, '{"type":"message","message":{"role":"user","content":[{"type":"text","text":"会话检索"}]}}');
        }

        \Pig\CodingAgent\Session\SessionManager::useSessionStore($store);

        try {
            $server = $this->server($port, login: $login);

            Async::run(function () use ($server, $port, $adas, $bobs, $nobodys): void {
                $server->start();
                $http = new HttpClient();
                $url = "http://127.0.0.1:{$port}";
                $post = fn (string $path, array $body, array $headers = []): \Pig\Ai\Http\Response => $http->send(new Request('POST', $url . $path, ['Content-Type' => 'application/json', ...$headers], json_encode($body)));
                $as = function (string $name, string $password) use ($post): array {
                    $in = $post('/api/login', ['name' => $name, 'password' => $password]);
                    $this->assertSame(200, $in->status, $name);

                    return ['Cookie' => (string) strtok((string) $in->header('set-cookie'), ';')];
                };
                $paths = function (array $session, string $path) use ($http, $url): array {
                    $body = json_decode($http->send(new Request('GET', $url . $path, $session))->body->all(), true);
                    $list = array_column($body['sessions'] ?? $body, 'path');
                    sort($list);

                    return $list;
                };

                $bob = $as('bob', 'battery staple');
                $this->assertSame([$bobs], $paths($bob, '/api/sessions/all'));
                $this->assertSame([$bobs], $paths($bob, '/api/sessions?cwd=' . rawurlencode($this->cwd)));
                $search = '/api/sessions/all?q=' . rawurlencode('"会话检索"');
                self::assertSame([$bobs], $paths($bob, $search));
                $this->assertSame([1], array_column(json_decode($http->send(new Request('GET', "{$url}/api/folders", $bob))->body->all(), true)['workspaces'], 'sessionCount'));
                $this->assertSame(400, $post('/api/sessions/delete', ['path' => $adas], $bob)->status, 'not his to delete');
                $this->assertSame(400, $post('/api/sessions/rename', ['path' => $nobodys, 'name' => 'mine now'], $bob)->status);

                $ws = $this->wsOpen($port, $bob);
                $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => $adas]);
                $seen = $this->wsCollect($ws, static fn (array $m): bool => in_array($m['type'] ?? '', ['error', 'session_bound'], true));
                $this->assertSame('error', end($seen)['type'] ?? null);
                $this->assertStringContainsString('no such conversation', (string) (end($seen)['message'] ?? ''));
                fclose($ws);

                // The admin's are theirs and those from before accounts, and nobody else's: what
                // people say to the agent is theirs, whoever manages the accounts.
                $ada = $as('ada', 'correct horse');
                $own = [$adas, $nobodys];
                sort($own);
                $this->assertSame($own, $paths($ada, '/api/sessions/all'));
                self::assertSame($own, $paths($ada, $search));
                $this->assertSame(200, $post('/api/sessions/rename', ['path' => $nobodys, 'name' => 'old one'], $ada)->status, 'one from before accounts is the admin\'s');
                $this->assertSame(400, $post('/api/sessions/delete', ['path' => $bobs], $ada)->status, 'bob\'s is not');
                $title = '/api/sessions/all?q=' . rawurlencode('"old one"');
                self::assertSame([$nobodys], $paths($ada, $title));
                self::assertSame([], $paths($bob, $title));

                $ws = $this->wsOpen($port, $ada);
                $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => $bobs]);
                $seen = $this->wsCollect($ws, static fn (array $m): bool => in_array($m['type'] ?? '', ['error', 'session_bound'], true));
                $this->assertSame('error', end($seen)['type'] ?? null, 'nor open it');
                fclose($ws);
                $this->assertSame(['name' => 'ada', 'admin' => true, 'runtime' => 'host', 'folders' => [], 'ssh' => null], json_decode($http->send(new Request('GET', "{$url}/api/login/state", $ada))->body->all(), true)['user']);

                $server->stop();
            });
        } finally {
            \Pig\CodingAgent\Session\SessionManager::useSessionStore(null);
        }
    }

    public function testTheAccountsAndTheServersKeysAreAnAdminsOnly(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('needs pdo_sqlite');
        }

        $port = 28201;
        $store = \Pig\CodingAgent\Session\SqlSessionStore::open('sqlite:' . $this->cwd . '/pig.db');
        $login = WebLogin::at($this->cwd . '/login-home', database: $store->database());
        $login->accounts()->add('ada', 'correct horse', true);
        $login->accounts()->add('bob', 'battery staple', false, 'docker');
        $server = $this->server($port, login: $login);

        Async::run(function () use ($server, $port): void {
            $server->start();
            $http = new HttpClient();
            $url = "http://127.0.0.1:{$port}";
            $post = fn (string $path, array $body, array $headers = []): \Pig\Ai\Http\Response => $http->send(new Request('POST', $url . $path, ['Content-Type' => 'application/json', ...$headers], json_encode($body)));
            $as = function (string $name, string $password) use ($post): array {
                $in = $post('/api/login', ['name' => $name, 'password' => $password]);
                $this->assertSame(200, $in->status, $name);

                return ['Cookie' => (string) strtok((string) $in->header('set-cookie'), ';')];
            };
            $names = static fn (\Pig\Ai\Http\Response $r): array => array_column(json_decode($r->body->all(), true)['accounts'] ?? [], 'name');

            $bob = $as('bob', 'battery staple');
            $this->assertSame(403, $http->send(new Request('GET', "{$url}/api/accounts", $bob))->status);
            $this->assertSame(403, $http->send(new Request('GET', "{$url}/api/keys", $bob))->status, 'the keys everybody is billed to');
            $this->assertSame(403, $post('/api/accounts/add', ['name' => 'eve', 'password' => 'long enough', 'admin' => true], $bob)->status);
            $this->assertSame(200, $http->send(new Request('GET', "{$url}/api/models", $bob))->status, 'the models are everybody\'s');

            $ada = $as('ada', 'correct horse');
            $this->assertSame(['ada', 'bob'], $names($http->send(new Request('GET', "{$url}/api/accounts", $ada))));
            $this->assertSame(200, $http->send(new Request('GET', "{$url}/api/keys", $ada))->status);

            // Node inventory broadcasts and an exited shell's replay stay with their audience.
            $owner = $this->wsOpen($port, $ada);
            $other = $this->wsOpen($port, $bob);
            try {
                foreach (['state', 'terminal_open', 'list', 'read', 'write'] as $action) {
                    $this->wsSend($other, ['type' => 'node_request', 'action' => $action, 'requestId' => $action]);
                    $denied = $this->wsCollect($other, static fn (array $m) => $m['type'] === 'node_event');
                    $this->assertSame('failure', $denied[0]['event']);
                    $this->assertSame($action, $denied[0]['requestId']);
                    $this->assertStringContainsString('admin', $denied[0]['message']);
                    $this->assertArrayNotHasKey('data', $denied[0]);
                }
                $this->wsSend($other, ['type' => 'probe']);
                $this->wsSend($other, ['type' => 'terminal_list']);
                $pong = $this->wsCollect($other, static fn (array $m) => $m['type'] === 'terminal_list');
                $this->assertSame(['probe_ack', 'terminal_list'], array_column($pong, 'type'));
                $this->wsSend($owner, ['type' => 'node_request', 'action' => 'forget_host_key', 'nodeId' => 'fixture-absent']);
                $updates = $this->wsCollect($owner, static fn (array $m) => ($m['event'] ?? null) === 'state');
                $this->assertSame('state', end($updates)['event']);
                $this->wsSend($owner, ['type' => 'terminal_create', 'terminalId' => 'fixture-pty', 'command' => 'printf done']);
                $output = $this->wsCollect($owner, static fn (array $m) => $m['type'] === 'terminal_exit');
                $this->assertContains('terminal_output', array_column($output, 'type'));
                $this->wsSend($other, ['type' => 'terminal_attach', 'terminalId' => 'fixture-pty', 'offset' => 0]);
                $this->wsSend($other, ['type' => 'terminal_list']);
                $seen = $this->wsCollect($other, static fn (array $m) => $m['type'] === 'terminal_list');
                $this->assertSame([['type' => 'terminal_list', 'terminals' => []]], $seen);
            } finally {
                fclose($owner);
                fclose($other);
            }

            // A response's body is read once: the list is taken from it a single time.
            $added = json_decode($post('/api/accounts/add', ['name' => 'carol', 'password' => 'long enough'], $ada)->body->all(), true)['accounts'];
            $this->assertSame(['ada', 'bob', 'carol'], array_column($added, 'name'));
            $this->assertSame(['name' => 'carol', 'admin' => false, 'runtime' => 'docker', 'folders' => [], 'ssh' => null], $added[2], 'Docker unless said');
            $this->assertSame(400, $post('/api/accounts/add', ['name' => 'carol', 'password' => 'long enough'], $ada)->status, 'one carol');
            $this->assertSame(400, $post('/api/accounts/add', ['name' => 'dan', 'password' => 'short'], $ada)->status);
            $this->assertSame(400, $post('/api/accounts/update', ['name' => 'ada', 'admin' => false], $ada)->status, 'the last admin');
            $this->assertSame(200, $post('/api/accounts/update', ['name' => 'carol', 'runtime' => 'host'], $ada)->status);

            $carol = $this->wsOpen($port, $as('carol', 'long enough'));
            $this->assertSame(200, $post('/api/accounts/update', ['name' => 'carol', 'runtime' => 'docker'], $ada)->status);
            $this->assertTrue($this->wsClosedBy($carol), 'runtime changes must take effect without waiting for a heartbeat');
            fclose($carol);

            // A new password, or no account at all, logs bob out.
            $this->assertSame(200, $post('/api/accounts/password', ['name' => 'bob', 'password' => 'new battery'], $ada)->status);
            $this->assertSame(401, $http->send(new Request('GET', "{$url}/api/models", $bob))->status);
            $bob = $as('bob', 'new battery');
            $this->assertSame(['ada', 'carol'], $names($post('/api/accounts/remove', ['name' => 'bob'], $ada)));
            $this->assertSame(401, $http->send(new Request('GET', "{$url}/api/models", $bob))->status);
            $this->assertSame(404, $post('/api/accounts/remove', ['name' => 'bob'], $ada)->status, 'gone');

            $server->stop();
        });
    }

    public function testADockerAccountWorksInItsOwnDirectoryAndContainer(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true) || PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('needs pdo_sqlite, and bash for the stand-in for docker');
        }

        // A stand-in for `docker` (`DockerOperationsTest` has the same): it writes down what it
        // was asked, "makes" a container, and runs what `exec` was given here.
        $docker = $this->cwd . '/docker';
        file_put_contents($docker, <<<'SH'
            #!/bin/bash
            echo "$*" >> "$(dirname "$0")/docker.log"
            case "$1" in
              inspect) [ -f "$(dirname "$0")/docker.running" ] && echo true && exit 0; exit 1;;
              run|start) touch "$(dirname "$0")/docker.running"; echo id; exit 0;;
              exec) shift; cwd=
                while [ $# -gt 0 ]; do case "$1" in -i|-t) shift;; -w) cwd=$2; shift 2;; -e) export "$2"; shift 2;; *) break;; esac; done
                shift; [ -n "$cwd" ] && cd "$cwd"; exec "$@";;
            esac
            exit 99
            SH);
        chmod($docker, 0o755);
        file_put_contents($this->home . '/settings.json', json_encode(['sandbox' => ['docker' => $docker, 'workspaces' => $this->cwd . '/workspaces']]));

        $port = 28202;
        $store = \Pig\CodingAgent\Session\SqlSessionStore::open('sqlite:' . $this->cwd . '/pig.db');
        $login = WebLogin::at($this->cwd . '/login-home', database: $store->database());
        $login->accounts()->add('ada', 'correct horse', true);
        $bob = $login->accounts()->add('bob', 'battery staple', false, 'docker');
        $workspace = $this->cwd . '/workspaces/bob-' . substr($bob->id, 0, 8);
        $spawned = [];

        \Pig\CodingAgent\Session\SessionManager::useSessionStore($store);

        try {
            $server = new HttpServer(
                $this->cwd,
                $port,
                auth: Auth::inMemory(),
                spawn: function (string $cwd, ?string $file, ?string $theme = null, bool $incognito = false, ?string $owner = null, array $environment = []) use (&$spawned): RpcClient {
                    $spawned[] = [$cwd, $environment];

                    return new RpcClient(cwd: $cwd, binary: self::FAKE, timeout: 5.0);
                },
                idleTtl: 0.2,
                login: $login,
            );

            Async::run(function () use ($server, $port, $workspace, $bob, &$spawned): void {
                $server->start();
                $http = new HttpClient();
                $url = "http://127.0.0.1:{$port}";
                $post = fn (string $path, string $body, array $headers = []): \Pig\Ai\Http\Response => $http->send(new Request('POST', $url . $path, ['Content-Type' => 'application/json', ...$headers], $body));
                $as = function (string $name, string $password) use ($post): array {
                    $in = $post('/api/login', (string) json_encode(['name' => $name, 'password' => $password]));
                    $this->assertSame(200, $in->status, $name);

                    return ['Cookie' => (string) strtok((string) $in->header('set-cookie'), ';')];
                };
                $bobs = $as('bob', 'battery staple');

                // A conversation asked for in the server's directory starts in bob's, its tools in
                // his container, which is made for it.
                $ws = $this->wsOpen($port, $bobs);
                $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd]);
                $seen = $this->wsCollect($ws, static fn (array $m): bool => in_array($m['type'] ?? '', ['error', 'session_bound'], true));
                fclose($ws);
                $this->assertSame('session_bound', end($seen)['type'] ?? null, json_encode($seen));
                $this->assertSame($workspace, $spawned[0][0] ?? null);
                $this->assertSame('pig-' . $bob->id, $spawned[0][1]['PIG_SANDBOX_CONTAINER'] ?? null);
                $this->assertNotEmpty(array_filter(file($this->cwd . '/docker.log') ?: [], static fn (string $l): bool => str_starts_with($l, 'run -d --name pig-' . $bob->id)));

                // The folder picker starts in his directory and does not leave it.
                $dirs = json_decode($http->send(new Request('GET', "{$url}/api/dirs?path=" . rawurlencode('/'), $bobs))->body->all(), true);
                $this->assertSame(realpath($workspace), $dirs['path'] ?? null);

                // An uploaded file lands in his directory, written through the container.
                $up = json_decode($http->send(new Request('POST', "{$url}/api/upload?name=note.txt", [...$bobs, 'Content-Type' => 'application/octet-stream'], 'hello'))->body->all(), true);
                $this->assertStringStartsWith($workspace . '/.pig-uploads/', (string) ($up['path'] ?? ''));
                $this->assertSame('hello', file_get_contents((string) $up['path']));

                $download = $http->send(new Request('GET', "{$url}/api/file?path=" . rawurlencode($up['path']), $bobs));
                self::assertSame('chunked', $download->header('transfer-encoding'));
                self::assertSame('hello', $download->body->all());
                self::assertNull($download->header('accept-ranges'));

                // A command from the page's terminal runs in the container.
                $ran = json_decode($post('/api/terminal/exec', (string) json_encode(['command' => 'echo hi', 'cwd' => $workspace]), $bobs)->body->all(), true);
                $this->assertSame("hi\n", $ran['stdout'] ?? null);
                $this->assertNotEmpty(array_filter(file($this->cwd . '/docker.log') ?: [], static fn (string $l): bool => str_contains($l, "exec -w {$workspace} pig-{$bob->id} bash -c echo hi")));

                // Ada's are this machine's, as before.
                $adas = $as('ada', 'correct horse');
                $ws = $this->wsOpen($port, $adas);
                $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd]);
                $this->wsCollect($ws, static fn (array $m): bool => in_array($m['type'] ?? '', ['error', 'session_bound'], true));
                fclose($ws);
                $this->assertSame([$this->cwd, []], end($spawned));

                // Ada gives bob a folder of this machine: his to list and start in, mounted in a
                // container made again for it; nothing of pig's own, and nothing to a host account.
                mkdir($this->cwd . '/shared/app', 0o777, true);
                $shared = (string) realpath($this->cwd . '/shared');
                $given = json_decode($post('/api/accounts/folders', (string) json_encode(['name' => 'bob', 'folders' => [['path' => $shared . '/', 'readonly' => true]]]), $adas)->body->all(), true);
                $this->assertSame([['path' => $shared, 'readonly' => true]], $given['accounts'][1]['folders'] ?? null, json_encode($given));
                $this->assertSame(400, $post('/api/accounts/folders', (string) json_encode(['name' => 'bob', 'folders' => [['path' => $this->home]]]), $adas)->status);
                $this->assertSame(400, $post('/api/accounts/folders', (string) json_encode(['name' => 'ada', 'folders' => [['path' => $shared]]]), $adas)->status);
                $this->assertSame(403, $post('/api/accounts/folders', (string) json_encode(['name' => 'bob', 'folders' => [['path' => '/srv']]]), $bobs)->status, 'an admin\'s to give');

                $bobs = $as('bob', 'battery staple');
                $folders = json_decode($http->send(new Request('GET', "{$url}/api/folders", $bobs))->body->all(), true);
                $this->assertContains($shared, array_column($folders['workspaces'] ?? [], 'path'));
                $dirs = json_decode($http->send(new Request('GET', "{$url}/api/dirs?path=" . rawurlencode($shared), $bobs))->body->all(), true);
                $this->assertSame([$shared, null, ['app']], [$dirs['path'] ?? null, array_key_exists('parent', $dirs) ? $dirs['parent'] : 'no', $dirs['dirs'] ?? null], 'no way up out of it');

                $ws = $this->wsOpen($port, $bobs);
                $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $shared . '/app']);
                $this->wsCollect($ws, static fn (array $m): bool => in_array($m['type'] ?? '', ['error', 'session_bound'], true));
                fclose($ws);
                $this->assertSame($shared . '/app', end($spawned)[0]);
                $runs = array_values(array_filter(file($this->cwd . '/docker.log') ?: [], static fn (string $l): bool => str_starts_with($l, 'run -d --name pig-' . $bob->id)));
                $this->assertCount(2, $runs, 'made again with the folder');
                $this->assertStringContainsString("-v {$shared}:{$shared}:ro", $runs[1]);

                $server->stop();
            });
        } finally {
            \Pig\CodingAgent\Session\SessionManager::useSessionStore(null);
        }
    }

    public function testTheServersExtensionPanelsAreTheAdmins(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('needs pdo_sqlite');
        }

        $port = 28204;
        $store = \Pig\CodingAgent\Session\SqlSessionStore::open('sqlite:' . $this->cwd . '/pig.db');
        $login = WebLogin::at($this->cwd . '/login-home', database: $store->database());
        $login->accounts()->add('ada', 'correct horse', true);
        $login->accounts()->add('bob', 'battery staple', false, 'host');
        $api = new ExtensionApi($this->cwd, 'probe.php');
        $api->registerWebPanel('probe.panel', 'Probe', static fn (array $context): array => [], static fn (string $action): ?string => 'done');

        try {
            $server = new HttpServer($this->cwd, $port, auth: Auth::inMemory(), login: $login);

            Async::run(function () use ($server, $port): void {
                $server->start();
                $http = new HttpClient();
                $url = "http://127.0.0.1:{$port}";
                $as = function (string $name, string $password) use ($http, $url): array {
                    $in = $http->send(new Request('POST', "{$url}/api/login", ['Content-Type' => 'application/json'], (string) json_encode(['name' => $name, 'password' => $password])));

                    return ['Cookie' => (string) strtok((string) $in->header('set-cookie'), ';')];
                };
                $adas = $as('ada', 'correct horse');
                $bobs = $as('bob', 'battery staple');

                foreach (['/api/panels', '/api/panels/probe.panel'] as $path) {
                    $this->assertSame(200, $http->send(new Request('GET', $url . $path, $adas))->status, "ada {$path}");
                    $this->assertSame(403, $http->send(new Request('GET', $url . $path, $bobs))->status, "bob {$path}");
                }

                $ws = $this->wsOpen($port, $bobs);
                $this->wsSend($ws, ['type' => 'panel_action', 'requestId' => 'r1', 'panel' => 'probe.panel', 'action' => 'go', 'args' => []]);
                $result = $this->wsCollect($ws, static fn (array $m): bool => ($m['type'] ?? '') === 'panel_result');
                fclose($ws);
                $this->assertSame([false, 'Only an admin may do that.'], [end($result)['ok'] ?? null, end($result)['error'] ?? null]);

                $server->stop();
            });
        } finally {
            ExtensionApi::forgetWebPanels();
        }
    }

    public function testAnSshAccountWorksAsAUserReachedOverSsh(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true) || PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('needs pdo_sqlite, and bash for the stand-in for ssh');
        }

        $ssh = SshOperationsTest::fakeSsh($this->cwd);
        file_put_contents($this->home . '/settings.json', json_encode(['sandbox' => ['ssh' => $ssh]]));
        $remote = $this->cwd . '/there/bob';

        $port = 28203;
        $store = \Pig\CodingAgent\Session\SqlSessionStore::open('sqlite:' . $this->cwd . '/pig.db');
        $login = WebLogin::at($this->cwd . '/login-home', database: $store->database());
        $login->accounts()->add('ada', 'correct horse', true);
        $bob = $login->accounts()->add('bob', 'battery staple', false, 'ssh');
        $spawned = [];

        \Pig\CodingAgent\Session\SessionManager::useSessionStore($store);

        try {
            $server = new HttpServer(
                $this->cwd,
                $port,
                auth: Auth::inMemory(),
                spawn: function (string $cwd, ?string $file, ?string $theme = null, bool $incognito = false, ?string $owner = null, array $environment = []) use (&$spawned): RpcClient {
                    $spawned[] = [$cwd, $environment];

                    return new RpcClient(cwd: $environment['PIG_SANDBOX_HERE'] ?? $cwd, binary: self::FAKE, timeout: 5.0);
                },
                idleTtl: 0.2,
                login: $login,
            );

            Async::run(function () use ($server, $port, $remote, $bob, &$spawned): void {
                $server->start();
                $http = new HttpClient();
                $url = "http://127.0.0.1:{$port}";
                $post = fn (string $path, array $body, array $headers = []): \Pig\Ai\Http\Response => $http->send(new Request('POST', $url . $path, ['Content-Type' => 'application/json', ...$headers], (string) json_encode($body)));
                $as = function (string $name, string $password) use ($post): array {
                    $in = $post('/api/login', ['name' => $name, 'password' => $password]);
                    $this->assertSame(200, $in->status, $name);

                    return ['Cookie' => (string) strtok((string) $in->header('set-cookie'), ';')];
                };
                $json = static fn (\Pig\Ai\Http\Response $r): array => json_decode($r->body->all(), true) ?? [];
                $adas = $as('ada', 'correct horse');

                // Ada says where bob connects: checked as it is saved, reached when asked.
                $this->assertSame(400, $post('/api/accounts/ssh', ['name' => 'bob', 'ssh' => ['host' => 'box', 'user' => 'bob', 'key' => '/no/key', 'workspace' => $remote]], $adas)->status);
                $this->assertSame(400, $post('/api/accounts/ssh', ['name' => 'bob', 'ssh' => ['host' => 'box', 'user' => 'bob', 'workspace' => 'bob']], $adas)->status);
                $saved = $json($post('/api/accounts/ssh', ['name' => 'bob', 'ssh' => ['host' => 'unreachable', 'port' => 22, 'user' => 'bob', 'workspace' => $remote]], $adas));
                $this->assertSame('unreachable', $saved['accounts'][1]['ssh']['host'] ?? null);
                $down = $json($post('/api/accounts/check', ['name' => 'bob'], $adas));
                $this->assertSame([true, false], [$down['ok'] ?? null, $down['reachable'] ?? null]);
                $this->assertStringContainsString('Connection refused', (string) ($down['error'] ?? ''));
                $post('/api/accounts/ssh', ['name' => 'bob', 'ssh' => ['host' => 'box', 'port' => 22, 'user' => 'bob', 'workspace' => $remote]], $adas);
                $this->assertTrue($json($post('/api/accounts/check', ['name' => 'bob'], $adas))['reachable'] ?? null);
                $this->assertDirectoryExists($remote, 'its workspace made there');

                // Bob starts in his workspace there, browses there, and his conversation's child is
                // started in a directory of pig's own, told how to reach it.
                $bobs = $as('bob', 'battery staple');
                $this->assertSame(403, $post('/api/accounts/ssh', ['name' => 'bob', 'ssh' => null], $bobs)->status);
                $this->assertSame($remote, $json($http->send(new Request('GET', "{$url}/api/folders", $bobs)))['currentCwd'] ?? null);
                mkdir($remote . '/app');
                $dirs = $json($http->send(new Request('GET', "{$url}/api/dirs?path=" . rawurlencode($remote), $bobs)));
                $this->assertSame(['app'], $dirs['dirs'] ?? null, json_encode($dirs));

                $ws = $this->wsOpen($port, $bobs);
                $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $remote . '/app']);
                $seen = $this->wsCollect($ws, static fn (array $m): bool => in_array($m['type'] ?? '', ['error', 'session_bound'], true));
                fclose($ws);
                $this->assertSame('session_bound', end($seen)['type'] ?? null, json_encode($seen));
                [$cwd, $environment] = end($spawned);
                $this->assertSame($remote . '/app', $cwd);
                $this->assertSame('box', json_decode($environment['PIG_SANDBOX_SSH'] ?? '', true)['host'] ?? null);
                $this->assertSame($this->home . '/ssh/here/bob-' . substr($bob->id, 0, 8), $environment['PIG_SANDBOX_HERE'] ?? null);

                // His terminal's commands, and a task's folder, are his there too.
                $ran = $json($post('/api/terminal/exec', ['command' => 'pwd', 'cwd' => $remote . '/app'], $bobs));
                $this->assertSame($remote . "/app\n", $ran['stdout'] ?? null, json_encode($ran));
                [$status] = [$post('/api/scheduled/save', ['name' => 'Brief', 'prompt' => 'hi', 'cwd' => $remote . '/nowhere', 'schedule' => 'manual', 'timezone' => 'UTC'], $bobs)->status];
                $this->assertSame(400, $status);
                $this->assertNotEmpty(file($this->cwd . '/ssh.log'));

                $server->stop();
            });
        } finally {
            \Pig\CodingAgent\Session\SessionManager::useSessionStore(null);
        }
    }

    public function testRenameAndDeleteSessionEndpoints(): void
    {
        $port = 28101;
        $server = $this->server($port);
        $session = \Pig\CodingAgent\Session\SessionManager::create($this->cwd);
        $session->append(new \Pig\Ai\UserMessage([new \Pig\Ai\TextContent('hello')]));
        $session->append(new \Pig\Ai\AssistantMessage(
            [new \Pig\Ai\TextContent('world')],
            \Pig\Ai\Api::AnthropicMessages,
            'anthropic',
            'claude-test',
            new \Pig\Ai\Usage(),
            \Pig\Ai\StopReason::Stop,
        ));

        $this->assertFileExists($session->path);

        Async::run(function () use ($server, $port, $session) {
            $server->start();
            $http = new HttpClient();

            // 1. Rename session
            $renameRes = $http->send(new Request(
                'POST',
                "http://127.0.0.1:{$port}/api/sessions/rename",
                ['Content-Type' => 'application/json'],
                json_encode(['path' => $session->path, 'name' => 'Renamed Test Session']),
            ));
            $this->assertSame(200, $renameRes->status);
            $renameBody = json_decode($renameRes->body->all(), true);
            $this->assertTrue($renameBody['success']);
            $this->assertSame('Renamed Test Session', $renameBody['name']);

            // Verify rename persisted on disk
            $opened = \Pig\CodingAgent\Session\SessionManager::open($session->path);
            $this->assertSame('Renamed Test Session', $opened->getSessionName());

            // 2. Reject unsafe deletion path outside session roots
            $badRes = $http->send(new Request(
                'POST',
                "http://127.0.0.1:{$port}/api/sessions/delete",
                ['Content-Type' => 'application/json'],
                json_encode(['path' => '/etc/passwd']),
            ));
            $this->assertSame(400, $badRes->status);

            // 3. Delete session successfully
            $delRes = $http->send(new Request(
                'POST',
                "http://127.0.0.1:{$port}/api/sessions/delete",
                ['Content-Type' => 'application/json'],
                json_encode(['path' => $session->path]),
            ));
            $this->assertSame(200, $delRes->status);
            $delBody = json_decode($delRes->body->all(), true);
            $this->assertTrue($delBody['success']);
            $this->assertFileDoesNotExist($session->path);

            $server->stop();
        });
    }

    // ---- scheduled tasks ---------------------------------------------------------------------

    /** @return array{int, array<string, mixed>} */
    private function post(HttpClient $http, int $port, string $path, array $body): array
    {
        $response = $http->send(new Request('POST', "http://127.0.0.1:{$port}{$path}", ['Content-Type' => 'application/json'], json_encode($body)));

        return [$response->status, json_decode($response->body->all(), true)];
    }

    /** @return array<string, mixed> */
    private function get(HttpClient $http, int $port, string $path): array
    {
        return json_decode($http->follow(new Request('GET', "http://127.0.0.1:{$port}{$path}"))->body->all(), true);
    }

    public function testAScheduledTaskIsSavedRunAndToldToEveryPage(): void
    {
        $port = 28140;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $server->schedules()->start();
            $http = new HttpClient(2.0);
            $ws = $this->wsConnect($port);

            [$status, $refused] = $this->post($http, $port, '/api/scheduled/save', ['name' => 'Brief', 'prompt' => 'hi', 'cwd' => $this->cwd, 'schedule' => 'cron', 'cron' => '0 9 * *', 'timezone' => 'UTC']);
            $this->assertSame(400, $status);
            $this->assertStringContainsString('five fields', $refused['error'], 'the reason, for the form to show');

            [$status, $saved] = $this->post($http, $port, '/api/scheduled/save', ['name' => 'Brief', 'prompt' => 'hi', 'cwd' => $this->cwd, 'schedule' => 'manual', 'timezone' => 'UTC']);
            $this->assertSame(200, $status);
            $id = $saved['task']['id'];
            $this->assertNotEmpty($this->wsCollect($ws, static fn (array $m) => $m['type'] === 'scheduled_update'), 'every page hears about it');

            $list = $this->get($http, $port, '/api/scheduled');
            $this->assertTrue($list['owner']);
            $this->assertSame('Brief', $list['tasks'][0]['name']);
            $this->assertNull($list['tasks'][0]['nextRunAt'], 'a manual task runs when it is asked to');

            [$status] = $this->post($http, $port, '/api/scheduled/run', ['id' => $id]);
            $this->assertSame(200, $status);

            $deadline = microtime(true) + 3.0;
            do {
                Async::delay(0.02);
                $runs = $this->get($http, $port, '/api/scheduled/runs?id=' . $id)['runs'];
            } while (($runs[0]['status'] ?? null) !== 'done' && microtime(true) < $deadline);
            $this->assertSame('done', $runs[0]['status'] ?? null);

            $this->assertSame(405, $http->follow(new Request('GET', "http://127.0.0.1:{$port}/api/scheduled/run"))->status);

            fclose($ws);
            $server->stop();
        });
    }

    public function testAQuestionAScheduledRunAskedIsAskedAgainOfWhoeverOpensIt(): void
    {
        $port = 28141;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $server->schedules()->start();
            $http = new HttpClient(2.0);

            [, $saved] = $this->post($http, $port, '/api/scheduled/save', ['name' => 'Ask', 'prompt' => 'ask: may I?', 'cwd' => $this->cwd, 'schedule' => 'manual', 'timezone' => 'UTC']);
            $id = $saved['task']['id'];
            $this->post($http, $port, '/api/scheduled/run', ['id' => $id]);

            $deadline = microtime(true) + 3.0;
            do {
                Async::delay(0.02);
                $run = $this->get($http, $port, '/api/scheduled/runs?id=' . $id)['runs'][0] ?? [];
            } while (($run['status'] ?? null) !== 'needs_input' && microtime(true) < $deadline);
            $this->assertSame('needs_input', $run['status'] ?? null);

            // Nobody was looking when it asked. Opening the conversation asks again.
            $ws = $this->wsConnect($port);
            $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => basename($run['sessionFile'])]);
            $seen = $this->wsCollect($ws, static fn (array $m) => ($m['event']['type'] ?? null) === 'extension_ui_request');
            $this->assertSame('q1', end($seen)['event']['id'] ?? null);
            $this->assertCount(1, $server->pool()->all(), 'the run’s own child, not a second one');

            $this->wsSend($ws, ['type' => 'rpc_command', 'command' => ['type' => 'extension_ui_response', 'id' => 'q1', 'confirmed' => true]]);
            $this->wsCollect($ws, static fn (array $m) => ($m['event']['type'] ?? null) === 'message_update');
            $this->assertSame([], $server->pool()->all()[0]->pendingUi, 'answered, so a tab opened now is not asked it again');
            $this->wsCollect($ws, static fn (array $m) => ($m['event']['type'] ?? null) === 'agent_settled');

            $this->assertSame('done', $this->get($http, $port, '/api/scheduled/runs?id=' . $id)['runs'][0]['status']);
            $this->assertSame([], $server->pool()->all()[0]->pendingUi);

            fclose($ws);
            $server->stop();
        });
    }

    public function testARunOfAnAutoTaskIsNotStoppedByAConfirmation(): void
    {
        // The Claude app's "auto" permission: the run works on without waiting for approval.
        $port = 28198;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $server->schedules()->start();
            $http = new HttpClient(2.0);

            [, $saved] = $this->post($http, $port, '/api/scheduled/save', ['name' => 'Auto', 'prompt' => 'ask: may I?', 'cwd' => $this->cwd, 'triggers' => [], 'timezone' => 'UTC', 'permissionMode' => 'auto']);
            $id = $saved['task']['id'];
            $this->assertSame('auto', $saved['task']['permissionMode']);
            $this->post($http, $port, '/api/scheduled/run', ['id' => $id]);

            $deadline = microtime(true) + 3.0;
            $statuses = [];
            do {
                Async::delay(0.02);
                $run = $this->get($http, $port, '/api/scheduled/runs?id=' . $id)['runs'][0] ?? [];
                $statuses[] = $run['status'] ?? null;
            } while (($run['status'] ?? null) !== 'done' && microtime(true) < $deadline);

            $this->assertSame('done', $run['status'] ?? null);
            $this->assertNotContains('needs_input', $statuses);

            $server->stop();
        });
    }

    public function testTheScheduleToolAsksTheServerThatRunsTheScheduleWithTheLocalToken(): void
    {
        // The `schedule` tool (`builtin:schedule`) from a conversation that is not the server: it
        // finds the server in the lock, gets in with the local token — which opens the scheduled
        // tasks and nothing else — and creates nothing the person has not said yes to.
        $port = 28142;
        $login = WebLogin::at($this->home);
        $login->setPassword('long enough');
        $server = $this->server($port, login: $login);
        $folder = $this->cwd . '/watched';
        mkdir($folder);
        $folder = realpath($folder);

        try {
            ScheduleClient::find($this->home);
            $this->fail('found a server before there was one');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('pig web start -d', $e->getMessage());
        }

        Async::run(function () use ($server, $port, $login, $folder): void {
            $server->start();
            $server->schedules()->start();
            $url = "http://127.0.0.1:{$port}";
            $this->assertSame($url, ScheduleManager::owner($this->home)['url'] ?? null);

            $http = new HttpClient(2.0);
            $bearer = static fn (string $token): array => ['Authorization' => "Bearer {$token}"];
            $token = $login->localToken();
            $this->assertSame(401, $http->send(new Request('GET', "{$url}/api/scheduled"))->status);
            $this->assertSame(401, $http->send(new Request('GET', "{$url}/api/scheduled", $bearer(str_repeat('0', 64))))->status);
            $this->assertSame(200, $http->send(new Request('GET', "{$url}/api/scheduled", $bearer($token)))->status);
            $this->assertSame(401, $http->send(new Request('GET', "{$url}/api/models", $bearer($token)))->status, 'the scheduled tasks and nothing else');
            $this->assertStringContainsString('401', $this->wsStatus($port, $bearer($token)), 'no conversation, no terminal');

            $asked = [];
            $answer = true;
            $ui = $this->createStub(ExtensionUi::class);
            $ui->method('confirm')->willReturnCallback(static function (string $title, string $message) use (&$asked, &$answer): bool {
                $asked[] = [$title, $message];

                return $answer;
            });
            $ctx = new ExtensionContext(cwd: $folder, ui: $ui, hasUi: true);
            $tool = new ScheduleTool(timezone: static fn (): string => 'Asia/Singapore');
            $text = static fn (\Pig\Agent\AgentToolResult $r): string => $r->content[0]->text;

            $created = $text($tool->execute(['name' => 'Upstream', 'prompt' => 'git fetch and report', 'cron' => '0 9 * * *'], $ctx));
            $this->assertStringContainsString('Created scheduled task', $created);
            $this->assertSame('Create a scheduled task?', $asked[0][0]);
            $this->assertStringContainsString("cron `0 9 * * *` (Asia/Singapore) — next ", $asked[0][1]);
            $this->assertStringContainsString("Folder: {$folder}", $asked[0][1], 'the conversation\'s folder when none is given');
            $this->assertStringContainsString("Prompt:\ngit fetch and report", $asked[0][1]);

            $tasks = $server->schedules()->list();
            $this->assertCount(1, $tasks);
            $this->assertSame(['Upstream', 'cron', '0 9 * * *', $folder, true], [$tasks[0]['name'], $tasks[0]['schedule'], $tasks[0]['cron'], $tasks[0]['cwd'], $tasks[0]['enabled']]);

            // One run at a time given in the task's timezone.
            $text($tool->execute(['name' => 'Once', 'prompt' => 'x', 'at' => '2099-01-02 08:30'], $ctx));
            $once = array_values(array_filter($server->schedules()->list(), static fn (array $t): bool => $t['name'] === 'Once'))[0];
            $this->assertSame('once', $once['schedule']);
            $this->assertSame((new \DateTimeImmutable('2099-01-02 08:30', new \DateTimeZone('Asia/Singapore')))->getTimestamp() * 1000, $once['runAt']);

            $answer = false;
            $this->assertStringContainsString('declined', $text($tool->execute(['name' => 'No', 'prompt' => 'x'], $ctx)));
            $this->assertCount(2, $server->schedules()->list(), 'a no is nothing saved');

            $answer = true;
            foreach ([
                [['name' => 'Both', 'prompt' => 'x', 'cron' => '0 9 * * *', 'at' => '2099-01-01 09:00'], 'cron or at'],
                [['name' => 'Bad', 'prompt' => 'x', 'cron' => '0 9 * *'], 'five fields'],
            ] as [$params, $why]) {
                try {
                    $tool->execute($params, $ctx);
                    $this->fail('accepted: ' . json_encode($params));
                } catch (\Pig\Agent\AgentError $e) {
                    $this->assertStringContainsString($why, $e->getMessage());
                }
            }

            try {
                $tool->execute(['name' => 'Nobody', 'prompt' => 'x'], new ExtensionContext(cwd: $folder));
                $this->fail('created with nobody to confirm');
            } catch (\Pig\Agent\AgentError $e) {
                $this->assertStringContainsString('nobody is here to confirm', $e->getMessage());
            }
            $this->assertCount(2, $server->schedules()->list());

            $server->stop();
        });
    }

    public function testFaultIsolationBoundaryPreventsServerCrashOnErrors(): void
    {
        $port = 28102;
        $server = $this->server($port);

        Async::run(function () use ($server, $port) {
            $server->start();
            $http = new HttpClient();

            // 1. Send an invalid/malformed request body to an endpoint that expects valid JSON
            $res = $http->send(new Request(
                'POST',
                "http://127.0.0.1:{$port}/api/sessions/delete",
                ['Content-Type' => 'application/json'],
                '{"malformed_json: missing_value',
            ));
            // Should return 400 Bad Request or 500 without crashing the server
            $this->assertTrue(in_array($res->status, [400, 500], true));

            // 2. Verify server is still alive and responds normally to subsequent requests
            $res2 = $http->send(new Request('GET', "http://127.0.0.1:{$port}/api/models"));
            $this->assertSame(200, $res2->status);
            $this->assertTrue($server->isRunning());

            $server->stop();
        });
    }

    public function testThemeEndpointsServeCssAndThemeList(): void
    {
        $port = 28103;
        $server = $this->server($port);

        Async::run(function () use ($server, $port): void {
            $server->start();
            $http = new HttpClient();

            $css = $http->send(new Request('GET', "http://127.0.0.1:{$port}/theme.css"));
            $this->assertSame(200, $css->status);
            $this->assertSame('text/css; charset=utf-8', $css->headers['content-type'] ?? null);
            $this->assertStringContainsString(':root[data-theme="dark"]', $css->body->all());

            $themes = $http->send(new Request('GET', "http://127.0.0.1:{$port}/api/themes"));
            $this->assertSame(200, $themes->status);
            $this->assertSame('application/json', $themes->headers['content-type'] ?? null);
            $list = json_decode($themes->body->all(), true);
            $this->assertSame('dark', $list['default'] ?? null);
            $this->assertNotEmpty($list['themes'] ?? []);

            $server->stop();
        });
    }

    /**
     * The page's assets: gzipped for a browser that takes it, and answered with a 304 for one that
     * has the same version already — the page used to download all 894KB of them on every load.
     */
    public function testAssetsAreGzippedAndAnUnchangedOneIsNotSentAgain(): void
    {
        $port = 28104;
        $server = $this->server($port);

        Async::run(function () use ($server, $port): void {
            $server->start();
            $http = new HttpClient();
            $url = "http://127.0.0.1:{$port}/assets/js/app.js";
            $source = (string) file_get_contents(__DIR__ . '/../src/Web/assets/js/app.js');

            $html = $http->send(new Request('GET', "http://127.0.0.1:{$port}/"));
            $this->assertSame(200, $html->status);
            $this->assertSame('no-cache', $html->headers['cache-control'] ?? null, 'HTML too, so an updated index.html is never read from a heuristic cache');

            $plain = $http->send(new Request('GET', $url));
            $this->assertSame(200, $plain->status);
            $this->assertArrayNotHasKey('content-encoding', $plain->headers, 'not gzip to a client that did not ask for it');
            $this->assertSame($source, $plain->body->all());
            $etag = $plain->headers['etag'] ?? '';
            $this->assertMatchesRegularExpression('/^W\/"[0-9a-f]+-[0-9a-f]+"$/', $etag);
            $this->assertSame('no-cache', $plain->headers['cache-control'] ?? null, 'still asked about every time, so an update is seen at once');

            $gzip = $http->send(new Request('GET', $url, ['Accept-Encoding' => 'gzip, deflate, br']));
            $this->assertInstanceOf(InflatedBody::class, $gzip->body);
            $this->assertArrayNotHasKey('content-encoding', $gzip->headers, 'undone by HttpClient along with the body');
            $this->assertSame('Accept-Encoding', $gzip->headers['vary'] ?? null);
            $this->assertSame($source, $gzip->body->all());

            $again = $http->send(new Request('GET', $url, ['If-None-Match' => $etag, 'Accept-Encoding' => 'gzip']));
            $this->assertSame(304, $again->status);
            $this->assertSame('', $again->body->all());
            $this->assertSame($etag, $again->headers['etag'] ?? null);

            // Another version is sent whole.
            $stale = $http->send(new Request('GET', $url, ['If-None-Match' => 'W/"0-0"']));
            $this->assertSame(200, $stale->status);

            $server->stop();
        });
    }

    /**
     * Every JS module the page loads must parse. A stray brace from a botched edit shipped once
     * and left the whole UI stuck on "Loading session…" — nothing in the PHP suite could see it,
     * because the server happily serves a file whether or not a browser can execute it.
     */
    public function testEveryServedJsAssetParses(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to parse the assets');
        }

        $root = realpath(__DIR__ . '/../src/Web/assets/js');
        $this->assertNotFalse($root);

        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'js') {
                $files[] = $file->getPathname();
            }
        }
        $this->assertNotEmpty($files);

        foreach ($files as $path) {
            $out = [];
            $code = 0;
            exec(escapeshellarg($node) . ' --check ' . escapeshellarg($path) . ' 2>&1', $out, $code);
            $this->assertSame(0, $code, basename($path) . " does not parse:\n" . implode("\n", $out));
        }
    }

    /**
     * `node --check` parses; it does not resolve names. `Number(limit)` for `Number(args.limit)`
     * parsed fine and threw `limit is not defined` the moment a session with a ranged `read`
     * was replayed — every tab opening that conversation showed "Cannot reach pig". So the
     * components are *run*, against a minimal DOM, over the argument shapes a real session
     * replays: `read` with and without a range, every tool the card knows, a bash card.
     */
    public function testToolExecutionComponentRendersEveryToolItKnowsWithoutThrowing(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the components');
        }

        $root = realpath(__DIR__ . '/../src/Web/assets/js');
        $script = <<<'JS'
        // Just enough DOM for the components to construct and render their HTML.
        const els = [];
        const mk = () => ({
          className: "", id: "", dataset: {}, style: {}, innerHTML: "", textContent: "", title: "", open: false,
          classList: { add() {}, remove() {}, toggle() { return false; }, contains() { return false; } },
          children: [], appendChild(c) { this.children.push(c); return c; },
          querySelector() { return mk(); }, querySelectorAll() { return []; },
          addEventListener() {}, remove() {}, insertBefore(c) { this.children.unshift(c); return c; },
          closest() { return null; },
        });
        globalThis.document = { createElement: () => { const e = mk(); els.push(e); return e; }, body: mk(), getElementById: () => mk() };
        globalThis.window = globalThis; globalThis.localStorage = { getItem: () => null, setItem() {} };
        Object.defineProperty(globalThis, "navigator", { value: { clipboard: { writeText: async () => {} } }, configurable: true });
        globalThis.requestAnimationFrame = (f) => f();

        const { ToolExecutionComponent } = await import(process.argv[2] + "/components/ToolExecutionComponent.js");
        const { ThinkingBlock } = await import(process.argv[2] + "/components/ThinkingBlock.js");

        const cases = [
          ["read", { path: "a.php" }],
          ["read", { path: "a.php", offset: 10 }],
          ["read", { path: "a.php", limit: 30 }],
          ["read", { path: "a.php", offset: 10, limit: 30 }],
          ["bash", { command: "ls -la", timeout: 5 }],
          ["edit", { path: "a.php", oldText: "a", newText: "b" }],
          ["edit", { path: "a.php", edits: [{ oldText: "a", newText: "b" }, { oldText: "c", newText: "d" }] }],
          ["write", { path: "a.php", content: "x\ny" }],
          ["grep", { pattern: "foo", path: "src" }],
          ["find", { pattern: "*.php", path: "." }],
          ["ls", { path: "." }],
          ["web_search", { query: "pig" }],
          ["fetch_web_page", { url: "https://x" }],
          ["web_search", { queries: ["pig", "pi"] }],
          ["fetch_content", { urls: ["https://x", "https://y"] }],
          ["browse_web_page", { url: "https://x" }],
          ["computer", { action: "click", coordinate: [1, 2], text: "hi" }],
          ["generate_image", { prompt: "a pig" }],
          ["some_unknown_tool", { a: 1 }],
          ["read", {}],
        ];
        for (const [toolName, args] of cases) {
          const c = new ToolExecutionComponent({ toolCallId: "t", toolName, arguments: args });
          c.updateProgress("partial");
          c.updateProgress("partial", 0.5);
          c.finish({ result: { content: [{ type: "text", text: "done" }], details: { exitCode: 0 } }, isError: false });
          c.finish({ result: "plain", isError: true });
        }
        const tb = new ThinkingBlock("x"); tb.appendDelta("y"); tb.finish();
        console.log("rendered", cases.length, "tool cards");
        JS;

        $file = tempnam(sys_get_temp_dir(), 'pig-tc-') . '.mjs';
        file_put_contents($file, $script);
        try {
            $out = [];
            $code = 0;
            exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($root) . ' 2>&1', $out, $code);
            $this->assertSame(0, $code, "components threw while rendering:\n" . implode("\n", $out));
            $this->assertStringContainsString('rendered 20 tool cards', implode("\n", $out));
        } finally {
            unlink($file);
        }
    }

    /** The tool cards say what the TUI says, which is what upstream says: titles and warning lines. */
    public function testToolExecutionComponentTitlesAndWarningsFollowUpstream(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the components');
        }

        $root = realpath(__DIR__ . '/../src/Web/assets/js');
        $script = <<<'JS'
        import assert from "node:assert/strict";
        const mk = () => {
          const parts = {};
          return {
            className: "", id: "", dataset: {}, style: {}, innerHTML: "", textContent: "", hidden: false,
            classList: { add() {}, remove() {}, toggle() { return false; }, contains() { return false; } },
            appendChild(c) { return c; }, addEventListener() {}, closest() { return null; },
            querySelector(sel) { return (parts[sel] ??= mk()); },
          };
        };
        globalThis.document = { createElement: () => mk(), body: mk(), getElementById: () => mk() };
        globalThis.window = globalThis; globalThis.localStorage = { getItem: () => "en", setItem() {} };
        Object.defineProperty(globalThis, "navigator", { value: { language: "en" }, configurable: true });
        const { ToolExecutionComponent } = await import(process.argv[2] + "/components/ToolExecutionComponent.js");
        const fixture = JSON.parse(Buffer.from(process.argv[3], "base64").toString("utf8"));
        for (const [toolName, args, presentation, expected] of fixture.titles) {
          assert.equal(new ToolExecutionComponent({ toolCallId: "t", toolName, arguments: args, presentation }).getDisplayTitle(), expected);
        }
        // A running tool's `details.progress`: a bar under the header with the update's first line,
        // gone when an update has none and when the tool ends.
        const running = new ToolExecutionComponent({ toolCallId: "t", toolName: "web_search", arguments: {} });
        const bar = running.element.querySelector(".tool-progress");
        running.updateProgress("Searching 1/2\nmore", 0.5);
        assert.equal(bar.hidden, false);
        assert.match(bar.innerHTML, /width: 50%.*>Searching 1\/2</);
        running.updateProgress("no fraction");
        assert.equal(bar.hidden, true);
        running.updateProgress("again", 1);
        running.finish({ result: { content: [{ type: "text", text: "x" }] }, isError: false });
        assert.equal(bar.hidden, true);

        for (const [toolName, details, presentation, expected] of fixture.notes) {
          const c = new ToolExecutionComponent({ toolCallId: "t", toolName, arguments: {} });
          c.finish({ result: { content: [{ type: "text", text: "x" }], details }, isError: false, presentation });
          assert.equal(c.element.querySelector(".tool-details-footer").textContent, expected);
        }        // The calls a tool made through the session: rows under the header, live from the nested
        // events and, read back, from the result's `nestedCalls`; a codemode card lists its own.
        const nested = new ToolExecutionComponent({ toolCallId: "p", toolName: "orchestrate", arguments: {} });
        nested.nestedStart({ toolCallId: "p/1", toolName: "read", args: { path: "a.php" } });
        nested.nestedStart({ toolCallId: "p/2", toolName: "bash", args: { command: "id" } });
        let rows = nested.element.querySelector(".tool-nested");
        assert.equal(rows.hidden, false);
        assert.match(rows.innerHTML, /data-status="running".*read.*path=a\.php/s);
        nested.nestedEnd({ toolCallId: "p/1", isError: false, durationMs: 12 });
        nested.nestedEnd({ toolCallId: "p/2", isError: true, result: { content: [{ type: "text", text: "No shells from scripts.\nmore" }] } });
        assert.match(rows.innerHTML, /data-status="ok".*read.*12ms/s);
        assert.match(rows.innerHTML, /data-status="error".*bash.*tool-nested-error">No shells from scripts\.</s, "the first line of the error, under the row");
        nested.finish({ result: { content: [{ type: "text", text: "done" }], details: {} }, isError: false });
        assert.equal(rows.hidden, false, "the rows stay after the result");

        const back = new ToolExecutionComponent({ toolCallId: "q", toolName: "orchestrate", arguments: {} });
        back.finish({ result: { content: [], details: {} }, isError: false, nestedCalls: { calls: [
          { id: "q/1", name: "read", arguments: { path: "b.php" }, status: "ok", durationMs: 3 },
          { id: "q/2", name: "write", argumentsBytes: 9000, status: "unfinished" },
        ], complete: false } });
        rows = back.element.querySelector(".tool-nested");
        assert.match(rows.innerHTML, /read.*path=b\.php.*3ms/s);
        assert.match(rows.innerHTML, /data-status="running".*write.*arguments 8\.8KB, not kept/s, "an unfinished row runs; omitted arguments say their size");
        assert.match(rows.innerHTML, /record incomplete/);

        const codemode = new ToolExecutionComponent({ toolCallId: "c", toolName: "codemode", arguments: { code: "1" } });
        codemode.nestedStart({ toolCallId: "c/1", toolName: "read", args: { path: "a.php" } });
        codemode.finish({ result: { content: [], details: { calls: [{ name: "read", status: "ok", args: "a.php" }] } }, isError: false });
        assert.equal(codemode.element.querySelector(".tool-nested").hidden, true, "codemode lists its own calls");

        console.log("titles ok");
        JS;

        $titles = [
            ['read', ['path' => '/x/skills/deploy/SKILL.md'], '[skill] deploy'],
            ['read', ['path' => 'AGENTS.md'], 'read resource AGENTS.md'],
            ['read', ['path' => 'a.php', 'offset' => 5, 'limit' => 25], 'read a.php:5-29'],
            ['grep', ['pattern' => 'todo', 'limit' => 5], 'grep /todo/ in . limit 5'],
            ['find', ['pattern' => '*.php', 'limit' => 9], 'find *.php in . (limit 9)'],
            ['ls', ['limit' => 3], 'ls . (limit 3)'],
            ['weather', ['city' => 'Singapore', 'days' => 3], 'weather city="Singapore" days=3'],
            ['bash', ['command' => 'make', 'timeout' => 30], '$ make (timeout 30s)'],
            ['web_search', ['queries' => ['a', 'b']], 'web_search "a", "b"'],
            ['fetch_content', ['url' => 'https://x'], 'fetch_content https://x'],
        ];
        $notes = [
            ['bash', ['exitCode' => 2], ''],
            ['bash', ['fullOutputPath' => '/tmp/o.log', 'truncation' => ['truncated' => true, 'truncatedBy' => 'lines', 'outputLines' => 2000, 'totalLines' => 9000]], '[Full output: /tmp/o.log. Truncated: showing 2000 of 9000 lines]'],
            ['grep', ['matchLimitReached' => 5, 'linesTruncated' => true], '[Truncated: 5 matches limit, some lines truncated]'],
            ['ls', ['entryLimitReached' => 200], '[Truncated: 200 entries limit]'],
        ];
        $fixture = base64_encode(json_encode([
            'titles' => array_map(static fn (array $case): array => [$case[0], $case[1], WebToolPresentation::call($case[0], $case[1], '/project'), $case[2]], $titles),
            'notes' => array_map(static fn (array $case): array => [$case[0], $case[1], WebToolPresentation::result($case[0], $case[1]), $case[2]], $notes),
        ], JSON_THROW_ON_ERROR));
        $file = tempnam(sys_get_temp_dir(), 'pig-tt-') . '.mjs';
        file_put_contents($file, $script);
        try {
            $out = [];
            $code = 0;
            exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($fixture) . ' 2>&1', $out, $code);
            $this->assertSame(0, $code, implode("\n", $out));
            $this->assertStringContainsString('titles ok', implode("\n", $out));
        } finally {
            unlink($file);
        }
    }

    /**
     * The copy buttons over plain http — a phone on the LAN, a Tailscale address — where
     * `navigator.clipboard` does not exist and calling it threw, so a click did nothing. And
     * over https, where the clipboard API is still the one used.
     */
    public function testTheCopyButtonsCopyWhereThereIsNoClipboardApi(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the components');
        }

        $root = realpath(__DIR__ . '/../src/Web/assets/js');
        $script = <<<'JS'
        import assert from "node:assert/strict";
        const mk = (tag = "div") => ({
          tagName: tag, className: "", dataset: {}, style: {}, innerHTML: "", innerText: "", textContent: "", value: "",
          classList: { add() {}, remove() {}, toggle() { return false; }, contains() { return false; } },
          children: [], appendChild(c) { this.children.push(c); return c; }, removeChild(c) { this.children = this.children.filter((x) => x !== c); },
          querySelector() { return mk(); }, querySelectorAll() { return []; }, addEventListener() {}, closest() { return null; },
          setAttribute() {}, select() {}, setSelectionRange() {}, focus() {},
        });
        let copied = null;
        globalThis.document = {
          createElement: (t) => mk(t), body: mk("body"), getElementById: () => mk(), activeElement: null,
          execCommand(cmd) { copied = cmd === "copy" ? document.body.children.at(-1)?.value : null; return cmd === "copy"; },
        };
        globalThis.window = globalThis; globalThis.localStorage = { getItem: () => null, setItem() {} };
        globalThis.HTMLElement = class {};
        globalThis.isSecureContext = false;
        Object.defineProperty(globalThis, "navigator", { value: {}, configurable: true });

        await import(process.argv[2] + "/components/ToolExecutionComponent.js");
        const terminal = mk(); terminal.textContent = "==> Downloading tailscale";
        const card = { querySelector: (sel) => (sel === ".tool-terminal" ? terminal : null) };
        const btn = mk("button"); btn.closest = () => card; btn.innerText = "📋";

        window.copyToolOutput(btn);
        await new Promise((r) => setTimeout(r, 10));
        assert.equal(copied, "==> Downloading tailscale", "plain http copies through the selection");
        assert.equal(btn.innerText, "✓");

        globalThis.isSecureContext = true;
        let written = null;
        Object.defineProperty(globalThis, "navigator", { value: { clipboard: { writeText: async (t) => { written = t; } } }, configurable: true });
        copied = null;
        const { copyText } = await import(process.argv[2] + "/utils.js");
        await copyText("over https");
        assert.equal(written, "over https");
        assert.equal(copied, null, "the clipboard API where there is one");

        globalThis.isSecureContext = false;
        document.execCommand = () => false;
        await assert.rejects(copyText("refused"), /refused to copy/);
        console.log("copied");
        JS;

        $file = tempnam(sys_get_temp_dir(), 'pig-copy-') . '.mjs';
        file_put_contents($file, $script);
        try {
            $out = [];
            $code = 0;
            exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($root) . ' 2>&1', $out, $code);
            $this->assertSame(0, $code, implode("\n", $out));
            $this->assertStringContainsString('copied', implode("\n", $out));
        } finally {
            unlink($file);
        }
    }

    /** The theme button says the theme's short name in the page's language, not its id. */
    public function testTheThemeButtonIsNamedInThePagesLanguage(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the components');
        }

        $root = realpath(__DIR__ . '/../src/Web/assets/js');
        $file = tempnam(sys_get_temp_dir(), 'pig-theme-') . '.mjs';
        file_put_contents($file, <<<'JS'
        const els = {};
        const mk = () => ({ textContent: "", title: "", style: {}, dataset: {}, classList: { add() {}, remove() {}, toggle() {}, contains() { return false; } }, setAttribute() {}, addEventListener() {}, querySelector() { return mk(); }, querySelectorAll() { return []; }, appendChild(c) { return c; } });
        globalThis.document = { documentElement: mk(), getElementById: (id) => (els[id] ??= mk()), createElement: mk, body: mk(), querySelectorAll: () => [], addEventListener() {} };
        globalThis.window = globalThis;
        const store = { pig_web_locale: process.argv[3] };
        globalThis.localStorage = { getItem: (k) => store[k] ?? null, setItem: (k, v) => { store[k] = v; } };
        Object.defineProperty(globalThis, "navigator", { value: { language: "en" }, configurable: true });
        const { applyTheme } = await import(process.argv[2] + "/theme.js");
        applyTheme("dark"); console.log(els["theme-btn"].textContent);
        applyTheme("light"); console.log(els["theme-btn"].textContent);
        applyTheme("solarized"); console.log(els["theme-btn"].textContent);
        JS);

        try {
            foreach (['zh-CN' => ['🎨 暗黑', '🎨 浅色'], 'en' => ['🎨 Dark', '🎨 Light']] as $locale => [$dark, $light]) {
                $out = [];
                exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($root) . ' ' . $locale . ' 2>&1', $out, $code);
                $this->assertSame(0, $code, implode("\n", $out));
                // A theme i18n has no name for keeps its own.
                $this->assertSame([$dark, $light, '🎨 solarized'], $out, $locale);
            }
        } finally {
            unlink($file);
        }
    }

    /**
     * When `pig web restart` brings up a server whose `assets/` changed, the reconnected socket's
     * `session_bound.assetVersion` has a new fingerprint and the page reloads once — how a
     * standalone desktop/home-screen PWA with no refresh button gets the new HTML, CSS and JS.
     * Reconnecting to the same assets does not reload.
     */
    public function testThePageReloadsWhenAReconnectedServerHasAnotherAssetVersion(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run network.js');
        }

        $root = realpath(__DIR__ . '/../src/Web/assets/js');
        $file = tempnam(sys_get_temp_dir(), 'pig-hello-') . '.mjs';
        file_put_contents($file, <<<'JS'
        import assert from "node:assert/strict";

        let reloads = 0;
        let sockets = [];
        const listeners = {};
        const addEventListener = (type, fn) => { listeners[type] = fn; };
        globalThis.window = { addEventListener };
        globalThis.document = { visibilityState: "visible", addEventListener };
        globalThis.sessionStorage = { getItem: () => "c1", setItem() {} };
        globalThis.localStorage = { getItem: () => null, setItem() {} };
        Object.defineProperty(globalThis, "navigator", { value: { language: "en" }, configurable: true });
        globalThis.location = {
          protocol: "http:",
          host: "127.0.0.1:8088",
          reload() { reloads++; },
          replace() {},
        };
        globalThis.WebSocket = class {
          static OPEN = 1;
          static CONNECTING = 0;
          constructor(url) {
            this.url = url;
            this.readyState = 1;
            sockets.push(this);
          }
          send() {}
          close() { this.readyState = 3; }
        };

        const { network } = await import(process.argv[2] + "/network.js");
        network.connect();
        const ws1 = sockets.at(-1);
        ws1.onopen();
        ws1.onmessage({ data: JSON.stringify({ type: "session_bound", tabId: "t1", assetVersion: "aaaaaaaa11111111" }) });
        assert.equal(reloads, 0, "first bind records the version without reloading");
        assert.equal(network.assetVersion, "aaaaaaaa11111111");

        // Reconnect with the same asset version (e.g. a network blip or backend-only restart): no reload.
        network.dropSocket();
        network.connect();
        const ws2 = sockets.at(-1);
        ws2.onopen();
        ws2.onmessage({ data: JSON.stringify({ type: "session_bound", tabId: "t1", assetVersion: "aaaaaaaa11111111" }) });
        assert.equal(reloads, 0, "same asset version does not reload");

        // Reconnect after an update changed assets/: reloads immediately.
        network.dropSocket();
        network.connect();
        const ws3 = sockets.at(-1);
        ws3.onopen();
        ws3.onmessage({ data: JSON.stringify({ type: "session_bound", tabId: "t1", assetVersion: "bbbbbbbb22222222" }) });
        assert.equal(reloads, 1, "a new asset version triggers location.reload()");
        let probes = 0, input = 0, lost = 0;
        network.addCloseListener(() => lost++);
        ws3.send = s => {
          if (JSON.parse(s).type === "probe") probes++;
          if (JSON.parse(s).type === "terminal_input") input++;
        };
        document.visibilityState = "hidden";
        listeners.visibilitychange();
        listeners.offline();
        network.send({ type: "terminal_input", data: "never replay" });
        assert.equal(network.canSendInput(), false, 'pause input on offline');
        assert.equal(network.ws, ws3, 'offline while suspended is not a close');
        assert.equal(probes, 0);
        listeners.online();
        document.visibilityState = "visible";
        listeners.visibilitychange();
        listeners.pageshow({ persisted: true });
        listeners.online();
        assert.equal(probes, 1, 'overlapping wake signals share one probe');
        const ack = () => ws3.onmessage({ data: '{"type":"probe_ack"}' });
        ack();
        assert.equal(network.canSendInput(), true);
        assert.equal(input, 0);
        assert.equal(lost, 0);
        assert.equal(network.reconnectTimer, null);

        // Even with no online event a foreground round trip proves the socket is alive.
        listeners.offline();
        assert.equal(probes, 2);
        assert.equal(network.canSendInput(), false);
        ack();
        network.send({ type: "terminal_input", data: "fresh" });
        assert.equal(input, 1);
        assert.equal(network.ws, ws3);
        assert.match(network.diagnostics(), /offline/i);
        assert.doesNotMatch(network.diagnostics(), /never replay|fresh/);

        network.lastTick = Date.now() - 60_000;
        listeners.visibilitychange();
        assert.equal(probes, 3, 'wake before the next clock tick also checks the connection');
        assert.equal(sockets.length, 3, 'a restored page keeps its live socket');
        ws3.onclose({code: 1006, reason: 'private details'});
        assert.equal(network.wakeTimer, null);
        assert.match(network.diagnostics(), /1006/);
        assert.doesNotMatch(network.diagnostics(), /private details/);
        listeners.visibilitychange();
        listeners.online();
        assert.equal(sockets.length, 4, 'a closed socket is replaced immediately, just once');
        assert.equal(lost, 1);
        sockets.at(-1).onopen();
        sockets.at(-1).onclose({code: 4001});
        assert.match(network.diagnostics(), /4001.*heartbeat/i);
        for (let i = 0; i < 20; i++) listeners.visibilitychange();
        assert.ok(network.diagnostics().split("\n").length <= 12);
        console.log("reloaded-once");
        process.exit(0);
        JS);

        try {
            $out = [];
            $code = 0;
            exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($root) . ' 2>&1', $out, $code);
            $this->assertSame(0, $code, implode("\n", $out));
            $this->assertStringContainsString('reloaded-once', implode("\n", $out));
        } finally {
            unlink($file);
        }
    }

    public function testAnOversizedHttpCommandResultStopsInsteadOfFillingMemory(): void
    {
        $port = 28245;
        $server = $this->server($port);
        Async::run(function () use ($server, $port): void {
            $server->start();
            $response = (new HttpClient())->send(new Request(
                'POST',
                "http://127.0.0.1:{$port}/api/terminal/exec",
                body: '{"command":"head -c 4194305 /dev/zero"}',
            ));
            $result = json_decode($response->body->all(), true, flags: JSON_THROW_ON_ERROR);
            $server->stop();
            self::assertTrue($result['stopped']);
            self::assertSame('', $result['stdout']);
            self::assertStringContainsString('4 MiB', $result['stderr']);
        });
    }

    public function testAHistoryWriterWaitingForSqliteDoesNotHoldTheLoopOrAnotherAccountView(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('needs pdo_sqlite');
        }
        $dsn = 'sqlite:' . $this->cwd . '/hold.db';
        $store = \Pig\CodingAgent\Session\SqlSessionStore::open($dsn, prefix: 'custom_');
        $path = $store->locationFor($this->cwd, 'existing');
        $store->append($path, '{"type":"session","id":"existing","version":3,"cwd":"/repo"}' . "\n");
        $db = new \PDO($dsn);
        \Pig\CodingAgent\Session\SessionManager::useSessionStore($store);
        try {
            $server = $this->server(28249);
            Async::run(function () use ($db, $server, $path, $store): void {
                $server->start();
                $db->exec('BEGIN IMMEDIATE');
                $observed = null;
                Loop::get()->delay(0.2, static function () use ($db, &$observed): void {
                    $observed = \Pig\CodingAgent\Session\SessionManager::sessionStore();
                    $db->exec('COMMIT');
                });
                $answer = (new HttpClient())->send(new Request(
                    'POST',
                    'http://127.0.0.1:28249/api/sessions/rename',
                    [],
                    json_encode(['path' => $path, 'name' => 'after lock']),
                ));
                $server->stop();
                self::assertSame(200, $answer->status);
                self::assertSame($store, $observed);
                self::assertSame('after lock', \Pig\CodingAgent\Session\SessionManager::glance($path)->opening);
            });
        } finally {
            \Pig\CodingAgent\Session\SessionManager::useSessionStore(null);
        }
    }

    public function testLargeSessionSearchGivesTimersATurnDuringTheScan(): void
    {
        $dir = $this->home . '/sessions/--repo--';
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/one.jsonl', '{"type":"session","id":"one","cwd":"/repo"}' . "\n"
            . str_repeat('{"type":"message","message":{"role":"toolResult","content":"ignored"}}' . "\n", 60000)
            . '{"type":"message","message":{"role":"user","content":[{"type":"text","text":"look for this needle"}]}}' . "\n");
        $port = 28244;
        $server = $this->server($port);
        Async::run(function () use ($server, $port): void {
            $server->start();
            $ticks = 0;
            $timer = Loop::get()->repeat(0.001, static function () use (&$ticks): void {
                $ticks++;
            });
            $url = "http://127.0.0.1:{$port}/api/sessions/all?q=needle";
            $http = new HttpClient();
            $result = $http->send(new Request('GET', $url))->body->all();
            Loop::get()->cancel($timer);
            $items = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
            self::assertContains('one', array_column($items['sessions'], 'id'));
            self::assertArrayNotHasKey('text', $items['sessions'][0]);
            self::assertGreaterThan(2, $ticks);

            $file = $this->home . '/sessions/--repo--/one.jsonl';
            file_put_contents($file, '{"type":"session_info","name":"newtitle"}' . "\n", FILE_APPEND);
            $after = $http->send(new Request('GET', str_replace('needle', 'newtitle', $url)));
            self::assertSame('newtitle', json_decode($after->body->all(), true)['sessions'][0]['opening']);
            unlink($file);
            $after = $http->send(new Request('GET', $url));
            self::assertSame([], json_decode($after->body->all(), true)['sessions']);
            $server->stop();
        });
    }

    public function testFileRangesUseTheUncompressedBytesAndKeepPreviewHeaders(): void
    {
        $port = 28243;
        $server = $this->server($port);
        $file = "{$this->cwd}/page.html";
        $bytes = str_repeat('0123456789', 1000);
        file_put_contents($file, $bytes);
        Async::run(function () use ($server, $port, $file, $bytes): void {
            $server->start();
            $url = "http://127.0.0.1:{$port}/api/file?path=" . rawurlencode($file);
            $http = new HttpClient();
            $get = static fn (string $range, array $headers = []) => $http->send(new Request('GET', $url, [
                'Range' => $range, 'Accept-Encoding' => 'gzip', ...$headers,
            ]));
            try {
                $head = $http->send(new Request('HEAD', $url));
                self::assertSame('bytes', $head->header('accept-ranges'));
                self::assertSame('10000', $head->header('content-length'));
                self::assertSame('', $head->body->all());
                $etag = $head->header('etag');
                foreach (['2-2000' => [2, 2000], '9987-' => [9987, 9999], '-3' => [9997, 9999], '9999-12000' => [9999, 9999]] as $range => [$from, $to]) {
                    $res = $get("bytes={$range}");
                    self::assertSame(206, $res->status);
                    self::assertSame("bytes {$from}-{$to}/10000", $res->header('content-range'));
                    self::assertSame("sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:", $res->header('content-security-policy'));
                    self::assertSame($etag, $res->header('etag'));
                    self::assertNull($res->header('content-encoding'));
                    self::assertSame(substr($bytes, $from, $to - $from + 1), $res->body->all());
                }
                foreach (['10000-', '-0', '9-5'] as $bad) {
                    $res = $get("bytes={$bad}");
                    self::assertSame(416, $res->status);
                    self::assertSame('bytes */10000', $res->header('content-range'));
                    self::assertSame('', $res->body->all());
                }
                self::assertSame(304, $get('bytes=2-', ['If-None-Match' => $etag])->status);
                // A weak validator cannot prove that a partial download still matches.
                self::assertSame($bytes, $get('bytes=2-', ['If-Range' => $etag])->body->all());
                self::assertSame($bytes, $get('bytes=1-2,5-6')->body->all());
                file_put_contents($file, '');
                self::assertSame(416, $get('bytes=0-')->status);
                self::assertSame('', $http->send(new Request('GET', $url))->body->all());
            } finally {
                $server->stop();
            }
        });
    }

    public function testUploadedFilesAreStagedUnderTheirSafeFilenameAndSupportChunkedAppend(): void
    {
        $port = 28199;
        $server = $this->server($port);
        $http = new HttpClient();

        Async::run(function () use ($server, $http, $port): void {
            $server->start();
            $id = 'a1b2c3d4e5f60718';
            $r1 = json_decode($http->follow(new Request(
                'POST',
                "http://127.0.0.1:{$port}/api/upload?id={$id}&name=" . rawurlencode('../../changelog-1.5.3.md'),
                body: 'part-1-',
            ))->body->all(), true);
            $r2 = json_decode($http->follow(new Request(
                'POST',
                "http://127.0.0.1:{$port}/api/upload?id={$id}&name=" . rawurlencode('../../changelog-1.5.3.md') . '&append=1',
                body: 'part-2',
            ))->body->all(), true);

            $this->assertTrue($r1['ok'] ?? false);
            $this->assertSame($r1['path'], $r2['path']);
            $this->assertSame('changelog-1.5.3.md', basename($r1['path']));
            $this->assertSame('part-1-part-2', file_get_contents($r1['path']));

            unlink($r1['path']);
            rmdir(dirname($r1['path']));
            $server->stop();
        });
    }

    /**
     * `/api/file`'s URL ends in `file`, so a download of a non-image was saved as `file.ext`: every
     * response names the file it serves, whatever its type, and stays `inline`, so an image still
     * shows in the page instead of downloading.
     */
    public function testAFileServedForPreviewCarriesItsOwnName(): void
    {
        $port = 28206;
        $server = $this->server($port);
        $http = new HttpClient();
        $dir = sys_get_temp_dir() . '/pig-file-name-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $file = "{$dir}/trainer-setup-0.1.0 \"中\".exe";
        file_put_contents($file, 'MZ');
        $image = "{$dir}/chart.png";
        file_put_contents($image, 'PNG');

        Async::run(function () use ($server, $http, $port, $file, $image): void {
            $server->start();
            $res = $http->follow(new Request('GET', "http://127.0.0.1:{$port}/api/file?path=" . rawurlencode($file)));

            $this->assertSame(200, $res->status);
            $this->assertSame('MZ', $res->body->all());
            $this->assertSame('application/octet-stream', $res->header('content-type'));
            $this->assertSame(
                "inline; filename=\"trainer-setup-0.1.0 _____.exe\"; filename*=UTF-8''" . rawurlencode(basename($file)),
                $res->header('content-disposition'),
            );

            $res = $http->follow(new Request('GET', "http://127.0.0.1:{$port}/api/file?path=" . rawurlencode($image)));
            $this->assertSame('PNG', $res->body->all());
            $this->assertSame(['image/png', "inline; filename=\"chart.png\"; filename*=UTF-8''chart.png"], [$res->header('content-type'), $res->header('content-disposition')]);
            $server->stop();
        });

        unlink($image);
        unlink($file);
        rmdir($dir);
    }

    /**
     * The types a browser shows in its own tab: a PDF in its viewer, a text file as text. An HTML
     * page or an SVG the agent wrote opens sandboxed, so its scripts cannot call the API as the
     * signed-in user; every file is `nosniff`. A file the agent writes again is not stale: `no-cache`,
     * with an ETag the browser asks with.
     */
    public function testAFileServedForPreviewHasTheTypeItsTabShows(): void
    {
        $port = 28207;
        $server = $this->server($port);
        $http = new HttpClient();
        $dir = sys_get_temp_dir() . '/pig-file-type-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $names = ['report.pdf', 'notes.md', 'page.HTML', 'page.htm', 'chart.svg', 'photo.avif', 'image.bmp', 'clip.MP4', 'clip.mkv', 'clip.avi'];
        foreach ($names as $name) {
            file_put_contents("{$dir}/{$name}", 'x');
        }

        Async::run(function () use ($server, $http, $port, $dir, $names): void {
            $server->start();
            $get = fn (string $name, array $headers = []) => $http->send(new Request('GET', "http://127.0.0.1:{$port}/api/file?path=" . rawurlencode("{$dir}/{$name}"), $headers));
            $seen = [];
            foreach ($names as $name) {
                $res = $get($name);
                self::assertSame('x', $res->body->all());
                $seen[$name] = [$res->header('content-type'), $res->header('content-security-policy'), $res->header('x-content-type-options'), $res->header('cache-control')];
            }
            $html = ['text/html; charset=utf-8', "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:", 'nosniff', 'no-cache'];
            $this->assertSame([
                'report.pdf' => ['application/pdf', null, 'nosniff', 'no-cache'],
                'notes.md' => ['text/plain; charset=utf-8', null, 'nosniff', 'no-cache'],
                'page.HTML' => $html,
                'page.htm' => $html,
                'chart.svg' => ['image/svg+xml', 'sandbox', 'nosniff', 'no-cache'],
                'photo.avif' => ['image/avif', null, 'nosniff', 'no-cache'],
                'image.bmp' => ['image/bmp', null, 'nosniff', 'no-cache'],
                'clip.MP4' => ['video/mp4', null, 'nosniff', 'no-cache'],
                'clip.mkv' => ['video/x-matroska', null, 'nosniff', 'no-cache'],
                'clip.avi' => ['video/x-msvideo', null, 'nosniff', 'no-cache'],
            ], $seen);

            $res = $get('report.pdf');
            self::assertSame('x', $res->body->all());
            $etag = (string) $res->header('etag');
            $this->assertNotSame('', $etag);
            $this->assertSame(304, $get('report.pdf', ['If-None-Match' => $etag])->status);
            $server->stop();
        });

        foreach ($names as $name) {
            unlink("{$dir}/{$name}");
        }
        rmdir($dir);
    }

    /**
     * A file the agent links to in its answer — `file://` or an absolute path — is read through
     * `/api/file`, since a page cannot follow `file://` and an absolute path was this server's own
     * "Not Found". Each gets one card under the answer: a picture for an image, a tile otherwise.
     * Web links, anchors and the page's own `/api/…` are left as they were.
     */
    public function testLocalFileLinksInAnAnswerOpenThroughTheServerAndGetCards(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the components');
        }

        $root = realpath(__DIR__ . '/../src/Web/assets/js');
        $script = <<<'JS'
        import assert from "node:assert/strict";
        globalThis.window = globalThis; globalThis.localStorage = { getItem: () => "en", setItem() {} };
        globalThis.document = { createElement: () => ({}), getElementById: () => null };
        Object.defineProperty(globalThis, "navigator", { value: { language: "en" }, configurable: true });
        const { renderMarkdown } = await import(process.argv[2] + "/markdown.js");
        const { fileKindOf, isDocumentPreview, localFilePath } = await import(process.argv[2] + "/files.js");

        for (const name of ["report.pdf", "report.html", "report.HTM", "notes.txt", "code.php"]) {
          const { kind } = fileKindOf(name);
          assert.equal(isDocumentPreview(kind), true, name);
          assert.match(renderMarkdown(`[link](/tmp/${name})`), /target="_blank"[^>]*data-kind="(?:pdf|html|text|code)"/);
        }
        for (const name of ["chart.svg", "photo.avif", "image.BMP"]) {
          assert.equal(fileKindOf(name).kind, "image");
          assert.match(renderMarkdown(`[link](/tmp/${name})`), /data-kind="image"[^>]*><img/);
        }

        assert.equal(localFilePath("file:///tmp/out/a%20b.pdf"), "/tmp/out/a b.pdf");
        assert.equal(localFilePath("/Users/me/chart.png"), "/Users/me/chart.png");
        assert.equal(localFilePath("/src/a.php#L12"), "/src/a.php");
        for (const url of ["https://x.dev/a.png", "//cdn/a.png", "/api/file?path=/a", "#top", "mailto:a@b.c", "a.png"]) {
          assert.equal(localFilePath(url), null, url);
        }

        const html = renderMarkdown([
          "Here is [the report](file:///tmp/out/report%20Q4.pdf) and [the chart](/tmp/out/chart.png).",
          "Again: [report](file:///tmp/out/report%20Q4.pdf), [notes](/tmp/out/a&b.md#L3), [site](https://pigagent.dev), [api](/api/x).",
        ].join("\n\n"));

        const pdf = encodeURIComponent("/tmp/out/report Q4.pdf");
        assert.match(html, new RegExp(`<a class="file-link" href="/api/file\\?path=${pdf}"[^>]*data-kind="pdf"[^>]*>the report</a>`));
        assert.match(html, /<a class="file-link" href="\/api\/file\?path=%2Ftmp%2Fout%2Fa%26b\.md"[^>]*data-kind="text"/, "the target is unescaped before it is encoded, its line left out");
        assert.match(html, /<a href="https:\/\/pigagent\.dev"/);
        assert.match(html, /<a href="\/api\/x"/);

        const cards = html.slice(html.indexOf('<div class="msg-files-grid file-cards">'));
        assert.notEqual(html.indexOf('<div class="msg-files-grid file-cards">'), -1, "the cards follow the answer");
        assert.equal((cards.match(/class="file-card"/g) || []).length, 3, "one card a file, however often it is linked");
        assert.match(cards, /data-kind="image"[^>]*><img class="msg-image-thumb" src="\/api\/file\?path=%2Ftmp%2Fout%2Fchart\.png"/);
        assert.match(cards, /data-kind="pdf"[\s\S]*pending-file-name">report Q4\.pdf<[\s\S]*pending-file-meta">\/tmp\/out</);

        assert.equal(renderMarkdown("[site](https://pigagent.dev)").includes("file-cards"), false, "no cards without files");

        const apk = renderMarkdown("[Download](/tmp/out/app_1.0+42_arm64.apk)");
        assert.match(apk, /class="file-link" href="\/api\/file\?path=%2Ftmp%2Fout%2Fapp_1\.0%2B42_arm64\.apk"/);
        assert.match(apk, /class="file-card"[^>]*data-kind="archive"/);
        // A Home Screen app and a new browser tab need not share a login. Both the link and
        // its card must use the browser's download, including Markdown's non-image fallback.
        for (const [markup, name] of [
          [apk, "app_1.0+42_arm64.apk"],
          [renderMarkdown("![build](file:///tmp/a%22b%26c.zip)"), "a&quot;b&amp;c.zip"],
          [renderMarkdown("[other](/tmp/out.bin)"), "out.bin"],
        ]) {
          const anchors = markup.match(/<a [^>]*>/g);
          assert.equal(anchors.length, 2);
          for (const a of anchors) {
            assert.ok(a.includes(` download="${name}"`), a);
            assert.doesNotMatch(a, / target=/);
          }
        }
        const previews = renderMarkdown("[photo](/tmp/a.png) [text](/tmp/a.txt) [source](/tmp/a.php) [doc](/tmp/a.pdf) [video](/tmp/a.mp4) [audio](/tmp/a.mp3) [site](https://example.org/a.apk)");
        assert.doesNotMatch(previews, / download=/);
        for (const a of previews.match(/<a [^>]*>/g)) {
          assert.match(a, /target="_blank" rel="noopener noreferrer"/, "previews and external links keep their tab behavior");
        }

        // `![alt](target)`: a local image is a picture in the text, opening in the lightbox, and
        // gets no card; a local file that is not an image is its link and card; a web image is a
        // link, not loaded unasked; anything else is its alt text. Never a `!` and a link.
        const pictures = renderMarkdown("![my_chart](/tmp/out/a_b.png) ![](file:///tmp/out/r.pdf) ![remote](https://e.com/a.png) ![inline](data:image/png;base64,AA)");
        assert.match(pictures, /<a class="file-link" href="\/api\/file\?path=%2Ftmp%2Fout%2Fa_b\.png"[^>]*data-kind="image"[^>]*><img class="msg-image-inline" src="\/api\/file\?path=%2Ftmp%2Fout%2Fa_b\.png" alt="my_chart"/, "alt and target are not emphasis");
        assert.match(pictures, /data-kind="pdf"[^>]*>r\.pdf<\/a>/, "a picture with no alt is named by the file");
        assert.match(pictures, /<a href="https:\/\/e\.com\/a\.png"[^>]*>remote<\/a>/);
        assert.doesNotMatch(pictures, /<img[^>]*e\.com|data:image|!</);
        assert.match(pictures, / inline<\/p>/);
        const pictureCards = pictures.slice(pictures.indexOf("file-cards"));
        assert.equal((pictureCards.match(/class="file-card"/g) || []).length, 1, "the PDF's card; the picture shown in the text has none");
        assert.doesNotMatch(pictureCards, /a_b\.png/);

        // An ordered list interrupted by a bullet list goes on from its own number, not from 1.
        const numbered = renderMarkdown("1. **One**\n- a\n2. **Two**\n- b\n3. **Three**");
        assert.match(numbered, /<ol><li><strong>One<\/strong><\/li><\/ol>/);
        assert.match(numbered, /<ol start="2"><li><strong>Two/);
        assert.match(numbered, /<ol start="3"><li><strong>Three/);
        console.log("file links ok");
        JS;

        $file = tempnam(sys_get_temp_dir(), 'pig-fl-') . '.mjs';
        file_put_contents($file, $script);
        try {
            $out = [];
            $code = 0;
            exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($root) . ' 2>&1', $out, $code);
            $this->assertSame(0, $code, implode("\n", $out));
            $this->assertStringContainsString('file links ok', implode("\n", $out));
        } finally {
            unlink($file);
        }
    }

    // ---- Web Push -------------------------------------------------------------------------------

    /**
     * A browser subscribes over `/api/push/*`; an extension's `systemNotify()` is then pushed to it
     * only while no page of the account's is being looked at (`attention`), signed and encrypted.
     */
    public function testASystemNotifyIsPushedOnlyWhileNoPageIsLookedAt(): void
    {
        $port = 28220;
        $sent = [];
        $transport = new class ($sent) implements \Pig\Ai\Http\HttpTransport {
            /** @param list<\Pig\Ai\Http\Request> $sent */
            public function __construct(private array &$sent)
            {
            }

            #[\Override]
            public function send(Request $request, ?\Pig\Async\AbortSignal $signal = null): \Pig\Ai\Http\Response
            {
                $this->sent[] = $request;

                return new \Pig\Ai\Http\Response(201, 'Created', [], new class () extends \Pig\Ai\Http\ResponseBody {
                    #[\Override]
                    public function getIterator(): \Generator
                    {
                        yield from [];
                    }

                    #[\Override]
                    public function close(): void
                    {
                    }
                });
            }
        };
        $push = new WebPush(new PushStore($this->home . '/web-push.json'), $transport);
        $server = $this->server($port, push: $push);
        $browser = P256::generate();

        Async::run(function () use ($server, $port, $browser, &$sent) {
            $server->start();
            $http = new HttpClient(2.0);

            $key = $this->get($http, $port, '/api/push/key');
            $this->assertSame(65, strlen(Base64Url::decode($key['publicKey'])));

            [$status] = $this->post($http, $port, '/api/push/subscribe', ['subscription' => [
                'endpoint' => 'https://evil.example/collect',
                'keys' => ['p256dh' => Base64Url::encode($browser['public']), 'auth' => Base64Url::encode(random_bytes(16))],
            ]]);
            $this->assertSame(400, $status, 'only a push service is POSTed to');

            [$status] = $this->post($http, $port, '/api/push/subscribe', ['subscription' => [
                'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc',
                'keys' => ['p256dh' => Base64Url::encode($browser['public']), 'auth' => Base64Url::encode(random_bytes(16))],
            ], 'labels' => ['done' => '已完成']]);
            $this->assertSame(200, $status);

            $ws = $this->wsConnect($port);
            $this->wsSend($ws, ['type' => 'start_session', 'cwd' => $this->cwd, 'sessionFile' => 'n.jsonl']);
            $this->wsCollect($ws, static fn (array $m) => $m['type'] === 'session_bound');

            // Looked at: the page says it itself, and `event.pushed` is false.
            $this->wsSend($ws, ['type' => 'rpc_command', 'command' => ['type' => 'prompt', 'message' => 'notify: one', 'id' => 'p1']]);
            $one = $this->wsCollect($ws, static fn (array $m) => ($m['event']['method'] ?? null) === 'systemNotify');
            $this->wsCollect($ws, static fn () => false, timeout: 0.2);
            $this->assertSame([], $sent, 'nothing is pushed while the page is looked at');
            $this->assertFalse($one[count($one) - 1]['event']['pushed']);

            // Left — another app, a locked phone: pushed, to the push service, as this server.
            $this->wsSend($ws, ['type' => 'attention', 'looking' => false]);
            $this->wsSend($ws, ['type' => 'rpc_command', 'command' => ['type' => 'prompt', 'message' => 'notify: two', 'id' => 'p2']]);
            $two = $this->wsCollect($ws, static fn (array $m) => ($m['event']['method'] ?? null) === 'systemNotify');
            $this->wsCollect($ws, static fn () => false, timeout: 0.3);

            $this->assertTrue($two[count($two) - 1]['event']['pushed']);
            $this->assertCount(1, $sent);
            $this->assertSame('https://fcm.googleapis.com/fcm/send/abc', $sent[0]->url);
            $this->assertStringStartsWith('vapid t=', $sent[0]->headers['Authorization']);
            $this->assertStringEndsWith(', k=' . $key['publicKey'], $sent[0]->headers['Authorization']);
            $this->assertSame('aes128gcm', $sent[0]->headers['Content-Encoding']);
            $this->assertStringNotContainsString('two', (string) $sent[0]->body, 'the push service sees ciphertext');

            // A second device still counts as looking (e.g. a locked tablet before SILENT_LIMIT):
            // push is skipped, and the background page is told `pushed: false` so it falls back
            // to its own Service Worker notification instead of playing only the chime.
            $other = $this->wsConnect($port);
            $this->wsSend($other, ['type' => 'attention', 'looking' => true]);
            $this->wsSend($ws, ['type' => 'rpc_command', 'command' => ['type' => 'prompt', 'message' => 'notify: three', 'id' => 'p3']]);
            $three = $this->wsCollect($ws, static fn (array $m) => ($m['event']['method'] ?? null) === 'systemNotify');
            $this->wsCollect($ws, static fn () => false, timeout: 0.2);

            $this->assertCount(1, $sent, 'no second push while another socket is looking');
            $this->assertFalse($three[count($three) - 1]['event']['pushed']);

            fclose($other);
            fclose($ws);
            $server->stop();
        });
    }
}


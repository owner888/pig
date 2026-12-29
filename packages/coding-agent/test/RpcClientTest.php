<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Rpc\RpcClient;
use Pig\CodingAgent\Rpc\RpcError;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\SqlSessionStore;
use Pig\CodingAgent\Version;
use Pig\CodingAgent\Web\HttpServer;
use Pig\Test\AssertsThrows;

/**
 * Driving a real `bin/pig --mode rpc` over a pipe.
 *
 * **This is the only test in the suite that starts the binary.** `RpcModeTest` builds an `RpcMode` in
 * process and hands it two streams, which exercises the dispatch and nothing else: not the process
 * starting, not a line crossing a pipe, not the framing when a read boundary falls mid-line, and not
 * the field names — the first draft of `RpcClient` sent `path` where the wire wants `sessionPath`,
 * and only something like this could have noticed.
 *
 * The model is a stand-in served on `127.0.0.1`, declared through a `models.json` in a temporary
 * home, so a turn can run end to end without a provider or a key that works.
 */
final class RpcClientTest extends TestCase
{
    use AssertsThrows;

    private string $root;

    private string $home;

    private string $cwd;

    private ?RpcClient $client = null;

    /** @var resource|null */
    private mixed $provider = null;

    private int $port = 0;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        $this->root = sys_get_temp_dir() . '/pig-rpc-' . bin2hex(random_bytes(4));
        $this->home = $this->root . '/home';
        $this->cwd = $this->root . '/project';
        mkdir($this->home . '/.pig', 0o755, true);
        mkdir($this->cwd, 0o755, true);
        $this->client = null;
        $this->provider = null;
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->client?->stop(2.0);

        if (is_resource($this->provider)) {
            // A process, not a stream: the stand-in serves one turn and exits, but a test that never
            // prompted leaves it waiting on `accept()`.
            proc_terminate($this->provider);
            proc_close($this->provider);
        }

        self::remove($this->root);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }

            rmdir($path);

            return;
        }

        if (file_exists($path)) {
            unlink($path);
        }
    }

    /**
     * A stand-in Anthropic endpoint that answers one turn with $text, in its own process.
     *
     * A separate process rather than a loop watcher, because the agent under test is a separate
     * process too: it has to be able to connect while this one is parked waiting for a response.
     */
    private function serveOneTurn(string $text): void
    {
        $listening = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($listening === false) {
            self::markTestSkipped("Cannot open a loopback server: {$errstr}");
        }

        $name = (string) stream_socket_get_name($listening, false);
        $this->port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($listening);

        $script = $this->root . '/provider.php';
        file_put_contents($script, <<<PHP
        <?php
        \$server = stream_socket_server('tcp://127.0.0.1:{$this->port}', \$errno, \$errstr);

        if (\$server === false) {
            exit(1);
        }

        \$connection = stream_socket_accept(\$server, 20);

        if (\$connection === false) {
            exit(1);
        }

        \$request = '';

        while ((\$line = fgets(\$connection)) !== false) {
            \$request .= \$line;

            if (trim(\$line) === '') {
                break;
            }
        }

        if (preg_match('/content-length: (\\d+)/i', \$request, \$match) === 1) {
            fread(\$connection, (int) \$match[1]);
        }

        \$body = "event: message_start\\ndata: " . json_encode(['type' => 'message_start', 'message' => [
            'id' => 'm1',
            'model' => 'stand-in',
            'usage' => ['input_tokens' => 3, 'output_tokens' => 0],
        ]]) . "\\n\\n"
            . "event: content_block_start\\ndata: " . json_encode([
                'type' => 'content_block_start',
                'index' => 0,
                'content_block' => ['type' => 'text', 'text' => ''],
            ]) . "\\n\\n"
            . "event: content_block_delta\\ndata: " . json_encode([
                'type' => 'content_block_delta',
                'index' => 0,
                'delta' => ['type' => 'text_delta', 'text' => {$this->quoted($text)}],
            ]) . "\\n\\n"
            . "event: content_block_stop\\ndata: " . json_encode(['type' => 'content_block_stop', 'index' => 0]) . "\\n\\n"
            . "event: message_delta\\ndata: " . json_encode([
                'type' => 'message_delta',
                'delta' => ['stop_reason' => 'end_turn'],
                'usage' => ['output_tokens' => 4],
            ]) . "\\n\\n"
            // Closed the way Anthropic closes a stream: without it the turn is now
            // "Anthropic stream ended before message_stop", as upstream's reader says.
            . "event: message_stop\\ndata: " . json_encode(['type' => 'message_stop']) . "\\n\\n";

        fwrite(\$connection, "HTTP/1.1 200 OK\\r\\nContent-Type: text/event-stream\\r\\nContent-Length: "
            . strlen(\$body) . "\\r\\n\\r\\n" . \$body);
        fclose(\$connection);
        PHP);

        $this->provider = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        file_put_contents($this->home . '/.pig/models.json', (string) json_encode([
            'providers' => [
                'stand-in' => [
                    'baseUrl' => 'http://127.0.0.1:' . $this->port,
                    'apiKey' => '\$KEY_FOR_THE_STAND_IN',
                    'api' => 'anthropic-messages',
                    'models' => [[
                        'id' => 'stand-in',
                        'name' => 'Stand-in',
                        'reasoning' => false,
                        'input' => ['text'],
                        'contextWindow' => 100_000,
                        'maxTokens' => 1_000,
                    ]],
                ],
                // **Two models with known ids, for the cases about switching and cycling.**
                // Those named live Anthropic ids until the registry became generated and the
                // first regeneration retired them; `Pig\Test\ProbeModels` is how the rest of
                // the suite answers that, and it cannot be used here because this test spawns
                // `bin/pig` and a registration in this process does not cross a process
                // boundary. Declaring them is the honest equivalent — and it is the same door a
                // person uses for a model pig has no entry for.
                'anthropic' => [
                    'baseUrl' => 'http://127.0.0.1:' . $this->port,
                    // The variable the two cases below turn on: with it set the switch is
                    // allowed, and without it `hasKeyFor()` says no and the refusal is the one
                    // being tested — a `$NAME` reference whose variable is unset is no key.
                    'apiKey' => '\$ANTHROPIC_API_KEY',
                    'api' => 'anthropic-messages',
                    'models' => [
                        [
                            'id' => 'zzp-alpha',
                            'name' => 'Probe Alpha',
                            'reasoning' => true,
                            'input' => ['text'],
                            'contextWindow' => 200_000,
                            'maxTokens' => 64_000,
                        ],
                        [
                            'id' => 'zzp-plain',
                            'name' => 'Probe Plain',
                            'reasoning' => false,
                            'input' => ['text'],
                            'contextWindow' => 200_000,
                            'maxTokens' => 8_192,
                        ],
                    ],
                ],
            ],
        ]));
    }

    private function quoted(string $text): string
    {
        return (string) json_encode($text);
    }

    public function testAHookCanRefuseANewSessionToo(): void
    {
        // The same three checks as `switch_session`, on its sibling — which is the whole value of
        // having found them once.
        mkdir($this->home . '/.pig/extensions', 0o755, true);
        file_put_contents($this->home . '/.pig/extensions/no-leaving.php', <<<'PHP'
        <?php

        use Pig\CodingAgent\Extensions\ExtensionApi;
        use Pig\CodingAgent\Extensions\Results\SessionBeforeSwitchResult;

        return function (ExtensionApi $pig): void {
            $pig->on('session_before_switch', static fn (object $event): SessionBeforeSwitchResult
                => new SessionBeforeSwitchResult(cancel: $event->reason === 'new'));
        };
        PHP);

        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in'], withExtensions: true);

        [$answer, $messages] = Async::run(static function () use ($client): array {
            $client->start();
            $client->promptAndWait('say something');
            $answer = $client->newSession();
            $messages = $client->getMessages();
            $client->stop();

            return [$answer, $messages];
        });

        $this->assertTrue($answer['cancelled'] ?? null, 'the hook said no');
        $this->assertNotSame([], $messages, 'and the conversation is still here');
    }

    public function testANewSessionEmptiesTheQueueOfTheOneBeingThrownAway(): void
    {
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in']);

        $state = Async::run(static function () use ($client): array {
            $client->start();
            $client->followUp('meant for the conversation being discarded');
            $client->newSession();
            $state = $client->getState();
            $client->stop();

            return $state;
        });

        $this->assertSame(0, $state['pendingMessageCount'] ?? null);
        $this->assertSame(0, $state['messageCount'] ?? null);
    }

    /** A saved conversation whose header names `$cwd`, written where the child will look for sessions. */
    private function conversationIn(string $cwd): string
    {
        $previous = getenv('PIG_CODING_AGENT_DIR');
        putenv('PIG_CODING_AGENT_DIR=' . $this->home . '/.pig');

        try {
            $file = \Pig\CodingAgent\Session\SessionManager::create($cwd);
            $file->append(new \Pig\Ai\UserMessage('asked in ' . basename($cwd)));
            $file->append(new \Pig\Ai\AssistantMessage(
                [new \Pig\Ai\TextContent('answered')],
                \Pig\Ai\Api::AnthropicMessages,
                'anthropic',
                'claude-sonnet-4-6',
                new \Pig\Ai\Usage(),
                \Pig\Ai\StopReason::Stop,
            ));

            return $file->path;
        } finally {
            putenv($previous === false ? 'PIG_CODING_AGENT_DIR' : 'PIG_CODING_AGENT_DIR=' . $previous);
        }
    }

    public function testASessionFromAnotherProjectCarriesOnInItsOwnDirectory(): void
    {
        // Upstream's `main()` and `switchSession()`: `--session <path>` and `switch_session` open a
        // conversation in the directory its header names, with everything loaded for that one.
        $other = $this->root . '/other';
        mkdir($other);
        $there = $this->conversationIn($other);
        $here = $this->conversationIn($this->cwd);
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in', '--session', $there]);

        [$first, $second, $third] = Async::run(static function () use ($client, $here, $there): array {
            $client->start();
            $first = $client->getState();
            $client->switchSession($here);
            $second = $client->getState();
            $client->switchSession($there);
            $third = $client->getState();
            $client->stop();

            return [$first, $second, $third];
        });

        $this->assertSame($other, $first['cwd'] ?? null);
        $this->assertSame($this->cwd, $second['cwd'] ?? null);
        $this->assertSame($here, $second['sessionFile'] ?? null);
        $this->assertSame($other, $third['cwd'] ?? null);
        $this->assertSame(2, $third['messageCount'] ?? null);
    }

    public function testStartingOnASessionWhoseDirectoryHasGoneFailsWithUpstreamsSentence(): void
    {
        // Upstream's `main()`: not interactive, so `MissingSessionCwdError`'s message and exit 1.
        $gone = $this->root . '/gone';
        mkdir($gone);
        $there = $this->conversationIn($gone);
        rmdir($gone);
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in', '--session', $there]);

        $error = $this->assertThrows(RpcError::class, static fn () => Async::run(static function () use ($client): void {
            $client->start();

            try {
                $client->getState();
            } finally {
                $client->stop();
            }
        }));

        $this->assertStringContainsString("Stored session working directory does not exist: {$gone}", $error->getMessage());
    }

    public function testASessionWhoseDirectoryHasGoneIsAnErrorWithoutATerminal(): void
    {
        $gone = $this->root . '/gone';
        mkdir($gone);
        $there = $this->conversationIn($gone);
        rmdir($gone);
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in']);

        $error = $this->assertThrows(RpcError::class, static fn () => Async::run(static function () use ($client, $there): void {
            $client->start();

            try {
                $client->switchSession($there);
            } finally {
                $client->stop();
            }
        }));

        $this->assertStringContainsString("Stored session working directory does not exist: {$gone}", $error->getMessage());
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment on top of the four below — a provider key, for the
     *                                           cases about which models this machine can talk to
     */
    private function client(array $arguments = [], bool $withExtensions = false, array $environment = [], ?string $cwd = null): RpcClient
    {
        $binary = RpcClient::defaultBinary();

        if (!is_file($binary)) {
            self::markTestSkipped("No bin/pig at {$binary}");
        }

        if (!is_file(dirname($binary) . '/../vendor/autoload.php')) {
            // Without an autoloader the binary cannot start, which is a `composer install` away and
            // not a failure of anything here.
            self::markTestSkipped('bin/pig needs vendor/autoload.php to run');
        }

        return $this->client = new RpcClient(
            cwd: $cwd ?? $this->cwd,
            // Extensions off by default: every case but two is about the protocol, and an extension
            // folder on the machine running the tests is not this file's business.
            arguments: [...($withExtensions ? [] : ['--no-extensions']), ...$arguments],
            environment: [
                'PIG_CODING_AGENT_DIR' => $this->home . '/.pig',
                'PI_HOME' => $this->root . '/pi',
                'HOME' => $this->home,
                'KEY_FOR_THE_STAND_IN' => 'not-checked-by-the-stand-in',
                // Blanked rather than left alone: the model list and `set_model` now go by which
                // providers have a key, and the machine running the tests may well have an
                // Anthropic one in its environment — `RpcClient` hands the child this on top of
                // its own. The two cases that want that key set it back through `$environment`.
                'ANTHROPIC_API_KEY' => '',
                'ANTHROPIC_OAUTH_TOKEN' => '',
                // The container this was written in has a proxy in its environment, and a tunnel to
                // reach 127.0.0.1 cannot work. `Proxy::bypasses()` says the same, but saying it
                // twice costs nothing and a proxy that refuses is a confusing way to fail.
                'https_proxy' => '',
                'HTTPS_PROXY' => '',
                ...$environment,
            ],
            timeout: 20.0,
        );
    }

    // ---- starting and stopping -----------------------------------------------------------------

    private static function hasSetsid(): bool
    {
        return trim((string) shell_exec('command -v setsid')) !== '';
    }

    /**
     * An SSH account's child, as the web server starts it: in a directory of pig's own, told the
     * folder it works in there (`--cwd`), and how to reach it (`PIG_SANDBOX_SSH`). The folder is
     * looked for there, `AGENTS.md` read there, and `!command` run there — through a stand-in
     * `ssh` that runs it here (`SshOperationsTest::fakeSsh()`).
     */
    public function testAnSshAccountsChildWorksInAFolderThere(): void
    {
        $ssh = SshOperationsTest::fakeSsh($this->root);
        $there = $this->root . '/there/app';
        mkdir($there, 0o755, true);
        file_put_contents($this->root . '/there/AGENTS.md', 'the remote rules');
        mkdir($here = $this->root . '/here');
        $target = new \Pig\CodingAgent\Sandbox\SshTarget('box', 22, 'bob', '', $this->home . '/.pig', $ssh);
        // Of the server's extensions, only what the admin let such accounts have loads.
        if (!is_dir($this->home . '/.pig/extensions')) {
            mkdir($this->home . '/.pig/extensions', 0o755, true);
        }
        foreach (['kept-out', 'let-in'] as $name) {
            file_put_contents($this->home . "/.pig/extensions/{$name}.php", "<?php return function (Pig\\CodingAgent\\Extensions\\ExtensionApi \$pig): void { \$pig->registerCommand('{$name}', ['handler' => static fn () => null]); };");
        }
        file_put_contents($this->home . '/.pig/settings.json', (string) json_encode(['sandbox' => ['extensions' => ['let-in']]]));
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in', '--no-approve', '--cwd', $there], withExtensions: true, environment: $target->environment(), cwd: $here);

        [$state, $bash, $commands] = Async::run(static function () use ($client): array {
            $client->start();
            $state = $client->getState();
            // Running a command there needs util-linux's `setsid` on that side, which is this
            // machine in the test, and macOS has none; the rest of the test does not need it.
            $bash = self::hasSetsid() ? $client->bash('pwd; echo "[$PIG_SANDBOX_SSH]"') : null;
            $commands = array_column($client->getCommands(), 'name');
            $client->stop();

            return [$state, $bash, $commands];
        });

        $this->assertContains('let-in', $commands);
        $this->assertNotContains('kept-out', $commands);

        $this->assertSame($there, $state['cwd'] ?? null, json_encode($state));
        if ($bash !== null) {
            $this->assertSame("{$there}\n[]", trim((string) ($bash['output'] ?? '')), 'run there, without the connection in its environment');
        }

        $asked = (string) file_get_contents($this->root . '/ssh.log');
        $this->assertStringContainsString('AGENTS.override.md', $asked, 'the context files were looked for there');
        $this->assertStringContainsString("'test' '-e' '{$there}'", $asked, 'and the folder');

        $gone = $this->client(['--model', 'stand-in', '--no-approve', '--cwd', $this->root . '/nowhere'], environment: $target->environment(), cwd: $here);
        $error = $this->assertThrows(RpcError::class, static fn () => Async::run(static function () use ($gone): void {
            $gone->start();

            try {
                $gone->getState();
            } finally {
                $gone->stop();
            }
        }));
        $this->assertStringContainsString("No such directory: {$this->root}/nowhere", $error->getMessage());
    }

    public function testWebCustomSessionMustExplicitlySelectTheSqliteHistoryReader(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requires SQLite.');
        }
        $home = $this->home . '/.pig';
        file_put_contents($home . '/settings.json', '{"storage":"sqlite:history.db"}');
        $store = SqlSessionStore::open('sqlite:' . $home . '/history.db');
        $resources = function (array $tools) use ($store): array {
            $options = SessionManager::withSessionStore($store, static fn () => HttpServer::customSession(['tools' => $tools]));
            $client = $this->client(HttpServer::customToolArguments($options['PIG_WEB_EXCLUDE_TOOLS']), environment: [
                'PIG_OFFLINE' => '1', 'PIG_DISABLE_MEMORY' => '', 'PIG_SESSION_OWNER' => 'viewer',
            ]);
            return Async::run(static function () use ($client): array {
                $client->start();
                $reply = new \Pig\Async\Deferred();
                $timer = Loop::get()->delay(20.0, static function () use ($reply): void {
                    if (!$reply->isComplete()) {
                        $reply->error(new \RuntimeException('Timed out waiting for get_loaded_resources'));
                    }
                });
                try {
                    $client->onEvent(static function (array $event) use ($reply): void {
                        if (($event['id'] ?? null) === 'resources' && $event['type'] === 'response' && !$reply->isComplete()) {
                            $reply->complete($event);
                        }
                    });
                    $client->relay(['type' => 'get_loaded_resources', 'id' => 'resources']);
                    $response = $reply->future->await();
                    self::assertTrue($response['success'], $response['error'] ?? '');
                    return $response['data'];
                } finally {
                    Loop::get()->cancel($timer);
                    $client->stop();
                }
            });
        };
        $read = $resources(['read']);
        self::assertSame(['read'], $read['tools']);
        self::assertContains('session_search', $read['builtinTools']);
        self::assertSame(['read', 'session_search'], $resources(['read', 'session_search'])['tools']);
    }

    /**
     * `pig web`'s custom session: the extensions its page left unticked, by name in
     * `PIG_WEB_DISABLED_EXTENSIONS` (`HttpServer::customSession()`), are not loaded — a built-in among
     * them too — and the rest are.
     */
    public function testTheExtensionsAWebPageLeftUntickedAreNotLoaded(): void
    {
        mkdir($this->home . '/.pig/extensions', 0o755, true);
        foreach (['keep-me', 'leave-me'] as $name) {
            file_put_contents($this->home . "/.pig/extensions/{$name}.php", "<?php return function (Pig\\CodingAgent\\Extensions\\ExtensionApi \$pig): void { \$pig->registerCommand('{$name}', ['handler' => static fn () => null]); };");
        }

        file_put_contents($this->home . '/.pig/extensions/reload-check.php', <<<'PHP'
        <?php
        return static function ($pig): void {
            $pig->registerCommand('reload-check', ['handler' => static function ($args, $ctx): void {
                $cwd = $ctx->cwd;
                $ctx->reload();
                file_put_contents($cwd . '/web-reload-marker', 'done');
            }]);
        };
        PHP);
        $commands = function (array $environment): array {
            $marker = $this->cwd . '/web-reload-marker';
            if (is_file($marker)) {
                unlink($marker);
            }
            $client = $this->client(['--no-approve'], withExtensions: true, environment: $environment);

            $names = Async::run(static function () use ($client): array {
                $client->start();
                $names = array_column($client->getCommands(), 'name');
                $client->prompt('/reload-check');
                self::assertSame($names, array_column($client->getCommands(), 'name'));
                $client->stop();

                return $names;
            });
            $this->assertSame('done', file_get_contents($marker));
            return $names;
        };

        $every = $commands([]);
        $this->assertContains('keep-me', $every);
        $this->assertContains('leave-me', $every);
        $this->assertContains('mcp', $every, 'the built-in MCP extension loads unless told not to');

        $chosen = $commands(['PIG_WEB_DISABLED_EXTENSIONS' => 'leave-me,pig-mcp']);
        $this->assertContains('keep-me', $chosen);
        $this->assertNotContains('leave-me', $chosen);
        $this->assertNotContains('mcp', $chosen);
    }

    public function testProjectConfiguredExtensionProvenanceIsOnlyLoadedAfterTrust(): void
    {
        if (!is_dir($this->cwd . '/.pig')) {
            mkdir($this->cwd . '/.pig', 0755, true);
        }
        $path = $this->cwd . '/configured-fixture.php';
        file_put_contents($path, '<?php return static function ($pig): void { $pig->registerCommand("configured-fixture", ["handler" => static fn () => null]); };');
        file_put_contents($this->cwd . '/.pig/settings.json', json_encode(['extensions' => [$path]]));
        $commands = function (string $trust): array {
            $client = $this->client([$trust], withExtensions: true);
            return Async::run(static function () use ($client): array {
                $client->start();
                try {
                    return array_column($client->getCommands(), null, 'name');
                } finally {
                    $client->stop();
                }
            });
        };
        $this->assertArrayNotHasKey('configured-fixture', $commands('--no-approve'));
        $allowed = $commands('--approve');
        $this->assertSame(['path' => $path, 'source' => 'local', 'scope' => 'project', 'origin' => 'top-level', 'baseDir' => realpath($this->cwd)], $allowed['configured-fixture']['sourceInfo']);
    }

    public function testPackageThemeIsSelectableAtStartupAndResourceCommandsKeepPackageSource(): void
    {
        $root = $this->root . '/fixture-package';
        mkdir($root . '/skills/fixture', 0755, true);
        mkdir($root . '/prompts', 0755, true);
        mkdir($root . '/themes', 0755, true);
        $skill = $root . '/skills/fixture/SKILL.md';
        $prompt = $root . '/prompts/fixture-prompt.md';
        $changelog = $root . '/CHANGELOG.md';
        file_put_contents($skill, "---\nname: fixture\ndescription: A fixture skill\n---\nFixture.");
        file_put_contents($prompt, 'A fixture prompt.');
        file_put_contents($changelog, '# Changelog');
        $theme = json_decode(file_get_contents(\Pig\CodingAgent\Theme\Themes::getThemesDir() . '/dark.json'), true, flags: JSON_THROW_ON_ERROR);
        file_put_contents($root . '/themes/fixture-theme.json', json_encode([...$theme, 'name' => 'fixture-theme'], JSON_THROW_ON_ERROR));
        file_put_contents($this->home . '/.pig/settings.json', json_encode(['packages' => [$root]]));
        $client = $this->client(['--no-approve', '--use-theme', 'fixture-theme']);
        $commands = Async::run(static function () use ($client): array {
            $client->start();
            try {
                return array_column($client->getCommands(), null, 'name');
            } finally {
                $client->stop();
            }
        });
        $expected = ['path' => $skill, 'source' => $root, 'scope' => 'user', 'origin' => 'package', 'baseDir' => $root, 'changelogPath' => $changelog];
        $this->assertSame($expected, $commands['skill:fixture']['sourceInfo']);
        $this->assertSame(array_replace($expected, ['path' => $prompt]), $commands['fixture-prompt']['sourceInfo']);
    }

    public function testWebReloadReplacesCommandsInTheSameConversation(): void
    {
        $home = $this->home . '/.pig';
        mkdir($home . '/extensions');
        $path = $home . '/extensions/before.php';
        file_put_contents($path, <<<'EXT'
        <?php
        return static function ($pig): void {
            $pig->registerCommand('before', ['handler' => static fn () => null]);
        };
        EXT);
        $client = $this->client(['--no-approve'], withExtensions: true);
        Async::run(function () use ($client, $home, $path): void {
            $client->start();
            try {
                $id = $client->getState()['sessionId'];
                $this->assertContains('before', array_column($client->getCommands(), 'name'));

                unlink($path);
                $package = $this->root . '/package';
                mkdir($package . '/prompts', 0755, true);
                file_put_contents($package . '/prompts/after.md', 'A new prompt.');
                file_put_contents($home . '/settings.json', json_encode(['packages' => [$package]], JSON_THROW_ON_ERROR));

                $reply = new \Pig\Async\Deferred();
                $client->onEvent(static function (array $event) use ($reply): void {
                    if (($event['id'] ?? null) === 'web-reload' && $event['type'] === 'response') {
                        $reply->complete($event);
                    }
                });
                $client->relay(['type' => 'reload', 'id' => 'web-reload']);
                $response = $reply->future->await();
                $this->assertTrue($response['success'], $response['error'] ?? '');
                $commands = array_column($client->getCommands(), 'name');
                $this->assertNotContains('before', $commands);
                $this->assertContains('after', $commands);
                $this->assertSame($id, $client->getState()['sessionId']);
                $this->assertSame([], $client->getMessages());
            } finally {
                $client->stop();
            }
        });
    }

    public function testRpcCommandReloadKeepsTheStartupResourceRestrictions(): void
    {
        mkdir($this->home . '/.pig/extensions', 0o755, true);
        file_put_contents($this->home . '/.pig/extensions/not-allowed.php', '<?php return static function ($pig): void { $pig->registerCommand("not-allowed", ["handler" => static fn () => null]); };');
        mkdir($this->cwd . '/.pig/skills/fixture', 0o755, true);
        mkdir($this->cwd . '/.pig/prompts', 0o755, true);
        file_put_contents($this->cwd . '/AGENTS.md', 'Excluded context.');
        file_put_contents($this->cwd . '/.pig/skills/fixture/SKILL.md', "---\nname: fixture\ndescription: Excluded skill.\n---\nFixture.");
        file_put_contents($this->cwd . '/.pig/prompts/excluded.md', 'Excluded prompt.');
        $extension = $this->root . '/reload.php';
        file_put_contents($extension, <<<'PHP'
        <?php
        return static function ($pig): void {
            $pig->registerFlag('reload-fixture', ['type' => 'boolean']);
            $pig->registerCommand('reload-check', ['handler' => static function ($args, $ctx): void {
                $cwd = $ctx->cwd;
                $ctx->reload();
                try {
                    $ctx->waitForIdle();
                } catch (\LogicException) {
                    file_put_contents($cwd . '/reload-stale', 'stale');
                }
            }]);
            $pig->registerCommand('inspect-policy', ['handler' => static function ($args, $ctx) use ($pig): void {
                $options = $ctx->getSystemPromptOptions();
                file_put_contents($ctx->cwd . '/reload-policy.json', json_encode([count($options['contextFiles']), count($options['skills']), $pig->getFlag('reload-fixture')]));
            }]);
        };
        PHP);
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in', '--extension', $extension, '--no-context-files', '--no-skills', '--no-prompt-templates', '--no-approve', '--reload-fixture']);
        [$before, $after] = Async::run(static function () use ($client): array {
            $client->start();
            $before = array_column($client->getCommands(), 'name');
            $sessionId = $client->getState()['sessionId'];
            $client->prompt('/reload-check');
            $after = array_column($client->getCommands(), 'name');
            $client->prompt('/inspect-policy');
            $afterState = $client->getState();
            $client->stop();
            self::assertSame($sessionId, $afterState['sessionId']);
            return [$before, $after];
        });
        $this->assertContains('reload-check', $before);
        $this->assertSame($before, $after);
        $this->assertNotContains('not-allowed', $after);
        $this->assertNotContains('excluded', $after);
        $this->assertSame('stale', file_get_contents($this->cwd . '/reload-stale'));
        $this->assertSame([0, 0, true], json_decode((string) file_get_contents($this->cwd . '/reload-policy.json'), true));
    }

    public function testItStartsAnswersAndStops(): void
    {
        $this->serveOneTurn('through the pipe');
        $client = $this->client(['--model', 'stand-in']);

        $state = Async::run(static function () use ($client): array {
            $client->start();
            $state = $client->getState();
            $client->stop();

            return $state;
        });

        $this->assertSame('stand-in', $state['model']['id'] ?? null);
        $this->assertFalse($client->isRunning(), 'and closing its input was enough to end it');
    }

    public function testAWholeTurnCrossesThePipe(): void
    {
        $this->serveOneTurn('through the pipe');
        $client = $this->client(['--model', 'stand-in']);

        [$events, $text] = Async::run(static function () use ($client): array {
            $client->start();
            $events = $client->promptAndWait('say something');
            $text = $client->getLastAssistantText();
            $client->stop();

            return [$events, $text];
        });

        $this->assertSame('through the pipe', $text);

        $types = array_map(static fn (array $e): string => (string) ($e['type'] ?? ''), $events);

        $this->assertContains('agent_start', $types);
        $this->assertContains('message_update', $types, 'the deltas arrived as they happened');
        $this->assertContains('agent_end', $types);
        $this->assertSame('agent_settled', end($types), 'and the wait ends where upstream\'s does');
    }

    public function testTheConversationIsReadableAfterwards(): void
    {
        $this->serveOneTurn('an answer');
        $client = $this->client(['--model', 'stand-in']);

        $messages = Async::run(static function () use ($client): array {
            $client->start();
            $client->promptAndWait('a question');
            $messages = $client->getMessages();
            $client->stop();

            return $messages;
        });

        $roles = array_map(static fn (array $m): string => (string) ($m['role'] ?? ''), $messages);

        // Upstream's `session.messages` leads with the system message that holds the prompt and
        // the tools (`agent.state.messages`), and `get_messages` hands it over as it is.
        $this->assertSame(['system', 'user', 'assistant'], $roles);
        $this->assertSame('a question', $messages[1]['content'][0]['text'] ?? null);
    }

    // ---- the commands that need no model -------------------------------------------------------

    public function testTheShellRunsInTheAgentsOwnProcess(): void
    {
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in']);

        $result = Async::run(static function () use ($client): array {
            $client->start();
            $result = $client->bash('printf ready');
            $client->stop();

            return $result;
        });

        $this->assertSame('ready', $result['output'] ?? null);
        $this->assertSame(0, $result['exitCode'] ?? null);
    }

    public function testUpstreamsNewerCommandsAnswerThroughTheBinary(): void
    {
        $this->serveOneTurn('an answer');
        $client = $this->client(['--model', 'stand-in']);

        $seen = Async::run(static function () use ($client): array {
            $client->start();
            $client->promptAndWait('a question');
            $client->setSessionName('named here');
            $seen = [
                'levels' => $client->getAvailableThinkingLevels(),
                'commands' => $client->getCommands(),
                'entries' => $client->getEntries(),
                'tree' => $client->getTree(),
                'state' => $client->getState(),
                'cleared' => $client->clearQueue(),
            ];
            $client->stop();

            return $seen;
        });

        $this->assertNotSame([], $seen['levels']);
        $this->assertIsArray($seen['commands']);
        $this->assertSame($seen['entries']['leafId'], end($seen['entries']['entries'])['id']);
        $this->assertSame($seen['entries']['leafId'], $seen['tree']['leafId']);
        $this->assertSame('named here', $seen['state']['sessionName']);
        $this->assertSame(['steering' => [], 'followUp' => []], $seen['cleared']);
    }

    public function testTheModelCanBeChangedAndTheStateSaysSo(): void
    {
        $this->serveOneTurn('unused');

        // With a key for it, because `set_model` refuses a model this machine cannot talk to —
        // the test below is that refusal.
        $client = $this->client(['--model', 'stand-in'], environment: ['ANTHROPIC_API_KEY' => 'not-called-here']);

        [$set, $state] = Async::run(static function () use ($client): array {
            $client->start();
            $set = $client->setModel('anthropic', 'zzp-alpha');
            $state = $client->getState();
            $client->stop();

            return [$set, $state];
        });

        $this->assertSame('zzp-alpha', $set['id'] ?? null);
        $this->assertSame('zzp-alpha', $state['model']['id'] ?? null);
    }

    public function testAModelWithNoKeyIsRefusedByNameRatherThanFailingOnTheNextTurn(): void
    {
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in']);

        $error = $this->assertThrows(RpcError::class, static fn () => Async::run(static function () use ($client): void {
            $client->start();

            try {
                $client->setModel('anthropic', 'zzp-alpha');
            } finally {
                $client->stop();
            }
        }));

        // There is no anthropic key in this home. Before, the switch succeeded, was written into
        // the session file as the model this conversation is on, and failed on the next turn from
        // inside `Stream` — where it reads as the provider's fault.
        $this->assertStringContainsString('No API key for anthropic/zzp-alpha', $error->getMessage());
    }

    public function testCyclingTheModelWalksTheListAHostCanSee(): void
    {
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in'], environment: ['ANTHROPIC_API_KEY' => 'not-called-here']);

        [$first, $second, $back] = Async::run(static function () use ($client): array {
            $client->start();
            $first = $client->cycleModel();
            $second = $client->cycleModel();
            // `direction` is pig's, and not on upstream's client — sent as a host would send it.
            $back = (new \ReflectionMethod($client, 'send'))->invoke($client, ['type' => 'cycle_model', 'direction' => 'backward']);
            $client->stop();

            return [$first, $second, $back];
        });

        // Through the real binary, because that is where the list and the keys actually come
        // from: `cycle_model` was the one command this file's docblock said a host could do
        // itself, until pig turned out to need the same rotation for ctrl+p.
        $this->assertNotNull($first['model']['id'] ?? null);
        $this->assertNotSame($first['model']['id'], $second['model']['id'] ?? null);
        $this->assertSame($first['model']['id'], $back['model']['id'] ?? null);
        $this->assertArrayHasKey('thinkingLevel', $first);
    }

    public function testTheModelsFlagNarrowsWhatTheAgentOpensOnAndCyclesThrough(): void
    {
        $this->serveOneTurn('unused');
        $client = $this->client(
            ['--models', 'zzp-plain,zzp-alpha:high'],
            environment: ['ANTHROPIC_API_KEY' => 'not-called-here'],
        );

        [$opened, $next, $round] = Async::run(static function () use ($client): array {
            $client->start();
            $opened = $client->getState();
            $next = $client->cycleModel();
            $round = $client->cycleModel();
            $client->stop();

            return [$opened, $next, $round];
        });

        // Through the real binary, because `bin/pig` is where the flag is split on commas and
        // handed to `session()` — a mutation removing that pass-through broke nothing at all until
        // this case existed, which is the wired-at-one-end shape from the index in `docs/dev/traps/README.md`.
        $this->assertSame('zzp-plain', $opened['model']['id'], 'the first of the scope');
        $this->assertSame('zzp-alpha', $next['model']['id'] ?? null);
        $this->assertSame('high', $next['thinkingLevel'] ?? null, 'and the level that entry named');
        $this->assertSame('zzp-plain', $round['model']['id'] ?? null, 'round the end of the scope');
        $this->assertTrue($next['isScoped'] ?? null);
    }

    public function testTheModelListIsTheModelsThereIsAKeyFor(): void
    {
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in']);

        $models = Async::run(static function () use ($client): array {
            $client->start();
            $models = $client->getAvailableModels();
            $client->stop();

            return $models;
        });

        $ids = array_map(static fn (array $m): string => (string) ($m['id'] ?? ''), $models);

        // `KEY_FOR_THE_STAND_IN` is in this environment and no anthropic key is, so upstream's
        // word for this list — "available" — is the whole of it: a host drawing a menu from it
        // would otherwise offer twenty models and have nineteen of them fail.
        $this->assertContains('stand-in', $ids, 'a model declared in a file is on the wire too');
        $this->assertNotContains('claude-sonnet-4-6', $ids, 'and a model with no key is not');
    }

    public function testAProviderKeyInTheEnvironmentIsEnoughToBeOnTheList(): void
    {
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in'], environment: ['ANTHROPIC_API_KEY' => 'not-called-here']);

        $models = Async::run(static function () use ($client): array {
            $client->start();
            $models = $client->getAvailableModels();
            $client->stop();

            return $models;
        });

        $ids = array_map(static fn (array $m): string => (string) ($m['id'] ?? ''), $models);

        // The other half of the same rule, so neither test can pass by the list being empty or
        // by it being everything.
        $this->assertContains('claude-sonnet-4-6', $ids);
        $this->assertContains('stand-in', $ids);
    }

    public function testAThinkingLevelThatIsNotOneIsRefusedByName(): void
    {
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in']);

        $error = $this->assertThrows(RpcError::class, static fn () => Async::run(static function () use ($client): void {
            $client->start();

            try {
                $client->setThinkingLevel('extremely');
            } finally {
                $client->stop();
            }
        }));

        // The command's own name on the error, which is the half upstream's plain `Error` loses.
        $this->assertSame('set_thinking_level', $error->command);
        $this->assertStringContainsString('No such thinking level', $error->getMessage());
    }

    public function testACommandThatIsNotOneIsRefusedRatherThanIgnored(): void
    {
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in']);

        $error = $this->assertThrows(RpcError::class, static fn () => Async::run(static function () use ($client): void {
            $client->start();

            try {
                // Reached through the one door a host has for a command this client has no method
                // for, which is also how a newer agent's command would be tried.
                (new \ReflectionMethod($client, 'send'))->invoke($client, ['type' => 'frobnicate']);
            } finally {
                $client->stop();
            }
        }));

        $this->assertStringContainsString('Unknown command: frobnicate', $error->getMessage());
    }

    // ---- when it goes wrong --------------------------------------------------------------------

    public function testSendingBeforeStartingIsRefusedRatherThanSilent(): void
    {
        $client = $this->client();

        $error = $this->assertThrows(RpcError::class, static fn () => Async::run(static fn () => $client->getState()));

        $this->assertStringContainsString('not started', $error->getMessage());
    }

    public function testStartingTwiceIsRefused(): void
    {
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in']);

        $error = $this->assertThrows(RpcError::class, static fn () => Async::run(static function () use ($client): void {
            $client->start();

            try {
                $client->start();
            } finally {
                $client->stop();
            }
        }));

        $this->assertStringContainsString('already started', $error->getMessage());
    }

    public function testAgentThatCannotStartSaysWhatItWroteToStandardError(): void
    {
        $client = $this->client(['--model', 'no-such-model-anywhere']);

        $error = $this->assertThrows(RpcError::class, static fn () => Async::run(static function () use ($client): void {
            $client->start();

            try {
                $client->getState();
            } finally {
                $client->stop();
            }
        }));

        // Upstream sleeps 100ms and checks the exit code, which is a race with a number on it. This
        // has no timing in it at all: the child died, so the wait for a response ends — and the
        // reason is the line the child printed on its way out.
        $this->assertStringContainsString('Model "no-such-model-anywhere" not found', $error->getMessage());
    }

    public function testTheReasonSurvivesWhenBothPipesEndInTheSameBreath(): void
    {
        // The real `--model no-such-model-anywhere` case above passes because `bin/pig` is slow
        // enough that its complaint lands a poll before it exits. A stand-in that writes the reason
        // and exits immediately puts both events in one `stream_select()`, and the stdout watcher is
        // registered first — so `readOut()` saw EOF and reported it with an empty trailer. Measured
        // as one full-suite failure in two runs before this; deterministic here.
        $agent = $this->root . '/quick-exit.php';
        file_put_contents($agent, "<?php\nfwrite(STDERR, \"the reason nobody saw\\n\");\nexit(1);\n");

        $client = new RpcClient(cwd: $this->cwd, binary: $agent);

        $error = $this->assertThrows(RpcError::class, static function () use ($client): void {
            Async::run(static function () use ($client): void {
                $client->start();

                try {
                    $client->getState();
                } finally {
                    $client->stop();
                }
            });
        });

        $this->assertStringContainsString('the reason nobody saw', $error->getMessage());

        unlink($agent);
    }

    public function testTheReasonIsReadOffThePipeRatherThanHopedFor(): void
    {
        // The test above is the shape the flake was *guessed* to have, and it passes either way,
        // which is why three full-suite failures went unexplained. This is the shape that
        // reproduces it every time: the stand-in writes its reason and closes standard output
        // while staying alive, so the poll that finds stdout at EOF finds standard error readable
        // and unread — and the stdout watcher is registered first, so `readOut()` words the
        // failure and `fail()` cancels the watcher that would have filled the trailer in.
        $agent = $this->root . '/closes-stdout-and-lingers.php';
        file_put_contents(
            $agent,
            "<?php\nfwrite(STDERR, \"the reason nobody saw\\n\");\nfclose(STDOUT);\nusleep(400000);\nexit(1);\n",
        );

        $client = new RpcClient(cwd: $this->cwd, binary: $agent);

        $error = $this->assertThrows(RpcError::class, static function () use ($client): void {
            Async::run(static function () use ($client): void {
                $client->start();

                try {
                    $client->getState();
                } finally {
                    $client->stop();
                }
            });
        });

        $this->assertStringContainsString('the reason nobody saw', $error->getMessage());

        unlink($agent);
    }

    public function testALongReplyAndItsNeighboursAreEachDispatchedOnce(): void
    {
        $agent = $this->root . '/long-lines.php';
        file_put_contents($agent, <<<'PHP'
            <?php
            $request = json_decode(fgets(STDIN), true);
            echo "{\"type\":\"before\"}\n{\"type\":\"history\",\"text\":\"", str_repeat('x', 2_000_000);
            echo "\u{2028}end\"}\r\n{\"type\":\"after\"}\n";
            echo json_encode(['type' => 'response', 'id' => $request['id'], 'success' => true, 'data' => []]), "\n";
            fgets(STDIN);
            PHP);
        $client = new RpcClient(cwd: $this->cwd, binary: $agent, timeout: 5.0);
        $events = [];
        $client->onEvent(static function (array $event) use (&$events): void {
            $events[] = $event;
        });
        Async::run(static function () use ($client): void {
            $client->start();
            try {
                $client->getState();
            } finally {
                $client->stop();
            }
        });
        self::assertSame(['before', 'history', 'after'], array_column($events, 'type'));
        self::assertSame(str_repeat('x', 2_000_000) . "\u{2028}end", $events[1]['text']);
    }

    public function testARelayOutsideAFiberIsQueuedWhenTheChildIsNotReading(): void
    {
        // `pig web` relays a page's command from its socket handler, which is not a fiber. With a
        // long conversation the child is busy writing `get_messages` back, its input pipe fills,
        // and `relay()` used to wait for room — `Future::await() must be called inside a
        // coroutine`, shown on the page, and the command lost. Now the rest waits in a queue.
        $agent = $this->root . '/slow-reader.php';
        $seen = $this->root . '/seen';
        file_put_contents($agent, "<?php\nusleep(300000);\n\$n = 0;\nwhile ((\$line = fgets(STDIN)) !== false) {\n    \$n++;\n    file_put_contents(" . var_export($seen, true) . ", (string) \$n);\n}\n");

        $client = new RpcClient(cwd: $this->cwd, binary: $agent);
        $client->start();

        // Far past a pipe's buffer, and outside any fiber.
        $payload = str_repeat('x', 256 * 1024);
        for ($i = 0; $i < 3; $i++) {
            $client->relay(['type' => 'prompt', 'id' => "r{$i}", 'message' => $payload]);
        }

        Async::run(static function () use ($seen, $client): void {
            $deadline = microtime(true) + 10;
            while (microtime(true) < $deadline && (!is_file($seen) || file_get_contents($seen) !== '3')) {
                Async::delay(0.05);
            }
            $client->stop(2.0);
        });

        $this->assertSame('3', file_get_contents($seen), 'all three lines arrived, whole and in order');
    }

    public function testAChildThatNeverReadsIsRefusedPastTheQueueLimitNotTheServersMemory(): void
    {
        $agent = $this->root . '/never-reads.php';
        file_put_contents($agent, "<?php\nsleep(30);\n");

        $client = new RpcClient(cwd: $this->cwd, binary: $agent);
        $client->start();
        // One message bigger than the limit still goes, when nothing is queued before it.
        $client->relay(['type' => 'prompt', 'id' => 'big', 'message' => str_repeat('y', RpcClient::MAX_QUEUED + 1024)]);
        $payload = str_repeat('x', 1024 * 1024);

        $error = $this->assertThrows(RpcError::class, static function () use ($client, $payload): void {
            for ($i = 0; $i < 20; $i++) {
                $client->relay(['type' => 'prompt', 'id' => "r{$i}", 'message' => $payload]);
            }
        });

        $this->assertStringContainsString('not reading', $error->getMessage());
        Async::run(static fn () => $client->stop(0.5));
    }

    public function testMissingWorkingDirectoryThrowsRpcError(): void
    {
        $nonExistentDir = $this->root . '/no-such-dir-' . bin2hex(random_bytes(4));
        $client = new RpcClient(cwd: $nonExistentDir);

        $error = $this->assertThrows(RpcError::class, static function () use ($client): void {
            $client->start();
        });

        $this->assertStringContainsString('Working directory does not exist', $error->getMessage());
    }

    public function testStoppingTwiceIsHarmless(): void
    {
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in']);

        Async::run(static function () use ($client): void {
            $client->start();
            $client->stop();
            $client->stop();
        });

        $this->assertFalse($client->isRunning());
    }

    public function testOneShotCloseListenersBelongToOneChild(): void
    {
        $client = new RpcClient(cwd: $this->cwd, binary: __DIR__ . '/fixtures/fake-rpc-agent.php');
        $closed = [];

        Async::run(static function () use ($client, &$closed): void {
            foreach (['first', 'second'] as $name) {
                $client->onClose(static function () use (&$closed, $name): void {
                    $closed[] = $name;
                });
                $client->start();
                $client->getState();
                $client->stop();
                $client->stop();
            }
        });

        self::assertSame(['first', 'second'], $closed);
    }

    public function testEveryEventIsOfferedToEveryListenerUntilItUnsubscribes(): void
    {
        $this->serveOneTurn('two listeners');
        $client = $this->client(['--model', 'stand-in']);

        [$first, $second] = Async::run(static function () use ($client): array {
            $client->start();

            $first = 0;
            $second = 0;
            $client->onEvent(static function () use (&$first): void {
                $first++;
            });
            $off = $client->onEvent(static function () use (&$second): void {
                $second++;
            });
            $off();

            $client->promptAndWait('say something');
            $client->stop();

            return [$first, $second];
        });

        $this->assertGreaterThan(0, $first);
        $this->assertSame(0, $second, 'and an unsubscribed one hears nothing');
    }

    // ---- switching conversations ---------------------------------------------------------------

    public function testAHookCanRefuseASessionSwitchOverRpcToo(): void
    {
        // It could not before: the terminal asked the hooks through `mayLeave()` and the RPC path
        // did not, so a hook that refuses to leave a conversation worked in one mode and was
        // silently ignored in the other. `ExtensionRunner::emitBeforeSwitch()` existed the whole time.
        mkdir($this->home . '/.pig/extensions', 0o755, true);
        file_put_contents($this->home . '/.pig/extensions/no-leaving.php', <<<'PHP'
        <?php

        use Pig\CodingAgent\Extensions\ExtensionApi;
        use Pig\CodingAgent\Extensions\Results\SessionBeforeSwitchResult;

        return function (ExtensionApi $pig): void {
            $pig->on('session_before_switch', static fn (): SessionBeforeSwitchResult
                => new SessionBeforeSwitchResult(cancel: true));
        };
        PHP);

        $this->serveOneTurn('unused');
        // Hooks on, which the other cases in this file turn off.
        $client = $this->client(['--model', 'stand-in'], withExtensions: true);
        $elsewhere = $this->root . '/elsewhere.jsonl';
        file_put_contents($elsewhere, json_encode(['type' => 'session', 'version' => 1, 'id' => 'x', 'cwd' => $this->cwd]) . "\n");

        [$answer, $state] = Async::run(static function () use ($client, $elsewhere): array {
            $client->start();
            $answer = $client->switchSession($elsewhere);
            $state = $client->getState();
            $client->stop();

            return [$answer, $state];
        });

        $this->assertTrue($answer['cancelled'] ?? null, 'the hook said no');
        $this->assertStringNotContainsString('elsewhere.jsonl', (string) ($state['sessionFile'] ?? ''));
    }

    public function testASwitchThatIsAllowedReportsItWasNotCancelled(): void
    {
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in']);
        $elsewhere = $this->root . '/elsewhere.jsonl';
        file_put_contents($elsewhere, json_encode(['type' => 'session', 'version' => 1, 'id' => 'x', 'cwd' => $this->cwd]) . "\n");

        $answer = Async::run(static function () use ($client, $elsewhere): array {
            $client->start();
            $answer = $client->switchSession($elsewhere);
            $client->stop();

            return $answer;
        });

        // Upstream's whole answer.
        $this->assertSame(['cancelled' => false], $answer);
    }

    public function testSwitchingEmptiesTheQueueOfTheConversationBeingLeft(): void
    {
        // What was queued was typed into the conversation being left. Sending it into the next one
        // is the same crossing as appending to the wrong file.
        $this->serveOneTurn('unused');
        $client = $this->client(['--model', 'stand-in']);
        $elsewhere = $this->root . '/elsewhere.jsonl';
        file_put_contents($elsewhere, json_encode(['type' => 'session', 'version' => 1, 'id' => 'x', 'cwd' => $this->cwd]) . "\n");

        $state = Async::run(static function () use ($client, $elsewhere): array {
            $client->start();
            $client->followUp('meant for the old conversation');
            $client->switchSession($elsewhere);
            $state = $client->getState();
            $client->stop();

            return $state;
        });

        $this->assertSame(0, $state['pendingMessageCount'] ?? null);
    }

    // ---- what the binary says about itself -------------------------------------------

    /**
     * `bin/pig <arguments>`, run to completion, standard output.
     *
     * Not through `RpcClient`: these two arguments print and exit, so there is no protocol to
     * speak. The reason they are in this file anyway is the reason the file exists — **it is the
     * only place that starts the binary**, and `bin/pig` is where both of these facts live.
     *
     * @param list<string> $arguments
     */
    private function saidBy(array $arguments): string
    {
        $binary = RpcClient::defaultBinary();

        if (!is_file($binary) || !is_file(dirname($binary) . '/../vendor/autoload.php')) {
            self::markTestSkipped('bin/pig needs to be there with its autoloader');
        }

        $process = proc_open(
            [PHP_BINARY, $binary, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        $this->assertTrue(is_resource($process), 'bin/pig would not start');

        $said = (string) stream_get_contents($pipes[1]);

        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $said;
    }

    public function testTheVersionTheBinaryPrintsIsTheOneInTheManifest(): void
    {
        // **The other end of `Version`, and it had nothing.** `bin/pig` does
        // `define('VERSION', Version::current())`, and replacing that with a literal broke no test
        // in the suite — the class was pinned and the one consumer that matters was not, which is
        // the wired-at-one-end shape this repository keeps paying for. What it would cost is the
        // whole point of the class: a version printed here that Packagist has never heard of, and
        // an update check comparing against it every start.
        $this->assertSame('pig ' . Version::current(), trim($this->saidBy(['--version'])));
    }

    public function testADeletedWorkingDirectoryIsOneLineAndExitOne(): void
    {
        $binary = RpcClient::defaultBinary();

        if (!is_file($binary) || !is_file(dirname($binary) . '/../vendor/autoload.php') || PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('bin/pig needs to be there with its autoloader, and a directory that can be removed under it');
        }

        $gone = sys_get_temp_dir() . '/pig-gone-' . bin2hex(random_bytes(4));
        mkdir($gone);

        // Upstream #11509: removed under the shell that is still in it, then `--version` from there.
        $process = proc_open(
            ['sh', '-c', 'cd "$1" && rmdir "$1" && exec "$2" "$3" --version', 'sh', $gone, PHP_BINARY, $binary],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertTrue(is_resource($process), 'bin/pig would not start');
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        $this->assertDirectoryDoesNotExist($gone);
        $this->assertSame('', $out);
        $this->assertStringContainsString('Error: The current working directory no longer exists. Change to an existing directory and try again.', $err);
        $this->assertSame(1, $code);
    }

    public function testTheHelpNamesTheFlagThatTurnsTheUpdateCheckOff(): void
    {
        // A flag nobody can find is a flag that is not there, and this one is the only way to skip
        // the check for a single run. Spelled exactly, because `Arguments` matches it exactly —
        // help text that says `--no-update-checks` is a flag that parses as nothing.
        $help = $this->saidBy(['--help']);

        $this->assertStringContainsString('--no-update-check ', $help);
    }
}

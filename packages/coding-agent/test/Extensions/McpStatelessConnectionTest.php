<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Extensions;

use Closure;
use PHPUnit\Framework\TestCase;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Mcp\Protocol\McpError;
use Pig\Mcp\Test\FakeMcpServer;
use Pig\Mcp\Transports\InMemoryTransport;
use PigMcp\McpServerLog;
use PigMcp\ServerConnection;
use PigMcp\ServerEntry;

/**
 * The MCP extension's connection to servers on MCP 2026-07-28 — upstream's `mcp-extension.test.ts`
 * cases for it, against in-memory servers.
 */
final class McpStatelessConnectionTest extends TestCase
{
    /** @var list<array{method: string, params: mixed}> every request any server received */
    private array $requests = [];

    /** @var list<FakeMcpServer> */
    private array $servers = [];

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();

        foreach (['ServerEntry', 'McpServerLog', 'ServerConnection'] as $class) {
            if (!class_exists("PigMcp\\{$class}", false)) {
                require dirname(__DIR__, 4) . "/extensions/pig-mcp/{$class}.php";
            }
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        Loop::reset();
    }

    /**
     * An in-memory server that only speaks MCP 2026-07-28: it rejects `initialize`. After that,
     * `exit`: it is gone, as rmcp servers are; `refuse`: it refuses stateless requests on that
     * connection, as Python servers tie a process to the revision of its first message; `ignore`:
     * it does not answer them. `$listChanged` advertises tool list changes.
     */
    private function statelessServer(string $kind = 'stay', bool $listChanged = false): InMemoryTransport
    {
        ['client' => $client, 'server' => $end] = InMemoryTransport::pair();
        $server = new FakeMcpServer($end);
        $this->servers[] = $server;
        $rejected = false;
        $answer = function (string $method, Closure $answer) use ($server, $kind, &$rejected): Closure {
            return function (array $params, int|string $id) use ($server, $kind, &$rejected, $method, $answer): mixed {
                $this->requests[] = ['method' => $method, 'params' => $params];

                if ($rejected && $kind === 'exit') {
                    $server->transport->close();

                    return FakeMcpServer::NO_ANSWER;
                }

                if ($rejected && $kind === 'refuse') {
                    throw new McpError(-32600, 'This connection serves the handshake protocol era');
                }

                if ($rejected && $kind === 'ignore') {
                    return FakeMcpServer::NO_ANSWER;
                }

                return $answer($params, $id);
            };
        };
        $server->handlers = [
            'initialize' => $answer('initialize', static function () use (&$rejected): never {
                $rejected = true;

                throw new McpError(-32022, 'Unsupported protocol version', ['supported' => ['2026-07-28']]);
            }),
            'server/discover' => $answer('server/discover', static fn (): array => [
                'supportedVersions' => ['2026-07-28'],
                'capabilities' => ['tools' => ['listChanged' => $listChanged]],
            ]),
            'subscriptions/listen' => $answer('subscriptions/listen', static function (array $params, int|string $id) use ($server): string {
                $server->notify('notifications/subscriptions/acknowledged', [
                    '_meta' => ['io.modelcontextprotocol/subscriptionId' => $id],
                    'notifications' => ['toolsListChanged' => true],
                ]);

                return FakeMcpServer::NO_ANSWER;
            }),
            'tools/list' => $answer('tools/list', static fn (): array => ['tools' => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]]]),
            'tools/call' => $answer('tools/call', static fn (): array => ['resultType' => 'complete', 'content' => [['type' => 'text', 'text' => 'ok']]]),
        ];

        return $client;
    }

    /** A server of the earlier revisions, which answers `initialize`. */
    private function legacyServer(bool $noTools = false): InMemoryTransport
    {
        ['client' => $client, 'server' => $end] = InMemoryTransport::pair();
        $server = new FakeMcpServer($end);
        $server->capabilities = $noTools ? [] : ['tools' => ['listChanged' => true]];
        $this->servers[] = $server;

        return $client;
    }

    /**
     * A connection whose transports are made, in order, by `$transports`.
     *
     * @param array<string, mixed> $config
     * @param list<Closure(): InMemoryTransport> $transports
     * @param-out int $opened
     */
    private function connection(array $config, array $transports, ?int &$opened = 0, ?McpServerLog $log = null): ServerConnection
    {
        $opened = 0;

        return new ServerConnection(
            new ServerEntry('fake', ['command' => 'unused', ...$config], 'test', 'project'),
            '/Users/dev/project',
            '1.0.0',
            createTransport: static function () use ($transports, &$opened): InMemoryTransport {
                $make = $transports[$opened++] ?? throw new \LogicException('no transport left');

                return $make();
            },
            log: $log,
        );
    }

    /** @return list<string> */
    private function methods(): array
    {
        return array_column($this->requests, 'method');
    }

    public function testConnectsToServersThatOnlySpeakTheStatelessRevisionAskingForLogMessages(): void
    {
        $log = new McpServerLog(sys_get_temp_dir() . '/unused-mcp.log');
        $connection = $this->connection([], [fn () => $this->statelessServer()], log: $log);

        [$version, $result] = Async::run(static function () use ($connection): array {
            $version = $connection->client()->protocolVersion();
            $result = $connection->callTool('echo', []);
            $connection->close();

            return [$version, $result];
        });

        $this->assertSame('2026-07-28', $version);
        $this->assertSame(['echo'], array_column($connection->tools, 'name'));
        $this->assertSame(['resultType' => 'complete', 'content' => [['type' => 'text', 'text' => 'ok']]], $result);
        $this->assertSame(['initialize', 'server/discover', 'tools/list', 'tools/call'], $this->methods());
        $meta = $this->requests[1]['params']['_meta'];
        $this->assertSame('2026-07-28', $meta['io.modelcontextprotocol/protocolVersion']);
        $this->assertSame('pig', $meta['io.modelcontextprotocol/clientInfo']['name']);
        $this->assertEquals(['roots' => new \stdClass()], $meta['io.modelcontextprotocol/clientCapabilities']);
        $this->assertSame('info', $meta['io.modelcontextprotocol/logLevel']);

        // Pinned, the server is not asked to initialize.
        $this->requests = [];
        $pinned = $this->connection(['protocol' => '2026-07-28'], [fn () => $this->statelessServer()]);
        Async::run(static function () use ($pinned): void {
            $pinned->client();
            $pinned->close();
        });
        $this->assertSame(['server/discover', 'tools/list'], $this->methods());
    }

    public function testStartsAStdioServerAgainWithTheStatelessRevisionWhenItIsGoneAfterRejectingInitialize(): void
    {
        $connection = $this->connection([], [fn () => $this->statelessServer('exit'), fn () => $this->statelessServer('exit')], $opened);

        $version = Async::run(static function () use ($connection): ?string {
            $version = $connection->client()->protocolVersion();
            $connection->close();

            return $version;
        });

        $this->assertSame('2026-07-28', $version);
        $this->assertSame(2, $opened);
        $this->assertSame(['initialize', 'server/discover', 'server/discover', 'tools/list'], $this->methods());

        // Only once, and not for servers that answer `initialize`.
        $legacy = $this->connection([], [fn () => $this->legacyServer()], $legacyOpened);
        Async::run(static function () use ($legacy): void {
            $legacy->client();
            $legacy->close();
        });
        $this->assertSame(1, $legacyOpened);
    }

    public function testStartsAStdioServerAgainWithTheStatelessRevisionWhenItRefusesItAfterRejectingInitialize(): void
    {
        $connection = $this->connection([], [fn () => $this->statelessServer('refuse'), fn () => $this->statelessServer('refuse')], $opened);

        $version = Async::run(static function () use ($connection): ?string {
            $version = $connection->client()->protocolVersion();
            $connection->close();

            return $version;
        });

        $this->assertSame('2026-07-28', $version);
        $this->assertSame(2, $opened);
        $this->assertSame(['initialize', 'server/discover', 'server/discover', 'tools/list'], $this->methods());
    }

    public function testReportsTheFirstFailureWhenStartingTheServerAgainDoesNotHelpAndNotAfterATimeout(): void
    {
        $refusing = $this->connection([], [fn () => $this->statelessServer('refuse'), fn () => $this->legacyServer(noTools: true)], $opened);

        try {
            Async::run(static fn () => $refusing->client());
            $this->fail('expected the connection to fail');
        } catch (\RuntimeException $error) {
            // The rejection proved a server of 2026-07-28, so its refusal of server/discover is the error.
            $this->assertSame('MCP server "fake" failed to connect: This connection serves the handshake protocol era', $error->getMessage());
        }

        $this->assertSame(2, $opened);

        $ignoring = $this->connection(['timeout' => 0.05], [fn () => $this->statelessServer('ignore')], $ignoringOpened);

        try {
            Async::run(static fn () => $ignoring->client());
            $this->fail('expected the connection to fail');
        } catch (\RuntimeException $error) {
            $this->assertSame('MCP server "fake" failed to connect: MCP request timed out after 50ms', $error->getMessage());
        }

        $this->assertSame(1, $ignoringOpened);
    }

    public function testFollowsToolChangesOfStatelessServersThroughASubscription(): void
    {
        $connection = $this->connection(['protocol' => '2026-07-28'], [fn () => $this->statelessServer('stay', true)]);
        $waitFor = function (Closure $condition): void {
            for ($i = 0; $i < 100 && !$condition(); $i++) {
                Async::delay(0.01);
            }
        };

        Async::run(function () use ($connection, $waitFor): void {
            $connection->client();
            $waitFor(fn (): bool => in_array('subscriptions/listen', $this->methods(), true));
            $listen = $this->requests[array_search('subscriptions/listen', $this->methods(), true)];
            $this->assertSame(['toolsListChanged' => true], $listen['params']['notifications']);

            end($this->servers)->notify('notifications/tools/list_changed', new \stdClass());
            $waitFor(fn (): bool => count(array_keys($this->methods(), 'tools/list', true)) === 2);
            $this->assertCount(2, array_keys($this->methods(), 'tools/list', true));
            $connection->close();
        });
    }
}

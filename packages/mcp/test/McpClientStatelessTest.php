<?php

declare(strict_types=1);

namespace Pig\Mcp\Test;

use PHPUnit\Framework\TestCase;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Mcp\McpClient;
use Pig\Mcp\McpInitializeRejectedError;
use Pig\Mcp\Protocol\McpConnectionClosedError;
use Pig\Mcp\Protocol\McpError;
use Pig\Mcp\Protocol\McpTimeoutError;
use Pig\Mcp\Transports\InMemoryTransport;

/** `McpClient` on MCP 2026-07-28, the stateless revision — upstream's `client.test.ts` for it. */
final class McpClientStatelessTest extends TestCase
{
    private FakeMcpServer $server;

    private InMemoryTransport $clientEnd;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        ['client' => $this->clientEnd, 'server' => $serverEnd] = InMemoryTransport::pair();
        $this->server = new FakeMcpServer($serverEnd);
    }

    /** @return array<string, mixed> */
    private static function meta(?string $logLevel = null): array
    {
        return [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
            'io.modelcontextprotocol/clientCapabilities' => ['roots' => new \stdClass()],
            ...($logLevel === null ? [] : ['io.modelcontextprotocol/logLevel' => $logLevel]),
        ];
    }

    /** A server that only speaks MCP 2026-07-28: it rejects `initialize` as SDK servers without legacy support do. */
    private function makeStateless(): void
    {
        $this->server->handlers['initialize'] = static fn () => throw new McpError(-32022, 'Unsupported protocol version: 2025-11-25', [
            'supported' => ['2026-07-28'],
            'requested' => '2025-11-25',
        ]);
        $this->server->handlers['server/discover'] = static fn (): array => [
            'supportedVersions' => ['2026-07-28'],
            'capabilities' => ['tools' => []],
            'instructions' => 'Stateless tools.',
            'resultType' => 'complete',
            '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => 'stateless-server', 'version' => '3.0.0']],
        ];
    }

    private function client(string $protocol = 'auto', ?string $logLevel = null, float $timeout = 30.0, ?float $connectTimeout = null, bool $roots = true): McpClient
    {
        return new McpClient(
            'test-client',
            '1.0.0',
            requestTimeout: $timeout,
            roots: $roots ? [['uri' => 'file:///workspace', 'name' => 'workspace']] : null,
            protocol: $protocol,
            logLevel: $logLevel,
            connectTimeout: $connectTimeout,
        );
    }

    /** @return list<array<string, mixed>> the requests the server received */
    private function requests(): array
    {
        return array_values(array_filter($this->server->received, static fn (array $m): bool => isset($m['method'], $m['id'])));
    }

    /** @return list<string> */
    private function requestMethods(): array
    {
        return array_column($this->requests(), 'method');
    }

    /** Connect a client to the stateless server through a transport that records headers. */
    private function connectStateless(string $protocol = 'auto', ?string $logLevel = null, bool $sendsHeaders = true): array
    {
        $this->makeStateless();
        $transport = new RecordingTransport($this->clientEnd, $sendsHeaders);
        $client = $this->client($protocol, $logLevel);
        $client->connect($transport);

        return [$client, $transport];
    }

    /**
     * Run `$body` in a fiber and give the loop two more ticks, for what the client sent last.
     *
     * @template T
     * @param \Closure(): T $body
     * @return T
     */
    private function drive(\Closure $body): mixed
    {
        $result = Async::run($body);

        for ($tick = 0; $tick < 2; $tick++) {
            Loop::get()->delay(0.0, static fn () => null);
            Loop::get()->tick();
        }

        return $result;
    }

    public function testAsksWithServerDiscoverOnlyWhenTheServerRejectsInitialize(): void
    {
        $client = $this->drive(function (): McpClient {
            [$client] = $this->connectStateless(logLevel: 'info');
            $this->server->handlers['tools/list'] = static fn (): array => ['tools' => []];
            $client->listTools();

            return $client;
        });

        $this->assertSame('2026-07-28', $client->protocolVersion());
        $this->assertSame(['name' => 'stateless-server', 'version' => '3.0.0'], $client->serverInfo());
        $this->assertSame(['tools' => []], $client->serverCapabilities());
        $this->assertSame('Stateless tools.', $client->instructions());

        $requests = $this->requests();
        $this->assertSame(['initialize', 'server/discover', 'tools/list'], array_column($requests, 'method'));
        // No handshake notification; every request names the version, the client, and the log level.
        $this->assertCount(count($requests), $this->server->received);
        $this->assertEquals(['_meta' => self::meta('info')], $requests[1]['params']);
        $this->assertEquals(['_meta' => self::meta('info')], $requests[2]['params']);
    }

    public function testSpeaksOnlyTheStatelessRevisionWhenPinned(): void
    {
        $client = $this->drive(fn (): McpClient => $this->connectStateless('2026-07-28')[0]);

        $this->assertSame('2026-07-28', $client->protocolVersion());
        $this->assertSame(['server/discover'], $this->requestMethods());

        $this->setUp();
        $pinned = $this->client('2026-07-28');

        try {
            Async::run(fn () => $pinned->connect($this->clientEnd));
            $this->fail('expected the legacy server to refuse server/discover');
        } catch (McpError $error) {
            $this->assertSame('Method not found: server/discover', $error->getMessage());
        }

        $this->assertSame(['server/discover'], $this->requestMethods());
    }

    public function testAnUnknownProtocolIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('MCP protocol must be "auto" or "2026-07-28", not "legacy"');

        $this->client('legacy');
    }

    public function testReportsTheInitializeErrorWhenServerDiscoverFailsToo(): void
    {
        $this->server->handlers['initialize'] = static fn () => throw new McpError(-32600, 'bad initialize');

        try {
            Async::run(fn () => $this->client()->connect($this->clientEnd));
            $this->fail('expected a failure');
        } catch (McpInitializeRejectedError $error) {
            $this->assertSame('bad initialize', $error->getMessage());
        }

        $this->assertSame(['initialize', 'server/discover'], $this->requestMethods());

        // A server that ignores the request does not hold up the error for longer than the request timeout.
        $this->setUp();
        $this->server->handlers['initialize'] = static fn () => throw new McpError(-32600, 'bad initialize');
        $this->server->handlers['server/discover'] = static fn (): string => FakeMcpServer::NO_ANSWER;
        $this->expectExceptionMessage('bad initialize');
        Async::run(fn () => $this->client(timeout: 0.02)->connect($this->clientEnd));
    }

    public function testAsksWithServerDiscoverWhenInitializeIsAnsweredWithTheStatelessRevision(): void
    {
        $this->makeStateless();
        $this->server->handlers['initialize'] = static fn (): array => [
            'protocolVersion' => '2026-07-28',
            'capabilities' => new \stdClass(),
            'serverInfo' => ['name' => 'stateless-server', 'version' => '3.0.0'],
        ];
        $client = $this->client();

        $this->drive(fn () => $client->connect($this->clientEnd));

        $this->assertSame('2026-07-28', $client->protocolVersion());
        $this->assertSame(['initialize', 'server/discover'], array_column($this->server->received, 'method'));
    }

    public function testReportsTheServerDiscoverErrorWhenTheRejectionProvedAStatelessServer(): void
    {
        $this->makeStateless();
        $this->server->handlers['server/discover'] = static fn () => throw new McpError(-32021, 'Missing required client capability: elicitation');

        $this->expectException(McpInitializeRejectedError::class);
        $this->expectExceptionMessage('Missing required client capability: elicitation');
        Async::run(fn () => $this->client()->connect($this->clientEnd));
    }

    public function testReportsTheInitializeRejectionWhenTheServerIsGoneAfterIt(): void
    {
        $this->makeStateless();
        $this->server->handlers['server/discover'] = function (): string {
            $this->server->transport->close();

            return FakeMcpServer::NO_ANSWER;
        };

        try {
            Async::run(fn () => $this->client()->connect($this->clientEnd));
            $this->fail('expected a failure');
        } catch (McpInitializeRejectedError $error) {
            $this->assertSame('Unsupported protocol version: 2025-11-25', $error->getMessage());
            $this->assertInstanceOf(McpError::class, $error->rejection);
            $this->assertSame(-32022, $error->rejection->rpcCode);
            $this->assertInstanceOf(McpConnectionClosedError::class, $error->discoverError);
        }
    }

    public function testBoundsTheRequestThatOpensTheConnectionWithConnectTimeout(): void
    {
        $this->makeStateless();
        $this->server->handlers['server/discover'] = static fn (): string => FakeMcpServer::NO_ANSWER;

        $this->expectException(McpTimeoutError::class);
        $this->expectExceptionMessage('MCP request timed out after 20ms');
        Async::run(fn () => $this->client('2026-07-28', timeout: 60.0, connectTimeout: 0.02)->connect($this->clientEnd));
    }

    public function testDoesNotAskWithServerDiscoverWhenInitializeFailsWithoutAnAnswer(): void
    {
        $this->server->handlers['initialize'] = static fn (): string => FakeMcpServer::NO_ANSWER;

        try {
            Async::run(fn () => $this->client(timeout: 0.005)->connect($this->clientEnd));
            $this->fail('expected a timeout');
        } catch (McpTimeoutError) {
        }

        $this->assertSame(['initialize'], $this->requestMethods());
    }

    public function testRejectsADiscoverResultWithoutThisClientsVersion(): void
    {
        $this->makeStateless();
        $this->server->handlers['server/discover'] = static fn (): array => ['supportedVersions' => ['2027-01-01'], 'capabilities' => []];

        $this->expectExceptionMessage("MCP server supports none of this client's protocol versions: 2027-01-01");
        Async::run(fn () => $this->client('2026-07-28')->connect($this->clientEnd));
    }

    public function testAnswersInputRequestsAndSendsTheRequestAgainUntilItCompletes(): void
    {
        $result = $this->drive(function (): array {
            [$client] = $this->connectStateless();
            $this->server->handlers['tools/call'] = static fn (array $params): array => !isset($params['requestState'])
                ? ['resultType' => 'input_required', 'inputRequests' => ['roots' => ['method' => 'roots/list']], 'requestState' => 'state-1']
                : ['resultType' => 'complete', 'content' => [['type' => 'text', 'text' => json_encode($params['inputResponses'])]]];

            return $client->callTool('needs-roots', ['a' => 1]);
        });

        $this->assertSame(
            [['type' => 'text', 'text' => json_encode(['roots' => ['roots' => [['uri' => 'file:///workspace', 'name' => 'workspace']]]])]],
            $result['content'],
        );
        $calls = array_values(array_filter($this->requests(), static fn (array $r): bool => $r['method'] === 'tools/call'));
        $this->assertEquals([
            ['name' => 'needs-roots', 'arguments' => ['a' => 1], '_meta' => self::meta()],
            [
                'name' => 'needs-roots',
                'arguments' => ['a' => 1],
                'inputResponses' => ['roots' => ['roots' => [['uri' => 'file:///workspace', 'name' => 'workspace']]]],
                'requestState' => 'state-1',
                '_meta' => self::meta(),
            ],
        ], array_column($calls, 'params'));
        // Every attempt is a new request.
        $this->assertCount(2, array_unique(array_column($calls, 'id')));
    }

    public function testFailsRequestsThatAskForInputTheClientDoesNotProvideOrThatNeverComplete(): void
    {
        $failures = $this->drive(function (): array {
            [$client] = $this->connectStateless();
            $this->server->handlers['tools/call'] = static fn (array $params): array => $params['name'] === 'form'
                ? ['resultType' => 'input_required', 'inputRequests' => ['form' => ['method' => 'elicitation/create', 'params' => []]]]
                : ['resultType' => 'input_required', 'requestState' => 'again'];
            $failures = [];
            $attempt = static function (\Closure $call) use (&$failures): void {
                try {
                    $call();
                    $failures[] = 'no failure';
                } catch (\RuntimeException $error) {
                    $failures[] = $error->getMessage();
                }
            };
            $attempt(static fn () => $client->callTool('form'));
            $attempt(static fn () => $client->callTool('loop'));
            $this->server->handlers['tools/list'] = static fn (): array => ['resultType' => 'input_required', 'requestState' => 'x'];
            $attempt(static fn () => $client->listTools());
            $this->server->handlers['tools/list'] = static fn (): array => ['resultType' => 'task', 'tools' => []];
            $attempt(static fn () => $client->listTools());

            return $failures;
        });

        $this->assertSame([
            'MCP server asked for input this client does not provide: elicitation/create',
            'MCP tools/call still asks for input after 16 rounds',
            'MCP tools/list result asks for input, which it may not',
            'Unsupported MCP tools/list result type: task',
        ], $failures);
    }

    public function testMirrorsXMcpHeaderArgumentsIntoHeadersAndLeavesOutToolsWithInvalidAnnotations(): void
    {
        $errors = [];
        [$tools, $transport] = $this->drive(function () use (&$errors): array {
            [$client, $transport] = $this->connectStateless();
            $client->onError(static function (\Throwable $error) use (&$errors): void {
                $errors[] = $error->getMessage();
            });
            $this->server->handlers['tools/list'] = static fn (): array => ['tools' => [
                ['name' => 'deploy', 'inputSchema' => ['type' => 'object', 'properties' => ['region' => ['type' => 'string', 'x-mcp-header' => 'Region']]]],
                ['name' => 'broken', 'inputSchema' => ['type' => 'object', 'properties' => ['data' => ['type' => 'object', 'x-mcp-header' => 'Data']]]],
            ]];
            $tools = $client->listTools();
            $this->server->handlers['tools/call'] = static fn (): array => ['content' => []];
            $client->callTool('deploy', ['region' => 'us-west1']);

            return [$tools, $transport];
        });

        $this->assertSame(['deploy'], array_column($tools, 'name'));
        $this->assertSame(['Excluded MCP tool "broken": x-mcp-header "Data" must be on a string, integer, or boolean property'], $errors);
        $this->assertSame(['method' => 'tools/call', 'headers' => ['Mcp-Param-Region' => 'us-west1']], end($transport->sent));
    }

    public function testKeepsToolsWithInvalidAnnotationsOnTransportsWithoutHeaders(): void
    {
        [$tools, $transport] = $this->drive(function (): array {
            [$client, $transport] = $this->connectStateless(sendsHeaders: false);
            $this->server->handlers['tools/list'] = static fn (): array => ['tools' => [
                ['name' => 'broken', 'inputSchema' => ['type' => 'object', 'properties' => ['data' => ['type' => 'object', 'x-mcp-header' => 'Data']]]],
            ]];
            $tools = $client->listTools();
            $this->server->handlers['tools/call'] = static fn (): array => ['content' => []];
            $client->callTool('broken', ['data' => ['x' => 1]]);

            return [$tools, $transport];
        });

        $this->assertSame(['broken'], array_column($tools, 'name'));
        $this->assertSame(['method' => 'tools/call', 'headers' => []], end($transport->sent));
    }

    public function testPingsWithServerDiscoverAsTheStatelessRevisionHasNoPing(): void
    {
        $this->drive(function (): void {
            [$client] = $this->connectStateless();
            $client->ping();
        });

        $methods = $this->requestMethods();
        $this->assertSame('server/discover', end($methods));
    }

    public function testListsTheToolsAgainAndRetriesOnceWhenTheServerReportsMismatchingHeaders(): void
    {
        $calls = 0;
        [$result, $sent, $second] = $this->drive(function () use (&$calls): array {
            [$client, $transport] = $this->connectStateless();
            $this->server->handlers['tools/list'] = static fn (): array => ['tools' => [
                ['name' => 'deploy', 'inputSchema' => ['type' => 'object', 'properties' => ['region' => ['type' => 'string', 'x-mcp-header' => 'Region']]]],
            ]];
            $this->server->handlers['tools/call'] = static function () use (&$calls): array {
                if (++$calls === 1) {
                    throw new McpError(-32020, 'Header mismatch: Mcp-Param-Region');
                }

                return ['content' => [['type' => 'text', 'text' => 'ok']]];
            };
            // Called before the tools were listed: no bindings yet.
            $result = $client->callTool('deploy', ['region' => 'eu']);
            $sent = array_slice($transport->sent, -3);

            $this->server->handlers['tools/call'] = static fn () => throw new McpError(-32020, 'Header mismatch');

            try {
                $client->callTool('deploy', ['region' => 'eu']);
                $second = 'no failure';
            } catch (McpError $error) {
                $second = $error->getMessage();
            }

            return [$result, $sent, $second];
        });

        $this->assertSame(['content' => [['type' => 'text', 'text' => 'ok']]], $result);
        $this->assertSame([
            ['method' => 'tools/call', 'headers' => []],
            ['method' => 'tools/list', 'headers' => []],
            ['method' => 'tools/call', 'headers' => ['Mcp-Param-Region' => 'eu']],
        ], $sent);
        $this->assertSame('Header mismatch', $second);
    }

    // ---- subscriptions --------------------------------------------------------------------------

    /**
     * A stateless server whose `subscriptions/listen` acknowledges with `$agreed` and stays open.
     *
     * @param array<string, mixed> $agreed
     * @param list<array{id: int|string, params: array<string, mixed>}> $listens
     */
    private function listening(array &$listens, array $agreed = ['toolsListChanged' => true]): McpClient
    {
        [$client] = $this->connectStateless();
        $this->server->handlers['subscriptions/listen'] = function (array $params, int|string $id) use (&$listens, $agreed): string {
            $listens[] = ['id' => $id, 'params' => $params];
            $this->server->notify('notifications/subscriptions/acknowledged', [
                '_meta' => ['io.modelcontextprotocol/subscriptionId' => $id],
                'notifications' => $agreed,
            ]);

            return FakeMcpServer::NO_ANSWER;
        };

        return $client;
    }

    public function testASubscriptionOpensDeliversItsNotificationsAndEndsWhenClosed(): void
    {
        $listens = [];
        $changed = [];
        $notifications = $this->drive(function () use (&$listens, &$changed): array {
            $client = $this->listening($listens, ['toolsListChanged' => true, 'bogus' => 1]);
            $client->onNotification('notifications/tools/list_changed', static function (mixed $params) use (&$changed): void {
                $changed[] = $params;
            });
            $subscription = $client->listen(['toolsListChanged' => true, 'promptsListChanged' => true]);
            $this->server->notify('notifications/tools/list_changed', ['_meta' => ['io.modelcontextprotocol/subscriptionId' => $listens[0]['id']]]);
            Async::delay(0.01);
            $subscription->close();
            $subscription->closed->await();

            return $subscription->notifications;
        });

        $this->assertSame(['toolsListChanged' => true], $notifications);
        $this->assertEquals(['notifications' => ['toolsListChanged' => true, 'promptsListChanged' => true], '_meta' => self::meta()], $listens[0]['params']);
        $this->assertSame([['_meta' => ['io.modelcontextprotocol/subscriptionId' => $listens[0]['id']]]], $changed);
        // Over stdio, a client ends a subscription with notifications/cancelled.
        $cancelled = array_values(array_filter($this->server->received, static fn (array $m): bool => ($m['method'] ?? null) === 'notifications/cancelled'));
        $this->assertSame($listens[0]['id'], $cancelled[0]['params']['requestId'] ?? null);
    }

    public function testASubscriptionEndsWhenTheServerEndsItWithAResultOrNotificationsCancelled(): void
    {
        $listens = [];
        $this->drive(function () use (&$listens): void {
            $client = $this->listening($listens);
            $first = $client->listen(['toolsListChanged' => true]);
            $this->server->sendRaw(['jsonrpc' => '2.0', 'id' => $listens[0]['id'], 'result' => ['resultType' => 'complete']]);
            $this->assertNull($first->closed->await());

            $second = $client->listen(['toolsListChanged' => true]);
            $this->server->notify('notifications/cancelled', ['requestId' => $listens[1]['id'], 'reason' => 'shutdown']);
            $this->assertNull($second->closed->await());
        });

        // The client does not cancel a subscription the server already ended.
        foreach ($this->server->received as $message) {
            $this->assertFalse(($message['method'] ?? null) === 'notifications/cancelled' && ($message['params']['requestId'] ?? null) === $listens[1]['id']);
        }
    }

    public function testASubscriptionFailsWhenTheStreamEndsBeforeItIsAcknowledgedOrTheConnectionCloses(): void
    {
        $listens = [];
        $early = Async::run(function (): string {
            [$client] = $this->connectStateless();
            $this->server->handlers['subscriptions/listen'] = static fn (): array => ['resultType' => 'complete'];

            try {
                $client->listen(['toolsListChanged' => true]);

                return 'no failure';
            } catch (\RuntimeException $error) {
                return $error->getMessage();
            } finally {
                $client->close();
            }
        });

        $this->setUp();
        $closed = Async::run(function () use (&$listens): string {
            $open = $this->listening($listens);
            $subscription = $open->listen(['toolsListChanged' => true]);
            $this->server->transport->close();

            try {
                $subscription->closed->await();

                return 'no failure';
            } catch (McpConnectionClosedError $error) {
                return $error->getMessage();
            }
        });

        $this->assertSame('MCP subscription ended before the server acknowledged it', $early);
        $this->assertSame('MCP connection closed', $closed);
    }

    public function testListenIsOnlyForServersOnTheStatelessRevision(): void
    {
        $this->expectExceptionMessage('subscriptions/listen needs a server on the stateless revision');

        Async::run(function (): void {
            $client = $this->client();
            $client->connect($this->clientEnd);
            $client->listen(['toolsListChanged' => true]);
        });
    }
}

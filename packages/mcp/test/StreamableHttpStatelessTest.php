<?php

declare(strict_types=1);

namespace Pig\Mcp\Test;

use Closure;
use PHPUnit\Framework\TestCase;
use Pig\Ai\Http\HttpClient;
use Pig\Async\AbortController;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Mcp\McpClient;
use Pig\Mcp\Protocol\McpAbortError;
use Pig\Mcp\Protocol\McpError;
use Pig\Mcp\Transports\McpAuthRequiredError;
use Pig\Mcp\Transports\StreamableHttpTransport;

/** `StreamableHttpTransport` on MCP 2026-07-28 — upstream's `streamable-http.test.ts` for it. */
final class StreamableHttpStatelessTest extends TestCase
{
    private FakeHttpMcpServer $server;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        $this->server = new FakeHttpMcpServer();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->server->stop();
    }

    private function transport(): StreamableHttpTransport
    {
        return new StreamableHttpTransport($this->server->url(), [], null, new HttpClient(5.0));
    }

    /**
     * A server that only speaks MCP 2026-07-28, answering like SDK servers without legacy support:
     * `initialize` gets a 400 with an `UnsupportedProtocolVersionError`. `$override` answers first.
     *
     * @param (Closure(resource, string, array<string, string>, array<string, mixed>|null): bool)|null $override
     */
    private function stateless(?Closure $override = null): void
    {
        $this->server->route = function ($connection, string $method, array $headers, ?array $body) use ($override): bool {
            if ($override !== null && $override($connection, $method, $headers, $body)) {
                return true;
            }

            if ($method !== 'POST') {
                $this->server->respond($connection, 405, [], '');

                return true;
            }

            // A session header the client must not send back.
            $reply = fn (int $status, array $payload) => $this->server->respond(
                $connection,
                $status,
                ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'ignored'],
                (string) json_encode(['jsonrpc' => '2.0', 'id' => $body['id'] ?? null, ...$payload]),
            );

            match ($body['method'] ?? null) {
                'initialize' => $reply(400, ['error' => ['code' => -32022, 'message' => 'Unsupported protocol version', 'data' => ['supported' => ['2026-07-28']]]]),
                'server/discover' => $reply(200, ['result' => ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => new \stdClass()]]]),
                'tools/list' => $reply(200, ['result' => ['tools' => [[
                    'name' => 'deploy',
                    'inputSchema' => ['type' => 'object', 'properties' => ['region' => ['type' => 'string', 'x-mcp-header' => 'Region']]],
                ]]]]),
                'resources/read' => $reply(404, ['error' => ['code' => -32602, 'message' => 'Unknown resource']]),
                default => self::sse($connection, "id: 1\ndata: " . json_encode(['jsonrpc' => '2.0', 'id' => $body['id'] ?? null, 'result' => ['content' => [['type' => 'text', 'text' => 'done']]]]) . "\n\n", true),
            };

            return true;
        };
    }

    /** Start an SSE answer with `$events`, ended when `$end`. */
    private static function sse(mixed $connection, string $events, bool $end): void
    {
        fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n" . $events);

        if ($end) {
            fclose($connection);
        }
    }

    /** Call `$onClose` once the client closed a held connection. */
    private static function watchClose(mixed $connection, Closure $onClose): void
    {
        $watcher = null;
        $watcher = Loop::get()->onReadable($connection, static function (mixed $peer) use (&$watcher, $onClose): void {
            fread($peer, 8192);

            if (feof($peer)) {
                Loop::get()->cancel((string) $watcher);
                fclose($peer);
                $onClose();
            }
        });
    }

    /** @return list<string> methods of the requests, a GET as "GET" */
    private function requestMethods(): array
    {
        return array_map(static fn (array $r): string => $r['body']['method'] ?? $r['method'], $this->server->requests);
    }

    private static function waitFor(Closure $condition): void
    {
        for ($i = 0; $i < 200 && !$condition(); $i++) {
            Async::delay(0.01);
        }
    }

    public function testFallsBackFromARejectedInitializeAndSendsRequestsWithoutASession(): void
    {
        $this->stateless();
        $transport = $this->transport();
        $client = new McpClient('http-test', '1.0.0');

        [$version, $result, $error] = Async::run(function () use ($client, $transport): array {
            $client->connect($transport);
            $client->listTools();
            $result = $client->callTool('deploy', ['region' => 'Zürich']);

            try {
                $client->readResource('file:///missing');
                $error = null;
            } catch (McpError $caught) {
                $error = $caught;
            }

            $version = $client->protocolVersion();
            $client->close();

            return [$version, $result, $error];
        });

        $this->assertSame('2026-07-28', $version);
        $this->assertSame(['content' => [['type' => 'text', 'text' => 'done']]], $result);
        $this->assertInstanceOf(McpError::class, $error);
        $this->assertSame(-32602, $error->rpcCode);
        $this->assertSame('Unknown resource', $error->getMessage());
        $this->assertNull($transport->sessionId());

        // No GET stream, no session to delete, no handshake notification.
        $this->assertSame(['initialize', 'server/discover', 'tools/list', 'tools/call', 'resources/read'], $this->requestMethods());
        $initialize = $this->server->requests[0];
        $stateless = array_slice($this->server->requests, 1);
        $this->assertArrayNotHasKey('mcp-method', $initialize['headers']);

        foreach ($stateless as $entry) {
            $this->assertSame('2026-07-28', $entry['headers']['mcp-protocol-version'] ?? null);
            $this->assertSame($entry['body']['method'], $entry['headers']['mcp-method'] ?? null);
            $this->assertArrayNotHasKey('mcp-session-id', $entry['headers']);
        }

        $call = $this->server->requests[3]['headers'];
        $this->assertSame('deploy', $call['mcp-name'] ?? null);
        $this->assertSame('=?base64?WsO8cmljaA==?=', $call['mcp-param-region'] ?? null);
        $this->assertSame('file:///missing', $this->server->requests[4]['headers']['mcp-name'] ?? null);
    }

    public function testDropsTheSessionOfAnInitializeAnsweredWithTheStatelessRevision(): void
    {
        $this->stateless(function ($connection, string $method, array $headers, ?array $body): bool {
            if (($body['method'] ?? null) !== 'initialize') {
                return false;
            }

            $this->server->respond($connection, 200, ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'session-1'], (string) json_encode([
                'jsonrpc' => '2.0',
                'id' => $body['id'],
                'result' => ['protocolVersion' => '2026-07-28', 'capabilities' => new \stdClass(), 'serverInfo' => ['name' => 's', 'version' => '1']],
            ]));

            return true;
        });
        $client = new McpClient('http-test', '1.0.0');

        Async::run(function () use ($client): void {
            $client->connect($this->transport());
            $client->listTools();
            $client->close();
        });

        $this->assertSame(['initialize', 'server/discover', 'tools/list'], $this->requestMethods());

        foreach (array_slice($this->server->requests, 1) as $entry) {
            $this->assertArrayNotHasKey('mcp-session-id', $entry['headers']);
        }
    }

    public function testReportsASignInAStatelessServerRequiresAfterRejectingInitialize(): void
    {
        $this->server->route = function ($connection, string $method, array $headers, ?array $body): bool {
            if (($body['method'] ?? null) === 'initialize') {
                $this->server->respond($connection, 400, ['Content-Type' => 'application/json'], (string) json_encode([
                    'jsonrpc' => '2.0',
                    'id' => $body['id'],
                    'error' => ['code' => -32020, 'message' => 'Missing MCP-Protocol-Version header'],
                ]));

                return true;
            }

            $this->server->respond($connection, 401, ['WWW-Authenticate' => 'Bearer resource_metadata="https://example.com/meta"'], '');

            return true;
        };

        try {
            Async::run(fn () => (new McpClient('http-test', '1.0.0'))->connect($this->transport()));
            $this->fail('expected a sign-in to be required');
        } catch (McpAuthRequiredError $error) {
            $this->assertSame(401, $error->status);
        }
    }

    public function testKeepsASubscriptionOnItsResponseStreamAndEndsItByClosingTheStream(): void
    {
        $streamClosed = false;
        $this->stateless(static function ($connection, string $method, array $headers, ?array $body) use (&$streamClosed): bool {
            if (($body['method'] ?? null) !== 'subscriptions/listen') {
                return false;
            }

            $meta = ['io.modelcontextprotocol/subscriptionId' => $body['id']];
            $ack = ['jsonrpc' => '2.0', 'method' => 'notifications/subscriptions/acknowledged', 'params' => ['_meta' => $meta, 'notifications' => ['toolsListChanged' => true]]];
            $changed = ['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed', 'params' => ['_meta' => $meta]];
            self::sse($connection, 'data: ' . json_encode($ack) . "\n\ndata: " . json_encode($changed) . "\n\n", false);
            self::watchClose($connection, static function () use (&$streamClosed): void {
                $streamClosed = true;
            });

            return true;
        });
        $client = new McpClient('http-test', '1.0.0');
        $changes = 0;
        $client->onNotification('notifications/tools/list_changed', static function () use (&$changes): void {
            $changes++;
        });

        Async::run(function () use ($client, &$changes, &$streamClosed): void {
            $client->connect($this->transport());
            $subscription = $client->listen(['toolsListChanged' => true]);
            self::waitFor(static function () use (&$changes): bool {
                return $changes === 1;
            });
            $this->assertSame(1, $changes);
            $subscription->close();
            $subscription->closed->await();
            self::waitFor(static function () use (&$streamClosed): bool {
                return $streamClosed;
            });
            $this->assertTrue($streamClosed, 'the stream closed before the client did');
            $client->close();
        });

        $listen = array_values(array_filter($this->server->requests, static fn (array $r): bool => ($r['body']['method'] ?? null) === 'subscriptions/listen'));
        $this->assertSame('subscriptions/listen', $listen[0]['headers']['mcp-method'] ?? null);
        $this->assertNotContains('notifications/cancelled', $this->requestMethods());
    }

    public function testCancelsARequestByClosingItsResponseStreamAndDoesNotResumeStreams(): void
    {
        $closed = [];
        $this->stateless(static function ($connection, string $method, array $headers, ?array $body) use (&$closed): bool {
            if (($body['method'] ?? null) !== 'tools/call') {
                return false;
            }

            $name = (string) ($body['params']['name'] ?? '');

            if ($name === 'dropped') {
                // An event id would let a legacy client resume; this stream ends without an answer.
                self::sse($connection, "id: 1\nretry: 5\ndata:\n\n", true);

                return true;
            }

            self::sse($connection, ": waiting\n\n", false);
            self::watchClose($connection, static function () use (&$closed, $name): void {
                $closed[] = $name;
            });

            return true;
        });
        $client = new McpClient('http-test', '1.0.0');

        [$aborted, $dropped] = Async::run(function () use ($client, &$closed): array {
            $client->connect($this->transport());
            $controller = new AbortController();
            Loop::get()->delay(0.05, static fn () => $controller->abort('stop'));

            try {
                $client->callTool('wait', [], ['signal' => $controller->signal]);
                $aborted = 'no failure';
            } catch (McpAbortError $error) {
                $aborted = $error->getMessage();
            }

            self::waitFor(static function () use (&$closed): bool {
                return $closed !== [];
            });

            try {
                $client->callTool('dropped');
                $dropped = 'no failure';
            } catch (McpError $error) {
                $dropped = $error->getMessage();
            }

            $this->assertSame(['wait'], $closed, 'the stream closed before the client did');
            $client->close();

            return [$aborted, $dropped];
        });

        $this->assertSame('MCP request aborted', $aborted);
        $this->assertSame(['wait'], $closed);
        $this->assertSame('MCP response stream failed: stream ended without a response', $dropped);
        $this->assertNotContains('GET', $this->requestMethods());
        $this->assertNotContains('notifications/cancelled', $this->requestMethods());
    }
}

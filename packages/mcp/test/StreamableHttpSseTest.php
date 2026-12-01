<?php

declare(strict_types=1);

namespace Pig\Mcp\Test;

use Closure;
use Generator;
use PHPUnit\Framework\TestCase;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Ai\Http\Response;
use Pig\Ai\Http\ResponseBody;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Mcp\McpClient;
use Pig\Mcp\Protocol\McpError;
use Pig\Mcp\Transports\StreamableHttpTransport;

/**
 * How `StreamableHttpTransport` reads an SSE answer to `tools/call`, with the body handed over in
 * the chunks a test chooses — through an `HttpTransport` that answers from memory, so the chunk
 * boundaries are exactly where the test put them.
 */
final class StreamableHttpSseTest extends TestCase
{
    /** @var list<string> methods of every request sent, GETs as "GET" */
    private array $sent = [];

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> body chunks of the SSE answer to `tools/call`, `{id}` its request id */
    private array $chunks = [];

    public int $closedBodies = 0;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
    }

    public function testAStreamedResponseEchoingTheRequestIdAsAStringAnswersTheRequest(): void
    {
        // Upstream #12205: a server that echoes id 1 as "1". Before, the stream counted as
        // unanswered: resumed with GET, then failed with a synthetic error for a request the
        // client had already resolved.
        $this->chunks = ["id: e1\nretry: 5\ndata: " . self::answerWith('"{id}"', 'hello') . "\n\n"];

        $result = $this->callTool();

        $this->assertSame('hello', $result['content'][0]['text']);
        $this->assertSame([], $this->errors);
        $this->assertNotContains('GET', $this->sent, 'no resumption');
    }

    public function testAnEventSplitAcrossChunksAtEveryLineEndingIsReadWhole(): void
    {
        foreach (["\n", "\r\n", "\r"] as $separator) {
            $text = "id: e1{$separator}data: " . self::answerWith('{id}', 'split') . "{$separator}{$separator}";
            $this->chunks = str_split($text, 7);
            $this->sent = $this->errors = [];
            Loop::reset();

            $this->assertSame('split', $this->callTool()['content'][0]['text'], json_encode($separator));
            $this->assertSame([], $this->errors);
        }
    }

    public function testAStreamThatEndsWithoutTheBlankLineStillAnswers(): void
    {
        // Upstream's `consumeSseStream` dispatches the event the stream ended on.
        $this->chunks = ['data: ' . self::answerWith('{id}', 'last')];

        $this->assertSame('last', $this->callTool()['content'][0]['text']);
    }

    public function testAnEventLargerThanTheLimitFailsTheRequestEvenInSmallChunks(): void
    {
        // Each chunk was measured on its own, so an event in many small chunks had no bound.
        $this->chunks = ['data: ', ...array_fill(0, 200, str_repeat('x', 16))];

        try {
            $this->callTool(maxMessageBytes: 256);
            $this->fail('expected the request to fail');
        } catch (McpError $error) {
            $this->assertSame('MCP response stream failed: MCP SSE event exceeds 256 bytes', $error->getMessage());
        }

        $this->assertSame(1, $this->closedBodies, 'the rest of the stream is not read');
    }

    public function testManyDataLinesWithoutABlankLineCountTowardTheLimit(): void
    {
        $this->chunks = array_fill(0, 100, "data: xxxxxxxx\n");

        $this->expectException(McpError::class);
        $this->expectExceptionMessage('MCP SSE event exceeds 256 bytes');

        $this->callTool(maxMessageBytes: 256);
    }

    public function testAnOversizedEventWithinOneChunkFailsTheRequest(): void
    {
        $this->chunks = ['data: ' . self::answerWith('{id}', str_repeat('y', 400)) . "\n\n"];

        $this->expectException(McpError::class);
        $this->expectExceptionMessage('MCP SSE event exceeds 256 bytes');

        $this->callTool(maxMessageBytes: 256);
    }

    public function testManySmallEventsInOneLargeChunkAreFine(): void
    {
        $note = 'data: ' . json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/message', 'params' => ['level' => 'info', 'data' => 'n']]) . "\n\n";
        $this->chunks = [str_repeat($note, 20) . 'data: ' . self::answerWith('{id}', 'ok') . "\n\n"];

        $this->assertSame('ok', $this->callTool(maxMessageBytes: 256)['content'][0]['text']);
    }

    /** @return array<string, mixed> */
    private function callTool(int $maxMessageBytes = StreamableHttpTransport::DEFAULT_MAX_MESSAGE_BYTES): array
    {
        $transport = new StreamableHttpTransport(
            'http://mcp.test/mcp',
            http: $this->http(),
            openGetStream: false,
            maxMessageBytes: $maxMessageBytes,
            reconnect: ['initialDelay' => 0.01, 'maxDelay' => 0.01, 'maxRetries' => 1],
        );
        $client = new McpClient('pig-test', '0.0');
        $client->onError(function (\Throwable $error): void {
            $this->errors[] = $error->getMessage();
        });

        return Async::run(static function () use ($client, $transport): array {
            $client->connect($transport);

            try {
                return $client->callTool('echo', [], ['timeout' => 2.0]);
            } finally {
                // Late errors (a synthetic one for a request already answered) land before close.
                Async::delay(0.05);
                $client->close();
            }
        });
    }

    private function http(): HttpTransport
    {
        return new class ($this) implements HttpTransport {
            public function __construct(private readonly StreamableHttpSseTest $test)
            {
            }

            public function send(Request $request, ?AbortSignal $signal = null): Response
            {
                return $this->test->answer($request);
            }
        };
    }

    /** @internal the scripted server */
    public function answer(Request $request): Response
    {
        $message = $request->body === null ? null : json_decode($request->body, true);
        $this->sent[] = $message['method'] ?? $request->method;

        if ($request->method !== 'POST' || !isset($message['id'])) {
            return self::response($request->method === 'POST' ? 202 : 405, [], ['']);
        }

        if ($message['method'] === 'initialize') {
            return self::response(200, ['content-type' => 'application/json'], [(string) json_encode([
                'jsonrpc' => '2.0',
                'id' => $message['id'],
                'result' => ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => new \stdClass()], 'serverInfo' => ['name' => 'fake', 'version' => '1']],
            ])]);
        }

        $id = (string) $message['id'];
        $chunks = array_map(static fn (string $chunk): string => str_replace('{id}', $id, $chunk), $this->chunks);

        return self::response(200, ['content-type' => 'text/event-stream'], $chunks, function (): void {
            $this->closedBodies++;
        });
    }

    private static function answerWith(string $id, string $text): string
    {
        return '{"jsonrpc":"2.0","id":' . $id . ',"result":{"content":[{"type":"text","text":' . json_encode($text) . '}]}}';
    }

    /**
     * @param array<string, string> $headers
     * @param list<string>          $chunks
     */
    private static function response(int $status, array $headers, array $chunks, ?Closure $onClose = null): Response
    {
        $body = new class ($chunks, $onClose) extends ResponseBody {
            private bool $closed = false;

            /** @param list<string> $chunks */
            public function __construct(private readonly array $chunks, private readonly ?Closure $onClose)
            {
            }

            #[\Override]
            public function getIterator(): Generator
            {
                foreach ($this->chunks as $chunk) {
                    if ($this->closed) {
                        return;
                    }

                    yield $chunk;
                }
            }

            #[\Override]
            public function close(): void
            {
                $this->closed = true;

                if ($this->onClose !== null) {
                    ($this->onClose)();
                }
            }
        };

        return new Response($status, 'OK', $headers, $body);
    }
}

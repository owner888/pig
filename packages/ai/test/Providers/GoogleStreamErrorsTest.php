<?php

declare(strict_types=1);

namespace Pig\Ai\Test\Providers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Context;
use Pig\Ai\Model;
use Pig\Ai\Pricing;
use Pig\Ai\Providers\Google;
use Pig\Ai\Providers\GoogleOptions;
use Pig\Ai\Providers\GoogleVertex;
use Pig\Ai\Providers\GoogleVertexOptions;
use Pig\Ai\StopReason;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\Retry;
use Pig\Ai\Utils\Transcript;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Test\CannedServer;

/**
 * Upstream #12330: a stream that ends without a finish reason says how many chunks it got and is
 * retried, while a prompt Google blocks (`promptFeedback` with no candidate and no finish reason)
 * is not. pig names the block in `GoogleShared::onChunk()`, its own rule, not with upstream's
 * `formatGooglePromptBlockError()` at the end of the stream.
 */
final class GoogleStreamErrorsTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function adapters(): iterable
    {
        yield 'Google Generative AI' => ['google', 'Google stream ended without a finish reason after receiving 0 chunks'];
        yield 'Google Vertex' => ['vertex', 'Google Vertex stream ended without a finish reason after receiving 0 chunks'];
    }

    #[DataProvider('adapters')]
    public function testABlockedPromptIsToldApartFromAnEmptyStream(string $adapter, string $emptyError): void
    {
        $feedback = ['blockReason' => 'PROHIBITED_CONTENT', 'safetyRatings' => [['category' => 'HARM_CATEGORY_SEXUALLY_EXPLICIT', 'probability' => 'HIGH']]];
        $blocked = $this->send($adapter, 'data: ' . json_encode(['promptFeedback' => $feedback]) . "\r\n\r\n");
        $empty = $this->send($adapter, '');

        self::assertSame(StopReason::Error, $blocked->stopReason);
        self::assertSame('Gemini refused the prompt: PROHIBITED_CONTENT', $blocked->errorMessage);
        self::assertFalse(Retry::isRetryableAssistantError($blocked));
        self::assertSame(StopReason::Error, $empty->stopReason);
        self::assertSame($emptyError, $empty->errorMessage);
        self::assertTrue(Retry::isRetryableAssistantError($empty));
    }

    private function send(string $adapter, string $body): AssistantMessage
    {
        $server = new CannedServer();
        $url = rtrim($server->start(["HTTP/1.1 200 OK\r\ncontent-type: text/event-stream\r\ncontent-length: " . strlen($body) . "\r\n\r\n{$body}"]), '/');
        $api = $adapter === 'google' ? Api::GoogleGenerativeAi : Api::GoogleVertex;
        $model = new Model('test-model', 'Test Model', $api, 'test-provider', $url, 10_000, 1_000, false, ['text'], new Pricing());
        $context = Transcript::normalizeContext(new Context([new UserMessage('hello')]));

        return Async::run(static function () use ($adapter, $model, $context): AssistantMessage {
            $stream = $adapter === 'google'
                ? (new Google())->stream($model, $context, new GoogleOptions(apiKey: 'test-key'))
                : (new GoogleVertex())->stream($model, $context, new GoogleVertexOptions(apiKey: 'test-key'));

            foreach ($stream as $ignored) {
            }

            return $stream->result()->await();
        });
    }
}

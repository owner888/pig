<?php

declare(strict_types=1);

namespace Pig\Ai\Test\Providers;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Context;
use Pig\Ai\Model;
use Pig\Ai\Pricing;
use Pig\Ai\Providers\OpenAiCompletions;
use Pig\Ai\Providers\OpenAiOptions;
use Pig\Ai\StopReason;
use Pig\Ai\ThinkingContent;
use Pig\Ai\Tool;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\TextContent;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\Transcript;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Test\CannedServer;

/**
 * Chat completions' reasoning replay data, streamed in and sent back: OpenRouter's
 * `reasoning_details` (upstream a9ee7a35, 7bfc1771) and GitHub Copilot's `reasoning_opaque`
 * (upstream #12505), and OpenRouter's `native_finish_reason` (upstream #11931, #12407).
 */
final class OpenAiCompletionsReasoningReplayTest extends TestCase
{
    private CannedServer $server;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        $this->server = new CannedServer();
    }

    // ---- reasoning_details ---------------------------------------------------------------

    public function testASignatureOnlyTextDeltaKeepsItsSignature(): void
    {
        // OpenRouter and Bifrost send Claude's final signature chunk as a `reasoning.text` with no
        // `text`; the validation dropped it, so the replayed reasoning was unsigned (upstream #9534).
        $message = $this->stream([
            ['choices' => [['delta' => ['reasoning' => 'hmm', 'reasoning_details' => [
                ['type' => 'reasoning.text', 'text' => 'hmm', 'format' => 'anthropic-claude-v1', 'index' => 0],
            ]]]]],
            ['choices' => [['delta' => ['reasoning_details' => [
                ['type' => 'reasoning.text', 'signature' => 'SIG', 'index' => 0],
            ]]]]],
            ['choices' => [['delta' => ['reasoning_details' => [
                ['type' => 'reasoning.text', 'text' => null, 'signature' => 'SIG2', 'index' => 1],
            ]]]]],
            ['choices' => [['delta' => ['content' => 'ok'], 'finish_reason' => 'stop']]],
        ]);

        $this->assertSame([
            ['type' => 'reasoning.text', 'text' => 'hmm', 'format' => 'anthropic-claude-v1', 'index' => 0, 'signature' => 'SIG'],
            ['type' => 'reasoning.text', 'text' => '', 'signature' => 'SIG2', 'index' => 1],
        ], json_decode((string) $this->thinking($message)->thinkingSignature, true));
    }

    public function testTextAndSummaryDeltasOfAnotherIndexStayTheirOwnEntry(): void
    {
        // Upstream #12615: two signed entries collapsed into one, keeping only the first signature.
        $message = $this->stream([
            ['choices' => [['delta' => ['reasoning_details' => [
                ['type' => 'reasoning.text', 'text' => 'one', 'signature' => 'S1', 'index' => 0],
                ['type' => 'reasoning.text', 'text' => 'two', 'signature' => 'S2', 'index' => 1],
                ['type' => 'reasoning.text', 'text' => '+', 'index' => 1],
                ['type' => 'reasoning.text', 'text' => '!'],
                ['type' => 'reasoning.summary', 'summary' => 'a', 'index' => 2],
                ['type' => 'reasoning.summary', 'summary' => 'b', 'index' => 3],
            ]]]]],
            ['choices' => [['delta' => ['content' => 'ok'], 'finish_reason' => 'stop']]],
        ]);

        $this->assertSame([
            ['type' => 'reasoning.text', 'text' => 'one', 'signature' => 'S1', 'index' => 0],
            ['type' => 'reasoning.text', 'text' => 'two+!', 'signature' => 'S2', 'index' => 1],
            ['type' => 'reasoning.summary', 'summary' => 'a', 'index' => 2],
            ['type' => 'reasoning.summary', 'summary' => 'b', 'index' => 3],
        ], json_decode((string) $this->thinking($message)->thinkingSignature, true));
    }

    public function testAStoredTextDetailWithoutTextIsStillNotADetail(): void
    {
        // The `text: ""` normalization is for the wire only: a stored list is validated as it is.
        $stored = [['type' => 'reasoning.text', 'signature' => 'SIG']];
        $body = $this->replay($this->assistant([new ThinkingContent('hmm', (string) json_encode($stored)), new TextContent('so')]));

        $this->assertArrayNotHasKey('reasoning_details', $body['messages'][1]);
    }

    // ---- reasoning_opaque ----------------------------------------------------------------

    public function testCopilotsOpaqueReasoningGoesBackWithTheTextItStreamedAfter(): void
    {
        $message = $this->stream([
            ['choices' => [['delta' => ['role' => 'assistant', 'reasoning_text' => 'Read the readme']]]],
            ['choices' => [['delta' => ['reasoning_text' => ' first.']]]],
            ['choices' => [['delta' => ['role' => 'assistant', 'reasoning_opaque' => 'opaque-1']]]],
            self::toolCallChunk('call_1'),
            ['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]],
        ]);

        $thinking = $this->thinking($message);
        $this->assertSame('Read the readme first.', $thinking->thinking);
        $this->assertSame('{"field":"reasoning_text","reasoning_opaque":"opaque-1"}', $thinking->thinkingSignature);

        $assistant = $this->replay($message)['messages'][1];
        $this->assertNull($assistant['content']);
        $this->assertSame('Read the readme first.', $assistant['reasoning_text']);
        $this->assertSame('opaque-1', $assistant['reasoning_opaque']);
    }

    public function testTheLatestOpaqueValueGoesBackWithTheTextAndFromTheSameChunk(): void
    {
        $message = $this->stream([
            ['choices' => [['delta' => ['reasoning_text' => 'Plan.', 'reasoning_opaque' => 'opaque-first']]]],
            ['choices' => [['delta' => ['reasoning_opaque' => 'opaque-second']]]],
            self::toolCallChunk('call_1'),
            ['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]],
        ]);

        $assistant = $this->replay($message)['messages'][1];
        $this->assertSame('Plan.', $assistant['reasoning_text']);
        $this->assertSame('opaque-second', $assistant['reasoning_opaque']);
    }

    public function testAnOpaqueValueWithoutTextGoesBackAlone(): void
    {
        $message = $this->stream([
            ['choices' => [['delta' => ['content' => 'Checking.', 'reasoning_opaque' => 'opaque-only']]]],
            self::toolCallChunk('call_1'),
            ['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]],
        ]);

        $this->assertSame(
            [ThinkingContent::class, TextContent::class, \Pig\Ai\ToolCall::class],
            array_map(static fn (object $block): string => $block::class, $message->content),
        );
        $this->assertSame('{"reasoning_opaque":"opaque-only"}', $this->thinking($message)->thinkingSignature);

        $assistant = $this->replay($message)['messages'][1];
        $this->assertSame('Checking.', $assistant['content']);
        $this->assertSame('opaque-only', $assistant['reasoning_opaque']);
        $this->assertArrayNotHasKey('reasoning_text', $assistant);
    }

    public function testReasoningDetailsWinOverAnOpaqueValue(): void
    {
        $detail = ['type' => 'reasoning.encrypted', 'id' => 'call_1', 'data' => 'encrypted'];
        $message = $this->stream([
            ['choices' => [['delta' => ['reasoning_text' => 'Plan.', 'reasoning_details' => [$detail]]]]],
            ['choices' => [['delta' => ['reasoning_opaque' => 'opaque-1']]]],
            self::toolCallChunk('call_1'),
            ['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]],
        ]);

        $assistant = $this->replay($message)['messages'][1];
        $this->assertSame([$detail], $assistant['reasoning_details']);
        $this->assertArrayNotHasKey('reasoning_opaque', $assistant);
        $this->assertArrayNotHasKey('reasoning_text', $assistant);
    }

    public function testAFailedStreamKeepsTheOpaqueValue(): void
    {
        $message = $this->stream([
            ['choices' => [['delta' => ['reasoning_text' => 'Plan.']]]],
            ['choices' => [['delta' => ['reasoning_opaque' => 'opaque-1']]]],
        ]);

        $this->assertSame(StopReason::Error, $message->stopReason);
        $this->assertStringContainsString('Stream ended without finish_reason', (string) $message->errorMessage);
        $this->assertSame('{"field":"reasoning_text","reasoning_opaque":"opaque-1"}', $this->thinking($message)->thinkingSignature);
    }

    public function testAnOpaqueValueIsNotSentToAnotherModel(): void
    {
        $message = $this->stream([
            ['choices' => [['delta' => ['reasoning_text' => 'Plan.']]]],
            ['choices' => [['delta' => ['reasoning_opaque' => 'opaque-1']]]],
            ['choices' => [['delta' => ['content' => 'Done.'], 'finish_reason' => 'stop']]],
        ]);
        $other = new AssistantMessage($message->content, $message->api, $message->provider, 'other-model', $message->usage, $message->stopReason);

        $assistant = $this->replay($other)['messages'][1];
        $this->assertSame('Done.', $assistant['content']);
        $this->assertArrayNotHasKey('reasoning_opaque', $assistant);
        $this->assertArrayNotHasKey('reasoning_text', $assistant);
    }

    public function testAStoredOpaqueSignatureIsReadOnlyInItsKnownShapes(): void
    {
        foreach (['{"reasoning_opaque":""}', '{"field":"content","reasoning_opaque":"o"}', '{not json', '{"field":null,"reasoning_opaque":"o"}'] as $signature) {
            $this->server = new CannedServer();
            $assistant = $this->replay($this->assistant([new ThinkingContent('hmm', $signature), new TextContent('so')]))['messages'][1];

            $this->assertSame(['role', 'content'], array_keys($assistant), $signature);
        }
    }

    // ---- OpenRouter native_finish_reason -------------------------------------------------

    public function testANativeReasonBehindASuccessfulStopIsRecordedWithoutChangingATurnWithText(): void
    {
        $message = $this->stream([
            ['choices' => [['delta' => ['content' => 'Done.']]]],
            ['choices' => [['delta' => [], 'finish_reason' => 'stop', 'native_finish_reason' => 'MALFORMED_RESPONSE']]],
        ], openRouter: true);

        $this->assertSame(StopReason::Stop, $message->stopReason);
        $this->assertSame('stop.MALFORMED_RESPONSE', $message->rawStopReason);
        $this->assertNull($message->errorMessage);
    }

    public function testAStopAfterReasoningOnlyWithAFailingNativeReasonIsAnEmptyResponseError(): void
    {
        $message = $this->stream([
            ['choices' => [['delta' => ['reasoning' => 'Let me think.']]]],
            ['choices' => [['delta' => [], 'finish_reason' => 'stop', 'native_finish_reason' => 'MALFORMED_RESPONSE']]],
        ], openRouter: true);

        $this->assertSame(StopReason::Error, $message->stopReason);
        $this->assertSame('stop.MALFORMED_RESPONSE', $message->rawStopReason);
        $this->assertSame('OpenRouter returned an empty response (native_finish_reason: MALFORMED_RESPONSE)', $message->errorMessage);
    }

    public function testMalformedResponseIsMatchedCaseInsensitivelyOnAWhitespaceOnlyStop(): void
    {
        $message = $this->stream([
            ['choices' => [['delta' => ['content' => '  ']]]],
            ['choices' => [['delta' => [], 'finish_reason' => 'stop', 'native_finish_reason' => 'malformed_response']]],
        ], openRouter: true);

        $this->assertSame(StopReason::Error, $message->stopReason);
    }

    public function testAnEmptyStopWithAnyOtherNativeReasonEndsQuietly(): void
    {
        // Only MALFORMED_RESPONSE is flagged; OTHER and SAFETY are not retried (upstream 4bd98dd6).
        foreach (['end_turn', 'OTHER', 'SAFETY'] as $native) {
            $this->server = new CannedServer();
            $message = $this->stream([
                ['choices' => [['delta' => [], 'finish_reason' => 'stop', 'native_finish_reason' => $native]]],
            ], openRouter: true);

            $this->assertSame(StopReason::Stop, $message->stopReason, $native);
            $this->assertSame("stop.{$native}", $message->rawStopReason);
            $this->assertNull($message->errorMessage);
        }
    }

    public function testATerminalToolCallRecordsItsNativeReason(): void
    {
        $message = $this->stream([
            self::toolCallChunk('call_1'),
            ['choices' => [['delta' => [], 'finish_reason' => 'tool_calls', 'native_finish_reason' => 'STOP']]],
        ], openRouter: true);

        $this->assertSame(StopReason::ToolUse, $message->stopReason);
        $this->assertSame('tool_calls.STOP', $message->rawStopReason);
    }

    public function testTheNativeReasonIsAddedToAnErrorAndKeptAcrossARepeatedFinishReason(): void
    {
        $message = $this->stream([
            ['choices' => [['delta' => [], 'finish_reason' => 'error', 'native_finish_reason' => 'MALFORMED_FUNCTION_CALL']]],
            ['choices' => [['delta' => [], 'finish_reason' => 'error']]],
        ], openRouter: true);

        $this->assertSame(StopReason::Error, $message->stopReason);
        $this->assertSame('error.MALFORMED_FUNCTION_CALL', $message->rawStopReason);
        $this->assertSame('Provider finish_reason: error (native_finish_reason: MALFORMED_FUNCTION_CALL)', $message->errorMessage);
    }

    public function testANativeReasonEqualToTheFinishReasonOrFromAnotherProviderIsNotRecorded(): void
    {
        $message = $this->stream([
            ['choices' => [['delta' => [], 'finish_reason' => 'stop', 'native_finish_reason' => 'stop']]],
        ], openRouter: true);
        $this->assertSame('stop', $message->rawStopReason);

        $this->server = new CannedServer();
        $message = $this->stream([
            ['choices' => [['delta' => [], 'finish_reason' => 'stop', 'native_finish_reason' => 'MALFORMED_RESPONSE']]],
        ]);
        $this->assertSame('stop', $message->rawStopReason);
        $this->assertSame(StopReason::Stop, $message->stopReason);
    }

    // ---- scaffolding ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function toolCallChunk(string $id): array
    {
        return ['choices' => [['delta' => ['tool_calls' => [
            ['index' => 0, 'id' => $id, 'type' => 'function', 'function' => ['name' => 'read', 'arguments' => '{"path":"README.md"}']],
        ]]]]];
    }

    private function thinking(AssistantMessage $message): ThinkingContent
    {
        $thinking = $message->content[0];
        $this->assertInstanceOf(ThinkingContent::class, $thinking);

        return $thinking;
    }

    /** @param list<mixed> $content */
    private function assistant(array $content): AssistantMessage
    {
        return new AssistantMessage($content, Api::OpenAiCompletions, 'test-provider', 'test-model', new \Pig\Ai\Usage(), StopReason::Stop);
    }

    /** @param list<array<string, mixed>> $chunks */
    private function stream(array $chunks, bool $openRouter = false): AssistantMessage
    {
        $url = $this->serve($chunks);
        $model = $this->model($url, $openRouter);

        return Async::run(function () use ($model): AssistantMessage {
            $stream = (new OpenAiCompletions())->stream(
                $model,
                Transcript::normalizeContext(new Context([new UserMessage('hi')], null, [self::readTool()])),
                new OpenAiOptions(apiKey: 'test-key'),
            );

            foreach ($stream as $ignored) {
            }

            return $stream->result()->await();
        });
    }

    /**
     * Sends a conversation with this assistant turn in it — and a result for each of its calls —
     * and returns the request body.
     *
     * @return array<string, mixed>
     */
    private function replay(AssistantMessage $message): array
    {
        $this->server = new CannedServer();
        $url = $this->serve([['choices' => [['delta' => ['content' => 'ok'], 'finish_reason' => 'stop']]]]);
        $messages = [new UserMessage('hi'), $message];

        foreach ($message->content as $block) {
            if ($block instanceof \Pig\Ai\ToolCall) {
                $messages[] = new ToolResultMessage($block->id, $block->name, [new TextContent('contents')]);
            }
        }

        $messages[] = new UserMessage('go on');
        $model = $this->model($url);

        Async::run(function () use ($model, $messages): void {
            $stream = (new OpenAiCompletions())->stream(
                $model,
                Transcript::normalizeContext(new Context($messages, null, [self::readTool()])),
                new OpenAiOptions(apiKey: 'test-key'),
            );

            foreach ($stream as $ignored) {
            }
        });

        return $this->server->receivedJson();
    }

    private static function readTool(): Tool
    {
        return new Tool('read', 'Read a file', ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]]);
    }

    private function model(string $url, bool $openRouter = false): Model
    {
        return new Model(
            'test-model',
            'Test Model',
            Api::OpenAiCompletions,
            $openRouter ? 'openrouter' : 'test-provider',
            rtrim($url, '/'),
            128_000,
            16_384,
            true,
            ['text'],
            new Pricing(input: 1.0, output: 2.0),
        );
    }

    /** @param list<array<string, mixed>> $chunks */
    private function serve(array $chunks): string
    {
        $pieces = ["HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nTransfer-Encoding: chunked\r\n\r\n"];

        foreach ($chunks as $chunk) {
            $body = 'data: ' . json_encode($chunk) . "\n\n";
            $pieces[] = sprintf("%x\r\n%s\r\n", strlen($body), $body);
        }

        $pieces[] = "0\r\n\r\n";

        return $this->server->start($pieces);
    }
}

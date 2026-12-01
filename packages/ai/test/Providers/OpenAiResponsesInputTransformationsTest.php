<?php

declare(strict_types=1);

namespace Pig\Ai\Test\Providers;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Context;
use Pig\Ai\Model;
use Pig\Ai\Providers\AssistantMessageBuilder;
use Pig\Ai\Providers\OpenAiCodexResponses;
use Pig\Ai\Providers\OpenAiCodexResponsesOptions;
use Pig\Ai\Providers\OpenAiResponsesShared;
use Pig\Ai\StopReason;
use Pig\Ai\Stream;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\AssistantMessageEventStream;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Test\WebSocketServer;

/**
 * Upstream 03de604b: the replayed reasoning items the Responses API reports it withheld from the
 * model (`input_transformations`), recorded as an `openai_input_transformations` diagnostic, with
 * `turn_boundary` removals left out.
 */
final class OpenAiResponsesInputTransformationsTest extends TestCase
{
    private const array PREFIX_MISMATCH = ['type' => 'reasoning', 'id' => 'rs_edited', 'action' => 'removed', 'reason' => 'prefix_mismatch'];
    private const array ORGANIZATION_MISMATCH = ['type' => 'reasoning', 'id' => 'rs_org', 'action' => 'removed', 'reason' => 'organization_mismatch'];
    private const array TURN_BOUNDARY = ['type' => 'reasoning', 'id' => 'rs_old_turn', 'action' => 'removed', 'reason' => 'turn_boundary'];

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
    }

    public function testRemovedReasoningItemsAreRecordedWithTheirReasons(): void
    {
        $message = self::process([self::PREFIX_MISMATCH, self::TURN_BOUNDARY, self::ORGANIZATION_MISMATCH]);

        self::assertSame(StopReason::Stop, $message->stopReason);
        self::assertCount(1, $message->diagnostics ?? []);
        self::assertSame('openai_input_transformations', $message->diagnostics[0]->type);
        self::assertSame(['transformations' => [self::PREFIX_MISMATCH, self::ORGANIZATION_MISMATCH]], $message->diagnostics[0]->details);
    }

    public function testRemovalsOnAnIncompleteResponseAndUnknownReasonsAreRecorded(): void
    {
        $message = self::process([self::PREFIX_MISMATCH], 'incomplete');
        self::assertSame(StopReason::Length, $message->stopReason);
        self::assertSame(['transformations' => [self::PREFIX_MISMATCH]], $message->diagnostics[0]->details ?? null);

        $future = ['type' => 'reasoning', 'id' => 'rs_future', 'action' => 'removed', 'reason' => 'future_reason'];
        self::assertSame(['transformations' => [$future]], self::process([$future])->diagnostics[0]->details ?? null);
    }

    public function testTurnBoundariesOtherTransformationsAndMalformedReportsAreIgnored(): void
    {
        // Models before GPT-5.6 report every earlier turn's reasoning as a turn boundary on each request.
        $reports = [
            null,
            [],
            [self::TURN_BOUNDARY, self::TURN_BOUNDARY],
            ['malformed' => true],
            [null, 'rs_text', ['type' => 'message', 'id' => 'msg_1', 'action' => 'removed', 'reason' => 'prefix_mismatch']],
            [['type' => 'reasoning', 'id' => 'rs_changed', 'action' => 'changed', 'reason' => 'prefix_mismatch']],
        ];

        foreach ($reports as $report) {
            $message = self::process($report);
            self::assertSame(StopReason::Stop, $message->stopReason, (string) json_encode($report));
            self::assertNull($message->diagnostics, (string) json_encode($report));
        }

        self::assertNull(self::process(null, omit: true)->diagnostics);
    }

    public function testCodexRemovalsInResponseDoneAreRecorded(): void
    {
        $terminal = ['type' => 'response.done', 'response' => ['id' => 'resp_codex', 'status' => 'completed', 'output' => [], 'input_transformations' => [self::PREFIX_MISMATCH, self::TURN_BOUNDARY]]];
        $server = new WebSocketServer();

        try {
            $base = $server->start(static fn (): null => null, static fn (array $request): array => [
                200,
                ['content-type' => 'text/event-stream'],
                'data: ' . json_encode($terminal) . "\n\n",
            ]);
            $payload = base64_encode((string) json_encode(['https://api.openai.com/auth' => ['chatgpt_account_id' => 'acc_test']]));
            $model = new Model('gpt-6.2-sol', 'GPT-6.2 Sol', Api::OpenAiCodexResponses, 'openai-codex', "{$base}/backend-api", 272000, 128000, true);
            $message = Async::run(static function () use ($model, $payload): AssistantMessage {
                $stream = Stream::start($model, new Context([new UserMessage('Hello')]), new OpenAiCodexResponsesOptions(apiKey: "aaa.{$payload}.bbb", transport: 'sse'));

                foreach ($stream as $ignored) {
                }

                return $stream->result()->await();
            });
        } finally {
            OpenAiCodexResponses::closeWebSocketSessions();
            $server->stop();
        }

        self::assertSame(StopReason::Stop, $message->stopReason, (string) $message->errorMessage);
        self::assertSame('openai_input_transformations', $message->diagnostics[0]->type ?? null);
        self::assertSame(['transformations' => [self::PREFIX_MISMATCH]], $message->diagnostics[0]->details);
    }

    /** One terminal response event carrying `$transformations`, through the shared stream processor. */
    private static function process(mixed $transformations, string $status = 'completed', bool $omit = false): AssistantMessage
    {
        $model = new Model('gpt-6.2-sol', 'GPT-6.2 Sol', Api::OpenAiResponses, 'openai', 'https://api.openai.com/v1', 272000, 128000, true);
        $response = [
            'id' => 'resp_transformations',
            'status' => $status,
            'output' => [],
            ...($status === 'incomplete' ? ['incomplete_details' => ['reason' => 'max_output_tokens']] : []),
            ...($omit ? [] : ['input_transformations' => $transformations]),
        ];
        $builder = new AssistantMessageBuilder($model);
        OpenAiResponsesShared::processResponsesStream(
            [['type' => $status === 'incomplete' ? 'response.incomplete' : 'response.completed', 'sequence_number' => 0, 'response' => $response]],
            $builder,
            new AssistantMessageEventStream(),
            $model,
        );

        return $builder->snapshot();
    }
}

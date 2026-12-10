<?php

declare(strict_types=1);

namespace Pig\Ai\Test\Providers;

use Generator;
use PHPUnit\Framework\TestCase;
use Pig\Ai\Context;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Ai\Http\Response;
use Pig\Ai\Http\ResponseBody;
use Pig\Ai\Models;
use Pig\Ai\Providers\GoogleInteractions;
use Pig\Ai\Providers\GoogleInteractionsErrors;
use Pig\Ai\Providers\GoogleInteractionsOptions;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\ThinkingContent;
use Pig\Ai\Tool;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\Transcript;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\Async\Loop;

/** Upstream's `google-interactions` tests (pi-ai 1.9.0): the request, the step stream, the errors. */
final class GoogleInteractionsTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
    }

    /** @param list<array{int, array<string, string>, string}> $answers */
    private static function transport(array $answers, ?array &$sent = null): HttpTransport
    {
        $sent = [];

        return new class ($answers, $sent) implements HttpTransport {
            /** @param list<array{int, array<string, string>, string}> $answers */
            public function __construct(private array $answers, private ?array &$sent)
            {
            }

            public function send(Request $request, ?AbortSignal $signal = null): Response
            {
                $this->sent[] = $request;
                [$status, $headers, $body] = array_shift($this->answers) ?? [500, [], 'no more answers'];

                return new Response($status, 'Status', $headers, new class ($body) extends ResponseBody {
                    public function __construct(private readonly string $body)
                    {
                    }

                    public function getIterator(): Generator
                    {
                        yield $this->body;
                    }

                    public function close(): void
                    {
                    }
                });
            }
        };
    }

    private static function sse(array ...$events): string
    {
        return implode('', array_map(static fn (array $event): string => 'data: ' . json_encode($event) . "\n\n", $events)) . "data: [DONE]\n\n";
    }

    public function testTheConversationGoesOutAsTypedSteps(): void
    {
        $model = Models::find('google-ai-ultra', 'gemini-4-neon');
        $this->assertNotNull($model);
        $context = Transcript::normalizeContext(new Context(
            [
                new UserMessage('hi'),
                new \Pig\Ai\AssistantMessage([new TextContent('calling'), new ToolCall('c1', 'read', ['path' => 'a'])], $model->api, $model->provider, 'other-model', new \Pig\Ai\Usage(), StopReason::ToolUse),
                new ToolResultMessage('c1', 'read', [new TextContent('contents')], true),
            ],
            'be brief',
            [new Tool('read', 'Read a file', ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]])],
        ));

        $request = GoogleInteractions::buildRequest($model, $context, new GoogleInteractionsOptions(maxTokens: 100, toolChoice: 'auto', thinkingLevel: 'high'));

        $this->assertSame('gemini-4-neon', $request['model']);
        $this->assertFalse($request['store']);
        $this->assertSame('be brief', $request['system_instruction']);
        $this->assertSame(['thinking_level' => 'high', 'thinking_summaries' => 'auto', 'max_output_tokens' => 100, 'tool_choice' => 'auto'], $request['generation_config']);
        $this->assertSame('function', $request['tools'][0]['type']);
        $this->assertSame(['type' => 'user_input', 'content' => [['type' => 'text', 'text' => 'hi']]], $request['input'][0]);
        $this->assertSame('model_output', $request['input'][1]['type']);
        // "Gemini rejects function calls of the current turn without a signed thought step before them."
        $this->assertSame(['type' => 'thought', 'signature' => GoogleInteractions::SKIP_THOUGHT_SIGNATURE], $request['input'][2]);
        $this->assertSame(['type' => 'function_call', 'id' => 'c1', 'name' => 'read', 'arguments' => ['path' => 'a']], $request['input'][3]);
        $this->assertSame(['type' => 'function_result', 'call_id' => 'c1', 'name' => 'read', 'result' => 'contents', 'is_error' => true], $request['input'][4]);
    }

    public function testTheStepStreamBecomesTheAnswer(): void
    {
        $model = Models::find('google-ai-ultra', 'gemini-4-neon');
        $body = self::sse(
            ['event_type' => 'step.start', 'index' => 0, 'step' => ['type' => 'thought']],
            ['event_type' => 'step.delta', 'index' => 0, 'delta' => ['type' => 'thought_summary', 'content' => ['type' => 'text', 'text' => 'pondering']]],
            ['event_type' => 'step.delta', 'index' => 0, 'delta' => ['type' => 'thought_signature', 'signature' => 'sig']],
            ['event_type' => 'step.stop', 'index' => 0],
            ['event_type' => 'step.start', 'index' => 1, 'step' => ['type' => 'model_output']],
            ['event_type' => 'step.delta', 'index' => 1, 'delta' => ['type' => 'text', 'text' => 'Hello']],
            ['event_type' => 'step.stop', 'index' => 1],
            ['event_type' => 'step.start', 'index' => 2, 'step' => ['type' => 'function_call', 'id' => 'c1', 'name' => 'read']],
            ['event_type' => 'step.delta', 'index' => 2, 'delta' => ['type' => 'arguments_delta', 'arguments' => '{"path":']],
            ['event_type' => 'step.delta', 'index' => 2, 'delta' => ['type' => 'arguments_delta', 'arguments' => '"a"}']],
            ['event_type' => 'step.stop', 'index' => 2],
            ['event_type' => 'interaction.completed', 'interaction' => ['id' => 'int-1', 'status' => 'requires_action', 'usage' => ['total_input_tokens' => 100, 'total_cached_tokens' => 40, 'total_output_tokens' => 10, 'total_thought_tokens' => 5, 'total_tokens' => 115]]],
        );
        $transport = self::transport([[200, ['content-type' => 'text/event-stream'], $body]], $sent);

        $message = Async::run(static fn () => (new GoogleInteractions($transport))->stream($model, Transcript::normalizeContext(new Context([new UserMessage('hi')])), new GoogleInteractionsOptions(apiKey: 'token'))->result()->await());

        $this->assertSame(StopReason::ToolUse, $message->stopReason, (string) $message->errorMessage);
        $this->assertSame('int-1', $message->responseId);
        $this->assertInstanceOf(ThinkingContent::class, $message->content[0]);
        $this->assertSame(['pondering', 'sig'], [$message->content[0]->thinking, $message->content[0]->thinkingSignature]);
        $this->assertSame('Hello', $message->content[1]->text);
        $this->assertSame(['path' => 'a'], $message->content[2]->arguments);
        $this->assertSame([60, 15, 40, 5], [$message->usage->input, $message->usage->output, $message->usage->cacheRead, $message->usage->reasoning]);
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/interactions:createPerUserQuota', $sent[0]->url);
        $this->assertSame('Bearer token', $sent[0]->headers['Authorization']);
    }

    public function testAStreamWithoutTheCompletionIsAnInterruptedTurn(): void
    {
        $model = Models::find('google-ai-ultra', 'gemini-4-neon');
        $transport = self::transport([[200, [], self::sse(['event_type' => 'step.start', 'index' => 0, 'step' => ['type' => 'model_output']])]]);

        $message = Async::run(static fn () => (new GoogleInteractions($transport))->stream($model, Transcript::normalizeContext(new Context([new UserMessage('hi')])), new GoogleInteractionsOptions(apiKey: 'token'))->result()->await());

        $this->assertSame(StopReason::Error, $message->stopReason);
        $this->assertSame('Google stream ended before interaction.completed', $message->errorMessage);
    }

    public function testTheMonthlyAllowanceFailsAtOnceWithGooglesWordsAndTheResetTime(): void
    {
        $body = json_encode(['error' => ['message' => "You've reached your monthly Google AI Ultra allowance in third-party apps."]]);
        $error = GoogleInteractionsErrors::classify(429, ['retry-after' => '18000'], (string) $body, 'gemini-4-neon');

        $this->assertTrue($error['final']);
        $this->assertSame("429 You've reached your monthly Google AI Ultra allowance in third-party apps. Resets in 5h 0m. Learn more: https://ai.dev/connect", $error['message']);

        $perMinute = GoogleInteractionsErrors::classify(429, ['retry-after' => '30'], '{"error":{"message":"Too many requests"}}', 'gemini-4-neon');
        $this->assertFalse($perMinute['final'], 'a per-minute limit is retried');

        $notOnPlan = GoogleInteractionsErrors::classify(429, [], '{"error":{"message":"Quota","details":[{"@type":"type.googleapis.com/google.rpc.QuotaFailure","violations":[{"quotaId":"X","quotaValue":"0"}]}]}}', 'gemini-4-carbon');
        $this->assertSame([true, '429 Quota gemini-4-carbon is not available on the Google AI Ultra plan. Choose another model.'], [$notOnPlan['final'], $notOnPlan['message']]);

        $this->assertSame('401 expired Run /login to sign in again.', GoogleInteractionsErrors::classify(401, [], '[{"error":{"message":"expired"}}]', 'm')['message']);
        $this->assertSame('12d 4h', GoogleInteractionsErrors::formatDuration(12 * 86400 + 4 * 3600));
    }
}

<?php

declare(strict_types=1);

namespace Pig\Ai\Test\Providers;

use Closure;
use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Context;
use Pig\Ai\Model;
use Pig\Ai\OpenAiCompat;
use Pig\Ai\Providers\OpenAiCodexResponses;
use Pig\Ai\Providers\OpenAiCodexResponsesOptions;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\Stream;
use Pig\Ai\UserMessage;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Test\WebSocketServer;

/**
 * Upstream #12269 and #12361 on the Codex backend: a thinking level change goes out as a
 * `configuration_update` input item, so it no longer invalidates the prompt cache, the request's
 * `reasoning.effort` is the first level the transcript sets, and
 * `maxTokens` goes out as `max_output_tokens`, which was dropped.
 */
final class OpenAiCodexEffortTest extends TestCase
{
    /** A token whose payload names account `acc_123`, as the recordings use. */
    private const string TOKEN = 'eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCJ9.eyJodHRwczovL2FwaS5vcGVuYWkuY29tL2F1dGgiOnsiY2hhdGdwdF9hY2NvdW50X2lkIjoiYWNjXzEyMyJ9LCJleHAiOjF9.sig';

    private WebSocketServer $server;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        OpenAiCodexResponses::closeWebSocketSessions();
        OpenAiCodexResponses::resetWebSocketDebugStats();
        $this->server = new WebSocketServer();
    }

    #[\Override]
    protected function tearDown(): void
    {
        OpenAiCodexResponses::closeWebSocketSessions();
        OpenAiCodexResponses::resetWebSocketDebugStats();
        $this->server->stop();
    }

    /** Regressions for upstream #12269 (cache preservation) and #12361 (request-level starting effort). */
    public function testTheInitialRequestEffortIsRebuiltAndOnlyLevelChangesAreItems(): void
    {
        $base = $this->server->start(static fn (): null => null, self::sse());
        $model = self::model($base, 'gpt-6.2-sol', new OpenAiCompat(supportsMidConvoEffort: true));
        $messages = [];

        foreach (['high', 'high', 'low', 'low'] as $effort) {
            $messages[] = new UserMessage('Again');
            $reply = $this->send($model, $messages, new OpenAiCodexResponsesOptions(apiKey: self::TOKEN, transport: 'sse', reasoningEffort: $effort));
            self::assertSame($effort, $reply->providerThinkingLevel);
            $messages[] = $reply;
        }

        $bodies = $this->bodies();
        self::assertSame(array_fill(0, 4, ['effort' => 'high', 'summary' => 'auto']), array_column($bodies, 'reasoning'));
        self::assertSame([
            ['user'],
            ['user', 'assistant', 'user'],
            ['user', 'assistant', 'user', 'assistant', 'user', 'configuration_update:low'],
            ['user', 'assistant', 'user', 'assistant', 'user', 'configuration_update:low', 'assistant', 'user'],
        ], array_map(self::summarize(...), $bodies));
    }

    public function testOnlyRetainedRepliesOfTheRequestedModelSetTheBaseline(): void
    {
        $base = $this->server->start(static fn (): null => null, self::sse());
        $model = self::model($base, 'gpt-6-sol', new OpenAiCompat(supportsMidConvoEffort: true));
        $other = self::model($base, 'gpt-6-luna', new OpenAiCompat(supportsMidConvoEffort: true));
        $user = new UserMessage('Again');
        $first = $this->send($other, [$user], new OpenAiCodexResponsesOptions(apiKey: self::TOKEN, transport: 'sse', reasoningEffort: 'low'));
        $history = [$user, $first, $user];
        $second = $this->send($model, $history, new OpenAiCodexResponsesOptions(apiKey: self::TOKEN, transport: 'sse', reasoningEffort: 'high'));

        // Resumed from the history, then compaction dropping both replies.
        foreach ([[...$history, $second, $user], [$user]] as $messages) {
            $this->send($model, $messages, new OpenAiCodexResponsesOptions(apiKey: self::TOKEN, transport: 'sse', reasoningEffort: 'low'));
        }

        self::assertSame(
            array_map(static fn (string $effort): array => ['effort' => $effort, 'summary' => 'auto'], ['low', 'high', 'high', 'low']),
            array_column($this->bodies(), 'reasoning'),
        );
    }

    public function testOffAnOmittedLevelIsTheRequestBaseline(): void
    {
        $base = $this->server->start(static fn (): null => null, self::sse());
        $model = new Model('gpt-6-sol', 'gpt-6-sol', Api::OpenAiCodexResponses, 'openai-codex', "{$base}/backend-api", 400000, 128000, true, compat: new OpenAiCompat(supportsMidConvoEffort: true), thinkingLevelMap: ['off' => 'none']);
        $message = $this->send($model, [new UserMessage('Say hello')], new SimpleStreamOptions(apiKey: self::TOKEN, transport: 'sse'));

        self::assertSame('none', $message->providerThinkingLevel);
        [$body] = $this->bodies();
        self::assertSame(['effort' => 'none', 'summary' => 'auto'], $body['reasoning']);
        self::assertSame(['user'], self::summarize($body));
    }

    public function testWithoutSupportsMidConvoEffortTheLevelIsTheRequestsEffort(): void
    {
        $base = $this->server->start(static fn (): null => null, self::sse());
        $message = $this->send(self::model($base, 'gpt-5.6-sol'), [new UserMessage('Say hello')], new OpenAiCodexResponsesOptions(apiKey: self::TOKEN, transport: 'sse', reasoningEffort: 'high'));

        self::assertNull($message->providerThinkingLevel);
        [$body] = $this->bodies();
        self::assertSame(['effort' => 'high', 'summary' => 'auto'], $body['reasoning']);
        self::assertSame(['user'], self::summarize($body));
    }

    public function testMaxTokensIsSentAsMaxOutputTokensUnlessTheModelOptsOut(): void
    {
        $base = $this->server->start(static fn (): null => null, self::sse());
        $messages = [new UserMessage('Say hello')];

        $this->send(self::model($base, 'gpt-6.2-sol'), $messages, new SimpleStreamOptions(apiKey: self::TOKEN, transport: 'sse', maxTokens: 5000));
        $this->send(self::model($base, 'gpt-6.2-sol'), $messages, new OpenAiCodexResponsesOptions(apiKey: self::TOKEN, transport: 'sse', maxTokens: 4));
        $this->send(self::model($base, 'gpt-6.2-sol', new OpenAiCompat(supportsMaxOutputTokens: false)), $messages, new OpenAiCodexResponsesOptions(apiKey: self::TOKEN, transport: 'sse', maxTokens: 5000));

        [$simple, $floor, $optedOut] = $this->bodies();
        self::assertSame(5000, $simple['max_output_tokens']);
        // The Responses API rejects max_output_tokens below 16.
        self::assertSame(16, $floor['max_output_tokens']);
        self::assertArrayNotHasKey('max_output_tokens', $optedOut);
    }

    public function testTheWebSocketKeepsSendingOnlyWhatIsNewWhenTheLevelChanges(): void
    {
        $turn = 0;
        $base = $this->server->start(static function (mixed $message, Closure $send) use (&$turn): void {
            $id = 'resp_' . ++$turn;

            foreach (self::events($id) as $event) {
                $send($event);
            }
        });
        $model = self::model($base, 'gpt-6.2-sol', new OpenAiCompat(supportsMidConvoEffort: true));
        $messages = [];

        foreach (['low', 'high', 'high'] as $i => $effort) {
            $messages[] = new UserMessage('Turn ' . ($i + 1));
            $messages[] = $this->send($model, $messages, new OpenAiCodexResponsesOptions(apiKey: self::TOKEN, sessionId: 'session-effort-deltas', reasoningEffort: $effort));
        }

        $bodies = $this->server->bodies();
        self::assertSame(array_fill(0, 3, ['effort' => 'low', 'summary' => 'auto']), array_column($bodies, 'reasoning'));
        self::assertSame([null, 'resp_1', 'resp_2'], array_map(static fn (array $body): ?string => $body['previous_response_id'] ?? null, $bodies));
        self::assertSame([
            ['user'],
            ['user', 'configuration_update:high'],
            ['user'],
        ], array_map(self::summarize(...), $bodies));
        $stats = OpenAiCodexResponses::webSocketDebugStats('session-effort-deltas');
        self::assertSame(1, $stats['fullContextRequests']);
        self::assertSame(2, $stats['deltaRequests']);
    }

    /** Upstream #12444: the context window clamp lowers `max_output_tokens` as the input grows. */
    public function testTheWebSocketKeepsTheContinuationWhenMaxOutputTokensChange(): void
    {
        $turn = 0;
        $base = $this->server->start(static function (mixed $message, Closure $send) use (&$turn): void {
            $id = 'resp_' . ++$turn;

            foreach (self::events($id) as $event) {
                $send($event);
            }
        });
        $model = self::model($base, 'gpt-6.2-sol');
        $messages = [];

        foreach ([9000, 8000, 7000] as $i => $maxTokens) {
            $messages[] = new UserMessage('Turn ' . ($i + 1));
            $messages[] = $this->send($model, $messages, new OpenAiCodexResponsesOptions(apiKey: self::TOKEN, sessionId: 'session-max-tokens', maxTokens: $maxTokens));
        }

        $bodies = $this->server->bodies();
        self::assertSame([9000, 8000, 7000], array_column($bodies, 'max_output_tokens'));
        self::assertSame([null, 'resp_1', 'resp_2'], array_map(static fn (array $body): ?string => $body['previous_response_id'] ?? null, $bodies));
        self::assertSame(2, OpenAiCodexResponses::webSocketDebugStats('session-max-tokens')['deltaRequests']);
    }

    private static function model(string $base, string $id, ?OpenAiCompat $compat = null): Model
    {
        return new Model($id, $id, Api::OpenAiCodexResponses, 'openai-codex', "{$base}/backend-api", 400000, 128000, true, compat: $compat);
    }

    /** @param list<UserMessage|AssistantMessage> $messages */
    private function send(Model $model, array $messages, OpenAiCodexResponsesOptions|SimpleStreamOptions $options): AssistantMessage
    {
        return Async::run(static function () use ($model, $messages, $options): AssistantMessage {
            $stream = $options instanceof SimpleStreamOptions
                ? Stream::simple($model, new Context($messages), $options)
                : Stream::start($model, new Context($messages), $options);

            foreach ($stream as $event) {
                // drained for the result
            }

            return $stream->result()->await();
        });
    }

    /** @return list<array<string, mixed>> the SSE requests' bodies */
    private function bodies(): array
    {
        return array_map(static fn (array $request): array => (array) json_decode($request['body'], true), $this->server->httpRequests);
    }

    /**
     * Input items as roles, with `configuration_update` items shown with their effort.
     *
     * @param array<string, mixed> $body
     * @return list<string>
     */
    private static function summarize(array $body): array
    {
        return array_map(
            static fn (array $item): string => ($item['type'] ?? null) === 'configuration_update'
                ? 'configuration_update:' . $item['reasoning']['effort']
                : (string) ($item['role'] ?? $item['type']),
            $body['input'] ?? [],
        );
    }

    /** @return list<array<string, mixed>> */
    private static function events(string $id): array
    {
        $item = ['type' => 'message', 'id' => "msg_{$id}", 'role' => 'assistant', 'status' => 'completed', 'content' => []];

        return [
            ['type' => 'response.created', 'response' => ['id' => $id]],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => $item],
            ['type' => 'response.output_text.delta', 'output_index' => 0, 'delta' => 'OK'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => [...$item, 'content' => [['type' => 'output_text', 'text' => 'OK']]]],
            ['type' => 'response.completed', 'response' => ['id' => $id, 'status' => 'completed', 'usage' => ['input_tokens' => 5, 'output_tokens' => 1, 'total_tokens' => 6]]],
        ];
    }

    private static function sse(): Closure
    {
        return static fn (array $request): array => [
            200,
            ['content-type' => 'text/event-stream'],
            implode('', array_map(static fn (array $event): string => 'data: ' . json_encode($event) . "\n\n", self::events('resp_sse'))),
        ];
    }
}

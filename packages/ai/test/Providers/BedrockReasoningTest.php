<?php

declare(strict_types=1);

namespace Pig\Ai\Test\Providers;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Context;
use Pig\Ai\Model;
use Pig\Ai\Models;
use Pig\Ai\Providers\Bedrock;
use Pig\Ai\Providers\BedrockOptions;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\ThinkingContent;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\Transcript;
use Pig\Async\Async;
use Pig\Async\Loop;
use RuntimeException;

/**
 * Upstream's `bedrock-thinking-payload.test.ts` "Bedrock flat reasoning_effort payload" (#12551) and
 * `bedrock-convert-messages.test.ts` "Bedrock reasoning replay" (#12555), on the catalogue's rows:
 * Kimi K3.1 and GLM-5.3 send the flat `reasoning_effort` their `thinkingLevelMap` maps the level to,
 * `off` included, and the Kimi K3 family does not get earlier reasoning back.
 *
 * The payload is caught in `onPayload`, which throws so nothing is sent.
 */
final class BedrockReasoningTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
    }

    public function testKimiAndGlmOfferModelsDevsEffortLevels(): void
    {
        $this->assertSame(['off', 'low', 'medium', 'high', 'xhigh', 'max'], self::row('us.moonshotai.kimi-k3.1')->supportedThinkingLevels());
        // "GLM 5.3 cannot turn thinking off."
        $this->assertSame(['low', 'medium', 'high', 'xhigh', 'max'], self::row('us.zai.glm-5.3')->supportedThinkingLevels());
    }

    public function testEachLevelIsSentAsAFlatReasoningEffort(): void
    {
        foreach (['low', 'medium', 'high', 'xhigh', 'max'] as $level) {
            $this->assertSame(['reasoning_effort' => $level], self::payload(self::row('us.moonshotai.kimi-k3.1'), $level)['additionalModelRequestFields'] ?? null, $level);
            $this->assertSame(['reasoning_effort' => $level], self::payload(self::row('us.zai.glm-5.3'), $level)['additionalModelRequestFields'] ?? null, $level);
        }
    }

    public function testOffIsSentWhereTheMapHasAWordForIt(): void
    {
        // "Off is sent too: without a value, models such as Kimi K3.1 reason at max."
        $this->assertSame(['reasoning_effort' => 'none'], self::payload(self::row('us.moonshotai.kimi-k3.1'), null)['additionalModelRequestFields'] ?? null);
        $this->assertNull(self::payload(self::row('us.zai.glm-5.3'), null)['additionalModelRequestFields'] ?? null);
    }

    public function testAModelWithNoMapSendsNoEffort(): void
    {
        // Nova and Grok land in the same branch but have no map: "they send nothing".
        $model = self::row('us.zai.glm-5.3');
        $bare = new Model($model->id, $model->name, $model->api, $model->provider, $model->baseUrl, $model->contextWindow, $model->maxTokens, true);

        $this->assertNull(self::payload($bare, 'high')['additionalModelRequestFields'] ?? null);
    }

    public function testEarlierReasoningIsReplayedByDefault(): void
    {
        $model = self::row('us.zai.glm-5.3');
        $this->assertNotFalse($model->compat?->supportsReasoningReplay ?? null);

        $this->assertSame(
            [['reasoningContent' => ['reasoningText' => ['text' => 'I should read it.']]], ['toolUse' => ['toolUseId' => 'tool-1', 'name' => 'read', 'input' => ['path' => 'a.txt']]]],
            self::payload($model, 'high', self::toolTurn($model))['messages'][1]['content'],
        );
    }

    public function testTheKimiK3FamilyIsNotSentEarlierReasoning(): void
    {
        foreach (['us.moonshotai.kimi-k3', 'us.moonshotai.kimi-k3.1', 'global.moonshotai.kimi-k3'] as $id) {
            $model = self::row($id);
            $this->assertFalse($model->compat?->supportsReasoningReplay, $id);

            $this->assertSame(
                [['toolUse' => ['toolUseId' => 'tool-1', 'name' => 'read', 'input' => ['path' => 'a.txt']]]],
                self::payload($model, 'high', self::toolTurn($model))['messages'][1]['content'],
                $id,
            );
        }
    }

    private static function row(string $id): Model
    {
        $model = Models::find(Models::AMAZON_BEDROCK, $id);
        self::assertNotNull($model, $id);

        return $model;
    }

    /** @return list<UserMessage|AssistantMessage|ToolResultMessage> */
    private static function toolTurn(Model $model): array
    {
        return [
            new UserMessage('Read the file', 1),
            new AssistantMessage(
                [new ThinkingContent('I should read it.'), new ToolCall('tool-1', 'read', ['path' => 'a.txt'])],
                Api::BedrockConverseStream,
                Models::AMAZON_BEDROCK,
                $model->id,
                new Usage(),
                StopReason::ToolUse,
                timestamp: 2,
            ),
            new ToolResultMessage('tool-1', 'read', [new TextContent('contents')], timestamp: 3),
        ];
    }

    /**
     * The request body `Bedrock` builds, caught before it is sent.
     *
     * @param list<UserMessage|AssistantMessage|ToolResultMessage>|null $messages
     * @return array<string, mixed>
     */
    private static function payload(Model $model, ?string $reasoning, ?array $messages = null): array
    {
        $captured = null;
        $context = new Context($messages ?? [new UserMessage('hi', 1)]);

        Async::run(static function () use ($model, $context, $reasoning, &$captured): void {
            $stream = (new Bedrock())->stream($model, Transcript::normalizeContext($context), new BedrockOptions(
                reasoning: $reasoning,
                region: 'us-east-1',
                cacheRetention: 'none',
                env: ['AWS_BEDROCK_SKIP_AUTH' => '1'],
                onPayload: static function (array $payload) use (&$captured): never {
                    $captured = $payload;

                    throw new RuntimeException('payload captured');
                },
            ));

            foreach ($stream as $event) {
            }
        });

        self::assertIsArray($captured);

        return $captured;
    }
}

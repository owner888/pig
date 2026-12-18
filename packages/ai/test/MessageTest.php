<?php

declare(strict_types=1);

namespace Pig\Ai\Test;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\AssistantMessageDiagnostic;
use Pig\Ai\Cost;
use Pig\Ai\DiagnosticErrorInfo;
use Pig\Ai\ImageContent;
use Pig\Ai\Model;
use Pig\Ai\NestedToolCallRecord;
use Pig\Ai\NestedToolCalls;
use Pig\Ai\Providers\TransformMessages;
use Pig\Ai\ReasoningEffort;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\ThinkingContent;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\MessageJson;

final class MessageTest extends TestCase
{
    public function testAUserMessageWrapsABareStringInATextBlock(): void
    {
        $message = new UserMessage('what changed in this file?');

        $this->assertCount(1, $message->content);
        $this->assertInstanceOf(TextContent::class, $message->content[0]);
        $this->assertSame('what changed in this file?', $message->content[0]->text);
    }

    public function testAUserMessageKeepsAContentListAsGiven(): void
    {
        $blocks = [new TextContent('look at this'), new ImageContent('AAAA', 'image/png')];
        $message = new UserMessage($blocks);

        $this->assertSame($blocks, $message->content);
    }

    public function testMessagesStampThemselvesUnlessToldOtherwise(): void
    {
        $before = (int) (microtime(true) * 1000);
        $stamped = new UserMessage('now');
        $explicit = new UserMessage('then', 1_700_000_000_000);

        $this->assertGreaterThanOrEqual($before, $stamped->timestamp);
        $this->assertSame(1_700_000_000_000, $explicit->timestamp);
    }

    public function testToolCallsPicksOutOnlyToolCallsAndKeepsOrder(): void
    {
        $message = $this->assistant([
            new ThinkingContent('the user wants the file read'),
            new ToolCall('call_1', 'read', ['path' => 'a.php']),
            new TextContent('reading now'),
            new ToolCall('call_2', 'read', ['path' => 'b.php']),
        ]);

        $calls = $message->toolCalls();

        $this->assertCount(2, $calls);
        $this->assertSame('call_1', $calls[0]->id);
        $this->assertSame('call_2', $calls[1]->id);
    }

    public function testADeferredTurnAndItsHandleSurviveTheSessionFile(): void
    {
        // Upstream's `stopReason: "deferred"` and `deferred: DeferredHandle` — what a session file
        // written by pi, or a gateway, may carry. The value used to fall back to `stop` on reading
        // and the handle was dropped, so the turn read as finished with nothing to fetch.
        $handle = ['provider' => 'openai', 'modelId' => 'gpt-x', 'api' => 'openai-responses', 'id' => 'resp_1', 'expiresAt' => 1_800_000_000_000, 'data' => ['k' => 'v']];
        $message = new AssistantMessage([], Api::OpenAiResponses, 'openai', 'gpt-x', new Usage(), StopReason::Deferred, deferred: $handle);

        $encoded = json_decode((string) json_encode(MessageJson::encode($message)), true);
        $this->assertSame('deferred', $encoded['stopReason']);
        $this->assertSame($handle, $encoded['deferred']);

        $decoded = MessageJson::decode($encoded);
        $this->assertSame(StopReason::Deferred, $decoded->stopReason);
        $this->assertSame($handle, $decoded->deferred);

        // And a turn without one is written without the key, as `JSON.stringify` drops undefined.
        $this->assertArrayNotHasKey('deferred', MessageJson::encode(new AssistantMessage([], Api::OpenAiResponses, 'openai', 'gpt-x', new Usage(), StopReason::Stop)));
    }

    public function testToolCallsIsEmptyWhenThereAreNone(): void
    {
        $this->assertSame([], $this->assistant([new TextContent('just talking')])->toolCalls());
    }

    public function testOnlyErrorAndAbortedCountAsFailures(): void
    {
        $this->assertTrue(StopReason::Error->isFailure());
        $this->assertTrue(StopReason::Aborted->isFailure());
        $this->assertFalse(StopReason::Stop->isFailure());
        $this->assertFalse(StopReason::ToolUse->isFailure());
        $this->assertFalse(StopReason::Length->isFailure());
    }

    public function testTheRawStopReasonSurvivesTheTripToJsonAndBack(): void
    {
        $message = new AssistantMessage(
            [new TextContent('')],
            Api::GoogleGenerativeAi,
            'google',
            'gemini-2.5-pro',
            new Usage(),
            StopReason::Error,
            'Provider stopped with: MALFORMED_FUNCTION_CALL',
            1_700_000_000_000,
            'MALFORMED_FUNCTION_CALL',
        );

        $encoded = MessageJson::encode($message);

        $this->assertSame('MALFORMED_FUNCTION_CALL', $encoded['rawStopReason'] ?? null);
        $this->assertSame('MALFORMED_FUNCTION_CALL', MessageJson::decode($encoded)->rawStopReason);
    }

    public function testAMessageWithNoRawStopReasonIsWrittenWithoutTheKey(): void
    {
        // Upstream's field is optional and `JSON.stringify` drops an undefined one, so the key is
        // absent rather than null — the same shape a session file from before the field had.
        $encoded = MessageJson::encode($this->assistant([new TextContent('hi')]));

        $this->assertArrayNotHasKey('rawStopReason', $encoded);
        $this->assertNull(MessageJson::decode($encoded)->rawStopReason);
    }

    public function testEveryNewOptionalFieldSurvivesTheTripToJsonAndBack(): void
    {
        // The fields upstream added after the version pig was ported from — `responseId`,
        // `responseModel`, `endTurn`, `diagnostics`, the two usage splits and a redacted thinking
        // block. Each is written by hand in `MessageJson`, so each needs its own trip: a field the
        // encoder forgets is a field every resumed session silently loses.
        $message = new AssistantMessage(
            [new ThinkingContent('[Reasoning redacted]', 'OPAQUE', true), new TextContent('hi')],
            Api::AnthropicMessages,
            'anthropic',
            'claude-sonnet-4-5',
            new Usage(10, 20, 30, 40, 100, new Cost(), reasoning: 5, cacheWrite1h: 15),
            StopReason::Stop,
            null,
            1_700_000_000_000,
            'end_turn',
            'msg_01',
            'claude-sonnet-4-5-20250929',
            false,
            [
                new AssistantMessageDiagnostic(
                    'anthropic_input_transformations',
                    1_700_000_000_001,
                    details: ['transformations' => [['type' => 'drop', 'path' => 'messages.0']]],
                ),
                new AssistantMessageDiagnostic(
                    'recovered',
                    1_700_000_000_002,
                    new DiagnosticErrorInfo('socket closed', 'Error', null, 'ECONNRESET'),
                ),
            ],
            // Upstream's `providerThinkingLevel`, which a managed-effort Anthropic model replays in
            // front of this turn on every later request — lost on resume, the replay is lost.
            'xhigh',
        );

        // Through a real JSON string, as a session file is, not just the array.
        $encoded = json_decode((string) json_encode(MessageJson::encode($message)), true);
        $decoded = MessageJson::decode($encoded);

        $this->assertSame('msg_01', $decoded->responseId);
        $this->assertSame('claude-sonnet-4-5-20250929', $decoded->responseModel);
        // `false` is a value, not an absence — it has to come back as false and not as null.
        $this->assertFalse($decoded->endTurn);
        $this->assertSame(5, $decoded->usage->reasoning);
        $this->assertSame(15, $decoded->usage->cacheWrite1h);

        $thinking = $decoded->content[0];
        $this->assertInstanceOf(ThinkingContent::class, $thinking);
        $this->assertTrue($thinking->redacted);
        $this->assertSame('OPAQUE', $thinking->thinkingSignature);

        $this->assertCount(2, $decoded->diagnostics ?? []);
        $this->assertSame('anthropic_input_transformations', $decoded->diagnostics[0]->type);
        $this->assertSame(1_700_000_000_001, $decoded->diagnostics[0]->timestamp);
        $this->assertNull($decoded->diagnostics[0]->error);
        $this->assertSame(['transformations' => [['type' => 'drop', 'path' => 'messages.0']]], $decoded->diagnostics[0]->details);
        $this->assertSame('socket closed', $decoded->diagnostics[1]->error?->message);
        $this->assertSame('ECONNRESET', $decoded->diagnostics[1]->error?->code);
        $this->assertNull($decoded->diagnostics[1]->details);
        $this->assertSame('xhigh', $decoded->providerThinkingLevel);

        // And the absent parts of a diagnostic stay absent, as upstream's undefined ones do.
        $this->assertArrayNotHasKey('error', $encoded['diagnostics'][0]);
        $this->assertArrayNotHasKey('details', $encoded['diagnostics'][1]);
        $this->assertArrayNotHasKey('stack', $encoded['diagnostics'][1]['error']);
    }

    public function testDurationsSurviveTheSessionFileAndAreLeftOutWhenUnknown(): void
    {
        $answer = $this->assistant([new TextContent('hi')])->withDurationMs(1234);
        $result = new ToolResultMessage('call-1', 'bash', [new TextContent('ok')], timestamp: 5, durationMs: 87);

        $encodedAnswer = json_decode((string) json_encode(MessageJson::encode($answer)), true);
        $encodedResult = json_decode((string) json_encode(MessageJson::encode($result)), true);

        $this->assertSame(1234, $encodedAnswer['durationMs']);
        // Before `timestamp`, where upstream's `createToolResultMessage()` spreads it.
        $this->assertSame(['durationMs', 'timestamp'], array_slice(array_keys($encodedResult), -2));
        $this->assertSame(1234, MessageJson::decode($encodedAnswer)->durationMs);
        $this->assertSame(87, MessageJson::decode($encodedResult)->durationMs);

        $this->assertArrayNotHasKey('durationMs', MessageJson::encode($this->assistant([new TextContent('hi')])));
        $this->assertArrayNotHasKey('durationMs', MessageJson::encode(new ToolResultMessage('call-1', 'bash', [])));
    }

    public function testTheNestedCallsOfAToolResultSurviveTheSessionFileAndAreLeftOutWhenThereWereNone(): void
    {
        // Upstream's `nestedCalls` on a tool result: the bounded record of the calls a tool made
        // through the session while it ran. Absent fields of a row are left out, as upstream
        // writes them (`arguments` or `argumentsBytes`, `error` only on an error).
        $calls = new NestedToolCalls([
            new NestedToolCallRecord('call-1/1', 'read', ['path' => 'a.php'], null, 'ok', 12),
            new NestedToolCallRecord('call-1/2', 'bash', null, 9000, 'error', 3, 'No shells from scripts.'),
            new NestedToolCallRecord('call-1/3', 'read', ['path' => 'b.php']),
        ], false);
        $result = new ToolResultMessage('call-1', 'codemode', [new TextContent('ok')], timestamp: 5, nestedCalls: $calls);

        $encoded = json_decode((string) json_encode(MessageJson::encode($result)), true);

        $this->assertSame([
            'calls' => [
                ['id' => 'call-1/1', 'name' => 'read', 'arguments' => ['path' => 'a.php'], 'status' => 'ok', 'durationMs' => 12],
                ['id' => 'call-1/2', 'name' => 'bash', 'argumentsBytes' => 9000, 'status' => 'error', 'durationMs' => 3, 'error' => 'No shells from scripts.'],
                ['id' => 'call-1/3', 'name' => 'read', 'arguments' => ['path' => 'b.php'], 'status' => 'unfinished'],
            ],
            'complete' => false,
        ], $encoded['nestedCalls']);

        $back = MessageJson::decode($encoded);
        $this->assertInstanceOf(ToolResultMessage::class, $back);
        $this->assertEquals($calls, $back->nestedCalls);
        $this->assertArrayNotHasKey('nestedCalls', MessageJson::encode(new ToolResultMessage('call-1', 'bash', [])));
    }

    public function testAMessageWithNoneOfTheNewFieldsIsWrittenWithoutTheirKeys(): void
    {
        // Upstream leaves an undefined field out rather than writing a null, so a message that has
        // none of these is written exactly as one from before they existed — and comes back with
        // all of them unknown rather than zero or false.
        $encoded = MessageJson::encode($this->assistant([new ThinkingContent('hm', 'SIG'), new TextContent('hi')]));

        foreach (['responseId', 'responseModel', 'endTurn', 'diagnostics', 'providerThinkingLevel'] as $key) {
            $this->assertArrayNotHasKey($key, $encoded);
        }

        $this->assertArrayNotHasKey('reasoning', $encoded['usage']);
        $this->assertArrayNotHasKey('cacheWrite1h', $encoded['usage']);
        $this->assertArrayNotHasKey('redacted', $encoded['content'][0]);

        $decoded = MessageJson::decode($encoded);

        $this->assertNull($decoded->responseId);
        $this->assertNull($decoded->responseModel);
        $this->assertNull($decoded->endTurn);
        $this->assertNull($decoded->diagnostics);
        $this->assertNull($decoded->usage->reasoning);
        $this->assertNull($decoded->usage->cacheWrite1h);
        $this->assertInstanceOf(ThinkingContent::class, $decoded->content[0]);
        $this->assertNull($decoded->content[0]->redacted);
    }

    public function testAToolCallsNamespaceSurvivesTheSessionFileAndAnotherProvidersRewrite(): void
    {
        // Upstream's `ToolCall.namespace` is part of the call, so the session file keeps it and
        // `transformMessages()` spreads it along with the call. A call without one is written
        // without the key, as before it existed.
        $call = new ToolCall('call_1|fc_1', 'search', ['q' => 'x'], null, 'mcp_docs');
        $encoded = json_decode((string) json_encode(MessageJson::encode($this->assistant([$call]))), true);

        $this->assertSame('mcp_docs', $encoded['content'][0]['namespace']);
        $decoded = MessageJson::decode($encoded)->content[0];
        $this->assertInstanceOf(ToolCall::class, $decoded);
        $this->assertSame('mcp_docs', $decoded->namespace);

        $plain = MessageJson::encode($this->assistant([new ToolCall('c', 'read', [])]));
        $this->assertArrayNotHasKey('namespace', $plain['content'][0]);

        $openai = new Model('gpt-5.2', 'GPT', Api::OpenAiResponses, 'openai', 'http://127.0.0.1:1', 400_000, 128_000);
        $rewritten = TransformMessages::apply(
            [$this->assistant([$call]), new ToolResultMessage('call_1|fc_1', 'search', [new TextContent('ok')])],
            $openai,
            static fn (string $id): string => str_replace('|', '-', $id),
        )[0];
        $this->assertInstanceOf(AssistantMessage::class, $rewritten);
        $this->assertSame('call_1-fc_1', $rewritten->content[0]->id, 'the id was rewritten');
        $this->assertSame('mcp_docs', $rewritten->content[0]->namespace);
    }

    public function testAZeroReasoningSplitIsWrittenBecauseZeroIsWhatTheProviderSaid(): void
    {
        // A provider that reports the split and found no reasoning says 0; one that reports no
        // split says nothing. Upstream keeps the difference, so the 0 is a value and is written.
        $encoded = MessageJson::encodeUsage(new Usage(1, 2, reasoning: 0, cacheWrite1h: 0));

        $this->assertSame(0, $encoded['reasoning'] ?? null);
        $this->assertSame(0, $encoded['cacheWrite1h'] ?? null);
    }

    public function testTheImageOutputSplitSurvivesTheSessionFileLikeReasoning(): void
    {
        // A resumed session's usage totals and cost lines read it back; without it every image
        // model's output would be re-priced as all image tokens after a resume.
        $encoded = MessageJson::encodeUsage(new Usage(1, 10, reasoning: 2, imageOutput: 7));

        $this->assertSame(7, $encoded['imageOutput'] ?? null);
        $this->assertSame(7, MessageJson::decodeUsage($encoded)->imageOutput);
        $this->assertArrayNotHasKey('imageOutput', MessageJson::encodeUsage(new Usage(1, 2)), 'left out when unreported');
        $this->assertNull(MessageJson::decodeUsage(MessageJson::encodeUsage(new Usage(1, 2)))->imageOutput);
    }

    public function testRewritingAMessageForAnotherProviderKeepsItsOptionalFields(): void
    {
        // `TransformMessages` builds a new message when it rewrites content for another provider,
        // and every field has to be copied by hand — `rawStopReason` was nearly lost there once.
        $message = new AssistantMessage(
            [new ThinkingContent('[Reasoning redacted]', 'OPAQUE', true), new ThinkingContent('why', 'SIG'), new TextContent('so')],
            Api::AnthropicMessages,
            'anthropic',
            'claude-sonnet-4-5',
            new Usage(reasoning: 3, cacheWrite1h: 2),
            StopReason::Stop,
            null,
            1_700_000_000_000,
            'end_turn',
            'msg_01',
            'claude-sonnet-4-5-20250929',
            true,
            [new AssistantMessageDiagnostic('t', 1)],
        );

        $google = new Model('gemini-2.5-pro', 'Gemini', Api::GoogleGenerativeAi, 'google', 'http://127.0.0.1:1', 1_000_000, 8_192);
        $rewritten = TransformMessages::apply([$message], $google)[0];

        $this->assertInstanceOf(AssistantMessage::class, $rewritten);
        $this->assertNotSame($message, $rewritten, 'the content was rewritten');
        $this->assertSame('end_turn', $rewritten->rawStopReason);
        $this->assertSame('msg_01', $rewritten->responseId);
        $this->assertSame('claude-sonnet-4-5-20250929', $rewritten->responseModel);
        $this->assertTrue($rewritten->endTurn);
        $this->assertSame($message->diagnostics, $rewritten->diagnostics);
        $this->assertSame($message->usage, $rewritten->usage);
        // Both thinking blocks are gone: thinking from another model is dropped, not sent as text (#10995).
        $this->assertCount(1, $rewritten->content);
        $this->assertNotInstanceOf(ThinkingContent::class, $rewritten->content[0]);
        $this->assertStringNotContainsString('why', (string) json_encode(MessageJson::encode($rewritten)));
    }

    public function testAnotherModelOfTheSameProviderAndApiGetsNoSignaturesBack(): void
    {
        // Upstream's `isSameModel` compares provider, API *and* model id. Pig used to stop at
        // provider and API, so `/model` from one Claude to another replayed thinking signed by
        // the first one — and a signature is only valid for the model that made it.
        $message = $this->assistant([
            new ThinkingContent('why', 'SIG'),
            new ThinkingContent('', 'ENCRYPTED-ONLY'),
            new TextContent('so', 'TEXT-SIG'),
            new ToolCall('c1', 'read', ['path' => 'a'], 'THOUGHT-SIG'),
        ]);
        $opus = new Model('claude-opus-4-1', 'Opus', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 8_192);

        $rewritten = TransformMessages::apply([$message], $opus)[0];

        $this->assertInstanceOf(AssistantMessage::class, $rewritten);
        $this->assertCount(2, $rewritten->content);

        // Thinking from another model is dropped, signed or not (#10995): sent as text, the new
        // model took it for part of its own visible answer. Text keeps its words but not its
        // signature; the call keeps everything but its thought signature.
        $this->assertEquals(new TextContent('so'), $rewritten->content[0]);
        $this->assertEquals(new ToolCall('c1', 'read', ['path' => 'a']), $rewritten->content[1]);
    }

    public function testTheSameModelGetsItsSignaturesBackAndOnlyLosesThinkingWithNothingInIt(): void
    {
        $sonnet = new Model('claude-sonnet-4-5', 'Sonnet', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 8_192);

        $intact = $this->assistant([new ThinkingContent('why', 'SIG'), new TextContent('so', 'TEXT-SIG')]);

        $this->assertSame($intact, TransformMessages::apply([$intact], $sonnet)[0], 'nothing to rewrite');

        // Signed but empty is kept — OpenAI's encrypted reasoning has no text, and the signature
        // is what is replayed. Unsigned and empty carries nothing, so upstream drops it even for
        // the model that wrote it.
        $signed = new ThinkingContent('', 'ENCRYPTED-ONLY');
        $rewritten = TransformMessages::apply([$this->assistant([$signed, new ThinkingContent('  '), new TextContent('so')])], $sonnet)[0];

        $this->assertInstanceOf(AssistantMessage::class, $rewritten);
        $this->assertCount(2, $rewritten->content);
        $this->assertSame($signed, $rewritten->content[0]);
    }

    public function testAModelThatCannotSeeIsToldAnImageWasLeftOutAndARunIsOneLine(): void
    {
        // Upstream's `downgradeUnsupportedImages()`. pig dropped the images in each provider and
        // said nothing, so a text-only model asked "what does this screenshot show?" answered as
        // if no screenshot existed. Two images in a row — or an image right after the placeholder
        // itself, which is what a history that went through here once looks like — are one line.
        $textOnly = new Model('deepseek-chat', 'DeepSeek', Api::OpenAiCompletions, 'deepseek', 'http://127.0.0.1:1', 64_000, 8_192, input: ['text']);
        $plain = new UserMessage('text only');
        $result = new ToolResultMessage('t', 'read', [new TextContent('ok')]);
        $this->assertSame([$plain, $result], TransformMessages::apply([$plain, $result], $textOnly));

        $user = '(image omitted: model does not support images)';
        $tool = '(tool image omitted: model does not support images)';

        $out = TransformMessages::apply([
            new UserMessage([
                new TextContent('look'),
                new ImageContent('AAA', 'image/png'),
                new ImageContent('BBB', 'image/png'),
                new TextContent('and'),
                new TextContent($user),
                new ImageContent('CCC', 'image/png'),
            ], 5),
            $this->assistant([new ToolCall('c1', 'read', ['path' => 'a.png'])]),
            new ToolResultMessage('c1', 'read', [new ImageContent('DDD', 'image/png')], false, null, 7, new Usage(5), 90),
        ], $textOnly);

        $this->assertInstanceOf(UserMessage::class, $out[0]);
        $this->assertEquals(
            [new TextContent('look'), new TextContent($user), new TextContent('and'), new TextContent($user)],
            $out[0]->content,
        );
        $this->assertSame(5, $out[0]->timestamp);

        // A tool result says so in its own words, and keeps everything else it had.
        $this->assertInstanceOf(ToolResultMessage::class, $out[2]);
        $this->assertEquals([new TextContent($tool)], $out[2]->content);
        $this->assertSame(5, $out[2]->usage?->input);
        $this->assertSame(90, $out[2]->durationMs);
        $this->assertSame(['c1', 'read', false, 7], [$out[2]->toolCallId, $out[2]->toolName, $out[2]->isError, $out[2]->timestamp]);
    }

    public function testAModelThatCanSeeGetsItsImagesUntouched(): void
    {
        // Upstream's `if (model.input.includes("image")) return messages`.
        $vision = new Model('claude-sonnet-4-5', 'Sonnet', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 8_192, input: ['text', 'image']);
        $message = new UserMessage([new TextContent('look'), new ImageContent('AAA', 'image/png')]);

        $this->assertSame($message, TransformMessages::apply([$message], $vision)[0]);
    }

    public function testOnlyXhighClampsDown(): void
    {
        $this->assertSame(ReasoningEffort::High, ReasoningEffort::Xhigh->clampToHigh());
        $this->assertSame(ReasoningEffort::Low, ReasoningEffort::Low->clampToHigh());
        $this->assertSame(ReasoningEffort::High, ReasoningEffort::High->clampToHigh());
    }

    /** @param list<\Pig\Ai\AssistantContent> $content */
    private function assistant(array $content): AssistantMessage
    {
        return new AssistantMessage(
            $content,
            Api::AnthropicMessages,
            'anthropic',
            'claude-sonnet-4-5',
            new Usage(),
            StopReason::ToolUse,
        );
    }
}

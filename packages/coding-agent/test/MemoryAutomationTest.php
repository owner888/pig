<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\DoneEvent;
use Pig\Ai\ErrorEvent;
use Pig\Ai\Model;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\StartEvent;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\ToolCall;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\AssistantMessageEventStream;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Memory\MemoryExtractor;
use Pig\CodingAgent\Memory\MemoryPaths;
use Pig\CodingAgent\Memory\MemoryRecall;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\CustomMessage;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Settings;
use Pig\CodingAgent\Tools\ToolSet;

final class MemoryAutomationTest extends ToolTestCase
{
    private string $home;

    private string $workspace;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->home = $this->cwd . '/pig-home';
        $this->workspace = $this->cwd . '/workspace';
        mkdir($this->home, 0o755, true);
        mkdir($this->workspace, 0o755, true);
        putenv('PIG_CODING_AGENT_DIR=' . $this->home);
        putenv(MemoryPaths::DISABLE_ENV);
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('PIG_CODING_AGENT_DIR');
        putenv(MemoryPaths::DISABLE_ENV);
        parent::tearDown();
    }

    // ---- MemoryRecall ----------------------------------------------------------------------

    public function testParseSelectedFilenamesHandlesPlainFencedAndCapsAtFive(): void
    {
        $this->assertSame(
            ['global/a.md', 'project/b.md'],
            MemoryRecall::parseSelectedFilenames('{"selected_memories": ["global/a.md", "project/b.md", "global/a.md"]}'),
        );

        $fenced = "```json\n{\"selected_memories\": [\"a.md\", \"b.md\", \"c.md\", \"d.md\", \"e.md\", \"f.md\"]}\n```";
        $this->assertCount(5, MemoryRecall::parseSelectedFilenames($fenced));

        $this->assertSame([], MemoryRecall::parseSelectedFilenames('not json at all'));
        $this->assertSame([], MemoryRecall::parseSelectedFilenames('{"selected_memories": []}'));
    }

    public function testCollectSurfacedAndRecentToolsTrackTranscriptState(): void
    {
        $fileA = MemoryPaths::globalDir() . '/user_role.md';
        $fileB = $this->workspace . '/notes.md';

        $messages = [
            new UserMessage('hi'),
            new CustomMessage(MemoryRecall::CUSTOM_TYPE, [new TextContent('body')], display: false, details: [
                'paths' => [$fileA],
                'totalBytes' => 1200,
            ]),
            new AssistantMessage([
                new ToolCall('t1', 'read', ['path' => 'notes.md']),
                new ToolCall('t2', 'bash', ['command' => 'ls']),
            ], Api::AnthropicMessages, 'anthropic', 'm', new Usage(1, 1, 0, 0, 2), StopReason::ToolUse),
        ];

        $surfaced = MemoryRecall::collectSurfaced($messages, $this->workspace);
        $this->assertArrayHasKey($fileA, $surfaced['paths']);
        $this->assertArrayHasKey($fileB, $surfaced['paths']);
        $this->assertSame(1200, $surfaced['totalBytes']);

        $this->assertSame(['read', 'bash'], MemoryRecall::recentTools($messages));
    }

    public function testMemoryRecallSkipsWhenEmptyAndInjectsWithStalenessAndDedup(): void
    {
        $model = new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 8_000, false);
        $calls = 0;
        $stream = function () use (&$calls): AssistantMessageEventStream {
            $calls++;
            $msg = new AssistantMessage([new TextContent('{"selected_memories": ["global/feedback_db.md"]}')], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(20, 10, 0, 0, 30), StopReason::Stop);
            $s = new AssistantMessageEventStream();
            Async::spawn(static function () use ($s, $msg): void {
                $s->push(new StartEvent($msg));
                $s->push(new DoneEvent(StopReason::Stop, $msg));
                $s->end();
            });

            return $s;
        };
        $buildOptions = static fn (Model $m, SimpleStreamOptions $o): SimpleStreamOptions => $o;
        $usageCalls = 0;
        $recordUsage = static function () use (&$usageCalls): void {
            $usageCalls++;
        };

        // 0 topic files → 0 API calls.
        $empty = Async::run(fn () => MemoryRecall::recall('run tests', $this->workspace, $model, 'k', [], $stream, $buildOptions, $recordUsage));
        $this->assertNull($empty);
        $this->assertSame(0, $calls);

        // Seed one stale global topic file.
        $globalDir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($globalDir);
        $topic = $globalDir . '/feedback_db.md';
        file_put_contents($topic, "---\nname: db\ndescription: Never mock DB in integration tests\ntype: feedback\n---\n\nAlways hit real DB.");
        touch($topic, time() - 7 * 86_400);

        $recalled = Async::run(fn () => MemoryRecall::recall('fix integration tests', $this->workspace, $model, 'k', [], $stream, $buildOptions, $recordUsage));
        $this->assertInstanceOf(CustomMessage::class, $recalled);
        $this->assertFalse($recalled->display);
        $this->assertSame(MemoryRecall::CUSTOM_TYPE, $recalled->customType);
        $this->assertStringContainsString('<system-reminder>', $recalled->toText());
        $this->assertStringContainsString('This memory is 7 days old.', $recalled->toText());
        $this->assertStringContainsString('Always hit real DB.', $recalled->toText());
        $this->assertSame(1, $calls);
        $this->assertSame(1, $usageCalls);

        // Second turn with the recalled message already in transcript → filtered out → 0 API calls.
        $again = Async::run(fn () => MemoryRecall::recall('fix integration tests again', $this->workspace, $model, 'k', [$recalled], $stream, $buildOptions, $recordUsage));
        $this->assertNull($again);
        $this->assertSame(1, $calls);
    }

    public function testSessionIntegratesMemoryRecallBeforePrompt(): void
    {
        $globalDir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($globalDir);
        file_put_contents($globalDir . '/user_go.md', "---\nname: go\ndescription: 10 years Go background\ntype: user\n---\n\nFrame explanations using Go analogues.");

        $requests = [];
        $call = 0;
        $stream = function (Model $m, TranscriptContext $ctx, SimpleStreamOptions $o) use (&$requests, &$call): AssistantMessageEventStream {
            $call++;
            $requests[] = $ctx;
            $text = $call === 1
                ? '{"selected_memories": ["global/user_go.md"]}'
                : 'Think of it like a goroutine.';
            $msg = new AssistantMessage([new TextContent($text)], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(15, 5, 0, 0, 20), StopReason::Stop);
            $s = new AssistantMessageEventStream();
            Async::spawn(static function () use ($s, $msg): void {
                $s->push(new StartEvent($msg));
                $s->push(new DoneEvent(StopReason::Stop, $msg));
                $s->end();
            });

            return $s;
        };

        $agent = new Agent(new AgentOptions(streamFn: $stream, apiKey: 'k', convertToLlm: CodingAgent::toLlm(...)));
        $agent->setModel(new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 8_000, false));
        $store = SessionManager::create($this->workspace);
        $session = new AgentSession($agent, $this->workspace, $store, Settings::inMemory());
        $session->enableMemoryRecall();

        Async::run(static fn () => $session->prompt('explain PHP fibers'));

        $this->assertSame(2, $call);
        // The main request (call 2) includes the recalled memory inside its user-role messages.
        $encoded = json_encode($requests[1]->messages, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Frame explanations using Go analogues.', $encoded);
    }

    // ---- MemoryExtractor -------------------------------------------------------------------

    public function testCountVisibleMessagesAndMutualExclusionWithDirectWrites(): void
    {
        $globalDir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($globalDir);

        $u1 = new UserMessage('remember I prefer terse answers');
        $a1 = new AssistantMessage([
            new ToolCall('tc1', 'write', ['path' => $globalDir . '/feedback_terse.md', 'content' => 'be terse']),
        ], Api::AnthropicMessages, 'anthropic', 'm', new Usage(1, 1, 0, 0, 2), StopReason::ToolUse);
        $u2 = new UserMessage('thanks');
        $a2 = new AssistantMessage([new TextContent('ok')], Api::AnthropicMessages, 'anthropic', 'm', new Usage(1, 1, 0, 0, 2), StopReason::Stop);

        $messages = [$u1, $a1, $u2, $a2];
        $this->assertSame(4, MemoryExtractor::countVisibleMessagesSince($messages, null));
        $this->assertSame(2, MemoryExtractor::countVisibleMessagesSince($messages, $a1));
        // Missing cursor (e.g. compacted away) falls back to all visible messages.
        $this->assertSame(4, MemoryExtractor::countVisibleMessagesSince($messages, new UserMessage('gone')));

        $this->assertTrue(MemoryExtractor::hasMemoryWritesSince($messages, null, $this->workspace));
        $this->assertFalse(MemoryExtractor::hasMemoryWritesSince($messages, $a1, $this->workspace));
    }

    public function testSessionBackgroundExtractionWritesMemoryAndSkipsWhenMainAgentAlreadyWrote(): void
    {
        $globalDir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($globalDir);
        $targetFile = $globalDir . '/feedback_style.md';

        $call = 0;
        $stream = function (Model $m, TranscriptContext $ctx, SimpleStreamOptions $o) use (&$call, $targetFile, $globalDir): AssistantMessageEventStream {
            $call++;
            // Call 1: main turn (no memory write).
            // Call 2: background extractor writes topic file.
            // Call 3: background extractor finishes.
            // Call 4: second main turn writes memory directly → extractor must skip!
            // Call 5: second main turn finishes.
            $msg = match ($call) {
                1 => new AssistantMessage([new TextContent('Got it, no summaries.')], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(10, 5, 0, 0, 15), StopReason::Stop),
                2 => new AssistantMessage([new ToolCall('ex1', 'write', ['path' => $targetFile, 'content' => "---\nname: style\ndescription: No summaries\ntype: feedback\n---\n\nSkip trailing summaries.\n"])], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(40, 20, 0, 0, 60), StopReason::ToolUse),
                3 => new AssistantMessage([new TextContent('Saved.')], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(50, 10, 0, 0, 60), StopReason::Stop),
                4 => new AssistantMessage([new ToolCall('m1', 'write', ['path' => $globalDir . '/user_name.md', 'content' => "User note\n"])], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(20, 10, 0, 0, 30), StopReason::ToolUse),
                default => new AssistantMessage([new TextContent('Saved directly.')], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(20, 10, 0, 0, 30), StopReason::Stop),
            };
            $s = new AssistantMessageEventStream();
            Async::spawn(static function () use ($s, $msg): void {
                $s->push(new StartEvent($msg));
                $s->push(new DoneEvent($msg->stopReason, $msg));
                $s->end();
            });

            return $s;
        };

        $agent = new Agent(new AgentOptions(streamFn: $stream, apiKey: 'k'));
        $agent->setModel(new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 8_000, false));
        $agent->setTools(ToolSet::create($this->workspace, ['read', 'write']));
        $store = SessionManager::create($this->workspace);
        $session = new AgentSession($agent, $this->workspace, $store, Settings::inMemory());
        $session->enableMemoryExtraction();

        // Turn 1: main agent didn't write → background extractor writes feedback_style.md.
        Async::run(static fn () => $session->prompt('stop summarizing diffs'));
        Loop::get()->run();

        $this->assertSame(3, $call);
        $this->assertFileExists($targetFile);
        $this->assertStringContainsString('Skip trailing summaries.', (string) file_get_contents($targetFile));

        // Turn 2: main agent writes memory directly → background extractor skips (only calls 4 & 5).
        Async::run(static fn () => $session->prompt('remember my note'));
        Loop::get()->run();

        $this->assertSame(5, $call);
        $this->assertFileExists($globalDir . '/user_name.md');
    }

    public function testExtractorKeepsCursorOnFailureAndRespectsSettings(): void
    {
        $model = new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 8_000, false);
        $buildOptions = static fn (Model $m, SimpleStreamOptions $o): SimpleStreamOptions => $o;
        $recordUsage = static function (): void {
        };

        $extractor = new MemoryExtractor();
        $messages = [new UserMessage('hello'), new AssistantMessage([new TextContent('hi')], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(1, 1, 0, 0, 2), StopReason::Stop)];

        $failCalls = 0;
        $failStream = function () use (&$failCalls): AssistantMessageEventStream {
            $failCalls++;
            $msg = new AssistantMessage([], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(0, 0, 0, 0, 0), StopReason::Error, 'network error');
            $s = new AssistantMessageEventStream();
            Async::spawn(static function () use ($s, $msg): void {
                $s->push(new StartEvent($msg));
                $s->push(new ErrorEvent(StopReason::Error, $msg));
                $s->end();
            });

            return $s;
        };

        $this->assertTrue($extractor->maybeRun($this->workspace, $model, 'k', $messages, $failStream, $buildOptions, $recordUsage));
        Loop::get()->run();
        $this->assertSame(1, $failCalls);

        // Because the previous run failed, cursor did not advance — same messages are eligible again.
        $this->assertTrue($extractor->maybeRun($this->workspace, $model, 'k', $messages, $failStream, $buildOptions, $recordUsage));
        Loop::get()->run();
        $this->assertSame(2, $failCalls);

        // Settings defaults & overrides.
        $defaults = Settings::inMemory();
        $this->assertTrue($defaults->memoryAutoRecall());
        $this->assertTrue($defaults->memoryAutoExtract());

        $disabled = Settings::inMemory(['memory' => ['autoRecall' => false, 'autoExtract' => false]]);
        $this->assertFalse($disabled->memoryAutoRecall());
        $this->assertFalse($disabled->memoryAutoExtract());
    }
}

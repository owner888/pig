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
use Pig\Ai\ToolResultMessage;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\AssistantMessageEventStream;
use Pig\Async\Async;
use Pig\Async\Deferred;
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
        $empty = Async::run(fn () => MemoryRecall::select('run tests', $this->workspace, $model, 'k', [], $stream, $buildOptions, $recordUsage));
        $this->assertSame([], $empty);
        $this->assertSame(0, $calls);

        // Seed one stale global topic file.
        $globalDir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($globalDir);
        $topic = $globalDir . '/feedback_db.md';
        file_put_contents($topic, "---\nname: db\ndescription: Never mock DB in integration tests\ntype: feedback\n---\n\nAlways hit real DB.");
        touch($topic, time() - 7 * 86_400);

        $selected = Async::run(fn () => MemoryRecall::select('fix integration tests', $this->workspace, $model, 'k', [], $stream, $buildOptions, $recordUsage));
        $read = new AssistantMessage([new ToolCall('read-topic', 'read', ['path' => $topic])], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(), StopReason::ToolUse);
        $this->assertNull(MemoryRecall::forTranscript($selected, [$read], $this->workspace), 'already read during prefetch');
        $recalled = MemoryRecall::forTranscript($selected, [], $this->workspace);
        $this->assertInstanceOf(CustomMessage::class, $recalled);
        $this->assertFalse($recalled->display);
        $this->assertSame(MemoryRecall::CUSTOM_TYPE, $recalled->customType);
        $this->assertStringContainsString('<system-reminder>', $recalled->toText());
        $this->assertStringContainsString('This memory is 7 days old.', $recalled->toText());
        $this->assertStringContainsString('Always hit real DB.', $recalled->toText());
        $this->assertSame(1, $calls);
        $this->assertSame(1, $usageCalls);

        // Second turn with the recalled message already in transcript → filtered out → 0 API calls.
        $again = Async::run(fn () => MemoryRecall::select('fix integration tests again', $this->workspace, $model, 'k', [$recalled], $stream, $buildOptions, $recordUsage));
        $this->assertSame([], $again);
        $this->assertSame(1, $calls);
        unlink($topic);
        $this->assertNull(MemoryRecall::forTranscript($selected, [], $this->workspace), 'deleted while a tool ran');
    }

    public function testMemoryPrefetchSkipsABusyBoundaryAndJoinsOnceAfterLaterTools(): void
    {
        $globalDir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($globalDir);
        file_put_contents($globalDir . '/user_go.md', "---\nname: go\ndescription: Go background\ntype: user\n---\n\nUse Go analogues.");
        file_put_contents($this->workspace . '/example.txt', 'example');

        $requests = [];
        $selectors = 0;
        $release = new Deferred();
        $stream = static function (Model $model, TranscriptContext $ctx, SimpleStreamOptions $options) use (&$requests, &$selectors, $release): AssistantMessageEventStream {
            $stream = new AssistantMessageEventStream();

            if ($options->maxTokens === 256) {
                $selectors++;
                Async::spawn(static function () use ($release, $stream): void {
                    $release->future->await();
                    $reply = new AssistantMessage([new TextContent('{"selected_memories":["global/user_go.md"]}')], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(15, 5, 0, 0, 20), StopReason::Stop);
                    $stream->push(new DoneEvent(StopReason::Stop, $reply));
                });

                return $stream;
            }

            $requests[] = json_encode($ctx->messages, JSON_THROW_ON_ERROR);
            $round = count($requests);

            if ($round === 2) {
                $release->complete();
            }

            $block = $round <= 3 ? new ToolCall("read-$round", 'read', ['path' => 'example.txt']) : new TextContent('Done.');
            $reason = $block instanceof ToolCall ? StopReason::ToolUse : StopReason::Stop;
            $reply = new AssistantMessage([$block], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(), $reason);
            Async::spawn(static function () use ($stream, $reply): void {
                $stream->push(new StartEvent($reply));
                $stream->push(new DoneEvent($reply->stopReason, $reply));
            });

            return $stream;
        };

        $agent = new Agent(new AgentOptions(streamFn: $stream, apiKey: 'k', convertToLlm: CodingAgent::toLlm(...)));
        $agent->setModel(new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'https://example.invalid', 200_000, 8_000, false));
        $agent->setTools(ToolSet::create($this->workspace, ['read']));
        $store = SessionManager::create($this->workspace);
        $session = new AgentSession($agent, $this->workspace, $store, Settings::inMemory());
        $session->enableMemoryRecall();

        Async::run(static fn () => $session->prompt('explain PHP fibers'));

        $this->assertCount(4, $requests);
        $this->assertStringNotContainsString('Use Go analogues.', $requests[0]);
        $this->assertStringNotContainsString('Use Go analogues.', $requests[1]);
        $this->assertSame(1, substr_count($requests[2], 'Use Go analogues.'));
        $this->assertSame(1, substr_count($requests[3], 'Use Go analogues.'));
        $this->assertCount(1, array_filter($store->messages(), static fn ($message): bool => $message instanceof CustomMessage && $message->customType === MemoryRecall::CUSTOM_TYPE));

        Async::run(static fn () => $session->prompt('explain another fiber example'));
        $this->assertSame(1, $selectors, 'the memory in the transcript is not recalled again');
    }

    public function testAbortCancelsTheSelectorWithoutWaitingForTheMainRequestToClose(): void
    {
        $dir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($dir);
        file_put_contents($dir . '/note.md', "---\nname: example\ndescription: Example note\ntype: user\n---\n\nExample.");
        $started = new Deferred();
        $main = new AssistantMessageEventStream();
        $selector = new AssistantMessageEventStream();
        $stream = static function (Model $model, TranscriptContext $ctx, SimpleStreamOptions $options) use ($started, $main, $selector): AssistantMessageEventStream {
            if ($options->maxTokens === 256) {
                $started->complete($options->signal);

                return $selector;
            }

            return $main;
        };
        $agent = new Agent(new AgentOptions(streamFn: $stream, apiKey: 'k'));
        $agent->setModel(new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'https://example.invalid', 200_000, 8_000, false));
        $session = new AgentSession($agent, $this->workspace, null, Settings::inMemory());
        $session->enableMemoryRecall();

        Async::run(function () use ($session, $started, $main, $selector): void {
            $prompt = Async::spawn(static fn () => $session->prompt('test cancellation'));
            $signal = $started->future->await();
            $this->assertFalse($signal->aborted());
            $session->abort();
            $this->assertTrue($signal->aborted());
            $aborted = new AssistantMessage([], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(), StopReason::Aborted);
            $selector->push(new ErrorEvent(StopReason::Aborted, $aborted));
            $main->push(new ErrorEvent(StopReason::Aborted, $aborted));
            $prompt->await();
        });
        $this->assertFalse($session->isStreaming());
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

        $this->assertFalse(MemoryExtractor::hasMemoryWritesSince($messages, null, $this->workspace), 'a call alone is not a write');
        $failed = new ToolResultMessage('tc1', 'write', [], true);
        $this->assertFalse(MemoryExtractor::hasMemoryWritesSince([$u1, $a1, $failed], null, $this->workspace));
        $messages = [$u1, $a1, new ToolResultMessage('tc1', 'write', []), $u2, $a2];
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
        $notices = [];
        $session->onMemorySaved(static function (string $notice) use (&$notices): void {
            $notices[] = $notice;
        });

        // Turn 1: main agent didn't write → background extractor writes feedback_style.md.
        Async::run(static fn () => $session->prompt('stop summarizing diffs'));
        Loop::get()->run();

        $this->assertSame(3, $call);
        $this->assertFileExists($targetFile);
        $this->assertSame(['Saved 1 memory'], $notices);
        $this->assertStringContainsString('Skip trailing summaries.', (string) file_get_contents($targetFile));

        // Turn 2: main agent writes memory directly → background extractor skips (only calls 4 & 5).
        Async::run(static fn () => $session->prompt('remember my note'));
        Loop::get()->run();

        $this->assertSame(5, $call);
        $this->assertFileExists($globalDir . '/user_name.md');
    }

    public function testShortSavedSessionResumesOnlyItsUnfinishedBatchWithoutCallingAModelAtExit(): void
    {
        $calls = [];
        $stream = static function ($model, $context) use (&$calls) {
            $calls[] = json_encode($context->messages, JSON_THROW_ON_ERROR);

            return self::reply(new TextContent('OK'));
        };
        $session = $this->memorySession($stream);
        Async::run(static fn () => $session->prompt('compact layout'));
        $path = $session->store()->path;
        $session->dispose();
        Loop::get()->run();
        $this->assertCount(1, $calls);
        $next = $this->memorySession($stream);
        Async::run(static fn () => $next->switchTo($path));
        $this->assertCount(1, $calls);
        Async::run(static fn () => $next->prompt('more details'));
        Loop::get()->run();
        $this->assertCount(3, $calls);
        $this->assertStringContainsString('most recent ~4 messages', $calls[2]);
        $this->assertTrue(MemoryExtractor::isExplicit('我偏好紧凑布局'));
        $this->assertTrue(MemoryExtractor::isExplicit('I prefer compact layouts'));
        $next->dispose();
        $again = $this->memorySession($stream);
        Async::run(static fn () => $again->switchTo($path));
        Async::run(static fn () => $again->prompt('another ordinary question'));
        Loop::get()->run();
        $this->assertCount(4, $calls, 'do not replay a completed batch');
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['cancel'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['memory'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['autoExtract'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['autoRecall'])]
    public function testOnlyExplicitBatchCancellationOrDisableInvalidatesTheSavedCheckpoint(string $action): void
    {
        $requests = [];
        $stream = static function ($model, $context) use (&$requests) {
            $json = json_encode($context->messages, JSON_THROW_ON_ERROR);
            if (str_contains($json, 'memory extraction subagent')) {
                $requests[] = $json;
            }

            return self::reply(new TextContent('OK'));
        };
        $session = $this->memorySession($stream);
        Async::run(static fn () => $session->prompt('pending question'));
        $path = $session->store()->path;
        $session->dispose();

        $next = $this->memorySession($stream);
        Async::run(static fn () => $next->switchTo($path));
        $next->store()->appendCustomEntry('extension', ['before' => true]);
        if ($action === 'cancel') {
            $next->cancelMemoryTasks();
            $next->cancelMemoryTasks();
        } else {
            foreach ([false, true] as $enabled) {
                match ($action) {
                    'memory' => $next->settings()->setMemoryEnabled($enabled),
                    'autoExtract' => $next->settings()->setMemoryAutoExtract($enabled),
                    'autoRecall' => $next->settings()->setMemoryAutoRecall($enabled),
                };
                $next->syncMemorySettings($action);
            }
        }
        $next->store()->appendCustomEntry('extension', ['after' => true]);
        $next->dispose();
        $restored = $this->memorySession($stream);
        Async::run(static fn () => $restored->switchTo($path));
        Async::run(static fn () => $restored->prompt('a new question'));
        Loop::get()->run();
        $this->assertCount($action === 'autoRecall' ? 1 : 0, $requests);
        $this->assertCount($action === 'autoRecall' ? 1 : 2, $restored->store()->customEntries('pig.memory-batch'));
        if ($action !== 'autoRecall') {
            Async::run(static fn () => $restored->prompt('remember the new detail'));
            Loop::get()->run();
            $this->assertCount(1, $requests);
            $this->assertStringNotContainsString('pending question', $requests[0]);
        }
    }

    public function testBatchCheckpointSurvivesTrailingMetadataButNotNewConversationTurns(): void
    {
        $calls = [];
        $stream = static function ($model, $context) use (&$calls) {
            $calls[] = json_encode($context->messages, JSON_THROW_ON_ERROR);

            return self::reply(new TextContent('OK'));
        };
        $session = $this->memorySession($stream);
        Async::run(static fn () => $session->prompt('compact layout'));
        $path = $session->store()->path;
        $session->dispose();

        $saved = SessionManager::open($path);
        $saved->appendCustomEntry('example.extension', ['status' => 'closed']);
        $saved->appendUsage('cache_warm', 'test', 'm', new Usage(1));
        $saved->setSessionName('Renamed');
        $next = $this->memorySession($stream);
        Async::run(static fn () => $next->switchTo($path));
        $next->dispose();
        $this->assertCount(1, SessionManager::open($path)->customEntries('pig.memory-batch'));

        $resumed = $this->memorySession($stream);
        Async::run(static fn () => $resumed->switchTo($path));
        Async::run(static fn () => $resumed->prompt('more details'));
        Loop::get()->run();
        $this->assertCount(3, $calls);
        $this->assertStringContainsString('most recent ~4 messages', $calls[2]);
        $resumed->dispose();
        SessionManager::open($path)->appendCustomEntry('example.extension', ['status' => 'updated']);
        $again = $this->memorySession($stream);
        Async::run(static fn () => $again->switchTo($path));
        Async::run(static fn () => $again->prompt('another question'));
        Loop::get()->run();
        $this->assertCount(4, $calls, 'do not cross the completed turn to reuse an old checkpoint');
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['memory', false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['autoExtract', true])]
    public function testExtractionNeverSendsTheDisabledPeriodOrAProcessedPrefix(string $feature, bool $resume): void
    {
        $requests = [];
        $stream = static function ($model, $context) use (&$requests) {
            $json = json_encode($context->messages, JSON_THROW_ON_ERROR);
            if (str_contains($json, 'memory extraction subagent')) {
                $requests[] = $json;
            }

            return self::reply(new TextContent(str_contains($json, 'hidden question') && !str_contains($json, 'visible question')
                ? 'hidden answer' : 'normal answer'));
        };
        $session = $this->memorySession($stream);
        $settings = $session->settings();
        foreach ([false, true] as $enabled) {
            if ($feature === 'memory') {
                $settings->setMemoryEnabled($enabled);
            } else {
                $settings->setMemoryAutoExtract($enabled);
            }
            $session->syncMemorySettings($feature);
            if (!$enabled) {
                Async::run(static fn () => $session->prompt('hidden question'));
                Loop::get()->run();
            }
        }
        $this->assertSame([], $requests);
        Async::run(static fn () => $session->prompt('visible question'));
        if ($resume) {
            $path = $session->store()->path;
            $session->dispose();
            $session = $this->memorySession($stream);
            Async::run(static fn () => $session->switchTo($path));
        }
        foreach (['remember visible preference', 'remember another preference'] as $question) {
            Async::run(static fn () => $session->prompt($question));
            Loop::get()->run();
        }
        $this->assertCount(2, $requests);
        foreach ($requests as $json) {
            $this->assertStringNotContainsString('hidden question', $json);
            $this->assertStringNotContainsString('hidden answer', $json);
        }
        $this->assertStringContainsString('visible question', $requests[0]);
        $this->assertStringNotContainsString('visible question', $requests[1]);
        $this->assertStringContainsString('hidden question', json_encode($session->messages(), JSON_THROW_ON_ERROR));
    }

    public function testFailedExtractionIsCheckpointedEvenAfterTheWorkerStops(): void
    {
        $attempts = [];
        $stream = static function ($model, $context) use (&$attempts) {
            $json = json_encode($context->messages, JSON_THROW_ON_ERROR);
            if (str_contains($json, 'memory extraction subagent')) {
                $attempts[] = $json;
                if (count($attempts) === 1) {
                    throw new \RuntimeException('synthetic failure');
                }
            }

            return self::reply(new TextContent('OK'));
        };
        $session = $this->memorySession($stream);
        Async::run(static fn () => $session->prompt('remember compact layout'));
        Loop::get()->run();
        $this->assertSame([], $session->memoryTasks());
        $path = $session->store()->path;
        $session->dispose();
        $next = $this->memorySession($stream);
        Async::run(static fn () => $next->switchTo($path));
        $this->assertCount(1, $attempts, 'neither exit nor resume calls the model');
        Async::run(static fn () => $next->prompt('another detail'));
        Loop::get()->run();
        $this->assertCount(2, $attempts);
        $this->assertStringContainsString('remember compact layout', $attempts[1]);
        $this->assertStringContainsString('most recent ~4 messages', $attempts[1]);
        $next->dispose();
        $this->assertCount(1, SessionManager::open($path)->customEntries('pig.memory-batch'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testDeletionKeepsUnrelatedTurnsButBlocksStaleTopicAndIndexWrites(bool $resume): void
    {
        $dir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($dir);
        file_put_contents($dir . '/old.md', 'old');
        file_put_contents($dir . '/MEMORY.md', "- [Old](old.md)\n- [New](new.md)\n");
        $extracts = [];
        $stream = static function ($model, $context) use (&$extracts, $dir) {
            $json = json_encode($context->messages, JSON_THROW_ON_ERROR);
            if (!str_contains($json, 'memory extraction subagent')) {
                return self::reply(new TextContent('OK'));
            }
            $extracts[] = $json;

            return self::reply(match (count($extracts)) {
                1 => new ToolCall('save', 'write', ['path' => $dir . '/new.md', 'content' => 'compact']),
                2 => new ToolCall('stale', 'write', ['path' => $dir . '/./old.md', 'content' => 'restored']),
                3 => new ToolCall('link', 'write', ['path' => $dir . '/MEMORY.md', 'content' => '- [Old](./old.md)']),
                4 => new ToolCall('partial', 'edit', ['path' => $dir . '/MEMORY.md', 'edits' => [['oldText' => 'new.md', 'newText' => 'old.md']]]),
                default => new TextContent('finished'),
            });
        };
        $session = $this->memorySession($stream);
        foreach (['compact layout', 'cross-platform work'] as $text) {
            Async::run(static fn () => $session->prompt($text));
            Loop::get()->run();
        }
        $session->deleteMemoryTopic($dir, 'old.md');
        if ($resume) {
            $path = $session->store()->path;
            $session->dispose();
            $session = $this->memorySession($stream);
            Async::run(static fn () => $session->switchTo($path));
        }
        Async::run(static fn () => $session->prompt('another detail'));
        Loop::get()->run();
        $this->assertCount(5, $extracts);
        $this->assertStringContainsString('most recent ~6 messages', $extracts[0]);
        $this->assertSame('compact', file_get_contents($dir . '/new.md'));
        $this->assertFileDoesNotExist($dir . '/old.md');
        $this->assertSame("- [New](new.md)\n", file_get_contents($dir . '/MEMORY.md'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testOtherSessionDeletionProtectsAnOlderBatchButNotAFreshOne(bool $project): void
    {
        $dir = $project ? MemoryPaths::projectDir($this->workspace) : MemoryPaths::globalDir();
        MemoryPaths::ensureDir($dir);
        $topic = $dir . '/removed.md';
        file_put_contents($topic, 'original');
        $writes = 0;
        $stream = static function ($model, $context) use (&$writes, $topic) {
            $json = json_encode($context->messages, JSON_THROW_ON_ERROR);
            if (str_contains($json, 'memory extraction subagent') && ++$writes % 2 === 1) {
                return self::reply(new ToolCall("write-$writes", 'write', ['path' => $topic, 'content' => 'new note']));
            }

            return self::reply(new TextContent('OK'));
        };
        $older = $this->memorySession($stream);
        $other = $this->memorySession($stream);
        Async::run(static fn () => $older->prompt('compact layout'));
        $other->deleteMemoryTopic($dir, 'removed.md');
        Async::run(static fn () => $older->prompt('remember earlier preferences'));
        Loop::get()->run();
        $this->assertSame(2, $writes);
        $this->assertFileDoesNotExist($topic);

        // A new, explicit request after the deletion is not part of the stale batch.
        Async::run(static fn () => Async::delay(0.005));
        Async::run(static fn () => $other->prompt('remember a new note'));
        Loop::get()->run();
        $this->assertSame('new note', file_get_contents($topic));
    }

    public function testDirectSaveDoesNotDiscardTheFirstTwoTurnsOfABatch(): void
    {
        $calls = [];
        $stream = static function (Model $model, TranscriptContext $context) use (&$calls): AssistantMessageEventStream {
            $calls[] = json_encode($context->messages, JSON_THROW_ON_ERROR);

            return self::reply(count($calls) === 3
                ? new ToolCall('direct', 'write', ['path' => MemoryPaths::globalDir() . '/note.md', 'content' => 'done'])
                : new TextContent('OK'));
        };
        MemoryPaths::ensureDir(MemoryPaths::globalDir());
        $session = $this->memorySession($stream);
        foreach (['compact layout', 'cross-platform work', 'remember dark mode', 'remember short replies'] as $text) {
            Async::run(static fn () => $session->prompt($text));
            Loop::get()->run();
        }
        $this->assertCount(7, $calls);
        $this->assertStringContainsString('compact layout', $calls[4]);
        $this->assertStringContainsString('cross-platform work', $calls[4]);
        $this->assertStringNotContainsString('remember dark mode', $calls[4]);
        $this->assertStringContainsString('most recent ~4 messages', $calls[4]);
        $this->assertStringContainsString('most recent ~2 messages', $calls[6]);
    }

    public function testAcknowledgementsSkipSideQueriesAndOrdinaryPromptsBatchInThrees(): void
    {
        MemoryPaths::ensureDir(MemoryPaths::globalDir());
        file_put_contents(MemoryPaths::globalDir() . '/note.md', "A fact\n");
        $calls = [];
        $keys = 0;
        $stream = static function (Model $model, TranscriptContext $context, SimpleStreamOptions $options) use (&$calls): AssistantMessageEventStream {
            $calls[] = $options->maxTokens === 256 ? 'recall'
                : (str_contains(json_encode($context->messages, JSON_THROW_ON_ERROR), 'memory extraction subagent') ? 'extract' : 'main');

            return self::reply(new TextContent('OK'));
        };
        $session = $this->memorySession($stream, static function () use (&$keys): string {
            $keys++;

            return 'k';
        });
        $session->enableAutoDream();
        $session->enableMemoryRecall();
        foreach (['好', '谢谢！', 'OK.'] as $question) {
            Async::run(static fn () => $session->prompt($question));
            Loop::get()->run();
        }
        $this->assertSame(['main', 'main', 'main'], $calls);
        $this->assertSame(3, $keys, 'a closed dream gate must not resolve credentials');

        foreach (['继续', '提交', '为什么这个功能没有生效'] as $question) {
            Async::run(static fn () => $session->prompt($question));
            Loop::get()->run();
        }
        $this->assertSame(['main' => 6, 'recall' => 3, 'extract' => 1], array_count_values($calls));
        Async::run(static fn () => $session->prompt('记住以后用中文'));
        Loop::get()->run();
        $this->assertSame(2, array_count_values($calls)['extract']);
        $results = implode("\n", $session->memoryResults());
        $this->assertStringContainsString('Extraction: Succeeded', $results);
        $this->assertStringContainsString('Extraction: Skipped — batch 2/3', $results);
        $this->assertStringContainsString('Consolidation: Skipped', $results);
        $this->assertStringNotContainsString('记住以后用中文', $results);
        Async::run(static fn () => $session->startNew());
        $this->assertSame([], $session->memoryResults());
    }

    public function testFailedBackgroundCredentialLookupDoesNotFailTheAnswer(): void
    {
        $keys = 0;
        $session = $this->memorySession(static fn () => self::reply(new TextContent('answer')), static function () use (&$keys): string {
            if (++$keys > 1) {
                throw new \RuntimeException('unavailable');
            }

            return 'k';
        });
        $session->enableMemoryRecall();
        $session->enableAutoDream();
        Async::run(static fn () => $session->prompt('remember my preference'));
        Loop::get()->run();
        $this->assertSame('answer', $session->lastAssistantText());
        $this->assertSame(2, $keys, 'no candidates, no recall key; no eligible sessions, no dream key');
        $results = implode("\n", $session->memoryResults());
        $this->assertStringContainsString('Extraction: Failed', $results);
        $this->assertStringNotContainsString('unavailable', $results, 'never show raw provider errors');
        $this->assertSame([], $session->memoryTasks());
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['incognito'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['disabled'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['new'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['dispose'])]
    public function testACancelledWriterAndItsTrailingRunCannotSaveAfterSwitch(string $action): void
    {
        $path = MemoryPaths::globalDir() . '/late.md';
        $held = new AssistantMessageEventStream();
        $started = new Deferred();
        $runs = 0;
        $stream = static function (Model $model, TranscriptContext $context, SimpleStreamOptions $options) use ($started, $held, &$runs): AssistantMessageEventStream {
            if (str_contains(json_encode($context->messages, JSON_THROW_ON_ERROR), 'memory extraction subagent')) {
                $runs++;
                $started->complete($options->signal);

                return $held;
            }

            return self::reply(new TextContent('done'));
        };
        $session = $this->memorySession($stream);
        Async::run(function () use ($session, $action, $started, $held, $path): void {
            $session->prompt('remember my first preference');
            $signal = $started->future->await();
            $session->prompt('remember my second preference');
            $this->assertSame(['Extraction'], $session->memoryTasks());
            if ($action === 'incognito') {
                $session->goIncognito();
            } elseif ($action === 'disabled') {
                $session->settings()->setMemoryEnabled(false);
                $session->syncMemorySettings();
            } elseif ($action === 'new') {
                $session->startNew();
            } else {
                $session->dispose();
            }
            $this->assertTrue($signal->aborted());
            // Even a provider ignoring cancellation must not be able to write.
            $late = new AssistantMessage([new ToolCall('late', 'write', ['path' => $path, 'content' => 'late'])], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(), StopReason::ToolUse);
            $held->push(new DoneEvent(StopReason::ToolUse, $late));
        });
        Loop::get()->run();
        $this->assertSame(1, $runs);
        $this->assertSame([], $session->memoryTasks());
        $this->assertFileDoesNotExist($path);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testBusyWriterRetriesWithoutAnotherPromptUnlessCancelled(bool $cancel): void
    {
        $dir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($dir);
        $lock = fopen($dir . '/.writer-lock', 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        $requests = [];
        $session = $this->memorySession(static function ($model, $context) use (&$requests) {
            $requests[] = json_encode($context->messages, JSON_THROW_ON_ERROR);

            return self::reply(new TextContent('done'));
        });
        Async::run(static fn () => $session->prompt('remember this preference'));
        Loop::get()->delay(0.01, static function () use ($dir, $lock, $session, $cancel): void {
            if ($cancel) {
                $session->cancelMemoryTasks();
            }
            file_put_contents($dir . '/other-writer.md', 'A new topic');
            fclose($lock);
        });
        Loop::get()->run();
        $this->assertCount($cancel ? 1 : 2, $requests);
        $this->assertStringContainsString($cancel ? 'Extraction: Cancelled' : 'Extraction: Succeeded', implode("\n", $session->memoryResults()));
        if (!$cancel) {
            $this->assertStringContainsString('other-writer.md', $requests[1]);
        }
        $this->assertSame([], $session->memoryTasks());
    }

    public function testMissingExtractionCursorDoesNotFallBackToEarlierPrivateHistory(): void
    {
        $extractor = new MemoryExtractor();
        $extractor->reset([new UserMessage('boundary')]);
        $messages = [new UserMessage('earlier private conversation')];
        $this->assertSame(0, $extractor->pendingCount($messages));
        $model = new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'https://example.invalid', 200_000, 8_000, false);
        $this->assertFalse($extractor->maybeRun($this->workspace, $model, 'k', $messages,
            static fn () => throw new \LogicException('unexpected request'), static fn ($m, $o) => $o, static fn () => null));
    }

    public function testOverlappingExtractionsCoalesceAndOnlyProcessNewMessages(): void
    {
        $seen = [];
        $stream = static function (Model $model, TranscriptContext $context) use (&$seen): AssistantMessageEventStream {
            $seen[] = json_encode($context->messages, JSON_THROW_ON_ERROR);

            return self::reply(new TextContent('done'));
        };
        $extractor = new MemoryExtractor();
        $model = new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'https://example.invalid', 200_000, 8_000, false);
        $messages = [];
        foreach (['one', 'two', 'latest preference'] as $text) {
            $messages[] = new UserMessage($text);
            $extractor->maybeRun($this->workspace, $model, 'k', $messages, $stream, static fn ($m, $o) => $o, static fn () => null);
        }
        Loop::get()->run();
        $this->assertCount(2, $seen);
        $this->assertStringNotContainsString('latest preference', $seen[0]);
        $this->assertStringContainsString('latest preference', $seen[1]);
        $this->assertStringContainsString('most recent ~2 messages', $seen[1]);
        $this->assertFalse($extractor->running());
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['refused'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['limit'])]
    public function testFailedWritesAndExhaustedTurnsKeepTheCursorAndDoNotNotify(string $mode): void
    {
        $model = new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'https://example.invalid', 200_000, 8_000, false);
        $extractor = new MemoryExtractor();
        $messages = [new UserMessage('save this')];
        $calls = 0;
        $notices = [];
        $stream = static function () use (&$calls, $mode): AssistantMessageEventStream {
            $calls++;
            if ($mode === 'refused' && $calls > 1) {
                return self::reply(new TextContent('done'));
            }

            return self::reply(new ToolCall("write-$calls", 'write', ['path' => 'outside.md', 'content' => 'denied']));
        };
        $params = [$this->workspace, $model, 'k', $messages, $stream, static fn ($m, $o) => $o, static fn () => null, null,
            static function (array $written) use (&$notices): void {
                $notices[] = $written;
            },
        ];
        $this->assertTrue($extractor->maybeRun(...$params));
        Loop::get()->run();
        $this->assertSame($mode === 'limit' ? MemoryExtractor::MAX_TURNS : 2, $calls);
        $this->assertSame([], $notices);
        $this->assertFileDoesNotExist($this->workspace . '/outside.md');
        $this->assertTrue($extractor->maybeRun(...$params), 'failed output did not advance the cursor');
        $extractor->cancel();
        Loop::get()->run();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testManualDreamIsNotUserEvidenceForLaterExtraction(bool $resume): void
    {
        $calls = 0;
        $extracts = [];
        $stream = static function ($model, $context) use (&$calls, &$extracts) {
            $json = json_encode($context->messages, JSON_THROW_ON_ERROR);
            if (str_contains($json, 'memory extraction subagent')) {
                $extracts[] = $json;
            }

            return self::reply(new TextContent(++$calls === 2 ? 'internal consolidation summary' : 'OK'));
        };
        $session = $this->memorySession($stream);
        Async::run(static fn () => $session->prompt("# Dream: Memory Consolidation\nordinary user discussion"));
        Async::run(static fn () => $session->prompt($session->manualDreamPrompt()));
        Loop::get()->run();
        $this->assertSame([], $extracts);
        $this->assertSame('internal consolidation summary', $session->lastAssistantText());
        if ($resume) {
            $path = $session->store()->path;
            $session->dispose();
            $session = $this->memorySession($stream);
            Async::run(static fn () => $session->switchTo($path));
        }
        foreach (['remember this preference', 'remember another preference'] as $input) {
            Async::run(static fn () => $session->prompt($input));
            Loop::get()->run();
        }
        $this->assertCount(2, $extracts);
        $this->assertStringContainsString('ordinary user discussion', $extracts[0]);
        $this->assertStringContainsString('most recent ~4 messages', $extracts[0]);
        $this->assertStringContainsString('most recent ~2 messages', $extracts[1]);
        foreach ($extracts as $json) {
            $this->assertStringNotContainsString('You are performing a dream', $json);
            $this->assertStringNotContainsString('internal consolidation summary', $json);
        }
    }

    public function testOnlySuccessfulManualConsolidationAdvancesTheTimeGate(): void
    {
        $dir = MemoryPaths::projectDir($this->workspace);
        $calls = 0;
        $session = $this->memorySession(static function () use (&$calls): AssistantMessageEventStream {
            return self::reply(++$calls === 1 ? new ToolCall('bad', 'missing', []) : new TextContent('done'));
        });
        Async::run(static fn () => $session->prompt($session->manualDreamPrompt()));
        $this->assertSame(0, \Pig\CodingAgent\Memory\DreamLock::readLastConsolidatedAt($dir));
        Async::run(static fn () => $session->prompt($session->manualDreamPrompt()));
        $this->assertGreaterThan(0, \Pig\CodingAgent\Memory\DreamLock::readLastConsolidatedAt($dir));
    }

    private function memorySession(\Closure $stream, ?\Closure $key = null): AgentSession
    {
        $agent = new Agent(new AgentOptions(streamFn: $stream, getApiKey: $key, apiKey: 'k'));
        $agent->setTools(ToolSet::create($this->workspace, ['write']));
        $agent->setModel(new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'https://example.invalid', 200_000, 8_000, false));
        $session = new AgentSession($agent, $this->workspace, SessionManager::create($this->workspace), Settings::inMemory());
        $session->enableMemoryExtraction();

        return $session;
    }

    private static function reply(TextContent|ToolCall $block): AssistantMessageEventStream
    {
        $stream = new AssistantMessageEventStream();
        $reason = $block instanceof ToolCall ? StopReason::ToolUse : StopReason::Stop;
        $msg = new AssistantMessage([$block], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(), $reason);
        Async::spawn(static function () use ($stream, $msg, $reason): void {
            $stream->push(new StartEvent($msg));
            $stream->push(new DoneEvent($reason, $msg));
        });

        return $stream;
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

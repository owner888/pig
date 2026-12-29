<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use Pig\Agent\Agent;
use Pig\Agent\AgentError;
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
use Pig\Ai\Utils\AssistantMessageEventStream;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Memory\AutoDream;
use Pig\CodingAgent\Memory\DreamLock;
use Pig\CodingAgent\Memory\MemoryPaths;
use Pig\CodingAgent\Memory\MemoryPrompt;
use Pig\CodingAgent\Memory\MemoryToolGuard;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\JsonlSessionStore;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\SqlSessionStore;
use Pig\CodingAgent\Settings;
use Pig\CodingAgent\Tools\ToolSet;
use Pig\Test\AssertsThrows;

final class AutoDreamTest extends ToolTestCase
{
    use AssertsThrows;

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

    // ---- DreamLock -------------------------------------------------------------------------

    public function testLockLifecycleAcquireBlockReclaimAndRollback(): void
    {
        $lockDir = MemoryPaths::projectDir($this->workspace);
        $this->assertNotNull($lockDir);

        $this->assertSame(0, DreamLock::readLastConsolidatedAt($lockDir));

        $t0 = 1_750_000_000;
        $prior = DreamLock::tryAcquire($lockDir, now: $t0, pid: 1111, isPidAlive: static fn (int $p): bool => $p === 1111);
        $this->assertSame(0, $prior);
        $this->assertGreaterThan(0, DreamLock::readLastConsolidatedAt($lockDir));

        // Live holder blocks another process within the stale window.
        $blocked = DreamLock::tryAcquire($lockDir, now: time(), pid: 2222, isPidAlive: static fn (int $p): bool => $p === 1111);
        $this->assertNull($blocked);

        // Dead holder is reclaimed.
        $reclaimed = DreamLock::tryAcquire($lockDir, now: time(), pid: 2222, isPidAlive: static fn (int $p): bool => false);
        $this->assertNotNull($reclaimed);
        $this->assertSame('2222', trim((string) file_get_contents(DreamLock::lockPath($lockDir))));

        // Rollback to prior mtime restores timestamp and clears PID body.
        DreamLock::rollback($lockDir, 1_740_000_000);
        $this->assertSame(1_740_000_000, DreamLock::readLastConsolidatedAt($lockDir));
        $this->assertSame('', file_get_contents(DreamLock::lockPath($lockDir)));

        // Rollback to 0 removes the lock file.
        DreamLock::rollback($lockDir, 0);
        $this->assertSame(0, DreamLock::readLastConsolidatedAt($lockDir));
        $this->assertFileDoesNotExist(DreamLock::lockPath($lockDir));
    }

    public function testStaleLockIsReclaimedEvenWhenPidAppearsLive(): void
    {
        $lockDir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($lockDir);

        $lockFile = DreamLock::lockPath($lockDir);
        file_put_contents($lockFile, '9999');
        touch($lockFile, 1_700_000_000);

        $acquired = DreamLock::tryAcquire(
            $lockDir,
            now: 1_700_000_000 + DreamLock::HOLDER_STALE_SECONDS + 10,
            pid: 5555,
            isPidAlive: static fn (int $p): bool => true,
        );

        $this->assertSame(1_700_000_000, $acquired);
        $this->assertSame('5555', trim((string) file_get_contents($lockFile)));
    }

    public function testListSessionsTouchedSinceFiltersByMtimeAndExcludesCurrent(): void
    {
        $transcriptDir = JsonlSessionStore::directory($this->workspace);
        mkdir($transcriptDir, 0o755, true);

        $since = 1_750_000_000;
        $files = [
            '2026-01-01T00-00-00-000Z_old.jsonl' => $since - 10,
            '2026-01-02T00-00-00-000Z_cur.jsonl' => $since + 50,
            '2026-01-03T00-00-00-000Z_s1.jsonl' => $since + 100,
            '2026-01-04T00-00-00-000Z_s2.jsonl' => $since + 200,
            'notes.txt' => $since + 300,
        ];

        foreach ($files as $name => $mtime) {
            file_put_contents($transcriptDir . '/' . $name, "{}\n");
            touch($transcriptDir . '/' . $name, $mtime);
        }

        $ids = DreamLock::listSessionsTouchedSince($transcriptDir, $since, excludeSessionId: 'cur');
        $this->assertSame(['s2', 's1'], $ids);
    }

    // ---- MemoryToolGuard -------------------------------------------------------------------

    public function testMemoryToolGuardAllowsMemoryWritesAndBlocksOutsideAndSymlinks(): void
    {
        $globalDir = MemoryPaths::globalDir();
        $projectDir = MemoryPaths::projectDir($this->workspace);
        $this->assertNotNull($projectDir);
        MemoryPaths::ensureDir($globalDir);
        MemoryPaths::ensureDir($projectDir);

        $tools = [];
        foreach (MemoryToolGuard::wrap(ToolSet::create($this->workspace, ['read', 'write', 'edit', 'bash']), $this->workspace) as $t) {
            $tools[$t->definition()->name] = $t;
        }

        // Write inside global and project memory directories succeeds.
        $tools['write']->execute('w1', ['path' => $globalDir . '/user_role.md', 'content' => "Global\n"]);
        $tools['write']->execute('w2', ['path' => $projectDir . '/MEMORY.md', 'content' => "- [A](a.md) — note\n"]);
        $this->assertFileExists($globalDir . '/user_role.md');
        $this->assertFileExists($projectDir . '/MEMORY.md');

        // Write outside memory directories is denied.
        $this->assertThrows(
            AgentError::class,
            fn () => $tools['write']->execute('w3', ['path' => $this->workspace . '/outside.md', 'content' => 'nope']),
            'only permitted for paths inside',
        );

        // Path traversal escaping memory directory is denied.
        $this->assertThrows(
            AgentError::class,
            fn () => $tools['write']->execute('w4', ['path' => $globalDir . '/../../escape.md', 'content' => 'nope']),
            'only permitted for paths inside',
        );

        // Symlink inside memory directory pointing outside is denied.
        $outside = $this->workspace . '/secret.txt';
        file_put_contents($outside, 'secret');
        symlink($outside, $globalDir . '/link.md');
        $this->assertThrows(
            AgentError::class,
            fn () => $tools['write']->execute('w5', ['path' => $globalDir . '/link.md', 'content' => 'pwn']),
            'only permitted for paths inside',
        );
    }

    public function testMemoryToolGuardBashReadOnlyFilter(): void
    {
        // Allowed read-only commands.
        $this->assertTrue(MemoryToolGuard::isReadOnlyBashCommand('ls -la /tmp'));
        $this->assertTrue(MemoryToolGuard::isReadOnlyBashCommand('grep -rn "error" "/tmp/sessions/" --include="*.jsonl" | tail -50'));
        $this->assertTrue(MemoryToolGuard::isReadOnlyBashCommand('find /tmp -name "*.md" | sort | head -20'));
        $this->assertTrue(MemoryToolGuard::isReadOnlyBashCommand('wc -l /tmp/MEMORY.md'));

        // Denied destructive / write / injection commands.
        $this->assertFalse(MemoryToolGuard::isReadOnlyBashCommand(''));
        $this->assertFalse(MemoryToolGuard::isReadOnlyBashCommand('rm -rf /tmp/foo'));
        $this->assertFalse(MemoryToolGuard::isReadOnlyBashCommand('echo hi > /tmp/x'));
        $this->assertFalse(MemoryToolGuard::isReadOnlyBashCommand('ls && rm /tmp/x'));
        $this->assertFalse(MemoryToolGuard::isReadOnlyBashCommand('ls; touch /tmp/x'));
        $this->assertFalse(MemoryToolGuard::isReadOnlyBashCommand('ls $(rm /tmp/x)'));
        $this->assertFalse(MemoryToolGuard::isReadOnlyBashCommand('find /tmp -delete'));
        $this->assertFalse(MemoryToolGuard::isReadOnlyBashCommand('find /tmp -exec rm {} +'));
        $this->assertFalse(MemoryToolGuard::isReadOnlyBashCommand('sort -o /tmp/out /tmp/in'));
        $this->assertFalse(MemoryToolGuard::isReadOnlyBashCommand('php -r "unlink(1);"'));
    }

    // ---- AutoDream gates & execution -------------------------------------------------------

    public function testAutoDreamGatesAndBackgroundExecutionAndRollback(): void
    {
        $transcriptDir = JsonlSessionStore::directory($this->workspace);
        mkdir($transcriptDir, 0o755, true);
        $lockDir = MemoryPaths::projectDir($this->workspace);
        $this->assertNotNull($lockDir);
        MemoryPaths::ensureDir($lockDir);

        $now = time();
        // Seed 5 recent other sessions.
        for ($i = 1; $i <= 5; $i++) {
            $path = $transcriptDir . "/2026-12-26T00-00-0{$i}-000Z_s{$i}.jsonl";
            file_put_contents($path, "{}\n");
            touch($path, $now - 60);
        }

        // Gate 1: recent consolidation blocks execution.
        DreamLock::recordConsolidation($lockDir);
        $dream = new AutoDream();
        $calls = 0;
        $model = new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 8_000, false);

        $stream = function (Model $m, TranscriptContext $ctx, SimpleStreamOptions $o) use (&$calls): AssistantMessageEventStream {
            $calls++;
            $msg = new AssistantMessage([new TextContent('Consolidated.')], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(100, 20, 0, 0, 120), StopReason::Stop);
            $s = new AssistantMessageEventStream();
            Async::spawn(static function () use ($s, $msg): void {
                $s->push(new StartEvent($msg));
                $s->push(new DoneEvent(StopReason::Stop, $msg));
                $s->end();
            });

            return $s;
        };
        $buildOptions = static fn (Model $m, SimpleStreamOptions $o): SimpleStreamOptions => $o;
        $recorded = [];
        $recordUsage = static function (string $provider, string $modelId, Usage $usage) use (&$recorded): void {
            $recorded[] = [$provider, $modelId, $usage->totalTokens];
        };

        $this->assertFalse($dream->maybeRun($this->workspace, $model, 'k', 'current', $stream, $buildOptions, $recordUsage, minHours: 24, minSessions: 5));
        $this->assertSame(0, $calls);

        // Age lock past 24h → gates open → runs subagent, records usage, updates lock mtime.
        $oldMtime = $now - 30 * 3600;
        touch(DreamLock::lockPath($lockDir), $oldMtime);
        $completed = false;

        $started = $dream->maybeRun(
            $this->workspace,
            $model,
            'k',
            'current',
            $stream,
            $buildOptions,
            $recordUsage,
            minHours: 24,
            minSessions: 5,
            onCompleted: static function () use (&$completed): void {
                $completed = true;
            },
        );
        $this->assertTrue($started);
        Loop::get()->run();

        $this->assertTrue($completed);
        $this->assertSame(1, $calls);
        $this->assertSame([['anthropic', 'test-model', 120]], $recorded);
        $this->assertGreaterThan($oldMtime, DreamLock::readLastConsolidatedAt($lockDir));

        // Failure rolls back lock mtime to pre-acquire timestamp.
        $dream2 = new AutoDream();
        $beforeFail = $now - 48 * 3600;
        touch(DreamLock::lockPath($lockDir), $beforeFail);
        $failStream = static function (): AssistantMessageEventStream {
            $msg = new AssistantMessage([], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(0, 0, 0, 0, 0), StopReason::Error, 'boom');
            $s = new AssistantMessageEventStream();
            Async::spawn(static function () use ($s, $msg): void {
                $s->push(new StartEvent($msg));
                $s->push(new ErrorEvent(StopReason::Error, $msg));
                $s->end();
            });

            return $s;
        };

        $startedFail = $dream2->maybeRun($this->workspace, $model, 'k', 'current', $failStream, $buildOptions, $recordUsage, minHours: 24, minSessions: 5);
        $this->assertTrue($startedFail);
        Loop::get()->run();

        $this->assertSame($beforeFail, DreamLock::readLastConsolidatedAt($lockDir));
    }

    public function testAutoDreamSubagentCanEditMemoryFilesAndSessionIntegratesCleanly(): void
    {
        $transcriptDir = JsonlSessionStore::directory($this->workspace);
        mkdir($transcriptDir, 0o755, true);
        $lockDir = MemoryPaths::projectDir($this->workspace);
        $this->assertNotNull($lockDir);
        MemoryPaths::ensureDir($lockDir);

        $now = time();
        for ($i = 1; $i <= 5; $i++) {
            $path = $transcriptDir . "/2026-12-26T00-00-0{$i}-000Z_prev{$i}.jsonl";
            file_put_contents($path, "{}\n");
            touch($path, $now - 60);
        }

        $callIndex = 0;
        $targetFile = $lockDir . '/MEMORY.md';
        $stream = function (Model $m, TranscriptContext $ctx, SimpleStreamOptions $o) use (&$callIndex, $targetFile): AssistantMessageEventStream {
            $callIndex++;
            // Call 1: main prompt answer. Call 2: autoDream writes MEMORY.md. Call 3: autoDream finishes.
            $msg = match ($callIndex) {
                1 => new AssistantMessage([new TextContent('Done.')], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(10, 5, 0, 0, 15), StopReason::Stop),
                2 => new AssistantMessage([new ToolCall('tc1', 'write', ['path' => $targetFile, 'content' => "- [Kept](kept.md) — pruned index\n"])], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(50, 20, 0, 0, 70), StopReason::ToolUse),
                default => new AssistantMessage([new TextContent('Pruned 1 stale entry.')], Api::AnthropicMessages, 'anthropic', 'test-model', new Usage(60, 10, 0, 0, 70), StopReason::Stop),
            };
            $s = new AssistantMessageEventStream();
            Async::spawn(static function () use ($s, $msg): void {
                $s->push(new StartEvent($msg));
                $s->push(new DoneEvent($msg->stopReason, $msg));
                $s->end();
            });

            return $s;
        };

        $agent = new Agent(new AgentOptions(streamFn: $stream, apiKey: 'test-key'));
        $agent->setModel(new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 8_000, false));
        $store = SessionManager::create($this->workspace);
        $settings = Settings::inMemory(['autoDream' => ['enabled' => true, 'minHours' => 24, 'minSessions' => 5]]);
        $session = new AgentSession($agent, $this->workspace, $store, $settings);
        $session->enableAutoDream();
        $notices = [];
        $session->onMemorySaved(static function (string $notice) use (&$notices): void {
            $notices[] = $notice;
        });

        Async::run(static fn () => $session->prompt('hello'));
        Loop::get()->run();

        $this->assertSame(3, $callIndex);
        $this->assertSame([], $notices, 'an index edit is not another topic');
        $this->assertSame("- [Kept](kept.md) — pruned index\n", file_get_contents($targetFile));
        $this->assertGreaterThan(0, DreamLock::readLastConsolidatedAt($lockDir));
    }

    public function testCancellationBeforeTheWorkerStartsImmediatelyRestoresTheLock(): void
    {
        $dir = JsonlSessionStore::directory($this->workspace);
        mkdir($dir, 0o755, true);
        touch($dir . '/previous.jsonl');
        $dream = new AutoDream();
        $calls = 0;
        $started = $dream->maybeRun(
            $this->workspace,
            new Model('test-model', 'Test', Api::AnthropicMessages, 'anthropic', 'https://example.invalid', 200_000, 8_000, false),
            'k',
            'current',
            static function () use (&$calls): void {
                $calls++;
            },
            static fn (Model $m, SimpleStreamOptions $o) => $o,
            static fn () => null,
            minSessions: 1,
        );
        $this->assertTrue($started);
        $this->assertTrue($dream->running());
        $dream->cancel();
        $this->assertFalse($dream->running());
        $this->assertSame(0, DreamLock::readLastConsolidatedAt(MemoryPaths::projectDir($this->workspace)));
        Loop::get()->run();
        $this->assertSame(0, $calls);
    }

    public function testSqlDreamCountsOnlyThisAccountsOtherLiveSessionsInThisFolder(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('needs pdo_sqlite');
        }

        $store = SqlSessionStore::open('sqlite::memory:');
        $cwd = $this->workspace;
        $files = JsonlSessionStore::directory($cwd);
        mkdir($files, 0o700, true);
        file_put_contents($files . '/2026_obsolete.jsonl', "{}\n");
        foreach (['current_id', 'other_id', 'deleted', 'elsewhere', 'foreign', 'unowned'] as $id) {
            $writer = match ($id) {
                'foreign' => 'b',
                'unowned' => null,
                default => 'a',
            };
            $folder = $id === 'elsewhere' ? '/other' : $cwd;
            $path = $store->locationFor($folder, "2026_{$id}");
            $store->withOwner($writer)->create($path, json_encode(['type' => 'session', 'cwd' => $folder, 'id' => $id]));
            if ($id === 'deleted') {
                $store->remove($path);
            }
        }

        SessionManager::withSessionStore($store->withOwner('a'), static function () use ($cwd, $files): void {
            $prompt = AutoDream::buildManualPrompt($cwd, 'current_id');
            self::assertStringContainsString("Sessions since last consolidation (1):\n- other_id", $prompt);
            self::assertStringNotContainsString($files, $prompt);
            self::assertStringNotContainsString('*.jsonl', MemoryPrompt::build($cwd, ToolSet::CODING));
            $model = new Model('test', 'Test', Api::AnthropicMessages, 'anthropic', 'http://127.0.0.1:1', 200_000, 8_000, false);
            $never = static fn () => self::fail('Cancelled before the model runs');
            $args = [$cwd, $model, 'k', 'current_id', $never, $never, $never];
            self::assertFalse((new AutoDream())->maybeRun(...$args, minSessions: 2));
            $dream = new AutoDream();
            self::assertTrue($dream->maybeRun(...$args, minSessions: 1));
            $dream->cancel();
            Loop::get()->run();
        });
    }

    public function testSqlConsolidationReadsOneScopedExcerptOnlyWhenRequested(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('needs pdo_sqlite');
        }
        $db = SqlSessionStore::open('sqlite::memory:');
        foreach (['current', 'prior', 'other'] as $id) {
            $header = json_encode(['type' => 'session', 'id' => $id, 'cwd' => $this->workspace]);
            $entry = json_encode(['type' => 'message', 'message' => ['role' => 'user', 'content' => "history-match-{$id}"]]);
            $db->withOwner($id === 'other' ? 'b' : 'a')->create("sql:2026_{$id}.jsonl", "{$header}\n{$entry}\n");
        }

        $requests = [];
        $stream = static function (Model $model, TranscriptContext $context) use (&$requests): AssistantMessageEventStream {
            $requests[] = json_encode($context->messages, JSON_THROW_ON_ERROR);
            $call = count($requests) === 1;
            $block = $call ? new ToolCall('find', 'session_search', ['term' => 'history-match']) : new TextContent('Done');
            $msg = new AssistantMessage([$block], Api::AnthropicMessages, 'anthropic', 'test', new Usage(), $call ? StopReason::ToolUse : StopReason::Stop);
            $events = new AssistantMessageEventStream();
            Async::spawn(static function () use ($events, $msg): void {
                $events->push(new StartEvent($msg));
                $events->push(new DoneEvent($msg->stopReason, $msg));
                $events->end();
            });

            return $events;
        };
        SessionManager::useSessionStore($db->withOwner('a'));
        try {
            $model = new Model('test', 'Test', Api::AnthropicMessages, 'anthropic', 'https://example.invalid', 200_000, 8_000, false);
            $dream = new AutoDream();
            self::assertTrue($dream->maybeRun(
                $this->workspace, $model, 'k', 'current', $stream,
                static fn ($m, $options) => $options, static fn () => null, minSessions: 1,
            ));
            Loop::get()->run();
            self::assertCount(2, $requests);
            self::assertStringNotContainsString('history-match-', $requests[0]);
            self::assertStringContainsString('history-match-prior', $requests[1]);
            self::assertStringNotContainsString('history-match-other', $requests[1]);
            self::assertStringNotContainsString('history-match-current', $requests[1]);
            self::assertGreaterThan(0, DreamLock::readLastConsolidatedAt(MemoryPaths::projectDir($this->workspace)));
        } finally {
            SessionManager::useSessionStore(null);
        }
    }

    public function testManualDreamPromptDoesNotStampTheLock(): void
    {
        $lockDir = MemoryPaths::projectDir($this->workspace);
        $this->assertNotNull($lockDir);

        $prompt = AutoDream::buildManualPrompt($this->workspace, 'cur-session');
        $this->assertStringContainsString('# Dream: Memory Consolidation', $prompt);
        $this->assertStringNotContainsString('Tool constraints for this run', $prompt);
        $this->assertSame(0, DreamLock::readLastConsolidatedAt($lockDir));
    }

    public function testSettingsDefaultsAndOverridesForAutoDream(): void
    {
        $defaults = Settings::inMemory();
        $this->assertTrue($defaults->autoDreamEnabled());
        $this->assertSame(AutoDream::DEFAULT_MIN_HOURS, $defaults->autoDreamMinHours());
        $this->assertSame(AutoDream::DEFAULT_MIN_SESSIONS, $defaults->autoDreamMinSessions());

        $custom = Settings::inMemory(['autoDream' => ['enabled' => false, 'minHours' => 12, 'minSessions' => 3]]);
        $this->assertFalse($custom->autoDreamEnabled());
        $this->assertSame(12, $custom->autoDreamMinHours());
        $this->assertSame(3, $custom->autoDreamMinSessions());
    }
}

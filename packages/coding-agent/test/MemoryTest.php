<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use Pig\Agent\AgentError;
use Pig\Async\Async;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Config;
use Pig\CodingAgent\Memory\MemoryControls;
use Pig\CodingAgent\Memory\MemoryIndex;
use Pig\CodingAgent\Memory\MemoryPaths;
use Pig\CodingAgent\Memory\MemoryPrompt;
use Pig\CodingAgent\Memory\MemoryStore;
use Pig\CodingAgent\Prompt\SystemPrompt;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\SqlSessionStore;
use Pig\CodingAgent\Settings;
use Pig\CodingAgent\Tools\ReadTool;
use Pig\CodingAgent\Tools\ToolSet;

final class MemoryTest extends ToolTestCase
{
    private string $home;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->home = $this->cwd . '/pig-home';
        mkdir($this->home, 0o755, true);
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

    // ---- paths -----------------------------------------------------------------------------

    public function testGlobalAndProjectPathsResolveCleanly(): void
    {
        $workspace = $this->cwd . '/app';
        mkdir($workspace, 0o755, true);

        $this->assertSame($this->home . '/memory', MemoryPaths::globalDir());
        $projectDir = MemoryPaths::projectDir($workspace);
        $this->assertNotNull($projectDir);
        $this->assertStringStartsWith($this->home . '/projects/--', $projectDir);
        $this->assertStringEndsWith('--/memory', $projectDir);
    }

    public function testHomeAndAgentDirUseGlobalOnlyMode(): void
    {
        $this->assertNull(MemoryPaths::projectDir(Config::userHome()));
        $this->assertNull(MemoryPaths::projectDir($this->home));
        $this->assertNull(MemoryPaths::projectDir('/'));
    }

    public function testLinkedGitWorktreeSharesCanonicalProjectMemoryDir(): void
    {
        $repo = $this->cwd . '/repo';
        $worktree = $this->cwd . '/repo-wt';
        mkdir($repo . '/.git/worktrees/wt1', 0o755, true);
        file_put_contents($repo . '/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($repo . '/.git/worktrees/wt1/HEAD', "ref: refs/heads/feat\n");
        file_put_contents($repo . '/.git/worktrees/wt1/commondir', "../..\n");

        mkdir($worktree . '/sub', 0o755, true);
        file_put_contents($worktree . '/.git', 'gitdir: ' . $repo . "/.git/worktrees/wt1\n");

        $this->assertSame(
            MemoryPaths::projectDir($repo),
            MemoryPaths::projectDir($worktree . '/sub'),
        );
    }

    public function testDisableEnvFlagRespectsTruthyValues(): void
    {
        $this->assertFalse(MemoryPaths::isDisabledByEnv());

        putenv(MemoryPaths::DISABLE_ENV . '=1');
        $this->assertTrue(MemoryPaths::isDisabledByEnv());

        putenv(MemoryPaths::DISABLE_ENV . '=true');
        $this->assertTrue(MemoryPaths::isDisabledByEnv());

        putenv(MemoryPaths::DISABLE_ENV . '=0');
        $this->assertFalse(MemoryPaths::isDisabledByEnv());
    }

    // ---- store: truncation, scanning, freshness -------------------------------------------

    public function testDeletingNestedTopicLeavesSameNamedRootTopicAndProtectsIndex(): void
    {
        $dir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($dir . '/folder');
        file_put_contents($dir . '/note.md', 'root');
        file_put_contents($dir . '/folder/note.md', 'nested');
        file_put_contents($dir . '/MEMORY.md', "- [Root](note.md)\n- [Nested](folder/note.md)\n");
        MemoryIndex::deleteTopic($this->cwd, $dir, 'folder/note.md');
        $this->assertFileDoesNotExist($dir . '/folder/note.md');
        $this->assertSame('root', file_get_contents($dir . '/note.md'));
        $this->assertSame("- [Root](note.md)\n", file_get_contents($dir . '/MEMORY.md'));
        $this->expectException(\RuntimeException::class);
        MemoryIndex::deleteTopic($this->cwd, $dir, 'MEMORY.md');
    }

    public function testCheckIndexReportsMissingDuplicateAndUnlinkedTopicsWithoutChangingFiles(): void
    {
        $dir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($dir);
        file_put_contents($dir . '/note one.md', 'note');
        file_put_contents($dir . '/other.md', 'other');
        $index = "- [First](note%20one.md)\n- [Again](./note one.md)\n- [Gone](gone.md)\n- [External](https://example.invalid/doc.md)\n";
        file_put_contents($dir . '/MEMORY.md', $index);
        $this->assertSame([
            'Duplicate link (line 2): note one.md',
            'Missing topic (line 3): gone.md',
            'Unindexed topic: other.md',
        ], MemoryIndex::issues($dir));
        $this->assertSame($index, file_get_contents($dir . '/MEMORY.md'));
    }

    public function testEntrypointTruncatesByLinesAndBytesAtNewlineBoundary(): void
    {
        $short = MemoryStore::truncateEntrypoint("- [Role](user_role.md) — senior Go dev\n");
        $this->assertFalse($short['wasLineTruncated']);
        $this->assertFalse($short['wasByteTruncated']);
        $this->assertSame('- [Role](user_role.md) — senior Go dev', $short['content']);

        $manyLines = implode("\n", array_map(static fn (int $i): string => "- [Item {$i}](m{$i}.md) — note", range(1, 220)));
        $byLines = MemoryStore::truncateEntrypoint($manyLines);
        $this->assertTrue($byLines['wasLineTruncated']);
        $this->assertFalse($byLines['wasByteTruncated']);
        $this->assertStringContainsString('> WARNING: MEMORY.md is 220 lines (limit: 200).', $byLines['content']);
        $this->assertStringContainsString('Item 200', $byLines['content']);
        $this->assertStringNotContainsString('Item 201', $byLines['content']);

        $longLines = implode("\n", array_map(static fn (int $i): string => sprintf('- [Long %02d](l%02d.md) — %s', $i, $i, str_repeat('a', 1_000)), range(1, 35)));
        $byBytes = MemoryStore::truncateEntrypoint($longLines);
        $this->assertFalse($byBytes['wasLineTruncated']);
        $this->assertTrue($byBytes['wasByteTruncated']);
        $this->assertStringContainsString('> WARNING: MEMORY.md is ', $byBytes['content']);
        $this->assertStringContainsString('index entries are too long', $byBytes['content']);
    }

    public function testScanFilesParsesFrontmatterSortsNewestFirstAndSkipsMalformedYaml(): void
    {
        $dir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($dir);

        file_put_contents($dir . '/MEMORY.md', "- [Role](user_role.md) — role\n");
        file_put_contents($dir . '/user_role.md', "---\nname: role\ndescription: Senior Go engineer\ntype: user\n---\n\nDetails.");
        file_put_contents($dir . '/feedback_terse.md', "---\nname: terse\ndescription: No trailing summaries\ntype: feedback\n---\n\nKeep it short.");
        file_put_contents($dir . '/broken.md', "---\n: [broken yaml\n---\n\nBody.");

        touch($dir . '/user_role.md', 1_700_000_000);
        touch($dir . '/feedback_terse.md', 1_700_100_000);
        touch($dir . '/broken.md', 1_699_000_000);

        $files = MemoryStore::scanFiles($dir, 'global');

        $this->assertCount(3, $files);
        $this->assertSame('global/feedback_terse.md', $files[0]['filename']);
        $this->assertSame('feedback', $files[0]['type']);
        $this->assertSame('No trailing summaries', $files[0]['description']);
        $this->assertSame('global/user_role.md', $files[1]['filename']);
        $this->assertSame('global/broken.md', $files[2]['filename']);
        $this->assertNull($files[2]['type']);

        $manifest = MemoryStore::formatManifest($files);
        $this->assertStringContainsString('- [feedback] global/feedback_terse.md (', $manifest);
        $this->assertStringContainsString(': No trailing summaries', $manifest);
    }

    public function testFreshnessNoteFiresOnlyAfterOneDay(): void
    {
        $now = 1_750_000_000;

        $this->assertSame('today', MemoryStore::ageText($now - 3600, $now));
        $this->assertSame('', MemoryStore::freshnessNote($now - 3600, $now));

        $this->assertSame('yesterday', MemoryStore::ageText($now - 90_000, $now));
        $this->assertSame('', MemoryStore::freshnessNote($now - 90_000, $now));

        $stale = MemoryStore::freshnessNote($now - 5 * 86_400, $now);
        $this->assertStringStartsWith('<system-reminder>This memory is 5 days old.', $stale);
        $this->assertStringEndsWith("</system-reminder>\n", $stale);
    }

    // ---- prompts ---------------------------------------------------------------------------

    public function testCombinedPromptPreservesCoreSectionsAndDualScope(): void
    {
        $workspace = $this->cwd . '/my-app';
        mkdir($workspace, 0o755, true);

        $globalDir = MemoryPaths::globalDir();
        $projectDir = MemoryPaths::projectDir($workspace);
        $this->assertNotNull($projectDir);

        MemoryPaths::ensureDir($globalDir);
        MemoryPaths::ensureDir($projectDir);
        file_put_contents($globalDir . '/MEMORY.md', "- [Terse](feedback_terse.md) — no trailing summaries\n");
        file_put_contents($projectDir . '/MEMORY.md', "- [Freeze](project_freeze.md) — merge freeze 2026-03-05\n");

        $prompt = MemoryPrompt::build($workspace, ToolSet::CODING);
        $this->assertNotNull($prompt);

        $this->assertLessThan(5000, strlen($prompt), 'short guidance leaves room for the two indexes');
        $this->assertStringContainsString('## Memory scope', $prompt);
        $this->assertStringContainsString('<scope>always global</scope>', $prompt);
        $this->assertStringContainsString('only in Project, including their index links', $prompt);
        $this->assertStringContainsString('General preferences belong in Global', $prompt);
        $this->assertStringContainsString('## What NOT to save in memory', $prompt);
        $this->assertStringContainsString('never save API keys, passwords, private keys, or auth tokens', $prompt);
        $this->assertStringContainsString('## How to save memories', $prompt);
        $this->assertStringContainsString('## Before recommending from memory', $prompt);
        $this->assertStringContainsString('"The memory says X exists" is not the same as "X exists now."', $prompt);
        $this->assertStringContainsString('## Global MEMORY.md', $prompt);
        $this->assertStringContainsString('no trailing summaries', $prompt);
        $this->assertStringContainsString('## Project MEMORY.md', $prompt);
        $this->assertStringContainsString('merge freeze 2026-03-05', $prompt);
        $this->assertStringContainsString('grep -rn "<search term>"', $prompt);
    }

    public function testGlobalOnlyAndReadOnlyAndNoToolsVariants(): void
    {
        $globalOnly = MemoryPrompt::build(Config::userHome(), ToolSet::CODING);
        $this->assertNotNull($globalOnly);
        $this->assertStringNotContainsString('## Memory scope', $globalOnly);
        $this->assertStringNotContainsString('only in Project', $globalOnly);
        $this->assertStringContainsString('## MEMORY.md', $globalOnly);

        $workspace = $this->cwd . '/ro-app';
        mkdir($workspace, 0o755, true);
        $readOnly = MemoryPrompt::build($workspace, ToolSet::READ_ONLY);
        $this->assertNotNull($readOnly);
        $this->assertStringContainsString('read-only access', $readOnly);
        $this->assertStringNotContainsString('## How to save memories', $readOnly);
        $this->assertStringContainsString('grep with pattern="<search term>"', $readOnly);

        $this->assertNull(MemoryPrompt::build($workspace, []));
    }

    public function testAuxiliaryPromptBuildersContainExpectedGuidance(): void
    {
        $globalDir = MemoryPaths::globalDir();
        $extract = MemoryPrompt::buildExtractPrompt(12, $globalDir, '/tmp/proj/memory', '- [user] u.md (2026-01-01T00:00:00.000Z): desc');
        $this->assertStringContainsString('memory extraction subagent', $extract);
        $this->assertStringContainsString('turn 1 — issue all read calls in parallel', $extract);
        $this->assertStringContainsString('## Existing memory files', $extract);
        $this->assertStringContainsString('Omit unknown dates', $extract);
        $this->assertStringContainsString('only in Project, including their index links', $extract);
        $this->assertStringContainsString('replace the superseded value', $extract);
        $this->assertStringContainsString('remove the fact from topics and index', $extract);

        $recallSys = MemoryPrompt::buildRecallSystemPrompt();
        $this->assertStringContainsString('useful to pig', $recallSys);
        $this->assertStringContainsString('warnings, gotchas, or known issues', $recallSys);

        $recallUser = MemoryPrompt::buildRecallUserMessage('fix tests', '- [feedback] f.md: no mocks', ['bash', 'read']);
        $this->assertStringContainsString('Recently used tools: bash, read', $recallUser);

        $dream = MemoryPrompt::buildConsolidationPrompt($globalDir, '/tmp/proj/memory', '/tmp/sessions', ['sess-1']);
        $this->assertStringContainsString('# Dream: Memory Consolidation', $dream);
        $this->assertStringContainsString('## Phase 4 — Prune and index', $dream);
        $this->assertStringContainsString('only when the original reference date is known', $dream);
        $this->assertStringContainsString('Sessions since last consolidation (1):', $dream);
    }

    // ---- ReadTool freshness note -----------------------------------------------------------

    public function testReadToolPrependsFreshnessReminderOnStaleMemoryTopicFile(): void
    {
        $dir = MemoryPaths::globalDir();
        MemoryPaths::ensureDir($dir);

        $stalePath = $dir . '/project_old.md';
        $freshPath = $dir . '/user_fresh.md';
        $indexPath = $dir . '/MEMORY.md';
        file_put_contents($stalePath, "Old fact.\n");
        file_put_contents($freshPath, "Fresh fact.\n");
        file_put_contents($indexPath, "- [Old](project_old.md) — old\n");
        touch($stalePath, time() - 10 * 86_400);
        touch($indexPath, time() - 10 * 86_400);

        $tool = new ReadTool($this->cwd);

        $staleOut = $tool->execute('c1', ['path' => $stalePath])->content[0]->text;
        $this->assertStringStartsWith('<system-reminder>This memory is 10 days old.', $staleOut);
        $this->assertStringContainsString('Old fact.', $staleOut);

        $freshOut = $tool->execute('c2', ['path' => $freshPath])->content[0]->text;
        $this->assertStringNotContainsString('<system-reminder>', $freshOut);

        $indexOut = $tool->execute('c3', ['path' => $indexPath])->content[0]->text;
        $this->assertStringNotContainsString('<system-reminder>', $indexOut);
    }

    // ---- SystemPrompt & CodingAgent::session integration ----------------------------------

    public function testSystemPromptPlacesMemorySectionBeforeCwdWhenProvided(): void
    {
        $sections = SystemPrompt::sections($this->cwd, ToolSet::CODING, contextFiles: [], memory: '# Memory');
        $keys = array_keys($sections);

        $this->assertContains('memory', $keys);
        $this->assertSame('cwd', $keys[count($keys) - 1]);
        $this->assertSame('memory', $keys[count($keys) - 2]);
        $this->assertSame("<memory>\n# Memory\n</memory>", $sections['memory']);
    }

    public function testSqliteHistoryToolFollowsSelectionAndCannotReadAfterMemoryIsDisabled(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('needs pdo_sqlite');
        }
        $workspace = $this->cwd . '/project';
        mkdir($workspace);
        $store = SqlSessionStore::open('sqlite::memory:')->withOwner('one');
        $lines = [json_encode(['type' => 'session', 'id' => 'older', 'cwd' => $workspace])];
        for ($i = 0; $i < 12; ++$i) {
            $lines[] = json_encode(['type' => 'message', 'message' => [
                'role' => 'user', 'content' => str_repeat('文', 600) . "背景{$i}" . str_repeat('字', 600),
            ]]);
        }
        $store->create('sql:2026_older.jsonl', implode("\n", $lines));
        $settings = Settings::inMemory(['defaultTools' => ['+codemode']]);
        SessionManager::useSessionStore($store);
        try {
            $start = static fn (?array $tools = null, bool $save = true, ?array $excluded = null) => Async::run(static fn () => CodingAgent::session(
                $workspace,
                $settings,
                Auth::inMemory($settings),
                tools: $tools,
                excludeTools: $excluded,
                save: $save,
                withExtensions: false,
                withSkills: false,
                withPromptTemplates: false,
                withContextFiles: false,
            ))->session;
            self::assertNotContains('session_search', $start(['read', 'bash'])->activeTools());
            self::assertNotContains('session_search', $start(save: false)->activeTools());
            self::assertNotContains('session_search', $start(excluded: ['session_search'])->activeTools());
            self::assertNotContains('session_search', $start(['-session_search'])->activeTools());
            $session = $start();
            self::assertContains('session_search', $session->activeTools());
            self::assertStringContainsString('session_search', $session->systemPrompt());
            $result = $session->executeTool('session_search', ['term' => '背景']);
            $hits = json_decode($result->content[0]->text, true, flags: JSON_THROW_ON_ERROR);
            self::assertCount(8, $hits);
            self::assertStringContainsString('背景11', $hits[0]['excerpt']);
            self::assertSame(400, mb_strlen($hits[0]['excerpt'], 'UTF-8'));
            self::assertSame(['session', 'seq', 'role', 'excerpt'], array_keys($hits[0]));
            self::assertSame('older', $hits[0]['session']);
            $stale = null;
            foreach ($session->callableTools() as $tool) {
                if ($tool->definition()->name === 'session_search') {
                    $stale = $tool;
                }
            }
            self::assertNotNull($stale);
            $controls = new MemoryControls($session, $settings);
            $controls->set('memory', false);
            self::assertNotContains('session_search', $session->activeTools());
            try {
                $stale->execute('late', ['term' => '背景']);
                self::fail('The old definition must check current permissions');
            } catch (AgentError $error) {
                self::assertStringContainsString('not available', $error->getMessage());
            }
            $controls->set('memory', true);
            self::assertContains('session_search', $session->activeTools());
            $session->goIncognito();
            self::assertNotContains('session_search', $session->activeTools());
            self::assertStringNotContainsString('session_search', $session->systemPrompt());
            $this->expectException(AgentError::class);
            $this->expectExceptionMessage('not available');
            $stale->execute('private', ['term' => '背景']);
        } finally {
            SessionManager::useSessionStore(null);
        }
    }

    public function testCodingAgentSessionRespectsMemorySettingAndIncognito(): void
    {
        $workspace = $this->cwd . '/proj';
        mkdir($workspace, 0o755, true);

        $enabledSettings = Settings::inMemory();
        $enabled = Async::run(static fn () => CodingAgent::session(
            $workspace,
            $enabledSettings,
            Auth::inMemory($enabledSettings),
            save: false,
            withExtensions: false,
            withSkills: false,
            withPromptTemplates: false,
            withContextFiles: false,
        ));
        $this->assertStringContainsString('<memory>', $enabled->session->systemPrompt());
        file_put_contents(MemoryPaths::entrypoint(MemoryPaths::globalDir()), 'updated-index-marker');
        $loadout = $enabled->session->loadout();
        $loadout->invalidateMemoryCache();
        $this->assertStringNotContainsString('updated-index-marker', $enabled->session->systemPrompt());
        $loadout->refreshMemory();
        $this->assertStringContainsString('updated-index-marker', $enabled->session->systemPrompt());
        $global = MemoryPaths::entrypoint(MemoryPaths::globalDir());
        $project = MemoryPaths::entrypoint(MemoryPaths::projectDir($workspace));
        $mtime = filemtime($global);
        file_put_contents($global, 'another-index-marker');
        touch($global, $mtime);
        file_put_contents($project, 'project-index-marker');
        $loadout->refreshMemory();
        $this->assertStringContainsString('another-index-marker', $enabled->session->systemPrompt());
        $this->assertStringContainsString('project-index-marker', $enabled->session->systemPrompt());
        unlink($project);
        $loadout->refreshMemory();
        $this->assertStringNotContainsString('project-index-marker', $enabled->session->systemPrompt());
        $enabled->session->goIncognito();
        $this->assertStringNotContainsString('<memory>', $enabled->session->systemPrompt());
        $this->assertStringNotContainsString('updated-index-marker', $enabled->session->systemPrompt());

        $disabledSettings = Settings::inMemory(['memory' => ['enabled' => false]]);
        $disabled = Async::run(static fn () => CodingAgent::session(
            $workspace,
            $disabledSettings,
            Auth::inMemory($disabledSettings),
            save: false,
            withExtensions: false,
            withSkills: false,
            withPromptTemplates: false,
            withContextFiles: false,
        ));
        $this->assertStringNotContainsString('<memory>', $disabled->session->systemPrompt());

        $incognito = Async::run(static fn () => CodingAgent::session(
            $workspace,
            $enabledSettings,
            Auth::inMemory($enabledSettings),
            save: false,
            withExtensions: false,
            withSkills: false,
            withPromptTemplates: false,
            withContextFiles: false,
            incognito: true,
        ));
        $this->assertStringNotContainsString('<memory>', $incognito->session->systemPrompt());
    }
}

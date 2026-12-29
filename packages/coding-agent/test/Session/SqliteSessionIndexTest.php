<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Session;

use PDO;
use Pig\Agent\AgentError;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\SqlSessionStore;
use Pig\CodingAgent\Test\ToolTestCase;

final class SqliteSessionIndexTest extends ToolTestCase
{
    private SqlSessionStore $store;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('needs pdo_sqlite');
        }
        $this->store = SqlSessionStore::open('sqlite:' . $this->cwd . '/test.db', prefix: 'trial_');
    }

    #[\Override]
    protected function tearDown(): void
    {
        unset($this->store);
        parent::tearDown();
    }

    private static function header(string $id, string $cwd = '/p'): string
    {
        return json_encode(['type' => 'session', 'version' => 3, 'cwd' => $cwd, 'id' => $id, 'timestamp' => '2026-01-01T00:00:00.000Z']);
    }

    private static function message(string $text, string $role = 'user'): string
    {
        return json_encode(['type' => 'message', 'message' => ['role' => $role, 'content' => $text, 'timestamp' => 1]]);
    }

    /** @return list<string> */
    private function search(string $query, int $limit = 30): array
    {
        return SessionManager::withSessionStore($this->store, static fn () => array_column(SessionManager::searchAll($query, $limit), 'id'));
    }

    public function testArchivedBodiesUseTheOpeningStoreAndRejectAReplacedRow(): void
    {
        $path = 'sql:time_saved.jsonl';
        $user = json_encode(['type' => 'message', 'id' => '12345678', 'parentId' => null,
            'message' => ['role' => 'user', 'content' => 'before', 'timestamp' => 0]]);
        $lines = [self::header('saved'), $user, '{"type":"compaction","id":"c","parentId":"12345678","summary":"old"}'];
        $this->store->withOwner('a')->create($path, implode("\n", $lines));
        $session = SessionManager::withSessionStore($this->store->visibleTo('a'), static fn () => SessionManager::open($path));
        self::assertCount(1, $session->messages());
        self::assertSame('before', $session->entry('12345678')['message']->content[0]->text);
        $lines[1] = str_replace('before', 'change', $user);
        $this->store->replace($path, $lines);
        self::assertSame(0, $this->store->database()->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchColumn());
        self::assertCount(1, $session->messages(), 'a compacted line is not needed to resume');
        self::assertSame(['c'], array_column([...$session->iterateEntries('12345678')], 'id'), 'a cursor must not load skipped entries');
        $session->goTo('12345678');
        $this->expectException(AgentError::class);
        $this->expectExceptionMessage('Reopen');
        $session->messages();
    }

    public function testOnlySealedHistoryUsesTheOutlineAndItsTailStillEditsTheKeptRange(): void
    {
        $path = 'sql:time_sealed.jsonl';
        $store = $this->store->withOwner('a');
        $db = $store->database();
        $reply = json_encode(['type' => 'message', 'id' => 'r', 'message' => [
            'role' => 'assistant', 'timestamp' => 1, 'content' => [
                ['type' => 'thinking', 'thinking' => 'private reasoning'],
                ['type' => 'text', 'text' => "preview\n[doc]"],
                ['type' => 'text', 'text' => '(url)'],
            ],
            'usage' => ['input' => 42, 'cost' => ['total' => 0.000123456789, 'totalFromProvider' => true]],
        ]]);
        $user = '{"type":"message","id":"u","parentId":"r","message":{"role":"user","content":"before","timestamp":0}}';
        $store->create($path, implode("\n", [self::header('sealed'), $reply, 'malformed', $user]));
        self::assertSame(0, $db->query('SELECT COUNT(*) FROM trial_session_outline')->fetchColumn());
        $store->append($path, '{"type":"compaction","id":"c","parentId":"u","firstKeptEntryId":"u","summary":"old"}');
        $store->append($path, '{"type":"context_edit","id":"e","parentId":"c","targetId":"u","replacement":"after"}');
        $block = $db->query('SELECT first, last, body FROM trial_session_outline')->fetch();
        self::assertSame([1, 4], [$block['first'], $block['last']]);
        self::assertStringNotContainsString('private reasoning', $block['body']);
        self::assertNull($store->visibleTo('b')->openLines($path)[0]);
        [$lines] = $store->visibleTo('a')->openLines($path);
        self::assertSame(['string', 'array', 'string', 'array', 'string', 'string'], array_map('gettype', [...$lines]));
        $open = static fn () => SessionManager::withSessionStore($store->visibleTo('a'), static fn () => SessionManager::open($path));
        $session = $open();
        self::assertSame('after', $session->messages()[1]->content[0]->text);
        self::assertSame('before', $session->entry('u')['message']->content[0]->text);
        self::assertTrue($session->historyEntry('r')['message']->isWorkspaceCandidate());
        self::assertSame(42, $session->bill()['input']);
        self::assertSame(0.000123456789, $session->bill()['cost']);
        $store->append($path, '{"type":"compaction","id":"c2","parentId":"e","summary":"second"}');
        self::assertSame(2, $db->query('SELECT COUNT(*) FROM trial_session_outline')->fetchColumn());
        $db->query("UPDATE trial_session_outline SET body = 'invalid' WHERE first = 1");
        self::assertSame($session->bill(), $open()->bill());
        $db->query('DELETE FROM trial_session_outline WHERE first = 1');
        self::assertSame(['r', 'u', 'c', 'e', 'c2'], array_column($open()->entries(), 'id'));
        $store->rebuildSearchIndex();
        self::assertSame(6, $db->query('SELECT MAX(last) FROM trial_session_outline')->fetchColumn());
        self::assertSame($session->bill(), $open()->bill());
        $db->query('UPDATE trial_session_lines SET line = ? WHERE seq = 1', [str_replace('42', '27', $reply)]);
        self::assertSame(0, $db->query('SELECT COUNT(*) FROM trial_session_outline')->fetchColumn());
        self::assertSame(27, $open()->bill()['input']);
    }

    public function testAnOutlineAndItsTailShareOneReadSnapshotButLaterLookupsRespectTheOwner(): void
    {
        $path = 'sql:time_shared.jsonl';
        $lines = [self::header('shared'),
            '{"type":"message","id":"u","message":{"role":"user","content":"old","timestamp":0}}',
            '{"type":"compaction","id":"c","parentId":"u","summary":"old"}',
            '{"type":"session_info","id":"n","parentId":"c","name":"old"}'];
        $this->store->withOwner('a')->create($path, implode("\n", $lines));
        $other = SqlSessionStore::open('sqlite:' . $this->cwd . '/test.db', prefix: 'trial_');
        [$reader, $read] = $this->store->visibleTo('a')->openLines($path);
        self::assertSame($lines[0], $reader->current());
        $other->replace($path, str_replace('old', 'new', $lines));
        $rows = iterator_to_array($reader);
        self::assertIsArray($rows[1]);
        self::assertSame($lines[2], $rows[2]);
        self::assertSame($lines[3], $rows[3]);
        self::assertSame(0, $other->database()->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchColumn());
        self::assertNull($other->remove($path));
        self::assertSame(0, $other->database()->query('SELECT COUNT(*) FROM trial_session_outline')->fetchColumn());
        $other->withOwner('b')->create($path, implode("\n", $lines));
        self::assertNull($read(1));
    }

    public function testOutlineBackfillReplaysAnAbandonedCutAndFailedSealingRollsBackTheAppend(): void
    {
        $path = 'sql:time_upgrade.jsonl';
        $user = '{"type":"message","id":"u","message":{"role":"user","content":"root","timestamp":1}}';
        $cut = '{"type":"compaction","id":"c","parentId":"u","summary":"other branch"}';
        $tail = '{"type":"message","id":"t","parentId":"u","message":{"role":"user","content":"tail","timestamp":2}}';
        $raw = [self::header('upgrade'), $user, $cut, $tail];
        $this->store->create($path, implode("\n", $raw));
        $db = $this->store->database();
        $db->query('DROP TABLE trial_session_outline');
        $legacy = new SqlSessionStore($db, migrate: false);
        $resume = static fn (SqlSessionStore $s) => SessionManager::withSessionStore($s, static fn () => SessionManager::open($path));
        $before = $resume($legacy);
        $store = new SqlSessionStore($db);
        self::assertSame(2, $db->query('SELECT MAX(last) FROM trial_session_outline')->fetchColumn());
        $session = $resume($store);
        self::assertEquals($before->messages(), $session->messages());
        self::assertSame('root', $session->messages()[0]->content[0]->text);
        self::assertSame('tail', $session->messages()[1]->content[0]->text);
        $db->query("CREATE TRIGGER stop_seal BEFORE INSERT ON trial_session_outline BEGIN SELECT RAISE(ABORT, 'seal failed'); END");
        try {
            $store->append($path, str_replace('"c"', '"c2"', $cut));
            self::fail('Expected the append to fail');
        } catch (AgentError $e) {
            self::assertStringContainsString('seal failed', $e->getMessage());
        }
        self::assertSame($raw, [...$store->lines($path)]);
        self::assertSame('t', $resume($store)->leaf());
        self::assertSame(2, $db->query('SELECT MAX(last) FROM trial_session_outline')->fetchColumn());
    }

    public function testWholeConversationLiteralsAndOriginalFuzzyMatches(): void
    {
        $path = $this->store->locationFor('/p', '2026_deep');
        $this->store->create($path, self::header('deep') . "\n" . self::message(str_repeat('x', 65536)));
        $this->store->append($path, self::message('性能优化 SQLite 100%_ok', 'assistant') . "\n" . self::message('性能优化'));
        $this->store->create('sql:2026_gap.jsonl', self::header('gap') . "\n" . self::message('性 能 优 化 SQLxxite 100abcAok'));
        self::assertSame(['gap', 'deep'], $this->search('性能优化'));
        self::assertSame(['gap'], $this->search('性能优化', 1));
        self::assertSame(['deep'], $this->search('"性能优化"', 1));
        foreach (['"sqlITE"', '"优化"', '"性优"', '"100%_ok"', '"%"', '"_"'] as $term) {
            self::assertSame($term === '"性优"' ? [] : ['deep'], $this->search($term), $term);
        }
        self::assertSame([], $this->search('"x\' OR 1=1 --"'));
        $meta = $this->store->description($path, null);
        self::assertSame(3, $meta->messages);
        self::assertSame(str_repeat('x', 65536), $meta->text);
    }

    public function testMemorySearchMakesRoomForEarlierConversationsAndTheOtherSpeaker(): void
    {
        $store = $this->store->withOwner('one');
        $term = 'TraceLedger::flushBatch';
        $store->create('sql:time_old.jsonl', implode("\n", [
            self::header('old'), self::message("{$term} build A17", 'assistant'),
            '{"type":"compaction","id":"a","summary":"cut"}',
            '{"type":"compaction","id":"b","parentId":"a","summary":"cut again"}',
        ]));
        $rows = [self::header('busy'), self::message("{$term} keep the old build")];
        for ($i = 1; $i <= 18; ++$i) {
            $rows[] = self::message("{$term} progress {$i}", 'assistant');
        }
        $store->create('sql:time_busy.jsonl', implode("\n", $rows));
        $store->database()->query("UPDATE trial_sessions SET updated_at = '2025-01-01 00:00:00.000' WHERE id = 'old'");
        $store->create('sql:time_current.jsonl', self::header('current') . "\n" . self::message($term));
        $store->create('sql:time_away.jsonl', self::header('away', '/other') . "\n" . self::message($term));
        $store->withOwner('two')->create('sql:time_private.jsonl', self::header('private') . "\n" . self::message($term));
        $hits = $store->excerpts('/p', 'current', strtolower($term));
        self::assertSame(['busy', 'busy', 'old', 'busy', 'busy', 'busy', 'busy', 'busy'], array_column($hits, 'session'));
        self::assertSame([19, 1, 1, 18, 17, 16, 15, 14], array_column($hits, 'seq'));
        self::assertSame('user', $hits[1]['role']);
        self::assertSame("{$term} build A17", $hits[2]['excerpt']);
        self::assertSame(0, $store->database()->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchColumn());
    }

    public function testMemorySearchDeduplicatesVisibleExcerptsButKeepsLiteralQueries(): void
    {
        $term = '回归 Build_100%';
        $rows = [self::header('build'), self::message("{$term} 9f303cd")];
        $same = $term . str_repeat('字', 400);
        for ($i = 0; $i < 12; ++$i) {
            $rows[] = self::message($same . $i);
        }
        $rows[] = self::message('回归 BuildX1000');
        $rows[] = self::message("{$term} hidden", 'toolResult');
        $this->store->create('sql:time_build.jsonl', implode("\n", $rows));
        $hits = $this->store->excerpts('/p', 'current', $term);
        self::assertSame([13, 1], array_column($hits, 'seq'));
        self::assertSame(400, mb_strlen($hits[0]['excerpt'], 'UTF-8'));
        self::assertSame("{$term} 9f303cd", $hits[1]['excerpt']);
        self::assertSame([], $this->store->excerpts('/p', 'current', '回归 9f303cd'), 'Spaces are literal, not an implicit AND');
        self::assertSame(['build'], array_column($this->store->excerpts('/p', 'current', '9F303CD'), 'session'));
        self::assertSame([14, 13, 1], array_column($this->store->excerpts('/p', 'current', '回归'), 'seq'));
    }

    public function testOnlyVisibleTextAndCurrentTitleSurviveReindexReplaceAndDelete(): void
    {
        $store = $this->store;
        $path = 'sql:2026_one.jsonl';
        $store->create($path, implode("\n", [
            self::header('one'), self::message('user-visible'), self::message('tool-hidden', 'toolResult'),
            '{"type":"message","message":{"role":"assistant","content":[{"type":"thinking","thinking":"thought-hidden"},{"type":"text","text":"assistant-visible"},{"type":"image","data":"image-hidden"},{"type":"toolCall","arguments":{"key":"arguments-hidden"}}]}}',
            '{"type":"session_info","name":"First title"}',
        ]));
        self::assertSame(['one'], $this->search('"First title"'));
        $store->append($path, '{"type":"session_info","name":"Final title"}');
        self::assertSame([], $this->search('"First title"'));
        self::assertSame(['one'], $this->search('"Final title"'));
        self::assertSame([], $this->search('"hidden"'));
        self::assertSame(2, count($store->excerpts('/p', 'current', 'visible')));
        self::assertSame([], $store->excerpts('/p', 'current', 'title'));
        $before = $store->description($path, null);
        $store->rebuildSearchIndex();
        self::assertEquals($before, $store->description($path, null));
        self::assertSame(['one'], $this->search('"assistant-visible"'));
        $store->replace($path, [self::header('one'), self::message('replacement')]);
        self::assertSame([], $this->search('"visible"'));
        self::assertSame([], $this->search('"Final title"'));
        self::assertSame(['one'], $this->search('"replacement"'));
        self::assertNull($store->remove($path));
        self::assertSame([], $this->search('"replacement"'));
        $db = $store->database();
        self::assertSame(0, (int) $db->query('SELECT COUNT(*) FROM trial_session_text')->fetchColumn());
        $store->create($path, self::header('one') . "\n" . self::message('reborn'));
        self::assertSame(['one'], $this->search('"reborn"'));
        if ($db->tableExists('session_fts')) {
            $db->query("INSERT INTO trial_session_fts(trial_session_fts,rank) VALUES('integrity-check',1)");
        }
    }

    public function testScopeReopenBackfillAndAtomicRollback(): void
    {
        $base = $this->store;
        foreach (['a' => 'viewer', 'b' => 'another', 'c' => null, 'other' => 'viewer'] as $id => $owner) {
            $cwd = $id === 'other' ? '/q' : '/p';
            $base->withOwner($owner)->create("sql:2026_{$id}.jsonl", self::header($id, $cwd) . "\n" . self::message('needle ' . $id));
        }
        $db = $base->database();
        $db->query('DROP TABLE trial_session_summary');
        $base = SqlSessionStore::open('sqlite:' . $this->cwd . '/test.db', prefix: 'trial_');
        $this->store = $base->visibleTo('viewer');
        self::assertEqualsCanonicalizing(['a', 'other'], $this->search('"needle"'));
        self::assertNull($this->store->description('sql:2026_b.jsonl', null));
        self::assertSame(['c'], array_column($base->excerpts('/p', 'current', 'needle'), 'session'));
        self::assertSame(['a'], array_column($base->withOwner('viewer')->excerpts('/p', 'current', 'needle'), 'session'));
        self::assertSame([], $base->withOwner('viewer')->excerpts('/p', 'a', 'needle'));
        $this->store = $base->visibleTo('viewer', unowned: true);
        self::assertEqualsCanonicalizing(['a', 'c', 'other'], $this->search('"needle"'));
        $db->query("CREATE TRIGGER fail BEFORE INSERT ON trial_session_lines BEGIN SELECT RAISE(ABORT, 'test rollback'); END");
        try {
            $base->append('sql:2026_a.jsonl', self::message('uncommitted'));
            self::fail('Expected insertion to fail');
        } catch (AgentError $e) {
            self::assertStringContainsString('test rollback', $e->getMessage());
        }
        self::assertSame([], $this->search('"uncommitted"'));
        self::assertSame(1, $base->description('sql:2026_a.jsonl', null)->messages);
    }
}

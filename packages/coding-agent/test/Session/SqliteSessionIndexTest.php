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

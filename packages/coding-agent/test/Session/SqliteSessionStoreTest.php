<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Session;

use PDO;
use Pig\CodingAgent\Database\Database;
use Pig\CodingAgent\Database\Databases;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\SessionStore;
use Pig\CodingAgent\Session\SqlSessionStore;

/** The conformance suite against `SqlSessionStore` on SQLite, a file of its own per test. */
final class SqliteSessionStoreTest extends SessionStoreConformance
{
    use SqlSessionStoreChecks;

    private string $file;

    private ?SqlSessionStore $store = null;

    #[\Override]
    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('needs pdo_sqlite');
        }

        $this->file = sys_get_temp_dir() . '/pig-sql-store-' . bin2hex(random_bytes(4)) . '.db';
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->store = null;

        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file($this->file . $suffix)) {
                unlink($this->file . $suffix);
            }
        }
    }

    #[\Override]
    protected function store(): SessionStore
    {
        return $this->store ??= SqlSessionStore::open('sqlite:' . $this->file);
    }

    #[\Override]
    protected function database(string $prefix): Database
    {
        return Databases::open('sqlite:' . $this->file, prefix: $prefix);
    }

    public function testALocationEndsInPisFileName(): void
    {
        $this->assertSame('sql:2026-01-01T00-00-00-000Z_x.jsonl', $this->store()->locationFor('/project/a', '2026-01-01T00-00-00-000Z_x'));
    }

    public function testAForkOfASessionKeptHereIsFoundByTheStoresOwnNameForIt(): void
    {
        // `forkFrom()` resolves a file's path as upstream does, and a session kept here has none:
        // `sql:…` is the store's name for it, and taking it for a relative path looks for a file
        // of that name in the working directory.
        $location = $this->store()->locationFor('/project/a', '2026-01-01T00-00-00-000Z_x');
        $this->store()->append($location, "{\"type\":\"session\",\"version\":3,\"id\":\"x\",\"timestamp\":\"2026-01-01T00:00:00.000Z\",\"cwd\":\"/project/a\"}\n");
        \Pig\CodingAgent\Session\SessionManager::useSessionStore($this->store());

        try {
            $fork = \Pig\CodingAgent\Session\SessionManager::forkFrom($location, '/project/./b/', 'forked-1');

            $this->assertSame($location, $fork->parentSession);
            $this->assertSame('/project/b', $fork->cwd);
            $this->assertStringStartsWith(SqlSessionStore::SCHEME, $fork->path);
            $this->assertTrue($this->store()->exists($fork->path));
        } finally {
            \Pig\CodingAgent\Session\SessionManager::useSessionStore(null);
        }
    }

    public function testASecondStoreOnTheSameDatabaseSeesTheSameSessions(): void
    {
        $location = $this->store()->locationFor('/project/a', '2026-01-01T00-00-00-000Z_x');
        $this->store()->append($location, "{\"type\":\"session\",\"cwd\":\"/project/a\"}\n");

        // Opening again runs the migrations again, which must change nothing.
        $again = SqlSessionStore::open('sqlite:' . $this->file);

        $this->assertTrue($again->exists($location));
        $this->assertSame(['{"type":"session","cwd":"/project/a"}'], [...($again->lines($location) ?? [])]);
    }

    public function testInitialBackfillRestoresTruncatedIdsWithoutChangingActivityOrOwner(): void
    {
        $db = $this->database('old_');
        $store = new SqlSessionStore($db);
        $path = $store->locationFor('/p', '2026_build_job_one');
        $store->withOwner('ada')->create($path, '{"type":"session","version":3,"id":"build_job_one","cwd":"/p"}');
        // The previous writer stored only the suffix following the last underscore.
        $at = 1_700_000_000_456;
        $db->query("UPDATE old_sessions SET id = 'one', updated_at = ?", [$db->at($at)]);
        $db->query('DROP TABLE old_session_summary');

        $upgraded = new SqlSessionStore($db);
        self::assertSame($path, $upgraded->findGlobal('build_job_one'));
        self::assertNull($upgraded->findGlobal('one'));
        self::assertSame($at, $upgraded->modifiedAt($path));
        self::assertSame('ada', $upgraded->ownerOf($path));
        self::assertSame([], $upgraded->withOwner('ada')->recentIds('/p', 0, 'build_job_one'));
    }

    public function testIndexedTitleUsesOnlyValidNamesAndTracksReplaceAndRemoval(): void
    {
        $db = $this->database('ui_');
        $store = new SqlSessionStore($db);
        $path = $store->locationFor('/p', '2026_work_one');
        $header = '{"type":"session","version":3,"id":"work_one","cwd":"/p","timestamp":"2026-01-01T00:00:00Z"}';
        $store->create($path, $header . "\n" . <<<'JSONL'
{"type":"session_info","name":"Old"}
{"type":"session_info","name":"New"}
{"type":"session_info","name":" "}
{"type":"message","message":{"role":"assistant","content":"never a title"}}
JSONL);
        self::assertSame($path, $store->findLocal('/p', 'work_one'));
        self::assertCount(3, [...$store->linesFromEnd($path, namesOnly: true)]);
        self::assertCount(5, [...$store->linesFromEnd($path)]);
        SessionManager::withSessionStore($store, static function () use ($store, $path, $header): void {
            [$rows, $total] = SessionManager::listAll(30, glance: true);
            self::assertSame(1, $total);
            self::assertSame('New', $rows[0]->name);
            $store->replace($path, [$header]);
            self::assertNull(SessionManager::glance($path)->name);
            $store->remove($path);
            self::assertSame([[], 0], SessionManager::listAll(30, glance: true));
            self::assertSame([], $store->recentIds('/p', 0, null));
        });
    }

    public function testAnUnknownDriverIsRefusedRatherThanFallenBackFrom(): void
    {
        $this->expectExceptionMessage('The storage setting is `jsonl`, a `mysql:` DSN or a `sqlite:` path');
        SqlSessionStore::open('pgsql:host=localhost');
    }
}

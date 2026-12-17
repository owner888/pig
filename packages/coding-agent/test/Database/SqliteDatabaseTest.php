<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Database;

use PDO;
use Pig\CodingAgent\Database\Database;
use Pig\CodingAgent\Database\Databases;

/** The `Database` conformance suite on SQLite, a file of its own per test. */
final class SqliteDatabaseTest extends DatabaseConformance
{
    private string $file;

    private ?Database $db = null;

    #[\Override]
    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('needs pdo_sqlite');
        }

        $this->file = sys_get_temp_dir() . '/pig-db-' . bin2hex(random_bytes(4)) . '.db';
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->db = null;

        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file($this->file . $suffix)) {
                unlink($this->file . $suffix);
            }
        }
    }

    #[\Override]
    protected function db(): Database
    {
        return $this->db ??= Databases::open('sqlite:' . $this->file);
    }

    public function testAnAccountWriterYieldsBeforeBeginAndRestoresTheBusyHandler(): void
    {
        $db = $this->db();
        $accounts = new \Pig\CodingAgent\Accounts\SqlAccounts($db);
        $other = new PDO('sqlite:' . $this->file);
        $other->exec('BEGIN IMMEDIATE');
        $db->query('PRAGMA busy_timeout = 1000');
        \Pig\Async\Loop::reset();
        $released = false;
        try {
            \Pig\Async\Async::run(function () use ($accounts, $db, $other, &$released): void {
                \Pig\Async\Loop::get()->delay(0.02, static function () use ($db, $other, &$released): void {
                    self::assertSame(1000, (int) $db->query('PRAGMA busy_timeout')->fetchColumn());
                    self::assertFalse($db->query('SELECT 1 FROM pig_users')->fetchColumn());
                    $other->exec('ROLLBACK');
                    $released = true;
                });
                $accounts->closeSession('nobody');
                self::assertTrue($released, 'only the event loop can release the lock');
            });
            self::assertSame(1000, (int) $db->query('PRAGMA busy_timeout')->fetchColumn());
        } finally {
            \Pig\Async\Loop::reset();
        }
    }

    public function testAFileDatabaseIsInWalMode(): void
    {
        $this->assertSame('wal', $this->db()->query('PRAGMA journal_mode')->fetchColumn());
    }
}

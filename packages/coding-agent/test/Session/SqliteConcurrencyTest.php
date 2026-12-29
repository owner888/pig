<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Session;

use PDO;
use Pig\CodingAgent\Session\SqlSessionStore;
use Pig\CodingAgent\Test\ToolTestCase;

final class SqliteConcurrencyTest extends ToolTestCase
{
    private const string LOCATION = 'sql:time_shared.jsonl';

    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true) || PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Requires SQLite and POSIX process pipes.');
        }
        $store = $this->store();
        $store->create(self::LOCATION, '{"type":"session","id":"shared","cwd":"/project","version":3,"timestamp":"2026-01-01T00:00:00.000Z"}');
    }

    private function store(): SqlSessionStore
    {
        return SqlSessionStore::open('sqlite:' . $this->cwd . '/data.db');
    }

    /** Wait for each process at a pipe barrier, not a guessed startup delay. */
    private function worker(string $name): array
    {
        $source = <<<'PHP'
            require $argv[1];
            $store = Pig\CodingAgent\Session\SqlSessionStore::open('sqlite:' . getcwd() . '/data.db');
            $db = $store->database();
            $path = $argv[2];
            $name = $argv[3];
            $write = static function (string $text) use ($store, $path): void {
                $store->append($path, json_encode(['type' => 'message', 'message' => ['role' => 'user', 'content' => $text]]));
            };
            if ($name === 'crash') {
                $db->query('PRAGMA cache_size = 8');
                $db->query('PRAGMA wal_autocheckpoint = 0');
                $write('committed turn');
                $db->exclusively('writer', static function () use ($write, $store, $path): void {
                    $write('unfinished turn');
                    $store->append($path, '{"type":"compaction","id":"cut","summary":"not committed"}');
                    $store->writeSidecar($path, 'running.json', str_repeat('x', 1024 * 1024));
                    fwrite(STDOUT, "ready\n");
                    fgets(STDIN);
                    throw new RuntimeException('The parent should kill this process.');
                });
            }
            fwrite(STDOUT, "ready\n");
            if (fgets(STDIN) !== "go\n") {
                exit(1);
            }
            for ($i = 0; $i < 20; ++$i) {
                $write("worker {$name} turn {$i}");
            }
            PHP;
        $cmd = [PHP_BINARY, '-r', $source, dirname(__DIR__, 4) . '/vendor/autoload.php', self::LOCATION, $name];
        $child = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->cwd);
        self::assertIsResource($child);
        stream_set_timeout($pipes[1], 15);
        $ready = fgets($pipes[1]);
        if ($ready !== "ready\n") {
            self::stop($child, $pipes);
            self::fail('Writer failed before the barrier: ' . $ready);
        }
        return [$child, $pipes];
    }

    private static function stop($child, array $pipes): void
    {
        proc_terminate($child, 9);
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($child);
    }

    public function testKillingTheOnlyWriterRecoversTheLastCommitWithoutPartialSearchOrSidecarData(): void
    {
        [$writer, $pipes] = $this->worker('crash');
        self::stop($writer, $pipes);
        self::assertFileExists($this->cwd . '/data.db-wal');
        $store = $this->store();
        self::assertSame('ok', $store->database()->query('PRAGMA integrity_check')->fetchColumn());
        self::assertSame([self::LOCATION => true], $store->literalMatches('committed turn', null));
        self::assertSame([], $store->literalMatches('unfinished turn', null));
        self::assertNull($store->readSidecar(self::LOCATION, 'running.json'));
        self::assertSame(0, $store->database()->query('SELECT COUNT(*) FROM pig_session_outline')->fetchColumn());
        self::assertCount(2, iterator_to_array($store->lines(self::LOCATION)));
        $store->append(self::LOCATION, '{"type":"session_info","name":"recovered"}');
        self::assertSame('recovered', $store->description(self::LOCATION, null)->name);
    }

    public function testParallelAppendsSurviveAPinnedReaderAndWalCanBeReclaimedAfterwards(): void
    {
        $store = $this->store();
        $db = $store->database();
        $reader = new PDO('sqlite:' . $this->cwd . '/data.db');
        $workers = [];
        try {
            foreach (['a', 'b', 'c'] as $name) {
                $workers[] = $this->worker($name);
            }
            $reader->beginTransaction();
            $counts = 'SELECT line_count FROM pig_sessions';
            self::assertSame(1, $reader->query($counts)->fetchColumn());
            foreach ($workers as [, $pipes]) {
                fwrite($pipes[0], "go\n");
            }
            foreach ($workers as $index => [$child, $pipes]) {
                $output = stream_get_contents($pipes[1]);
                self::assertFalse(stream_get_meta_data($pipes[1])['timed_out']);
                fclose($pipes[0]);
                fclose($pipes[1]);
                unset($workers[$index]);
                self::assertSame(0, proc_close($child), $output);
            }
            self::assertSame(1, $reader->query($counts)->fetchColumn());
            self::assertSame(61, $db->query($counts)->fetchColumn());
            [, $frames, $copied] = $db->query('PRAGMA wal_checkpoint(PASSIVE)')->fetch(PDO::FETCH_NUM);
            self::assertGreaterThan($copied, $frames);
            $reader->commit();
        } finally {
            foreach ($workers as [$child, $pipes]) {
                self::stop($child, $pipes);
            }
        }
        self::assertSame([0, 0, 0], $db->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetch(PDO::FETCH_NUM));
        $texts = $db->query('SELECT body FROM pig_session_text ORDER BY seq')->fetchAll(PDO::FETCH_COLUMN);
        self::assertCount(60, $texts);
        foreach (['a', 'b', 'c'] as $name) {
            self::assertSame(array_map(static fn ($i) => "worker {$name} turn {$i}", range(0, 19)),
                array_values(array_filter($texts, static fn ($text) => str_starts_with($text, "worker {$name} "))));
        }
        self::assertSame(60, $db->query('SELECT messages FROM pig_session_summary')->fetchColumn());
        self::assertSame([self::LOCATION => true], $store->literalMatches('worker b turn 19', null));
    }
}

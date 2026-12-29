<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PDO;
use Pig\Ai\UserMessage;
use Pig\CodingAgent\Session\JsonlSessionStore;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\SqlSessionStore;
use Pig\CodingAgent\Web\Schedule\FileScheduleStore;
use Pig\CodingAgent\Web\Schedule\SqlScheduleStore;
use Pig\CodingAgent\Web\WebLogin;

final class SqliteSnapshotTest extends ToolTestCase
{
    private const string HEADER = '{"type":"session","version":3,"id":"my_id","timestamp":"2026-01-01T00:00:00.000Z","cwd":"/project"}';

    private function snapshot(string $action, bool $ok, string $database = 'copy.db', ?string $extra = null, ?array $env = null): string
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('needs pdo_sqlite');
        }
        $script = dirname(__DIR__, 3) . '/scripts/sqlite-snapshot.php';
        $args = match ($action) {
            'backup' => ['copy.db', $database],
            'health' => $extra === null ? [$database] : [$database, ...explode(' ', $extra)],
            'rotate' => $extra === null ? ['copy.db', $database] : ['copy.db', $database, $extra],
            'unpack' => [$database, $extra],
            'build', 'verify' => ['source', $database],
            default => [$action === 'restore-home' ? 'export' : 'source', $database, '/original'],
        };
        $process = proc_open([PHP_BINARY, $script, $action, ...$args], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->cwd, $env);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame($ok, proc_close($process) === 0, $output);
        if ($ok && in_array($action, ['backup', 'unpack'], true)) {
            $path = $this->cwd . '/' . ($action === 'unpack' ? $extra : $database);
            self::assertStringContainsString('SHA-256: ' . hash_file('sha256', $path), $output);
            self::assertSame([$path], glob($path . '*'));
            if (PHP_OS_FAMILY !== 'Windows') {
                self::assertSame(0o600, fileperms($path) & 0o777);
            }
        }
        return $output;
    }

    private function needZstd(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (explode(PATH_SEPARATOR, getenv('PATH')) as $directory) {
                if (is_executable($directory . '/zstd')) {
                    return;
                }
            }
        }
        self::markTestSkipped('needs the POSIX zstd CLI');
    }

    public function testRoundTripIncludesLongLinesMetadataAndSidecarsAndNeverOverwrites(): void
    {
        $data = self::HEADER . "\n" . json_encode(['type' => 'custom', 'data' => str_repeat('x', 1048576)]) . "\n{\"type\":\"usage\"}\n";
        $source = $this->file('source/project/time_my_id.jsonl', $data);
        $this->file('source/project/time_my_id.running.json', '{"output":"partial"}');
        touch($source, 1_780_000_000);
        $this->snapshot('build', true);
        $this->snapshot('verify', true);
        $this->snapshot('build', false);
        self::assertSame($data, file_get_contents($source));
        $store = SqlSessionStore::open('sqlite:' . $this->cwd . '/copy.db');
        $location = 'sql:time_my_id.jsonl';
        self::assertSame(1_780_000_000_000, $store->modifiedAt($location));
        self::assertSame('{"output":"partial"}', $store->readSidecar($location, 'running.json'));
        $store->database()->query("UPDATE pig_session_lines SET line = ? WHERE seq = 2", ['{"type":"other"}']);
        $this->snapshot('verify', false);
    }

    private function home(): string
    {
        $this->file('source/web-login.json', json_encode([
            'password' => password_hash('fixture-password', PASSWORD_DEFAULT),
            'sessions' => ['old' => time() + 3600],
        ]));
        $relative = '/sessions/----/time_my_id.jsonl';
        $this->file('source' . $relative, str_replace('/project', '/', self::HEADER) . "\n");
        $this->file('source/sessions/----/time_my_id.running.json', '{}');
        $header = json_decode(self::HEADER, true);
        $header['id'] = 'child';
        $header['parentSession'] = '/original' . $relative;
        $this->file('source/sessions/--project--/time_child.jsonl', json_encode($header) . "\n");
        (new FileScheduleStore($this->cwd . '/source/scheduled-tasks.json'))->save([
            ['id' => 't1', 'cwd' => '/', 'name' => 'job', 'prompt' => 'check', 'timezone' => 'UTC',
                'triggers' => [], 'sessionFile' => '/original' . $relative, 'owner' => null],
        ], ['t1' => [['id' => 'r1', 'status' => 'done', 'startedAt' => 1, 'sessionFile' => '/original' . $relative]]]);
        return $relative;
    }

    public function testSingleAccountCanResumeForkAndRollBackAfterNewWrites(): void
    {
        $relative = $this->home();
        $this->snapshot('build-home', true);
        $this->snapshot('verify-home', true);
        $store = SqlSessionStore::open('sqlite:' . $this->cwd . '/copy.db');
        $login = WebLogin::at($this->cwd, database: $store->database());
        self::assertNull($login->sessionUser('old'));
        [$error, $token] = $login->logIn('admin', 'fixture-password', 'local');
        self::assertNull($error);
        $user = $login->sessionUser(hash('sha256', $token));
        self::assertTrue($user->admin);
        $parent = 'sql:time_my_id.jsonl';
        self::assertSame($user->id, $store->ownerOf($parent));
        self::assertFalse($store->visibleTo('other', true)->exists($parent));
        $schedule = new SqlScheduleStore($store->database());
        ['tasks' => $tasks, 'runs' => $runs] = $schedule->load();
        self::assertSame($user->id, $tasks[0]['owner']);
        self::assertSame($parent, $tasks[0]['sessionFile']);
        self::assertSame($parent, $runs['t1'][0]['sessionFile']);
        $tasks[0]['enabled'] = false;
        $runs['t1'][] = ['id' => 'r2', 'status' => 'error', 'startedAt' => 2, 'sessionFile' => $parent];
        $schedule->save($tasks, $runs);
        $fork = SessionManager::withSessionStore($store->withOwner($user->id), static function () use ($parent): string {
            self::assertSame($parent, SessionManager::open('sql:time_child.jsonl')->parentSession);
            $resumed = SessionManager::open($parent);
            $resumed->append(new UserMessage('new turn after cutover'));
            $branch = SessionManager::forkFrom($parent, '/project', 'another_fork');
            self::assertStringContainsString('new turn after cutover', $branch->serializeBranch());
            return $branch->path;
        });
        self::assertNull($store->remove('sql:time_child.jsonl'));
        $this->snapshot('restore-home', true);
        $this->snapshot('restore-home', false);
        $export = $this->cwd . '/export';
        self::assertSame(str_replace('/project', '/', self::HEADER) . "\n", file_get_contents($this->cwd . '/source' . $relative));
        self::assertStringContainsString('new turn after cutover', file_get_contents($export . $relative));
        self::assertSame('{}', file_get_contents(JsonlSessionStore::sidecarPath($export . $relative, 'running.json')));
        self::assertFileDoesNotExist($export . '/sessions/--project--/time_child.jsonl');
        $branch = $export . '/sessions/--project--/' . substr($fork, 4);
        self::assertSame('/original' . $relative, json_decode(file($branch)[0], true)['parentSession']);
        $restored = (new FileScheduleStore($export . '/scheduled-tasks.json'))->load();
        self::assertFalse($restored['tasks'][0]['enabled']);
        self::assertNull($restored['tasks'][0]['owner']);
        self::assertSame('/original' . $relative, $restored['runs']['t1'][1]['sessionFile']);
        $fileLogin = WebLogin::at($export);
        self::assertNull($fileLogin->sessionUser(hash('sha256', $token)));
        self::assertNull($fileLogin->logIn('admin', 'fixture-password', 'local')[0]);
    }

    public function testHomeRejectsUnresolvedPathsUnfinishedRunsAndMultipleAccounts(): void
    {
        $this->home();
        $file = new FileScheduleStore($this->cwd . '/source/scheduled-tasks.json');
        ['tasks' => $tasks, 'runs' => $runs] = $file->load();
        $wrong = $tasks;
        $wrong[0]['sessionFile'] = '/wrong/sessions/----/time_my_id.jsonl';
        $file->save($wrong, $runs);
        $this->snapshot('build-home', false);
        $wrongRun = $runs;
        $wrongRun['t1'][0]['cwd'] = '/different';
        $file->save($tasks, $wrongRun);
        $this->snapshot('build-home', false);
        $busy = $runs;
        $busy['t1'][0]['status'] = 'needs_input';
        $file->save($tasks, $busy);
        $this->snapshot('build-home', false);
        self::assertSame([], glob($this->cwd . '/copy.db*'));
        $file->save($tasks, $runs);
        $this->snapshot('build-home', true);
        $store = SqlSessionStore::open('sqlite:' . $this->cwd . '/copy.db');
        $store->database()->query("UPDATE pig_scheduled_tasks SET owner = 'other'");
        $this->snapshot('verify-home', false);
        $store->database()->query('UPDATE pig_scheduled_tasks SET owner = (SELECT id FROM pig_users)');
        WebLogin::at($this->cwd, database: $store->database())->accounts()->add('other', 'other-password', false);
        $this->snapshot('restore-home', false);
        self::assertDirectoryDoesNotExist($this->cwd . '/export');
    }

    public function testScheduleMustMatchTheActualProjectEvenWhenFolderSlugsCollide(): void
    {
        $this->home();
        $project = $this->cwd . '/a/b';
        $other = $this->cwd . '/a-b';
        mkdir($project, 0o700, true);
        mkdir($other, 0o700);
        $relative = '/sessions/' . JsonlSessionStore::slug($project) . '/time_third.jsonl';
        $header = json_decode(self::HEADER, true);
        $header['cwd'] = $project;
        $header['id'] = 'third';
        $this->file('source' . $relative, json_encode($header) . "\n");
        $file = new FileScheduleStore($this->cwd . '/source/scheduled-tasks.json');
        ['tasks' => $tasks, 'runs' => $runs] = $file->load();
        $tasks[0]['sessionFile'] = '/original' . $relative;
        $tasks[0]['cwd'] = $other;
        $file->save($tasks, $runs);
        $this->snapshot('build-home', false);
        $tasks[0]['cwd'] = $project;
        $file->save($tasks, $runs);
        $this->snapshot('build-home', true);
        $db = new PDO('sqlite:' . $this->cwd . '/copy.db');
        $task = json_decode($db->query('SELECT data FROM pig_scheduled_tasks')->fetchColumn(), true);
        $task['cwd'] = $other;
        $db->prepare('UPDATE pig_scheduled_tasks SET data = ?')->execute([json_encode($task)]);
        $this->snapshot('restore-home', false);
        self::assertDirectoryDoesNotExist($this->cwd . '/export');
    }

    public function testRestoreDoesNotSilentlyRenumberGapsOrOmitOrphanedLines(): void
    {
        $this->home();
        $this->snapshot('build-home', true);
        $db = new PDO('sqlite:' . $this->cwd . '/copy.db');
        $db->exec("UPDATE pig_session_lines SET seq = 3 WHERE location = 'sql:time_child.jsonl'");
        $this->snapshot('restore-home', false);
        self::assertDirectoryDoesNotExist($this->cwd . '/export');
        $db->exec('UPDATE pig_session_lines SET seq = 0');
        $db->exec("INSERT INTO pig_session_lines (location, seq, line) VALUES ('missing', 0, '{}')");
        $this->snapshot('restore-home', false);
        self::assertDirectoryDoesNotExist($this->cwd . '/export');
    }

    public function testOnlineBackupSeesCommittedWalAndNotTheTransactionInFlight(): void
    {
        $relative = $this->home();
        $this->snapshot('build-home', true);
        $store = SqlSessionStore::open('sqlite:' . $this->cwd . '/copy.db');
        $db = $store->database();
        $db->query('PRAGMA wal_autocheckpoint = 0');
        $db->query('PRAGMA wal_checkpoint(TRUNCATE)');
        $path = 'sql:time_my_id.jsonl';
        $store->append($path, '{"type":"message","message":{"role":"user","content":"committed WAL"}}');
        self::assertGreaterThan(0, filesize($this->cwd . '/copy.db-wal'));
        $db->exclusively('writer', function () use ($store, $path): void {
            $store->append($path, '{"type":"message","message":{"role":"user","content":"second edit"}}');
            $store->writeSidecar($path, 'running.json', '{"second":true}');
            $this->snapshot('backup', true, 'safe.db');
        });
        self::assertNotEmpty($store->literalMatches('second edit', null));
        $this->snapshot('backup', false, 'safe.db');
        $this->snapshot('restore-home', true, 'safe.db');
        $file = $this->cwd . '/export' . $relative;
        self::assertStringContainsString('committed WAL', file_get_contents($file));
        self::assertStringNotContainsString('second edit', file_get_contents($file));
        self::assertSame('{}', file_get_contents(JsonlSessionStore::sidecarPath($file, 'running.json')));
        $restored = SqlSessionStore::open('sqlite:' . $this->cwd . '/safe.db');
        self::assertSame([$path => true], $restored->literalMatches('committed WAL', null));
        self::assertSame([], $restored->literalMatches('second edit', null));
        self::assertSame('admin', WebLogin::at($this->cwd, database: $restored->database())->accounts()->users()[0]->name);
        self::assertSame($path, (new SqlScheduleStore($restored->database()))->load()['runs']['t1'][0]['sessionFile']);
    }

    public function testBackupRejectsDriftAndDoesNotPublishOrRepairTheSource(): void
    {
        $this->file('source/project/time_my_id.jsonl', self::HEADER . "\n");
        $this->snapshot('build', true);
        $db = SqlSessionStore::open('sqlite:' . $this->cwd . '/copy.db')->database();
        $db->query('UPDATE pig_session_summary SET messages = 5');
        $this->snapshot('backup', false, 'bad.db');
        self::assertSame([], glob($this->cwd . '/bad.db*'));
        self::assertSame(5, $db->query('SELECT messages FROM pig_session_summary')->fetchColumn());
        $db->query('UPDATE pig_session_summary SET messages = 0');
        $db->query("UPDATE pig_sessions SET id = 'incorrect'");
        $this->snapshot('backup', false, 'bad.db');
        self::assertSame([], glob($this->cwd . '/bad.db*'));
        $db->query("UPDATE pig_sessions SET id = 'my_id'");
        $this->snapshot('backup', false, 'other.db-wal');
        self::assertFileDoesNotExist($this->cwd . '/other.db-wal');
        $db->query('UPDATE pig_session_lines SET seq = 1');
        $this->snapshot('backup', false, 'bad.db');
        self::assertSame([], glob($this->cwd . '/bad.db*'));
        $this->file('stale.db-wal', 'keep this journal');
        $this->snapshot('backup', false, 'stale.db');
        self::assertSame('keep this journal', file_get_contents($this->cwd . '/stale.db-wal'));
    }

    public function testRotationKeepsRecentDailyWeeklyAndMonthlyRecoveryPointsForOneSourceOnly(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Private POSIX directory required.');
        }
        $this->file('source/project/time_my_id.jsonl', self::HEADER . "\n");
        $this->snapshot('build', true);
        $source = $this->cwd . '/copy.db';
        $vault = $this->cwd . '/vault';
        mkdir($vault, 0o700);
        $prefix = $vault . '/pig-' . hash('sha256', realpath($source)) . '-';
        $suffix = '-' . hash_file('sha256', $source) . '.db';
        // Four runs a day ending on a Sunday. Today's snapshot takes one slot in each tier.
        $end = new \DateTimeImmutable('2024-06-30 18:00 UTC');
        $paths = [];
        for ($i = 0; $i < 4 * 65; ++$i) {
            $date = $end->modify('-' . (6 * $i) . ' hours');
            $path = $prefix . $date->format('Ymd\THis\Z') . $suffix;
            copy($source, $path);
            $paths[$date->format('m-d H')] = $path;
        }
        $this->file('vault/keep.db', 'manual');
        $foreign = $vault . '/pig-' . str_repeat('a', 64) . '-20240101T000000Z' . $suffix;
        copy($source, $foreign);
        $this->snapshot('rotate', true, 'vault');
        $kept = array_keys(array_filter($paths, is_file(...)));
        self::assertSame([
            '06-30 18', '06-30 12', '06-30 06',
            '06-29 18', '06-28 18', '06-27 18', '06-26 18', '06-25 18',
            '06-23 18', '06-16 18', '05-31 18',
        ], $kept);
        self::assertSame('manual', file_get_contents($vault . '/keep.db'));
        self::assertFileExists($foreign);
        $new = array_values(array_diff(glob($prefix . '*.db'), $paths));
        self::assertCount(1, $new);
        self::assertStringEndsWith('-' . hash_file('sha256', $new[0]) . '.db', $new[0]);
        copy($new[0], $this->cwd . '/recovered.db');
        $this->snapshot('verify', true, 'recovered.db');
    }

    public function testFailedOrConcurrentRotationDoesNotPruneEarlierCopies(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Private POSIX directory required.');
        }
        $this->file('source/project/time_my_id.jsonl', self::HEADER . "\n");
        $this->snapshot('build', true);
        $source = $this->cwd . '/copy.db';
        $vault = $this->cwd . '/vault';
        mkdir($vault, 0o700);
        chmod($vault, 0o755);
        $this->snapshot('rotate', false, 'vault');
        chmod($vault, 0o700);
        symlink($vault, $this->cwd . '/linked');
        $this->snapshot('rotate', false, 'linked');
        $lock = fopen($vault, 'rb');
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $this->snapshot('rotate', false, 'vault');
            self::assertSame([], glob($vault . '/*'));
        } finally {
            fclose($lock);
        }
        $prefix = $vault . '/pig-' . hash('sha256', realpath($source)) . '-';
        $suffix = '-' . hash_file('sha256', $source) . '.db';
        for ($i = 0; $i < 6; ++$i) {
            copy($source, $prefix . "20240101T0{$i}0000Z" . $suffix);
        }
        $older = glob($prefix . '*.db');
        $db = new PDO('sqlite:' . $source);
        $db->exec('UPDATE pig_session_summary SET messages = 3');
        $this->snapshot('rotate', false, 'vault');
        self::assertSame($older, glob($prefix . '*'));
        $db->exec('UPDATE pig_session_summary SET messages = 0');
        file_put_contents($older[0], 'damaged');
        $this->snapshot('rotate', false, 'vault');
        self::assertCount(7, glob($prefix . '*.db'), 'Keep the new backup too when pruning is unsafe');
        foreach ($older as $file) {
            self::assertFileExists($file);
        }
    }

    public function testCompressedBackupRecoversExactlyAndRejectsDamageOrOverwrite(): void
    {
        $this->needZstd();
        $relative = $this->home();
        $this->snapshot('build-home', true);
        $store = SqlSessionStore::open('sqlite:' . $this->cwd . '/copy.db');
        $path = 'sql:time_my_id.jsonl';
        $store->database()->query('PRAGMA wal_autocheckpoint = 0');
        $store->append($path, self::messageLine('committed'));
        $store->database()->exclusively('writer', function () use ($store, $path): void {
            $store->append($path, self::messageLine('uncommitted'));
            $output = $this->snapshot('backup', true, 'safe copy.db.zst');
            $this->snapshot('unpack', true, 'safe copy.db.zst', 'recovered.db');
            self::assertStringContainsString('Database SHA-256: ' . hash_file('sha256', $this->cwd . '/recovered.db'), $output);
        });
        $this->snapshot('restore-home', true, 'recovered.db');
        $data = file_get_contents($this->cwd . '/export' . $relative);
        self::assertStringContainsString('committed', $data);
        self::assertStringNotContainsString('uncommitted', $data);
        $this->snapshot('backup', false, 'safe copy.db.zst');
        $this->snapshot('unpack', false, 'safe copy.db.zst', 'recovered.db');
        $this->file('stale.db-shm', 'keep');
        $this->snapshot('unpack', false, 'safe copy.db.zst', 'stale.db');
        self::assertSame('keep', file_get_contents($this->cwd . '/stale.db-shm'));

        $archive = file_get_contents($this->cwd . '/safe copy.db.zst');
        foreach ([substr($archive, 0, -1), $archive . $archive, 'not zstd'] as $bad) {
            $this->file('bad.db.zst', $bad);
            $this->snapshot('unpack', false, 'bad.db.zst', 'fail.db');
            self::assertSame([], glob($this->cwd . '/fail.db*'));
        }
        // Even a valid frame cannot be substituted under a managed digest.
        $name = 'pig-' . str_repeat('a', 64) . '-20240101T000000Z-' . str_repeat('b', 64) . '.db.zst';
        $this->file($name, $archive);
        self::assertStringContainsString('checksum mismatch', $this->snapshot('unpack', false, $name, 'fail.db'));
        self::assertSame([], glob($this->cwd . '/fail.db*'));
    }

    private static function messageLine(string $text): string
    {
        return json_encode(['type' => 'message', 'message' => ['role' => 'user', 'content' => $text]]);
    }

    public function testMixedRotationUsesOneRetentionWindowAndChecksRetainedFilesBeforeDeleting(): void
    {
        $this->needZstd();
        $this->file('source/project/time_my_id.jsonl', self::HEADER . "\n");
        $this->snapshot('build', true);
        $this->snapshot('backup', true, 'first.db.zst');
        $vault = $this->cwd . '/vault';
        mkdir($vault, 0o700);
        $prefix = $vault . '/pig-' . hash('sha256', realpath($this->cwd . '/copy.db')) . '-';
        for ($i = 0; $i < 6; ++$i) {
            $file = $i % 2 ? 'first.db.zst' : 'copy.db';
            $suffix = $i % 2 ? '.db.zst' : '.db';
            $source = $this->cwd . '/' . $file;
            $path = $prefix . "20240101T0{$i}0000Z-" . hash_file('sha256', $source) . $suffix;
            copy($source, $path);
            $old[] = $path;
        }
        $this->snapshot('rotate', true, 'vault', '--zstd');
        self::assertSame(array_slice($old, 3), array_values(array_filter($old, is_file(...))));
        $new = array_values(array_diff(glob($prefix . '*'), $old));
        self::assertCount(1, $new);
        self::assertStringEndsWith('-' . hash_file('sha256', $new[0]) . '.db.zst', $new[0]);
        $this->snapshot('unpack', true, 'vault/' . basename($new[0]), 'checked.db');
        $this->snapshot('verify', true, 'checked.db');

        // Avoid a same-second clock tie. Damage a retained copy, not an expiry candidate.
        $saved = $prefix . '20240201T000000Z-' . hash_file('sha256', $new[0]) . '.db.zst';
        rename($new[0], $saved);
        file_put_contents($old[5], 'damaged');
        copy($this->cwd . '/copy.db', $old[0]);
        self::assertStringContainsString('checksum mismatch', $this->snapshot('rotate', false, 'vault'));
        foreach ([$old[0], ...array_slice($old, 3), $saved] as $path) {
            self::assertFileExists($path);
        }
    }

    public function testMissingCompressorAndLowSpaceNeverConsumeRecoveryPoints(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Private POSIX directory required.');
        }
        $this->file('source/project/time_my_id.jsonl', self::HEADER . "\n");
        $this->snapshot('build', true);
        $vault = $this->cwd . '/vault';
        mkdir($vault, 0o700);
        $source = $this->cwd . '/copy.db';
        $prefix = $vault . '/pig-' . hash('sha256', realpath($source)) . '-';
        for ($i = 0; $i < 6; ++$i) {
            copy($source, $prefix . "20240101T0{$i}0000Z-" . hash_file('sha256', $source) . '.db');
        }
        $before = glob($vault . '/*');
        $this->snapshot('rotate', false, 'vault', '--zstd', ['PATH' => $vault]);
        self::assertSame($before, glob($vault . '/*'));
        require_once dirname(__DIR__, 3) . '/scripts/SqliteArchive.php';
        // A raw copy and a reserve fit; the worst-case archive does not.
        $bytes = (int) (disk_free_space($vault) * 0.4);
        \SqliteArchive::preflight($bytes, $source, $vault, false);
        try {
            \SqliteArchive::preflight($bytes, $source, $vault, true);
            self::fail('Expected the space guard to refuse.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('free space', $e->getMessage());
        }
        self::assertSame($before, glob($vault . '/*'));
    }

    public function testHealthDoesNotCreateMigrateCheckpointOrPrintPrivateData(): void
    {
        $this->snapshot('health', false, 'missing.db');
        self::assertFileDoesNotExist($this->cwd . '/missing.db');
        $this->file('source/project/time_my_id.jsonl', self::HEADER . "\n");
        $this->snapshot('build', true);
        $path = $this->cwd . '/copy.db';
        $store = SqlSessionStore::open('sqlite:' . $path);
        $db = $store->database();
        $db->query('PRAGMA wal_autocheckpoint = 0');
        $db->query('PRAGMA wal_checkpoint(TRUNCATE)');
        $store->append('sql:time_my_id.jsonl', self::messageLine('private fragment'));
        $before = [hash_file('sha256', $path), hash_file('sha256', $path . '-wal')];
        $db->exclusively('writer', function () use ($store): void {
            $store->append('sql:time_my_id.jsonl', self::messageLine('not committed'));
            $output = $this->snapshot('health', true, 'copy.db', '--deep');
            self::assertStringNotContainsString('private fragment', $output);
            self::assertStringNotContainsString('my_id', $output);
            self::assertStringNotContainsString($this->cwd, $output);
            $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($report['deep']);
            self::assertSame(1, $report['sessions']);
            self::assertSame(2, $report['lines']);
            self::assertGreaterThan(0, $report['wal_bytes']);
            self::assertSame($report['page_size'] * $report['pages'], $report['logical_bytes']);
            self::assertSame(2 * $report['logical_bytes'], $report['backup_required_bytes']);
            self::assertGreaterThan(3 * $report['logical_bytes'], $report['zstd_required_bytes']);
            self::assertNull($report['backups']);
        });
        self::assertSame($before[0], hash_file('sha256', $path));
        self::assertNotSame($before[1], hash_file('sha256', $path . '-wal'));
        $wal = hash_file('sha256', $path . '-wal');
        $report = json_decode($this->snapshot('health', true), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($report['deep']);
        self::assertSame(3, $report['lines']);
        self::assertSame($wal, hash_file('sha256', $path . '-wal'));
        $db->query('DROP TABLE pig_session_outline');
        self::assertFalse(json_decode($this->snapshot('health', true), true)['outline_present']);
        self::assertFalse($db->tableExists('session_outline'));
    }

    public function testDeepHealthDetectsInvalidOutlineAndTextWithoutRepairingEither(): void
    {
        $user = '{"type":"message","id":"u","message":{"role":"user","content":"original","timestamp":1}}';
        $cut = '{"type":"compaction","id":"c","parentId":"u","summary":"cut"}';
        $this->file('source/project/time_my_id.jsonl', self::HEADER . "\n{$user}\n{$cut}\n");
        $this->snapshot('build', true);
        $db = new PDO('sqlite:' . $this->cwd . '/copy.db');
        $this->snapshot('health', true, 'copy.db', '--deep');
        $db->exec("UPDATE pig_session_outline SET body = 'broken'");
        $this->snapshot('health', true);
        self::assertStringContainsString('damaged session outline', $this->snapshot('health', false, 'copy.db', '--deep'));
        self::assertStringContainsString('damaged session outline', $this->snapshot('backup', false, 'bad.db'));
        self::assertFileDoesNotExist($this->cwd . '/bad.db');
        self::assertSame('broken', $db->query('SELECT body FROM pig_session_outline')->fetchColumn());
        $db->exec("UPDATE pig_session_text SET body = 'drift'");
        self::assertStringContainsString('Search text mismatch', $this->snapshot('health', false, 'copy.db', '--deep'));
        self::assertSame('drift', $db->query('SELECT body FROM pig_session_text')->fetchColumn());
        $db->exec('PRAGMA journal_mode = DELETE');
        $report = json_decode($this->snapshot('health', false), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains('not_wal', $report['issues']);
        self::assertSame('delete', $db->query('PRAGMA journal_mode')->fetchColumn());
    }

    public function testHealthReportsOnlyThisSourcesManagedFilesWithoutPruning(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Private POSIX directory required.');
        }
        $this->file('source/project/time_my_id.jsonl', self::HEADER . "\n");
        $this->snapshot('build', true);
        $vault = $this->cwd . '/vault';
        mkdir($vault, 0o700);
        $this->file('vault/manual.db', 'not managed');
        $this->file('vault/other.partial', 'not managed');
        $empty = json_decode($this->snapshot('health', false, 'copy.db', 'vault'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['no_managed_backup'], $empty['issues']);
        $this->snapshot('rotate', true, 'vault');
        $file = glob($vault . '/pig-*.db')[0];
        $report = json_decode($this->snapshot('health', true, 'copy.db', 'vault --deep'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $report['backups']['checksums_checked']);
        self::assertSame(filesize($file), $report['backups']['bytes']);
        self::assertGreaterThanOrEqual(0, $report['backups']['age_seconds']);
        $partial = substr($file, 0, -68) . '.0123456789abcdef.partial.zst';
        file_put_contents($partial, 'interrupted');
        $report = json_decode($this->snapshot('health', false, 'copy.db', 'vault'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['partial_backup'], $report['issues']);
        self::assertSame(1, $report['backups']['partials']);
        self::assertSame(0, $report['backups']['checksums_checked']);
        file_put_contents($file, 'damaged');
        self::assertStringContainsString('checksum mismatch', $this->snapshot('health', false, 'copy.db', 'vault --deep'));
        self::assertSame('interrupted', file_get_contents($partial));
        self::assertSame('damaged', file_get_contents($file));
    }

    public function testIncompleteAndDuplicateSourcesNeverPublishAPartialDatabase(): void
    {
        $this->file('source/project/time_my_id.jsonl', self::HEADER . "\n{\"type\":");
        $this->snapshot('build', false);
        self::assertSame([], glob($this->cwd . '/copy.db*'));
        $this->file('source/project/time_my_id.jsonl', self::HEADER . "\n");
        $this->file('source/project/later_my_id.jsonl', self::HEADER . "\n");
        $this->snapshot('build', false);
        self::assertSame([], glob($this->cwd . '/copy.db*'));
    }
}

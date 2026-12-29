<?php

declare(strict_types=1);

use Pig\CodingAgent\Database\Database;
use Pig\CodingAgent\Database\Databases;
use Pig\CodingAgent\Database\SqliteDatabase;
use Pig\CodingAgent\Session\JsonlSessionStore;
use Pig\CodingAgent\Session\SessionEntries;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\SessionSummary;
use Pig\CodingAgent\Session\SqliteSessionOutline;
use Pig\CodingAgent\Session\SqlSessionStore;
use Pig\CodingAgent\Session\ToolProgress;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/SqliteHome.php';
require __DIR__ . '/SqliteRetention.php';
require __DIR__ . '/SqliteArchive.php';

// Only health, backup and rotate may read a live store. Never load settings or change the source.
ini_set('zend.exception_ignore_args', '1');
umask(0o077);
$whole = $argc === 5 && in_array($argv[1], ['build-home', 'verify-home', 'restore-home'], true);
$compressedRotation = $argc === 5 && $argv[1] === 'rotate' && $argv[4] === '--zstd';
$deep = ($argv[1] ?? null) === 'health' && end($argv) === '--deep';
$health = ($argv[1] ?? null) === 'health' && in_array($argc - (int) $deep, [3, 4], true);
if (!$whole && !$compressedRotation && !$health && ($argc !== 4 || !in_array($argv[1], ['build', 'verify', 'backup', 'rotate', 'unpack'], true))) {
    fwrite(STDERR, "Usage: php scripts/sqlite-snapshot.php build|verify <frozen-sessions-dir> <snapshot.db>\n"
        . "    or php scripts/sqlite-snapshot.php health <live.db> [private-backup-dir] [--deep]\n"
        . "    or php scripts/sqlite-snapshot.php backup <live.db> <new-backup.db[.zst]>\n"
        . "    or php scripts/sqlite-snapshot.php rotate <live.db> <private-backup-dir> [--zstd]\n"
        . "    or php scripts/sqlite-snapshot.php unpack <backup.db.zst> <new.db>\n"
        . "    or php scripts/sqlite-snapshot.php build-home|verify-home|restore-home <staging-home> <snapshot.db> <original-absolute-home>\n");
    exit(2);
}
if ($health) {
    require __DIR__ . '/SqliteHealth.php';
    $source = realpath($argv[2]);
    $vault = $argc - (int) $deep === 4 ? realpath($argv[3]) : null;
    if (!$source || !is_file($source) || is_link($argv[2]) || $vault === false
        || ($vault !== null && is_link(rtrim($argv[3], '/')))) {
        throw new RuntimeException('Expected an existing database and optional private backup directory.');
    }
    $report = SqliteHealth::report(reader($source), $source, $vault, $deep);
    echo json_encode($report, JSON_THROW_ON_ERROR) . "\n";
    exit($report['issues'] === [] ? 0 : 1);
}
$rotate = $argv[1] === 'rotate';
$backup = $rotate || $argv[1] === 'backup';
$unpack = $argv[1] === 'unpack';
$compress = $compressedRotation || ($argv[1] === 'backup' && str_ends_with($argv[3], '.db.zst'));
if (($unpack && (!str_ends_with($argv[2], '.db.zst') || !str_ends_with($argv[3], '.db')))
    || (!$rotate && !$compress && str_ends_with($argv[3], '.zst'))) {
    throw new RuntimeException('Use .db.zst for compressed backups and .db for recovered databases.');
}
$restore = $argv[1] === 'restore-home';
if ($restore && (file_exists($argv[2]) || is_link($argv[2]))) {
    throw new RuntimeException('Restore requires a new directory.');
}
$source = $restore ? realpath(dirname($argv[2])) : realpath($argv[2]);
$parent = realpath($rotate ? $argv[3] : dirname($argv[3]));
if ($source === false || $parent === false || !is_dir($parent) || ($rotate && is_link(rtrim($argv[3], '/')))
    || (($backup || $unpack) ? !is_file($source) || is_link($argv[2]) : !is_dir($source))
    || (!$restore && !$backup && !$unpack && str_starts_with($parent . '/', $source . '/'))) {
    throw new RuntimeException('Check the source and choose an existing output directory outside it.');
}
$retention = $rotate ? new SqliteRetention($source, $parent) : null;
$target = $retention?->base ?? $parent . '/' . basename($argv[3]);
$home = $whole ? new SqliteHome($restore ? $source . '/' . basename($argv[2]) : $source, $argv[4]) : null;
$build = $backup || $unpack || in_array($argv[1], ['build', 'build-home'], true);
if ($build) {
    requireNewTarget($target);
}
if (!$build && (!is_file($target) || is_link($target))) {
    throw new RuntimeException('Expected an existing snapshot.');
}
$start = hrtime(true);
$path = $build ? $target . '.' . bin2hex(random_bytes(8)) . '.partial' : $target;
if ($build) {
    register_shutdown_function(static function () use ($path): void {
        foreach (['', '-wal', '-shm', '-journal', '.zst'] as $suffix) {
            if (is_file($path . $suffix)) {
                unlink($path . $suffix);
            }
        }
    });
    if ($backup) {
        // SQLite reads the committed WAL as part of the same snapshot. Release the source
        // before running the expensive integrity checks so writers can recycle WAL pages.
        $live = openReadOnly($source);
        $live->exec('PRAGMA busy_timeout = 5000');
        // The main file alone can be smaller than the committed view in WAL mode.
        $bytes = (int) $live->query('PRAGMA page_count')->fetchColumn() * (int) $live->query('PRAGMA page_size')->fetchColumn();
        SqliteArchive::preflight($bytes, $source, $parent, $compress);
        $live->prepare('VACUUM INTO ?')->execute([$path]);
        unset($live);
    } elseif ($unpack) {
        SqliteArchive::unpack($source, $path);
    }
    if ($backup || $unpack) {
        $db = Databases::open('sqlite:' . $path);
        $sessions = checkBackup($db);
        finishDatabase($db);
        unset($db);
        if ($compress) {
            SqliteArchive::compress($path, $path . '.zst');
        }
        $published = publish($compress ? $path . '.zst' : $path, $target, $rotate, $compress);
        if ($retention !== null) {
            printf("Snapshot: %s\n", basename($published));
            printf("Expired backups removed: %d\n", $retention->prune($published));
        }
        printf("Verified backup: %d active sessions; %.2fs, peak %.1f MiB\n", $sessions, (hrtime(true) - $start) / 1e9, memory_get_peak_usage(true) / 1048576);
        exit(0);
    }
    $store = SqlSessionStore::open('sqlite:' . $path);
} else {
    $db = reader($path);
    // Pin every validation and export read to the same committed state.
    $db->query('BEGIN');
    $store = new SqlSessionStore($db, migrate: false);
}
$db = $store->database();
if ($restore) {
    checkIntegrity($db);
    $home->restore($store);
    $db->query('COMMIT');
    exit(0);
}
$files = $home !== null ? $home->inventory() : glob($source . '/*/*.jsonl');
if (!$files) {
    throw new RuntimeException('No project session files found.');
}
$owner = $home?->import($db, $build);
$store = $store->withOwner($owner);
$ids = [];
$bytes = $lines = $sidecars = 0;
foreach ($files as $file) {
    if (is_link($file) || is_link(dirname($file)) || !is_file($file)) {
        throw new RuntimeException("Expected a regular file: {$file}");
    }
    $stream = fopen($file, 'rb');
    if ($stream === false) {
        throw new RuntimeException("Cannot read {$file}");
    }
    $first = fgets($stream);
    $header = is_string($first) ? json_decode($first, true, flags: JSON_THROW_ON_ERROR) : null;
    $id = $header['id'] ?? null;
    $cwd = $header['cwd'] ?? null;
    $time = $header['timestamp'] ?? null;
    if (($header['type'] ?? null) !== 'session' || ($header['version'] ?? null) !== 3
        || !is_string($id) || !SessionManager::validSessionId($id) || !is_string($cwd) || $cwd === '' || !is_string($time)
        || strtotime($time) === false || !str_ends_with($file, "_{$id}.jsonl") || isset($ids[$id])) {
        throw new RuntimeException("Invalid, duplicate or unsupported session: {$file}");
    }
    $sizeDelta = 0;
    if ($home !== null && (dirname($file) !== JsonlSessionStore::directory($cwd, $source)
        || !preg_match('/^[a-zA-Z0-9._:-]+$/D', basename($file)))) {
        throw new RuntimeException('Nonstandard session directory or filename.');
    }
    if (isset($header['parentSession'])) {
        if ($home === null || !str_ends_with($first, "\n")) {
            throw new RuntimeException('A complete fork header and build-home are required.');
        }
        $mapped = $home->header($first) . "\n";
        $sizeDelta = strlen($mapped) - strlen($first);
        $first = $mapped;
    }
    $ids[$id] = true;
    $location = $store->locationFor($cwd, basename($file, '.jsonl'));
    $mtime = filemtime($file);
    if ($mtime === false) {
        throw new RuntimeException("Cannot read the modification time: {$file}");
    }
    $modified = $mtime * 1000;
    $created = SessionEntries::millis($time);
    $side = JsonlSessionStore::sidecarPath($file, ToolProgress::SIDECAR);
    if (is_link($side)) {
        throw new RuntimeException('Unexpected sidecar link.');
    }
    $progress = is_file($side) ? file_get_contents($side) : null;
    if ($progress === false) {
        throw new RuntimeException("Cannot read {$side}");
    }
    $sidecars += (int) ($progress !== null);
    $hash = hash_init('sha256');
    $copy = static function () use ($stream, $first, $hash, $store, $location, $created, $modified, $db, $progress, $build, &$lines): void {
        if (!str_ends_with($first, "\n")) {
            throw new RuntimeException("Incomplete header: {$location}");
        }
        ++$lines;
        hash_update($hash, $first);
        if ($build) {
            $store->create($location, $first);
        }
        $chunk = '';
        while (($line = fgets($stream)) !== false) {
            ++$lines;
            if (!str_ends_with($line, "\n") || !json_validate($line)) {
                throw new RuntimeException("Incomplete or invalid JSONL: {$location} at byte " . ftell($stream));
            }
            hash_update($hash, $line);
            if (!$build) {
                continue;
            }
            $chunk .= $line;
            // Keep peak memory proportional to the largest entry, not the whole session.
            if (strlen($chunk) >= 1024 * 1024) {
                $store->append($location, $chunk);
                $chunk = '';
            }
        }
        if (!feof($stream)) {
            throw new RuntimeException("Read failed: {$location}");
        }
        if ($build) {
            if ($chunk !== '') {
                $store->append($location, $chunk);
            }
            if ($progress !== null) {
                $store->writeSidecar($location, ToolProgress::SIDECAR, $progress);
            }
            $db->query('UPDATE pig_sessions SET created_at = ?, updated_at = ? WHERE location = ?', [
                $db->at($created), $db->at($modified), $location,
            ]);
        }
    };
    if ($build) {
        $db->exclusively('snapshot', $copy);
    } else {
        $copy();
    }
    $size = ftell($stream) + $sizeDelta;
    fclose($stream);
    $bytes += $size;
    $row = $db->query('SELECT * FROM pig_sessions WHERE location = ? AND deleted_at IS NULL', [$location])->fetch();
    if (!$row || checkConversation($db, $row, hash_final($hash)) !== $size
        || $row['id'] !== $id || $row['cwd'] !== $cwd || $row['owner'] !== $owner
        || $db->timestamp($row['created_at']) !== $created || $store->modifiedAt($location) !== $modified
        || $store->readSidecar($location, ToolProgress::SIDECAR) !== $progress) {
        throw new RuntimeException("Round trip failed: {$location}");
    }
}
foreach (['sessions' => count($ids), 'session_lines' => $lines, 'session_sidecars' => $sidecars] as $table => $expected) {
    if ((int) $db->query("SELECT COUNT(*) FROM pig_{$table}")->fetchColumn() !== $expected) {
        throw new RuntimeException("Count mismatch: {$table}");
    }
}
if ($build) {
    finishDatabase($db);
    unset($copy, $store, $db);
    publish($path, $target);
} else {
    checkIntegrity($db);
    $db->query('COMMIT');
}
printf("Verified %d sessions, %d lines, %d sidecars, %d bytes; %.2fs, peak %.1f MiB\n", count($ids), $lines, $sidecars, $bytes, (hrtime(true) - $start) / 1e9, memory_get_peak_usage(true) / 1048576);

function reader(string $path): SqliteDatabase
{
    return new SqliteDatabase(static fn () => openReadOnly($path), 'pig_', readOnly: true);
}

function openReadOnly(string $path): PDO
{
    $flags = PHP_VERSION_ID >= 80400 ? [Pdo\Sqlite::ATTR_OPEN_FLAGS => Pdo\Sqlite::OPEN_READONLY]
        : [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY];
    return new PDO('sqlite:' . $path, options: $flags);
}

/** Check the ordered source and its derived text without materializing an entire conversation. */
function checkConversation(Database $db, array $row, ?string $expected = null): int
{
    $location = $row['location'];
    $hash = $expected !== null ? hash_init('sha256') : null;
    $count = $bytes = 0;
    $summary = new SessionSummary();
    $texts = $db->query('SELECT seq,role,body FROM pig_session_text WHERE location = ? ORDER BY seq', [$location]);
    $saved = $db->query('SELECT seq,line FROM pig_session_lines WHERE location = ? AND deleted_at IS NULL ORDER BY seq', [$location]);
    while ($entry = $saved->fetch()) {
        $line = $entry['line'];
        if ($entry['seq'] !== $count || ($hash === null && !json_validate($line))) {
            throw new RuntimeException("Invalid session sequence or JSON at line {$count}.");
        }
        if ($count === 0) {
            $header = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (($header['type'] ?? null) !== 'session' || ($header['id'] ?? null) !== $row['id'] || ($header['cwd'] ?? null) !== $row['cwd']) {
                throw new RuntimeException('Session header does not match its metadata.');
            }
        }
        $bytes += strlen($line) + 1;
        if ($hash !== null) {
            hash_update($hash, $line . "\n");
        }
        if ($count !== 0 && ($part = $summary->consume($line)) !== null
            && $texts->fetch(PDO::FETCH_NUM) !== [$count, ...$part]) {
            throw new RuntimeException("Search text mismatch at line {$count}.");
        }
        ++$count;
    }
    $fields = $db->query('SELECT messages, opening, name FROM pig_session_summary WHERE location = ?', [$location]);
    if ($texts->fetch() !== false || $fields->fetch(PDO::FETCH_NUM) !== [$summary->messages, $summary->opening, $summary->name]) {
        throw new RuntimeException('Search metadata mismatch.');
    }
    if (!$count || $count !== $row['line_count'] || $bytes !== $row['bytes'] || ($hash !== null && hash_final($hash) !== $expected)) {
        throw new RuntimeException('Transcript size, count or digest mismatch.');
    }
    return $bytes;
}

function checkBackup(Database $db): int
{
    $count = 0;
    foreach ($db->query('SELECT * FROM pig_sessions WHERE deleted_at IS NULL') as $row) {
        checkConversation($db, $row);
        ++$count;
    }
    foreach (['session_summary', 'session_text', 'session_lines', 'session_sidecars'] as $table) {
        $live = in_array($table, ['session_lines', 'session_sidecars'], true) ? 'AND t.deleted_at IS NULL' : '';
        if ($db->query("SELECT 1 FROM pig_{$table} t LEFT JOIN pig_sessions s ON s.location = t.location
            WHERE (s.location IS NULL OR s.deleted_at IS NOT NULL) {$live} LIMIT 1")->fetchColumn() !== false) {
            throw new RuntimeException("Orphaned rows in {$table}.");
        }
    }
    if ($db->tableExists('session_outline')) {
        (new SqliteSessionOutline($db))->verify();
    }
    return $count;
}

function checkIntegrity(Database $db): void
{
    if ($db->query('PRAGMA integrity_check')->fetchColumn() !== 'ok' || $db->query('PRAGMA foreign_key_check')->fetch() !== false) {
        throw new RuntimeException('SQLite integrity check failed.');
    }
}

function finishDatabase(Database $db): void
{
    checkIntegrity($db);
    if ($db->tableExists('session_fts')) {
        $db->query("INSERT INTO pig_session_fts(pig_session_fts,rank) VALUES('integrity-check',1)");
    }
    if ((int) $db->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchColumn() !== 0) {
        throw new RuntimeException('SQLite WAL checkpoint busy.');
    }
}

function requireNewTarget(string $target): void
{
    if (preg_match('/-(?:wal|shm|journal)$/iD', $target)) {
        throw new RuntimeException('Do not use a SQLite journal name as a snapshot target.');
    }
    foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
        if (file_exists($target . $suffix) || is_link($target . $suffix)) {
            throw new RuntimeException('Refusing to overwrite a database or reuse a stale journal.');
        }
    }
}

function publish(string $path, string $target, bool $rotate = false, bool $compress = false): string
{
    $file = fopen($path, 'r+b');
    if (!fsync($file) || !fclose($file)) {
        throw new RuntimeException('Could not sync the snapshot.');
    }
    $digest = hash_file('sha256', $path);
    if ($rotate) {
        $target .= "-{$digest}.db" . ($compress ? '.zst' : '');
    }
    requireNewTarget($target);
    // Never clobber a target that appeared during the build.
    if ($digest === false || !link($path, $target)) {
        throw new RuntimeException('Could not publish the snapshot.');
    }
    unlink($path);
    printf("SHA-256: %s\n", $digest);
    return $target;
}

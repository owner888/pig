<?php

declare(strict_types=1);

use Pig\CodingAgent\Accounts\FileAccounts;
use Pig\CodingAgent\Accounts\SqlAccounts;
use Pig\CodingAgent\Accounts\User;
use Pig\CodingAgent\Database\Database;
use Pig\CodingAgent\Session\JsonlSessionStore;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\SqlSessionStore;
use Pig\CodingAgent\Session\ToolProgress;
use Pig\CodingAgent\Web\Schedule\FileScheduleStore;
use Pig\CodingAgent\Web\Schedule\ScheduledTask;
use Pig\CodingAgent\Web\Schedule\ScheduleManager;
use Pig\CodingAgent\Web\Schedule\SqlScheduleStore;

/** Offline, single local account only. Never resolve a path from a transcript on this host. */
final class SqliteHome
{
    /** @var array<string,array{string,string}> Reference to [mapped location, exact session cwd]. */
    private array $locations = [];

    public function __construct(private readonly string $home, private readonly string $logicalHome)
    {
        if (!str_starts_with($logicalHome, '/') || str_ends_with($logicalHome, '/')) {
            throw new RuntimeException('Expected the absolute agent home as recorded in the files, without a trailing slash.');
        }
    }

    /** @return list<string> */
    public function inventory(): array
    {
        $files = [];
        $root = $this->home . '/sessions';
        if (is_link($root) || file_exists($this->home . '/.incomplete')) {
            throw new RuntimeException('Unexpected sessions link or incomplete restore.');
        }
        foreach (new FilesystemIterator($root) as $dir) {
            if ($dir->isLink() || !$dir->isDir()) {
                throw new RuntimeException('Unexpected entry in sessions.');
            }
            foreach (new FilesystemIterator($dir->getPathname()) as $file) {
                $name = $file->getFilename();
                if ($file->isLink() || !$file->isFile()) {
                    throw new RuntimeException('Expected regular session files only.');
                }
                if (str_ends_with($name, '.running.json') && is_file($dir . '/' . basename($name, '.running.json') . '.jsonl')) {
                    continue;
                }
                if (!str_ends_with($name, '.jsonl')) {
                    throw new RuntimeException('Unknown file or orphan sidecar in session folder.');
                }
                $stream = fopen($file->getPathname(), 'rb');
                $first = fgets($stream);
                fclose($stream);
                $cwd = json_decode($first, true, flags: JSON_THROW_ON_ERROR)['cwd'] ?? null;
                if (!is_string($cwd) || JsonlSessionStore::slug($cwd) !== $dir->getFilename()) {
                    throw new RuntimeException('Nonstandard session directory.');
                }
                $files[] = $file->getPathname();
                $original = $this->logicalHome . '/sessions/' . $dir->getFilename() . '/' . $name;
                $this->locations[$original] = [SqlSessionStore::SCHEME . $name, $cwd];
            }
        }
        return $files;
    }

    private function mapped(mixed $reference, ?string $cwd = null): string
    {
        if (!is_string($reference) || !isset($this->locations[$reference])) {
            throw new RuntimeException('Unresolved conversation reference. Check the original home and frozen session tree.');
        }
        [$location, $project] = $this->locations[$reference];
        // Slugs are not unique: /a/b and /a-b share a directory.
        if ($cwd !== null && $cwd !== $project) {
            throw new RuntimeException('Task or run refers to a conversation in a different project.');
        }
        return $location;
    }

    /** Only the fork header changes. Preserve all message lines, even literal old paths in text. */
    public function header(string $line): string
    {
        $header = json_decode($line, flags: JSON_THROW_ON_ERROR);
        if (!isset($header->parentSession)) {
            return $line;
        }
        $header->parentSession = $this->mapped($header->parentSession);
        return json_encode($header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function source(string $name): array
    {
        $file = $this->home . '/' . $name;
        if (!is_file($file) || is_link($file)) {
            throw new RuntimeException("Missing or linked {$name}. Supply a frozen copy.");
        }
        return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function account(Database $db): array
    {
        $users = $db->query('SELECT * FROM pig_users')->fetchAll();
        $user = $users[0] ?? null;
        if (count($users) !== 1 || $user['deleted_at'] !== null || !$user['admin'] || $user['runtime'] !== User::HOST
            || $user['options'] !== null || $user['name'] === '' || $user['id'] === ''
            || password_get_info($user['password_hash'])['algo'] === null) {
            throw new RuntimeException('Expected exactly one unrestricted local administrator.');
        }
        return $user;
    }

    public function import(Database $db, bool $build): string
    {
        $login = $this->source('web-login.json');
        $name = $login['name'] ?? FileAccounts::NAME;
        $hash = $login['password'] ?? null;
        if (!is_string($name) || $name === '' || !is_string($hash) || password_get_info($hash)['algo'] === null) {
            throw new RuntimeException('Invalid file account.');
        }
        if ($build) {
            new SqlAccounts($db);
            $db->query('INSERT INTO pig_users (id,name,password_hash,admin,runtime) VALUES (?,?,?,1,?)',
                [bin2hex(random_bytes(8)), $name, $hash, User::HOST]);
        }
        $user = self::account($db);
        if ($user['name'] !== $name || $user['password_hash'] !== $hash || (int) $db->query('SELECT COUNT(*) FROM pig_login_sessions')->fetchColumn() !== 0) {
            throw new RuntimeException('Account mismatch or unexpected login tokens.');
        }
        $data = $this->source('scheduled-tasks.json');
        $expected = $this->schedule($data, null, $user['id']);
        if ($build) {
            (new SqlScheduleStore($db))->save($expected['tasks'], $expected['runs']);
            // SqlScheduleStore lists by creation time; one import transaction can tie every task.
            foreach ($expected['tasks'] as $task) {
                if (isset($task['createdAt'])) {
                    $db->query('UPDATE pig_scheduled_tasks SET created_at = ? WHERE id = ?', [$db->at($task['createdAt']), $task['id']]);
                }
            }
        }
        if ($expected !== self::sqlSchedule($db)) {
            throw new RuntimeException('Task or run mismatch.');
        }
        return $user['id'];
    }

    /** Read without a schema migration, takeover, filtering or a write lock. */
    private static function sqlSchedule(Database $db): array
    {
        $tasks = $runs = [];
        foreach ($db->query('SELECT id,owner,data FROM pig_scheduled_tasks WHERE deleted_at IS NULL ORDER BY id') as $row) {
            $task = json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR);
            if ($task['id'] !== $row['id'] || ($task['owner'] ?? null) !== $row['owner']) {
                throw new RuntimeException('Inconsistent task metadata.');
            }
            $tasks[] = $task;
        }
        foreach ($db->query('SELECT id,task_id,data FROM pig_scheduled_runs WHERE deleted_at IS NULL ORDER BY task_id,id') as $row) {
            $run = json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR);
            if ($run['id'] !== $row['id']) {
                throw new RuntimeException('Inconsistent run metadata.');
            }
            $runs[$row['task_id']][] = $run;
        }
        return ['tasks' => $tasks, 'runs' => $runs];
    }

    private function conversation(array $entry): array
    {
        if (isset($entry['sessionFile'])) {
            $entry['sessionFile'] = $this->mapped($entry['sessionFile'], $entry['cwd'] ?? null);
        }
        return $entry;
    }

    private function schedule(array $data, ?string $from, ?string $to): array
    {
        $tasks = $runs = $ids = [];
        if (!is_array($data['tasks'] ?? null) || !array_is_list($data['tasks']) || !is_array($data['runs'] ?? null)) {
            throw new RuntimeException('Invalid schedule.');
        }
        foreach ($data['tasks'] as $task) {
            $id = $task['id'] ?? null;
            if (!is_string($id) || $id === '' || isset($tasks[$id]) || !in_array($task['owner'] ?? null, [null, $from], true)) {
                throw new RuntimeException('Invalid task identity or owner.');
            }
            ScheduledTask::fromArray($task);
            $task['owner'] = $to;
            $tasks[$id] = $this->conversation($task);
        }
        foreach ($data['runs'] as $taskId => $list) {
            if (!isset($tasks[$taskId]) || !is_array($list) || !array_is_list($list)) {
                throw new RuntimeException('Invalid or orphaned task history.');
            }
            foreach ($list as $run) {
                $id = $run['id'] ?? null;
                if (!is_string($id) || $id === '' || isset($ids[$id])
                    || !in_array($run['status'] ?? null, [ScheduleManager::DONE, ScheduleManager::ERROR, ScheduleManager::SKIPPED], true)) {
                    throw new RuntimeException('Duplicate, invalid or unfinished scheduled run.');
                }
                $ids[$id] = true;
                $runs[$taskId][$id] = $this->conversation($run);
            }
        }
        ksort($tasks, SORT_STRING);
        ksort($runs, SORT_STRING);
        foreach ($runs as $taskId => $list) {
            ksort($list, SORT_STRING);
            $runs[$taskId] = array_values($list);
        }
        printf("Checked one account, %d tasks and %d runs.\n", count($tasks), count($ids));
        return ['tasks' => array_values($tasks), 'runs' => $runs];
    }

    /** Export only active data into a new staging tree. Never merge with the original files. */
    public function restore(SqlSessionStore $store): void
    {
        $db = $store->database();
        $user = self::account($db);
        // JSONL has implicit positions. Reject gaps before export can silently renumber rows.
        if ($db->query('SELECT 1 FROM pig_session_lines l
            LEFT JOIN pig_sessions s ON s.location = l.location AND s.deleted_at IS NULL
            WHERE l.deleted_at IS NULL GROUP BY l.location
            HAVING COUNT(s.location) = 0 OR MIN(l.seq) <> 0 OR MAX(l.seq) <> COUNT(*) - 1 LIMIT 1')->fetchColumn() !== false) {
            throw new RuntimeException('Orphaned or out-of-sequence session lines.');
        }
        $files = $ids = [];
        foreach ($db->query('SELECT * FROM pig_sessions WHERE deleted_at IS NULL') as $row) {
            $location = $row['location'];
            $name = substr($location, strlen(SqlSessionStore::SCHEME));
            $id = $row['id'];
            if (!str_starts_with($location, SqlSessionStore::SCHEME) || !SessionManager::validSessionId($id) || isset($ids[$id])
                || !preg_match('/^[a-zA-Z0-9._:-]+$/D', $name) || !str_ends_with($name, "_{$id}.jsonl") || $row['cwd'] === ''
                || !in_array($row['owner'], [null, $user['id']], true)) {
                throw new RuntimeException('Unsupported location, duplicate ID or foreign owner.');
            }
            $ids[$id] = true;
            $relative = '/sessions/' . JsonlSessionStore::slug($row['cwd']) . '/' . $name;
            $this->locations[$location] = [$this->logicalHome . $relative, $row['cwd']];
            $files[$location] = [$this->home . $relative, $row];
        }
        $schedule = $this->schedule(self::sqlSchedule($db), $user['id'], null);
        usort($schedule['tasks'], static fn ($a, $b) => ($a['createdAt'] ?? 0) <=> ($b['createdAt'] ?? 0));
        foreach ($schedule['runs'] as &$list) {
            usort($list, static fn ($a, $b) => ($a['startedAt'] ?? 0) <=> ($b['startedAt'] ?? 0));
        }
        unset($list);
        $login = ['name' => $user['name'], 'password' => $user['password_hash'], 'sessions' => []];
        if (!mkdir($this->home, 0o700) || !touch($this->home . '/.incomplete') || !mkdir($this->home . '/sessions', 0o700)) {
            throw new RuntimeException('Cannot create a new staging directory.');
        }
        $sidecars = 0;
        foreach ($files as $location => [$file, $row]) {
            $dir = dirname($file);
            if (!is_dir($dir) && !mkdir($dir, 0o700)) {
                throw new RuntimeException('Cannot create project directory.');
            }
            $out = fopen($file, 'xb');
            $hash = hash_init('sha256');
            $count = $bytes = 0;
            foreach ($store->lines($location) as $line) {
                $bytes += strlen($line) + 1;
                if ($count === 0) {
                    $header = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                    if (($header['type'] ?? null) !== 'session' || ($header['version'] ?? null) !== 3
                        || ($header['id'] ?? null) !== $row['id'] || ($header['cwd'] ?? null) !== $row['cwd']) {
                        throw new RuntimeException('Invalid session header.');
                    }
                    $line = $this->header($line);
                }
                if (!json_validate($line) || str_contains($line, "\n") || fwrite($out, $line . "\n") !== strlen($line) + 1) {
                    throw new RuntimeException('Invalid or incomplete JSONL output.');
                }
                hash_update($hash, $line . "\n");
                ++$count;
            }
            if (!fclose($out) || $count === 0 || $count !== $row['line_count'] || $bytes !== $row['bytes']
                || hash_final($hash) !== hash_file('sha256', $file) || !touch($file, intdiv($db->timestamp($row['updated_at']), 1000))) {
                throw new RuntimeException('Session restore mismatch.');
            }
            $progress = $store->readSidecar($location, ToolProgress::SIDECAR);
            if ($progress !== null) {
                $path = JsonlSessionStore::sidecarPath($file, ToolProgress::SIDECAR);
                if (file_put_contents($path, $progress) !== strlen($progress) || file_get_contents($path) !== $progress) {
                    throw new RuntimeException('Sidecar restore mismatch.');
                }
                ++$sidecars;
            }
        }
        if ($sidecars !== (int) $db->query('SELECT COUNT(*) FROM pig_session_sidecars WHERE deleted_at IS NULL')->fetchColumn()) {
            throw new RuntimeException('Unexpected sidecars.');
        }
        FileAccounts::writePrivate($this->home . '/web-login.json', json_encode($login, JSON_THROW_ON_ERROR) . "\n");
        (new FileScheduleStore($this->home . '/scheduled-tasks.json'))->save($schedule['tasks'], $schedule['runs']);
        if ($this->source('web-login.json') !== $login || $this->source('scheduled-tasks.json') !== $schedule || !unlink($this->home . '/.incomplete')) {
            throw new RuntimeException('Restored account or task mismatch.');
        }
        printf("Verified %d restored sessions, %d sidecars.\n", count($files), $sidecars);
    }
}

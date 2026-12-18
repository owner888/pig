<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web;

use Pig\Async\AbortSignal;
use Pig\CodingAgent\Accounts\User;
use Pig\CodingAgent\Cli\SessionList;
use Pig\CodingAgent\Database\Databases;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Session\JsonlSearchIndex;
use Pig\CodingAgent\Session\JsonlSessionStore;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\SqlSessionStore;
use Pig\Tui\Process;

/**
 * A line can hold a whole image, and a PDO query or a mounted folder can wait
 * indefinitely. Return just the encoded page, never the transcript.
 */
final class SessionHistory
{
    public static function request(
        string $path,
        array $params,
        User $viewer,
        ?AbortSignal $signal,
        ?SessionSearch $search = null,
    ): string {
        $store = SessionManager::sessionStore();
        $connection = $store instanceof SqlSessionStore ? $store->workerConnection() : null;

        // An injected/in-memory store cannot be shared with a child. Installed deletion
        // handlers belong to the server too: never silently bypass them in a clean PHP.
        if (($connection === null && !$store instanceof JsonlSessionStore)
            || ($path === '/api/sessions/delete' && ExtensionApi::sessionDeletionHandlers() !== [])
        ) {
            $work = static fn (): string => self::answer($path, $params);
            return $store instanceof SqlSessionStore
                ? SessionManager::withSessionStore($store->visibleTo($viewer->id, $viewer->admin), $work)
                : $work();
        }

        $code = <<<'PHP'
            require $argv[1];
            \Pig\CodingAgent\Web\SessionHistory::worker(($argv[2] ?? null) === 'search');
            PHP;
        $vendor = dirname((new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2);
        $command = [
            PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'memory_limit=' . ini_get('memory_limit'),
            '-r', $code, '--', $vendor . '/autoload.php',
        ];
        if ($store instanceof JsonlSessionStore && $path === '/api/sessions/all'
            && trim((string) ($params[0]['q'] ?? '')) !== '' && $signal !== null && $search !== null && !$search->busy()
        ) {
            $command[] = 'search';
            return $search->query($command, json_encode([SessionManager::sessionDir(), $params], JSON_THROW_ON_ERROR), $signal);
        }
        $result = Process::captureResult($command, 60.0, null, $signal, TcpConnection::HARD_SEND_BUFFER, json_encode([
            $path, $params, SessionManager::sessionDir(), $connection?->getValue(), $viewer->id, $viewer->admin,
        ], JSON_THROW_ON_ERROR));
        if ($result['code'] !== 0 || $result['killed'] || $result['stdout'] === '') {
            // Neither stderr nor the pipe input is safe to log.
            throw new \RuntimeException('History request failed.');
        }

        return $result['stdout'];
    }

    /** Only called in the short-lived reader. The parent has already migrated the tables. */
    public static function worker(bool $search): void
    {
        if ($search) {
            $index = new JsonlSearchIndex();
            while (($line = fgets(STDIN)) !== false) {
                [$dir, [$params, $tasks]] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                SessionManager::useSessionDir($dir);
                clearstatcache(true);
                $page = self::sessionList('/api/sessions/all', $params, $tasks, $index);
                echo json_encode($page, JSON_THROW_ON_ERROR), "\n";
                unset($page, $line, $params, $tasks);
            }
            return;
        }
        [$path, $params, $dir, $connection, $owner, $admin] = json_decode(
            stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR,
        );
        if ($connection !== null) {
            $store = new SqlSessionStore(Databases::open(...$connection), migrate: false);
            SessionManager::useSessionStore($store->visibleTo($owner, $admin));
        } else {
            SessionManager::useSessionDir($dir);
        }
        echo self::answer($path, $params);
    }

    private static function answer(string $path, array $params): string
    {
        if ($path === '/api/folders') {
            [$cwd, $given, $here] = $params;
            $answer = ['currentCwd' => $cwd, 'workspaces' => self::listAllWorkspaces($cwd, $given, $here)];
        } elseif ($path === '/api/sessions' || $path === '/api/sessions/all') {
            $answer = self::sessionList($path, ...$params);
        } else {
            [$raw, $cwd, $name] = $params;
            $safe = self::resolveSafeSessionPath($raw, $cwd);
            if ($safe === null) {
                return 'null';
            }
            if ($path === '/api/sessions/rename') {
                SessionManager::renameSaved($safe, $name);
            } elseif ($path === '/api/sessions/delete') {
                $error = SessionList::deleteSessionFile($safe);
                if ($error !== null) {
                    return json_encode(['error' => $error], JSON_THROW_ON_ERROR);
                }
            } else {
                throw new \LogicException('Unknown history request');
            }
            $answer = ['path' => $safe];
        }
        return json_encode($answer, JSON_THROW_ON_ERROR);
    }

    /**
     * The projects with conversations, the one new ones start in (`$currentCwd`) first, then by how
     * many; and the folders `$given` a Docker account, with none yet. Those two are looked for
     * on this machine unless `$here` is false (an SSH account's).
     *
     * @param list<string> $given
     * @return list<array{path: string, name: string, sessionCount: int, isCurrent: bool}>
     */
    private static function listAllWorkspaces(string $currentCwd, array $given = [], bool $here = true): array
    {
        $workspaces = [];

        foreach (SessionManager::sessionStore()->projects() as ['cwd' => $cwd, 'sessions' => $count]) {
            if (!isset($workspaces[$cwd])) {
                $workspaces[$cwd] = [
                    'path' => $cwd,
                    'name' => basename($cwd) ?: $cwd,
                    'sessionCount' => $count,
                    'isCurrent' => $cwd === $currentCwd,
                ];
            } else {
                $workspaces[$cwd]['sessionCount'] += $count;
            }
        }

        if ($currentCwd !== '' && !isset($workspaces[$currentCwd]) && (!$here || is_dir($currentCwd))) {
            $workspaces[$currentCwd] = [
                'path' => $currentCwd,
                'name' => basename($currentCwd) ?: $currentCwd,
                'sessionCount' => 0,
                'isCurrent' => true,
            ];
        }

        foreach ($given as $folder) {
            if (!isset($workspaces[$folder]) && (!$here || is_dir($folder))) {
                $workspaces[$folder] = ['path' => $folder, 'name' => basename($folder) ?: $folder, 'sessionCount' => 0, 'isCurrent' => false];
            }
        }

        $list = array_values($workspaces);
        usort($list, static function ($a, $b) {
            if ($a['isCurrent']) {
                return -1;
            }
            if ($b['isCurrent']) {
                return 1;
            }

            return $b['sessionCount'] <=> $a['sessionCount'];
        });

        return $list;
    }

    /** @param array<string, string> $params */
    private static function sessionList(string $path, array $params, array $tasks, ?JsonlSearchIndex $index = null): array
    {
        if ($path === '/api/sessions') {
            $sessions = SessionManager::listFor($params['cwd']);
            return array_map(static fn ($s) => [
                'id' => $s->id,
                'path' => $s->path,
                'filename' => basename($s->path),
                'opening' => $s->opening,
                'timestamp' => $s->timestamp,
            ], $sessions);
        }

        $limit = max(1, (int) ($params['limit'] ?? 30));
        $offset = max(0, (int) ($params['offset'] ?? 0));
        $query = trim((string) ($params['q'] ?? ''));
        if ($query === '') {
            [$sessions, $total] = SessionManager::listAll($limit, $offset, glance: true);
        } else {
            $sessions = SessionManager::searchAll($query, $limit, index: $index);
            $total = count($sessions);
        }

        [$scheduled, $taskIds, $unread] = $tasks;
        $items = array_map(static fn ($s) => [
            'id' => $s->id,
            'path' => $s->path,
            'filename' => basename($s->path),
            'cwd' => $s->cwd,
            'opening' => $s->opening,
            'timestamp' => $s->timestamp,
            'modified' => $s->modified,
            'scheduledTask' => $scheduled[basename($s->path)] ?? null,
            'scheduledTaskId' => $taskIds[basename($s->path)] ?? null,
            'scheduledUnread' => isset($unread[basename($s->path)]),
        ], $sessions);

        return ['sessions' => $items, 'total' => $total];
    }

    /**
     * Resolve and validate that a session file path is safe and points inside a legitimate session root.
     */
    private static function resolveSafeSessionPath(string $rawPath, ?string $cwd = null): ?string
    {
        $rawPath = trim($rawPath);
        if ($rawPath === '') {
            return null;
        }

        // Only a session of the store, as the store names it — for pi's files a `.jsonl` under a
        // sessions directory, links resolved — whether the page sent its location or its id.
        $store = SessionManager::sessionStore();
        $safe = $store->canonical($rawPath);

        if ($safe === null && $cwd !== null && !$store->exists($rawPath)) {
            $found = SessionManager::find($cwd, $rawPath);
            $safe = $found !== null ? $store->canonical($found) : null;
        }

        return $safe;
    }
}

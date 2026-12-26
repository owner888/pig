<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

/**
 * Lock file and session-activity tracking for background memory consolidation (`AutoDream`).
 *
 * Mirrors Claude Code's `consolidationLock.ts`: the lock file's `mtime` IS `lastConsolidatedAt`
 * (so the per-turn time gate costs a single `stat`), and its body holds the owning process's PID
 * so a crashed process's lock can be reclaimed while a live holder blocks concurrent runs.
 */
final class DreamLock
{
    public const string LOCK_FILE = '.consolidate-lock';

    /** Stale past this even if the PID is live (PID reuse guard). */
    public const int HOLDER_STALE_SECONDS = 3600;

    public static function lockPath(string $lockDir): string
    {
        return rtrim($lockDir, '/') . '/' . self::LOCK_FILE;
    }

    /**
     * `mtime` of the lock file in Unix seconds, or `0` when no lock file exists yet.
     */
    public static function readLastConsolidatedAt(string $lockDir): int
    {
        $path = self::lockPath($lockDir);

        if (!is_file($path)) {
            return 0;
        }

        clearstatcache(true, $path);
        $mtime = filemtime($path);

        return $mtime !== false ? $mtime : 0;
    }

    /**
     * Acquire the consolidation lock: write PID so `mtime = now`.
     * Returns the pre-acquire `mtime` (for `rollback()`), or null if blocked or lost a race.
     *
     * @param (callable(int): bool)|null $isPidAlive override for deterministic tests
     */
    public static function tryAcquire(
        string $lockDir,
        ?int $now = null,
        ?int $pid = null,
        ?callable $isPidAlive = null,
    ): ?int {
        $now ??= time();
        $pid ??= getmypid() ?: 0;
        $isPidAlive ??= self::isProcessRunning(...);
        $path = self::lockPath($lockDir);

        $priorMtime = null;
        $holderPid = null;

        if (is_file($path)) {
            clearstatcache(true, $path);
            $statMtime = filemtime($path);
            $raw = is_readable($path) ? file_get_contents($path) : false;

            if ($statMtime !== false) {
                $priorMtime = $statMtime;
            }

            if ($raw !== false && preg_match('/^\d+$/', trim($raw)) === 1) {
                $holderPid = (int) trim($raw);
            }
        }

        if ($priorMtime !== null && ($now - $priorMtime) < self::HOLDER_STALE_SECONDS) {
            if ($holderPid !== null && $holderPid > 0 && $isPidAlive($holderPid)) {
                return null;
            }
        }

        MemoryPaths::ensureDir($lockDir);

        if (file_put_contents($path, (string) $pid) === false) {
            return null;
        }

        $verify = is_readable($path) ? file_get_contents($path) : false;

        if ($verify === false || trim($verify) !== (string) $pid) {
            return null;
        }

        return $priorMtime ?? 0;
    }

    /**
     * Rewind `mtime` to pre-acquire after a failed consolidation run. Clears the PID body so our
     * still-running process does not look like it holds the lock. `priorMtime === 0` unlinks it.
     */
    public static function rollback(string $lockDir, int $priorMtime): void
    {
        $path = self::lockPath($lockDir);

        if (!is_file($path)) {
            return;
        }

        set_error_handler(static fn (): bool => true);

        try {
            if ($priorMtime <= 0) {
                unlink($path);

                return;
            }

            file_put_contents($path, '');
            touch($path, $priorMtime, $priorMtime);
            clearstatcache(true, $path);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Stamp the lock file optimistically when the user runs manual `/dream`.
     */
    public static function recordConsolidation(string $lockDir, ?int $pid = null): void
    {
        $pid ??= getmypid() ?: 0;
        MemoryPaths::ensureDir($lockDir);

        set_error_handler(static fn (): bool => true);

        try {
            file_put_contents(self::lockPath($lockDir), (string) $pid);
            clearstatcache(true, self::lockPath($lockDir));
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Session IDs whose transcript `.jsonl` file in `$transcriptDir` has `mtime > $sinceSeconds`,
     * excluding `$excludeSessionId` (the currently active session).
     *
     * @return list<string>
     */
    public static function listSessionsTouchedSince(
        string $transcriptDir,
        int $sinceSeconds,
        ?string $excludeSessionId = null,
    ): array {
        if (!is_dir($transcriptDir) || !is_readable($transcriptDir)) {
            return [];
        }

        $entries = scandir($transcriptDir);

        if ($entries === false) {
            return [];
        }

        $touched = [];

        foreach ($entries as $entry) {
            if (!str_ends_with($entry, '.jsonl')) {
                continue;
            }

            $fullPath = rtrim($transcriptDir, '/') . '/' . $entry;

            if (!is_file($fullPath)) {
                continue;
            }

            clearstatcache(true, $fullPath);
            $mtime = filemtime($fullPath);

            if ($mtime === false || $mtime <= $sinceSeconds) {
                continue;
            }

            $base = substr($entry, 0, -6);
            $underscore = strrpos($base, '_');
            $sessionId = $underscore !== false ? substr($base, $underscore + 1) : $base;

            if ($sessionId === '' || $sessionId === $excludeSessionId) {
                continue;
            }

            $touched[$sessionId] = $mtime;
        }

        arsort($touched);

        return array_keys($touched);
    }

    public static function isProcessRunning(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }

        if (function_exists('posix_kill')) {
            if (posix_kill($pid, 0)) {
                return true;
            }

            // EPERM (1) means the process exists but belongs to another user.
            return function_exists('posix_get_last_error') && posix_get_last_error() === 1;
        }

        return is_dir('/proc/' . $pid);
    }
}

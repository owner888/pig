<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

use Pig\CodingAgent\Config;
use Pig\CodingAgent\Session\JsonlSessionStore;
use Pig\CodingAgent\Tools\Paths;

/**
 * Where persistent memories live on disk.
 *
 * Two scopes:
 * - Global personal memory (`~/.pig/agent/memory/`) persists across all conversations and projects.
 * - Project memory (`~/.pig/agent/projects/<slug>/memory/`) is scoped to the current project or
 *   canonical git repository root (so linked worktrees share one project memory directory).
 *
 * When running from the user's home directory, filesystem root, or pig's own config home, there is
 * no distinct project scope — `projectDir()` answers null and the prompt degrades to global-only.
 */
final class MemoryPaths
{
    public const string DISABLE_ENV = 'PIG_DISABLE_MEMORY';

    public static function isDisabledByEnv(): bool
    {
        $raw = getenv(self::DISABLE_ENV);

        if ($raw === false || $raw === '') {
            return false;
        }

        return in_array(strtolower(trim($raw)), ['1', 'true', 'yes'], true);
    }

    /** Global personal memory directory (`~/.pig/agent/memory`). */
    public static function globalDir(?string $home = null): string
    {
        return rtrim($home ?? Config::home(), '/') . '/memory';
    }

    /**
     * Canonical project root for `$cwd`, or null when `$cwd` is not a project (home, root, or
     * pig's own config directory). Inside a linked git worktree, resolves to the main repository
     * root via `.git`'s `commondir` so all worktrees share one project memory directory.
     */
    public static function projectRoot(string $cwd, ?string $home = null): ?string
    {
        $resolvedCwd = self::canonical($cwd);
        $userHome = self::canonical(Config::userHome());
        $agentHome = self::canonical($home ?? Config::home());

        if ($resolvedCwd === '' || $resolvedCwd === '/' || $resolvedCwd === $userHome || $resolvedCwd === $agentHome) {
            return null;
        }

        $gitRoot = self::canonicalGitRoot($resolvedCwd);

        if ($gitRoot !== null) {
            if ($gitRoot === '/' || $gitRoot === $userHome || $gitRoot === $agentHome) {
                return null;
            }

            return $gitRoot;
        }

        return $resolvedCwd;
    }

    /** Project memory directory (`~/.pig/agent/projects/<slug>/memory`), or null in global-only mode. */
    public static function projectDir(string $cwd, ?string $home = null): ?string
    {
        $root = self::projectRoot($cwd, $home);

        if ($root === null) {
            return null;
        }

        return rtrim($home ?? Config::home(), '/') . '/projects/' . JsonlSessionStore::slug($root) . '/memory';
    }

    public static function entrypoint(string $dir): string
    {
        return rtrim($dir, '/') . '/' . MemoryStore::ENTRYPOINT_NAME;
    }

    /** Ensure `$dir` exists so the model can write directly without running mkdir. */
    public static function ensureDir(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }

        set_error_handler(static fn (): bool => true);

        try {
            mkdir($dir, 0o700, true);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Whether `$absolutePath` resolves inside either memory directory (including `MEMORY.md` and
     * not-yet-created files). Resolves the deepest existing ancestor via `realpath()` so symlinks
     * inside a memory directory cannot escape outside it.
     */
    public static function isWithinMemoryDir(string $absolutePath, string $cwd, ?string $home = null): bool
    {
        if (str_contains($absolutePath, "\0")) {
            return false;
        }

        $resolved = self::resolveDeepestExisting($absolutePath);

        if ($resolved === '') {
            return false;
        }

        $dirs = [self::globalDir($home)];
        $projectDir = self::projectDir($cwd, $home);

        if ($projectDir !== null) {
            $dirs[] = $projectDir;
        }

        foreach ($dirs as $dir) {
            $base = self::resolveDeepestExisting($dir);

            if ($base !== '' && ($resolved === $base || str_starts_with($resolved, rtrim($base, '/') . '/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$absolutePath` is a topic `.md` file inside either memory directory (excluding the
     * `MEMORY.md` index itself). Used by `ReadTool` to prepend a freshness reminder on stale reads.
     */
    public static function isMemoryTopicFile(string $absolutePath, string $cwd, ?string $home = null): bool
    {
        if (!str_ends_with(strtolower($absolutePath), '.md')) {
            return false;
        }

        if (basename($absolutePath) === MemoryStore::ENTRYPOINT_NAME) {
            return false;
        }

        return self::isWithinMemoryDir($absolutePath, $cwd, $home);
    }

    /**
     * Canonical git repository root for `$cwd`, walking up to `.git`. For a linked worktree whose
     * `.git` file points into `<main>/.git/worktrees/<name>`, resolves `commondir` back to `<main>`.
     */
    private static function canonicalGitRoot(string $cwd): ?string
    {
        for ($dir = $cwd; ; $dir = dirname($dir)) {
            $gitPath = rtrim($dir, '/') . '/.git';

            if (is_file($gitPath) && is_readable($gitPath)) {
                $content = trim((string) file_get_contents($gitPath));

                if (!str_starts_with($content, 'gitdir: ')) {
                    return null;
                }

                $gitDir = Paths::resolve(trim(substr($content, 8)), $dir);

                if (!is_file($gitDir . '/HEAD')) {
                    return null;
                }

                $commonDir = is_file($gitDir . '/commondir') && is_readable($gitDir . '/commondir')
                    ? Paths::resolve(trim((string) file_get_contents($gitDir . '/commondir')), $gitDir)
                    : $gitDir;

                $commonReal = self::canonical($commonDir);

                if (basename($commonReal) === '.git') {
                    return self::canonical(dirname($commonReal));
                }

                return self::canonical($dir);
            }

            if (is_dir($gitPath) && is_file($gitPath . '/HEAD')) {
                return self::canonical($dir);
            }

            $parent = dirname($dir);

            if ($parent === $dir) {
                return null;
            }
        }
    }

    /**
     * Normalize `..` segments and resolve symlinks on the deepest existing ancestor so non-existent
     * target files still get canonical containment checks.
     */
    private static function resolveDeepestExisting(string $path): string
    {
        $normalized = self::normalizeSegments($path);

        if ($normalized === '') {
            return '';
        }

        $tail = [];
        $current = $normalized;

        while (true) {
            if (is_link($current) && !file_exists($current)) {
                // Dangling symlink: reject to prevent writing through it outside memory dirs.
                return '';
            }

            if (file_exists($current)) {
                $real = realpath($current);

                if ($real === false) {
                    return '';
                }

                $real = str_replace('\\', '/', rtrim($real, '/\\'));

                return $tail === [] ? $real : $real . '/' . implode('/', array_reverse($tail));
            }

            $parent = dirname($current);

            if ($parent === $current) {
                return $normalized;
            }

            $tail[] = basename($current);
            $current = $parent;
        }
    }

    private static function normalizeSegments(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $isAbsolute = str_starts_with($path, '/');
        $parts = explode('/', $path);
        $stack = [];

        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                if ($stack !== []) {
                    array_pop($stack);
                }

                continue;
            }

            $stack[] = $part;
        }

        return ($isAbsolute ? '/' : '') . implode('/', $stack);
    }

    /** Identify a deleted path across a restart without copying its name into the session. */
    public static function topicKey(string $path): string
    {
        return hash('sha256', self::resolveDeepestExisting($path));
    }

    private static function canonical(string $path): string
    {
        $normalized = str_replace('\\', '/', rtrim($path, '/\\'));

        if ($normalized === '') {
            return str_starts_with($path, '/') ? '/' : '';
        }

        if (file_exists($normalized)) {
            $real = realpath($normalized);

            if ($real !== false) {
                return str_replace('\\', '/', rtrim($real, '/\\'));
            }
        }

        return $normalized;
    }
}

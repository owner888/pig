<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

use Pig\Ai\Timestamp;
use Pig\CodingAgent\Tools\EditDiff;
use RuntimeException;

/** Edit only the documented one-link-per-line index format, not incidental prose. */
final class MemoryIndex
{
    public const string DELETIONS = '.deleted-topics.json';

    /** One deletion time per path fingerprint. No names, bodies or conversation data. */
    private static function deletions(string $raw): array
    {
        $times = $raw === '' ? [] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($times)) {
            throw new RuntimeException('Invalid memory deletion record.');
        }
        foreach ($times as $key => $time) {
            if (!is_string($key) || preg_match('/^[0-9a-f]{64}$/D', $key) !== 1 || !is_int($time)) {
                throw new RuntimeException('Invalid memory deletion record.');
            }
        }

        return $times;
    }

    /** @return array<string, true> Read under the same writer lock as deleteTopic(). */
    public static function deletedSince(string $cwd, ?string $home, int $since): array
    {
        $excluded = [];
        foreach ([MemoryPaths::globalDir($home), MemoryPaths::projectDir($cwd, $home)] as $dir) {
            if ($dir === null) {
                continue;
            }
            foreach (self::deletions(self::read($dir . '/' . self::DELETIONS)) as $key => $time) {
                if ($time >= $since) {
                    $excluded[$key] = true;
                }
            }
        }

        return $excluded;
    }

    private static function target(string $line): ?string
    {
        if (!preg_match('~^\h*[-*+]\h+\[[^]]*\]\(([^)]+)\)~', $line, $match)) {
            return null;
        }
        $name = rawurldecode(trim($match[1], " \t<>"));
        if (str_starts_with($name, './')) {
            $name = substr($name, 2);
        }

        return str_ends_with(strtolower($name), '.md') && !str_contains($name, '://') ? $name : null;
    }

    /** @param array<string, true> $excluded */
    public static function restoresDeletedLink(string $path, array $arguments, array $excluded): bool
    {
        $dir = dirname($path);
        // An edit can replace just the target, not the entire Markdown line.
        if (isset($arguments['edits'])) {
            [, $current] = EditDiff::splitBom(self::read($path));
            [$text] = EditDiff::apply(EditDiff::toLf($current), array_values($arguments['edits']), $path);
        } else {
            [, $text] = EditDiff::splitBom($arguments['content']);
        }
        foreach (explode("\n", $text) as $line) {
            $name = self::target($line);
            if ($name !== null && !str_contains($name, "\0") && isset($excluded[MemoryPaths::topicKey($dir . '/' . $name)])) {
                return true;
            }
        }

        return false;
    }

    private static function read(string $path): string
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException('Cannot update a linked memory index.');
        }
        if (!file_exists($path)) {
            return '';
        }
        $raw = is_file($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new RuntimeException('Cannot read the memory index.');
        }

        return $raw;
    }

    /** @return list<string> Diagnostics only. Never follow a path supplied by the index. */
    public static function issues(string $dir): array
    {
        $topics = MemoryStore::topicFiles($dir);
        $raw = self::read(MemoryPaths::entrypoint($dir));
        $seen = [];
        $issues = [];
        foreach (explode("\n", $raw) as $line => $text) {
            $name = self::target($text);
            if ($name === null) {
                continue;
            }
            if (isset($seen[$name])) {
                $issues[] = 'Duplicate link (line ' . ($line + 1) . '): ' . $name;
            } elseif (!isset($topics[$name])) {
                $issues[] = 'Missing topic (line ' . ($line + 1) . '): ' . $name;
            }
            $seen[$name] = true;
        }
        foreach (array_diff_key($topics, $seen) as $name => $path) {
            $issues[] = "Unindexed topic: $name";
        }
        $limits = MemoryStore::truncateEntrypoint($raw);
        if ($limits['wasLineTruncated'] || $limits['wasByteTruncated']) {
            $issues[] = 'Only part of the index fits in the memory prompt.';
        }

        return $issues;
    }

    /** Replace the whole index only if the snapshot we edited is still current. */
    private static function replace(string $path, string $before, string $after): void
    {
        $temp = tempnam(dirname($path), '.memory-');
        if ($temp === false) {
            throw new RuntimeException('Cannot prepare the memory index.');
        }
        try {
            if (file_put_contents($temp, $after) !== strlen($after) || self::read($path) !== $before
                || !rename($temp, $path)) {
                throw new RuntimeException('Cannot update the memory index. Reopen /memory and try again.');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    /** Only an index or an existing, discovered Markdown topic in the selected scope. */
    public static function file(string $cwd, string $dir, string $name): string
    {
        if (!in_array($dir, [MemoryPaths::globalDir(), MemoryPaths::projectDir($cwd)], true)) {
            throw new RuntimeException('Unknown memory scope.');
        }
        $path = $name === MemoryStore::ENTRYPOINT_NAME
            ? MemoryPaths::entrypoint($dir)
            : (MemoryStore::topicFiles($dir)[$name] ?? null);
        if ($path === null || is_link($path) || !MemoryPaths::isWithinMemoryDir($path, $cwd)
            || (file_exists($path) && (!is_file($path) || !is_readable($path)))) {
            throw new RuntimeException('This memory file is no longer available.');
        }
        return $path;
    }

    public static function save(string $cwd, string $dir, string $name, string $before, string $after): void
    {
        $lock = MemoryStore::openWriterLock();
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Memory is being updated. Try again later.');
            }
            $path = self::file($cwd, $dir, $name);
            MemoryPaths::ensureDir(dirname($path));
            self::replace($path, $before, $after);
        } finally {
            fclose($lock);
        }
    }

    public static function deleteTopic(string $cwd, string $dir, string $name): void
    {
        if (!in_array($dir, [MemoryPaths::globalDir(), MemoryPaths::projectDir($cwd)], true)) {
            throw new RuntimeException('Unknown memory scope.');
        }
        $lock = MemoryStore::openWriterLock();
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Memory is being updated. Try again later.');
            }
            $topics = MemoryStore::topicFiles($dir);
            if (!isset($topics[$name]) || !MemoryPaths::isMemoryTopicFile($topics[$name], $cwd)) {
                throw new RuntimeException('This memory topic is no longer available.');
            }
            $record = $dir . '/' . self::DELETIONS;
            $before = self::read($record);
            $times = self::deletions($before);
            $times[MemoryPaths::topicKey($topics[$name])] = Timestamp::nowMs();
            $after = json_encode($times, JSON_THROW_ON_ERROR);
            $path = MemoryPaths::entrypoint($dir);
            $raw = self::read($path);
            $lines = explode("\n", $raw);
            $updated = implode("\n", array_filter($lines, static fn (string $line) => self::target($line) !== $name));
            if ($updated !== $raw) {
                self::replace($path, $raw, $updated);
            }
            $recorded = false;
            try {
                self::replace($record, $before, $after);
                $recorded = true;
                if (!unlink($topics[$name])) {
                    throw new RuntimeException('Cannot delete the memory topic.');
                }
            } catch (\Throwable $error) {
                if ($recorded) {
                    self::replace($record, $after, $before);
                }
                if ($updated !== $raw) {
                    self::replace($path, $updated, $raw);
                }
                throw $error;
            }
        } finally {
            fclose($lock);
        }
    }
}

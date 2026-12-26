<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

use RuntimeException;

/** Edit only the documented one-link-per-line index format, not incidental prose. */
final class MemoryIndex
{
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

    private static function read(string $path): string
    {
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
            $path = MemoryPaths::entrypoint($dir);
            $raw = self::read($path);
            $lines = explode("\n", $raw);
            $updated = implode("\n", array_filter($lines, static fn (string $line) => self::target($line) !== $name));
            if ($updated !== $raw) {
                self::replace($path, $raw, $updated);
            }
            try {
                if (!unlink($topics[$name])) {
                    throw new RuntimeException('Cannot delete the memory topic.');
                }
            } catch (\Throwable $error) {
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

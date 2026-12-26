<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

use Pig\CodingAgent\Prompt\Frontmatter;
use Pig\CodingAgent\Utils\YamlError;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Reading, truncating, scanning, and freshness-annotating persistent memory files.
 *
 * `MEMORY.md` indexes are capped by both lines (200) and bytes (25 KB) so memory never crowds the
 * context window. Topic files remain on disk and are read on demand; files older than one day get
 * a human-readable staleness reminder ("47 days ago") rather than a raw ISO timestamp.
 */
final class MemoryStore
{
    public const string ENTRYPOINT_NAME = 'MEMORY.md';

    public const int MAX_ENTRYPOINT_LINES = 200;

    public const int MAX_ENTRYPOINT_BYTES = 25_000;

    public const int MAX_MEMORY_FILES = 200;

    public const int FRONTMATTER_MAX_LINES = 30;

    /** @return resource */
    public static function openWriterLock(?string $home = null)
    {
        $global = MemoryPaths::globalDir($home);
        MemoryPaths::ensureDir($global);
        $lock = fopen($global . '/.writer-lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open the memory writer lock');
        }

        return $lock;
    }

    /** @return array<string, string> Relative name to local path, without loading any bodies. */
    public static function topicFiles(string $dir): array
    {
        if (!is_dir($dir) || !is_readable($dir)) {
            return [];
        }

        $root = rtrim(str_replace('\\', '/', $dir), '/');
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            flags: RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if (!$entry->isFile() || $entry->isLink() || !$entry->isReadable()) {
                continue;
            }
            $name = $entry->getFilename();
            if (!str_ends_with(strtolower($name), '.md') || $name === self::ENTRYPOINT_NAME) {
                continue;
            }

            $path = str_replace('\\', '/', $entry->getPathname());
            $relative = ltrim(substr($path, strlen($root)), '/');
            if (preg_match('/[\x00-\x1f\x7f]/', $relative) === 0) {
                $files[$relative] = $path;
            }
        }

        return $files;
    }

    /** @var list<string> */
    public const array TYPES = ['user', 'feedback', 'project', 'reference'];

    /**
     * Truncate `MEMORY.md` content to both the line cap and the byte cap, appending a warning
     * naming whichever cap fired. Line-truncates first, then byte-truncates at the last newline.
     *
     * @return array{content: string, lineCount: int, byteCount: int, wasLineTruncated: bool, wasByteTruncated: bool}
     */
    public static function truncateEntrypoint(string $raw): array
    {
        $trimmed = trim($raw);
        $contentLines = $trimmed === '' ? [] : explode("\n", $trimmed);
        $lineCount = count($contentLines);
        $byteCount = strlen($trimmed);

        $wasLineTruncated = $lineCount > self::MAX_ENTRYPOINT_LINES;
        $wasByteTruncated = $byteCount > self::MAX_ENTRYPOINT_BYTES;

        if (!$wasLineTruncated && !$wasByteTruncated) {
            return [
                'content' => $trimmed,
                'lineCount' => $lineCount,
                'byteCount' => $byteCount,
                'wasLineTruncated' => false,
                'wasByteTruncated' => false,
            ];
        }

        $truncated = $wasLineTruncated
            ? implode("\n", array_slice($contentLines, 0, self::MAX_ENTRYPOINT_LINES))
            : $trimmed;

        if (strlen($truncated) > self::MAX_ENTRYPOINT_BYTES) {
            $slice = substr($truncated, 0, self::MAX_ENTRYPOINT_BYTES);
            $cutAt = strrpos($slice, "\n");
            $truncated = $cutAt !== false && $cutAt > 0 ? substr($slice, 0, $cutAt) : $slice;
        }

        $reason = match (true) {
            $wasByteTruncated && !$wasLineTruncated => self::formatBytes($byteCount) . ' (limit: ' . self::formatBytes(self::MAX_ENTRYPOINT_BYTES) . ') — index entries are too long',
            $wasLineTruncated && !$wasByteTruncated => "{$lineCount} lines (limit: " . self::MAX_ENTRYPOINT_LINES . ')',
            default => "{$lineCount} lines and " . self::formatBytes($byteCount),
        };

        return [
            'content' => $truncated
                . "\n\n> WARNING: " . self::ENTRYPOINT_NAME . " is {$reason}. Only part of it was loaded. Keep index entries to one line under ~200 chars; move detail into topic files.",
            'lineCount' => $lineCount,
            'byteCount' => $byteCount,
            'wasLineTruncated' => $wasLineTruncated,
            'wasByteTruncated' => $wasByteTruncated,
        ];
    }

    /**
     * Prompt-boundary check only. Stat alone misses same-size edits in the same second;
     * read at most the visible prefix of each index, never scan the topic directory.
     */
    public static function indexRevision(string $cwd): string
    {
        $revision = [];
        foreach ([MemoryPaths::globalDir(), MemoryPaths::projectDir($cwd)] as $dir) {
            if ($dir === null) {
                continue;
            }
            $path = MemoryPaths::entrypoint($dir);
            clearstatcache(true, $path);
            if (is_file($path) && is_readable($path)) {
                $prefix = file_get_contents($path, length: self::MAX_ENTRYPOINT_BYTES);
                if ($prefix !== false) {
                    $revision[] = $path . ':' . filesize($path) . ':' . hash('xxh3', $prefix);
                }
            }
        }

        return implode("\n", $revision);
    }

    /** Read and truncate `$dir/MEMORY.md`, returning null when missing or empty. */
    public static function readEntrypoint(string $dir): ?string
    {
        $path = MemoryPaths::entrypoint($dir);

        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $raw = file_get_contents($path);

        if ($raw === false || trim($raw) === '') {
            return null;
        }

        return self::truncateEntrypoint($raw)['content'];
    }

    /**
     * Scan a memory directory for `.md` topic files (excluding `MEMORY.md`), parse their YAML
     * frontmatter headers, and return newest-first up to `MAX_MEMORY_FILES`.
     *
     * @return list<array{filename: string, path: string, mtime: int, description: ?string, type: ?string}>
     */
    public static function scanFiles(string $dir, string $prefix = ''): array
    {
        $headers = [];
        foreach (self::topicFiles($dir) as $relative => $fullPath) {
            $filename = $prefix !== '' ? $prefix . '/' . $relative : $relative;
            $head = self::readHeadLines($fullPath, self::FRONTMATTER_MAX_LINES);
            $meta = self::parseHeader($head);

            $mtime = filemtime($fullPath);
            $headers[] = [
                'filename' => $filename,
                'path' => $fullPath,
                'mtime' => $mtime !== false ? $mtime : 0,
                'description' => $meta['description'],
                'type' => $meta['type'],
            ];
        }

        usort($headers, static fn (array $a, array $b): int => $b['mtime'] <=> $a['mtime']);

        return array_slice($headers, 0, self::MAX_MEMORY_FILES);
    }

    /**
     * Format scanned memory headers as a one-line-per-file manifest for recall and extraction.
     *
     * @param list<array{filename: string, path: string, mtime: int, description: ?string, type: ?string}> $files
     */
    public static function formatManifest(array $files): string
    {
        $lines = [];

        foreach ($files as $file) {
            $tag = $file['type'] !== null ? "[{$file['type']}] " : '';
            $ts = gmdate('Y-m-d\TH:i:s.000\Z', $file['mtime']);
            $lines[] = $file['description'] !== null
                ? "- {$tag}{$file['filename']} ({$ts}): {$file['description']}"
                : "- {$tag}{$file['filename']} ({$ts})";
        }

        return implode("\n", $lines);
    }

    public static function ageDays(int $mtimeSeconds, ?int $now = null): int
    {
        $now ??= time();

        return max(0, intdiv(max(0, $now - $mtimeSeconds), 86_400));
    }

    public static function ageText(int $mtimeSeconds, ?int $now = null): string
    {
        $days = self::ageDays($mtimeSeconds, $now);

        return match ($days) {
            0 => 'today',
            1 => 'yesterday',
            default => "{$days} days ago",
        };
    }

    /**
     * Plain-text staleness caveat for memories older than 1 day. Empty string for today/yesterday.
     */
    public static function freshnessText(int $mtimeSeconds, ?int $now = null): string
    {
        $days = self::ageDays($mtimeSeconds, $now);

        if ($days <= 1) {
            return '';
        }

        return "This memory is {$days} days old. "
            . 'Memories are point-in-time observations, not live state — '
            . 'claims about code behavior, file:line citations, or external state may be outdated. '
            . 'Verify against current state before asserting as fact.';
    }

    /** Per-memory staleness note wrapped in `<system-reminder>` for `ReadTool` output. */
    public static function freshnessNote(int $mtimeSeconds, ?int $now = null): string
    {
        $text = self::freshnessText($mtimeSeconds, $now);

        return $text === '' ? '' : "<system-reminder>{$text}</system-reminder>\n";
    }

    private static function readHeadLines(string $path, int $maxLines): string
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return '';
        }

        $lines = [];

        try {
            while (count($lines) < $maxLines && ($line = fgets($handle)) !== false) {
                $lines[] = $line;
            }
        } finally {
            fclose($handle);
        }

        return implode('', $lines);
    }

    /** @return array{description: ?string, type: ?string} */
    private static function parseHeader(string $content): array
    {
        try {
            [$fields] = Frontmatter::parse($content);
        } catch (YamlError) {
            return ['description' => null, 'type' => null];
        }

        $description = isset($fields['description']) && is_string($fields['description']) && trim($fields['description']) !== ''
            ? trim($fields['description'])
            : null;
        $rawType = isset($fields['type']) && is_string($fields['type']) ? trim($fields['type']) : null;
        $type = $rawType !== null && in_array($rawType, self::TYPES, true) ? $rawType : null;

        return ['description' => $description, 'type' => $type];
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return "{$bytes}B";
        }

        return sprintf('%.1fKB', $bytes / 1024);
    }
}

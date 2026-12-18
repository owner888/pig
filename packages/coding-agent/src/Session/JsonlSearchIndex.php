<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

/** Descriptions kept between queries only in the Web search child, never on disk. */
final class JsonlSearchIndex
{
    /** @var array<string, array{string, SessionInfo, int}> */
    private array $rows = [];
    private int $bytes = 0;

    /** @param list<string> $paths */
    public function retain(array $paths): void
    {
        foreach (array_diff_key($this->rows, array_flip($paths)) as $path => $row) {
            $this->bytes -= $row[2];
            unset($this->rows[$path]);
        }
    }

    public function describe(string $path): ?SessionInfo
    {
        $stamp = self::stamp($path);
        if (isset($this->rows[$path])) {
            [$saved, $info, $size] = $this->rows[$path];
            if ($stamp === $saved) {
                return $info;
            }
            $this->bytes -= $size;
            unset($this->rows[$path]);
        }

        $info = SessionManager::info($path);
        if ($stamp !== null && $info !== null && count($this->rows) < 2048) {
            $size = strlen($info->text) + strlen($info->opening) + strlen($info->cwd) + strlen($info->id)
                + strlen($path) + strlen($info->parentSessionPath ?? '');
            if ($this->bytes + $size <= 8 * 1024 * 1024 && self::stamp($path) === $stamp) {
                $this->rows[$path] = [$stamp, $info, $size];
                $this->bytes += $size;
            }
        }
        return $info;
    }

    private static function stamp(string $path): ?string
    {
        $now = time();
        clearstatcache(true, $path);
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $stat = stat($path);
        // PHP's timestamps have second resolution. A same-length rewrite in the
        // same clock tick must never match an entry built in that tick.
        if ($stat === false || max($stat['mtime'], $stat['ctime']) >= $now) {
            return null;
        }
        return implode(':', [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']]);
    }
}

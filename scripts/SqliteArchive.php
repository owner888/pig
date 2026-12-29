<?php

declare(strict_types=1);

/** Private staging only. The caller publishes and rotates after all checks have passed. */
final class SqliteArchive
{
    public static function preflight(int $bytes, string $source, string $directory, bool $compress): void
    {
        // Leave a database's worth of slack for pinned WAL pages and temporary writes.
        // Check both mounts; this is an estimate, not a reservation against other writers.
        self::space(dirname($source), $bytes);
        self::space($directory, self::required($bytes, $compress));
    }

    public static function required(int $bytes, bool $compress): int
    {
        return 2 * $bytes + ($compress ? self::bound($bytes) : 0);
    }

    private static function space(string $directory, int $required): void
    {
        $free = disk_free_space($directory);
        if ($free === false || $required <= 0 || $free < $required) {
            throw new RuntimeException("Insufficient or unknown free space in {$directory}; need {$required} bytes. No backups pruned.");
        }
    }

    /** ZSTD_COMPRESSBOUND, including the small-input margin from zstd.h. */
    private static function bound(int $bytes): int
    {
        return $bytes + ($bytes >> 8) + (max(0, (128 << 10) - $bytes) >> 11);
    }

    public static function compress(string $snapshot, string $archive): void
    {
        clearstatcache(true, $snapshot);
        $size = filesize($snapshot);
        if (!$size) {
            throw new RuntimeException('Missing SQLite snapshot.');
        }
        self::space(dirname($archive), $size + self::bound($size));
        $expected = hash_file('sha256', $snapshot);
        $out = fopen($archive, 'xb');
        if (!$out) {
            throw new RuntimeException('Cannot create the compressed staging file.');
        }
        try {
            $process = proc_open(['zstd', '-q', '-3', '--check', '-c', '--', $snapshot], [1 => $out], $pipes);
            if (!$process || proc_close($process) !== 0) {
                throw new RuntimeException('Compression failed. Check zstd on PATH and available space.');
            }
        } finally {
            fclose($out);
        }

        // Read the complete frame back, including its checksum, without a second raw copy.
        $hash = hash_init('sha256');
        self::decode($archive, static function ($stream) use ($hash, $size): void {
            if (hash_update_stream($hash, $stream, $size + 1) !== $size) {
                throw new RuntimeException('Unexpected decompressed snapshot size.');
            }
        });
        if (hash_final($hash) !== $expected) {
            throw new RuntimeException('Compressed snapshot does not match the verified database.');
        }
        printf("Database SHA-256: %s\n", $expected);
    }

    public static function unpack(string $archive, string $snapshot): void
    {
        if (preg_match('/^pig-[a-f0-9]{64}-\d{8}T\d{6}Z-([a-f0-9]{64})\.db\.zst$/D', basename($archive), $match)
            && hash_file('sha256', $archive) !== $match[1]) {
            throw new RuntimeException('Managed backup checksum mismatch.');
        }
        self::decode($archive, static function ($stream) use ($snapshot): void {
            // SQLite file header: big-endian page size at 16 (1 means 64 KiB), page count at 28.
            // These are checkpointed snapshots. Reject truncation and appended frames, and
            // bound the output even if an archive claims a smaller database than it contains.
            $header = stream_get_contents($stream, 100);
            if (strlen($header) !== 100 || !str_starts_with($header, "SQLite format 3\0")) {
                throw new RuntimeException('Not a SQLite snapshot.');
            }
            $page = unpack('nsize', $header, 16)['size'];
            $size = ($page === 1 ? 65536 : $page) * unpack('Npages', $header, 28)['pages'];
            if ($size < 512) {
                throw new RuntimeException('Invalid SQLite snapshot size.');
            }
            self::space(dirname($snapshot), 2 * $size);
            $out = fopen($snapshot, 'xb');
            if (!$out) {
                throw new RuntimeException('Cannot create the recovery staging file.');
            }
            try {
                if (fwrite($out, $header) !== 100 || stream_copy_to_stream($stream, $out, $size - 100) !== $size - 100
                    || fread($stream, 1) !== '' || !feof($stream) || !fflush($out)) {
                    throw new RuntimeException('Incomplete or oversized SQLite snapshot.');
                }
            } finally {
                fclose($out);
            }
        });
    }

    private static function decode(string $archive, Closure $consume): void
    {
        $process = proc_open(['zstd', '-q', '-d', '-c', '--', $archive], [1 => ['pipe', 'w']], $pipes);
        if (!$process) {
            throw new RuntimeException('Cannot start zstd.');
        }
        try {
            $consume($pipes[1]);
        } finally {
            fclose($pipes[1]);
            $status = proc_close($process);
        }
        if ($status !== 0) {
            throw new RuntimeException('Zstandard decompression or frame checksum failed.');
        }
    }
}

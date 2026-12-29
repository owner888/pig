<?php

declare(strict_types=1);

/** Host-scheduled rotation, independent of pig's own scheduler. UTC avoids DST collisions. */
final class SqliteRetention
{
    /** @var resource Held through publication and pruning, never on the database itself. */
    private $lock;
    private readonly string $prefix;
    public readonly string $base;

    public function __construct(string $source, private readonly string $directory)
    {
        if (PHP_OS_FAMILY === 'Windows' || !is_dir($directory) || (fileperms($directory) & 0o077) !== 0
            || str_starts_with($source, $directory . '/')) {
            throw new RuntimeException('Rotation needs a private POSIX backup directory outside the live store.');
        }
        $this->lock = fopen($directory, 'rb');
        if (!$this->lock || !flock($this->lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Cannot lock the backup directory.');
        }
        $this->prefix = 'pig-' . hash('sha256', $source) . '-';
        $this->base = $directory . '/' . $this->prefix . gmdate('Ymd\THis\Z');
    }

    /** Only complete snapshots of this exact source are eligible. Never follow links. */
    private function inventory(): array
    {
        $copies = [];
        $partials = 0;
        foreach (new FilesystemIterator($this->directory) as $entry) {
            if (preg_match('/^' . $this->prefix . '\d{8}T\d{6}Z\.[a-f0-9]{16}\.partial(?:\.zst|-wal|-shm|-journal)?$/D', $entry->getFilename())) {
                ++$partials;
                continue;
            }
            if (!preg_match('/^' . $this->prefix . '(\d{8}T\d{6}Z)-([a-f0-9]{64})\.db(?:\.zst)?$/D', $entry->getFilename(), $matches)) {
                continue;
            }
            $date = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $matches[1], new DateTimeZone('UTC'));
            if (!$date || $date->format('Ymd\THis\Z') !== $matches[1] || $entry->isLink() || !$entry->isFile()) {
                throw new RuntimeException('Unexpected managed backup entry; not pruning.');
            }
            $copies[$entry->getPathname()] = [$date, $matches[2]];
        }
        krsort($copies, SORT_STRING);
        return [$copies, $partials];
    }

    /** The date in a published filename is not proof of a successful recovery. */
    public function report(bool $deep): array
    {
        [$copies, $partials] = $this->inventory();
        $newest = array_key_first($copies);
        $bytes = 0;
        foreach ($copies as $path => [, $digest]) {
            $size = filesize($path);
            if ($size === false) {
                throw new RuntimeException('Could not measure a managed backup.');
            }
            $bytes += $size;
            if ($deep) {
                self::verify($path, $digest);
            }
        }
        $date = $newest === null ? null : $copies[$newest][0];
        return [
            'copies' => count($copies),
            'bytes' => $bytes,
            'latest_utc' => $date?->format('Y-m-d\TH:i:s\Z'),
            'age_seconds' => $date === null ? null : time() - $date->getTimestamp(),
            'partials' => $partials,
            'checksums_checked' => $deep ? count($copies) : 0,
        ];
    }

    private static function verify(string $path, string $digest): void
    {
        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            if (file_exists($path . $suffix) || is_link($path . $suffix)) {
                throw new RuntimeException('A backup has a SQLite journal; not pruning.');
            }
        }
        if (hash_file('sha256', $path) !== $digest) {
            throw new RuntimeException('Backup checksum mismatch; not pruning.');
        }
    }

    public function prune(string $published): int
    {
        [$copies] = $this->inventory();
        if (array_key_first($copies) !== $published) {
            throw new RuntimeException('The new backup is not the newest one. Check the clock; not pruning.');
        }

        // One file can serve several periods. Keep the last four runs even when run manually.
        $seen = $expired = [];
        $rank = 0;
        foreach ($copies as $path => [$date, $digest]) {
            $keep = ++$rank <= 4;
            foreach (['Y-m-d' => 7, 'o-W' => 4, 'Y-m' => 3] as $format => $limit) {
                $key = $date->format($format);
                if (!isset($seen[$format][$key]) && count($seen[$format] ?? []) < $limit) {
                    $seen[$format][$key] = true;
                    $keep = true;
                }
            }
            if (!$keep) {
                $expired[] = $path;
            }
        }
        // Before discarding any copy, check the recovery points we intend to rely on too.
        foreach ($expired === [] ? [$published] : array_keys($copies) as $path) {
            self::verify($path, $copies[$path][1]);
        }
        // Persist the new directory entry before releasing any previous recovery point.
        if (!fsync($this->lock)) {
            throw new RuntimeException('Could not sync the backup directory; not pruning.');
        }
        foreach ($expired as $path) {
            if (!unlink($path)) {
                throw new RuntimeException('Could not remove an expired backup.');
            }
        }
        return count($expired);
    }
}

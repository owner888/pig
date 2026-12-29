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
    public function prune(string $published): int
    {
        $copies = [];
        foreach (new FilesystemIterator($this->directory) as $entry) {
            if (!preg_match('/^' . $this->prefix . '(\d{8}T\d{6}Z)-([a-f0-9]{64})\.db$/D', $entry->getFilename(), $matches)) {
                continue;
            }
            $date = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $matches[1], new DateTimeZone('UTC'));
            if (!$date || $date->format('Ymd\THis\Z') !== $matches[1] || $entry->isLink() || !$entry->isFile()) {
                throw new RuntimeException('Unexpected managed backup entry; not pruning.');
            }
            $copies[$entry->getPathname()] = [$date, $matches[2]];
        }
        krsort($copies, SORT_STRING);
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
        // Validate the new file and every deletion candidate before removing even one.
        foreach ([$published, ...$expired] as $path) {
            foreach (['-wal', '-shm', '-journal'] as $suffix) {
                if (file_exists($path . $suffix) || is_link($path . $suffix)) {
                    throw new RuntimeException('A backup has a SQLite journal; not pruning.');
                }
            }
            if (hash_file('sha256', $path) !== $copies[$path][1]) {
                throw new RuntimeException('Backup checksum mismatch; not pruning.');
            }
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

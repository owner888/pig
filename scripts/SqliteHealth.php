<?php

declare(strict_types=1);

use Pig\CodingAgent\Database\Database;

/** One observation, not a scheduler. No paths, transcript contents or account identifiers. */
final class SqliteHealth
{
    public static function report(Database $db, string $source, ?string $vault, bool $deep): array
    {
        $db->query('BEGIN');
        try {
            $mode = $db->query('PRAGMA journal_mode')->fetchColumn();
            $pageSize = (int) $db->query('PRAGMA page_size')->fetchColumn();
            $pages = (int) $db->query('PRAGMA page_count')->fetchColumn();
            $unused = (int) $db->query('PRAGMA freelist_count')->fetchColumn();
            $bytes = $pageSize * $pages;
            $counts = $db->query('SELECT COUNT(*) AS sessions, COALESCE(SUM(line_count), 0) AS lines,
                COALESCE(SUM(bytes), 0) AS transcript_bytes FROM pig_sessions WHERE deleted_at IS NULL')->fetch();
            $deleted = (int) $db->query('SELECT COUNT(*) FROM pig_sessions WHERE deleted_at IS NOT NULL')->fetchColumn();
            $outline = $db->tableExists('session_outline');
            if ($deep) {
                checkIntegrity($db);
                checkBackup($db);
            }
        } finally {
            // Never keep a WAL reader alive while hashing files on a backup volume.
            $db->query('ROLLBACK');
        }

        $main = filesize($source);
        $wal = is_file($source . '-wal') ? filesize($source . '-wal') : 0;
        $free = disk_free_space(dirname($source));
        if ($main === false || $wal === false || $free === false) {
            throw new RuntimeException('Cannot measure SQLite storage.');
        }
        $issues = [];
        if ($mode !== 'wal') {
            $issues[] = 'not_wal';
        }
        if ($free < $bytes) {
            $issues[] = 'low_source_space';
        }
        $plain = SqliteArchive::required($bytes, false);
        $compressed = SqliteArchive::required($bytes, true);
        $backups = null;
        if ($vault !== null) {
            $backups = (new SqliteRetention($source, $vault))->report($deep);
            $available = disk_free_space($vault);
            if ($available === false) {
                throw new RuntimeException('Cannot measure backup space.');
            }
            $backups['free_bytes'] = (int) $available;
            if ($available < $plain) {
                $issues[] = 'low_backup_space';
            } elseif ($available < $compressed) {
                $issues[] = 'low_zstd_space';
            }
            if ($backups['copies'] === 0) {
                $issues[] = 'no_managed_backup';
            } elseif ($backups['age_seconds'] < 0) {
                $issues[] = 'future_backup';
            }
            if ($backups['partials'] !== 0) {
                $issues[] = 'partial_backup';
            }
        }
        return [
            'observed_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'deep' => $deep,
            'journal_mode' => $mode,
            'main_bytes' => $main,
            'wal_bytes' => $wal,
            'logical_bytes' => $bytes,
            'page_size' => $pageSize,
            'pages' => $pages,
            'free_pages' => $unused,
            'free_page_percent' => $pages ? round(100 * $unused / $pages, 2) : 0,
            'free_bytes' => (int) $free,
            ...$counts,
            'deleted_sessions' => $deleted,
            'outline_present' => $outline,
            'backup_required_bytes' => $plain,
            'zstd_required_bytes' => $compressed,
            'backups' => $backups,
            'issues' => $issues,
        ];
    }
}

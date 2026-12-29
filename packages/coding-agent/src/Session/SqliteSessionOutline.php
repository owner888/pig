<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

use PDO;
use Pig\CodingAgent\Database\Database;

/**
 * A disposable prefix of the session tree, extended only at compactions. A cut on
 * an abandoned branch is fine: it bounds indexing, never context selection.
 * @internal
 */
final readonly class SqliteSessionOutline
{
    // Bound the temporary strings on both sides, even for a single huge import.
    private const int BLOCK_BYTES = 256 * 1024;

    public string $table;
    private string $lines;

    public function __construct(private Database $db)
    {
        $this->table = $db->table('session_outline');
        $this->lines = $db->table('session_lines');
    }

    /** Under the same schema lock as the search index. */
    public function migrate(bool $rebuild = false): void
    {
        $table = $this->table;
        if (!$rebuild && $this->db->tableExists('session_outline')) {
            return;
        }
        // Keep the primary-key index separate from the large bodies. With WITHOUT
        // ROWID even the insert trigger's empty range touched overflow pages.
        $this->db->query("CREATE TABLE IF NOT EXISTS {$table} (location TEXT NOT NULL, first INTEGER NOT NULL,
            last INTEGER NOT NULL, body TEXT NOT NULL, digest TEXT NOT NULL, PRIMARY KEY(location, last))");
        // Also cover old writers, soft deletes, and INSERT OR REPLACE (whose implicit
        // delete does not necessarily fire a DELETE trigger). Appends match no block.
        foreach (['INSERT' => 'NEW', 'DELETE' => 'OLD', 'UPDATE' => 'OLD'] as $event => $row) {
            $moved = $event === 'UPDATE' ? "DELETE FROM {$table} WHERE location = NEW.location AND last >= NEW.seq;" : '';
            $this->db->query("CREATE TRIGGER IF NOT EXISTS {$table}_{$event} AFTER {$event} ON {$this->lines}
                BEGIN DELETE FROM {$table} WHERE location = {$row}.location AND last >= {$row}.seq; {$moved} END");
        }
        $this->db->query("DELETE FROM {$table}");
        $sessions = $this->db->table('sessions');
        $locations = $this->db->query("SELECT location FROM {$sessions} WHERE deleted_at IS NULL");
        while (($location = $locations->fetchColumn()) !== false) {
            $cuts = $this->db->query("SELECT seq, line FROM {$this->lines} WHERE location = ? AND deleted_at IS NULL
                AND line GLOB '{\"type\":\"compaction\"*' ORDER BY seq DESC", [$location]);
            while ($cut = $cuts->fetch(PDO::FETCH_NUM)) {
                if (self::isCut($cut[1])) {
                    $this->seal($location, (int) $cut[0]);
                    break;
                }
            }
        }
    }

    /** Other spellings still resume normally from the lines. */
    public static function isCut(string $line): bool
    {
        return str_starts_with($line, '{"type":"compaction"') && (json_decode($line, true)['type'] ?? null) === 'compaction';
    }

    public function seal(string $location, int $last): void
    {
        $next = 1 + (int) $this->db->query("SELECT MAX(last) FROM {$this->table} WHERE location = ?", [$location])->fetchColumn();
        $rows = $this->db->query("SELECT seq, line FROM {$this->lines} WHERE location = ? AND seq BETWEEN ? AND ?
            AND deleted_at IS NULL ORDER BY seq", [$location, $next, $last]);
        $first = $next;
        $body = '';
        while ($row = $rows->fetch(PDO::FETCH_NUM)) {
            [$seq, $line] = $row;
            if ($seq !== $next++) {
                return; // Never invent a position for a gap.
            }
            $body .= self::record($line) . "\n";
            if ($seq === $last || strlen($body) >= self::BLOCK_BYTES) {
                $digest = hash('xxh128', "{$location}:{$first}:{$seq}:{$body}");
                $this->db->query("INSERT INTO {$this->table} (location, first, last, body, digest) VALUES (?, ?, ?, ?, ?)",
                    [$location, $first, $seq, $body, $digest]);
                $first = $next;
                $body = '';
            }
        }
    }

    /** One line per sequence. An empty line means read the original control or unusual record. */
    private static function record(string $line): string
    {
        $raw = json_decode(trim($line), true);
        if (!is_array($raw) || !StoredMessage::canDefer($raw) || !is_string($raw['id'] ?? null)
            || (isset($raw['parentId']) && !is_string($raw['parentId']))
            || (isset($raw['timestamp']) && !is_string($raw['timestamp']))) {
            return '';
        }
        $meta = StoredMessage::describe($raw['message']);
        // A host can configure JSON to round floats. Never round the stored bill.
        if ($meta[1] !== null && ini_get('serialize_precision') !== '-1') {
            return '';
        }
        $meta[] = hash('xxh128', $line);
        $json = json_encode([$raw['id'], $raw['parentId'] ?? null, $raw['timestamp'] ?? null, $meta],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        return $json === false || strlen($json) > self::BLOCK_BYTES ? '' : $json;
    }

    /** Read-only audit. Gaps or damaged blocks that a normal resume can skip are errors here. */
    public function verify(): void
    {
        $sessions = $this->db->table('sessions');
        $ranges = $this->db->query("SELECT o.location, MAX(o.last), s.line_count
            FROM {$this->table} o LEFT JOIN {$sessions} s ON s.location = o.location AND s.deleted_at IS NULL
            GROUP BY o.location");
        while ($range = $ranges->fetch(PDO::FETCH_NUM)) {
            [$location, $last, $count] = $range;
            if ($count === null || $last < 1 || $last >= $count) {
                throw new \RuntimeException('Orphaned or out-of-range session outline.');
            }
            $rows = $this->db->query("SELECT seq, line FROM {$this->lines} WHERE location = ?
                AND deleted_at IS NULL AND seq BETWEEN 1 AND ? ORDER BY seq", [$location, $last]);
            $seen = 0;
            foreach ($this->prefix($location, ['', []]) as $seq => $meta) {
                $row = $rows->fetch(PDO::FETCH_NUM);
                if (!$row || $row[0] !== $seq || ($meta !== null && $meta[3][4] !== hash('xxh128', $row[1]))) {
                    throw new \RuntimeException('Session outline and saved lines disagree.');
                }
                $seen = $seq;
            }
            if ($seen !== $last || $rows->fetch() !== false) {
                throw new \RuntimeException('Incomplete or damaged session outline.');
            }
        }
    }

    /**
     * Consume only a consecutive, intact prefix. The caller streams the rest from
     * the original lines in the same SQLite snapshot, including on a cache miss.
     * @return iterable<int, array|null>
     */
    public function prefix(string $location, array $visibility): iterable
    {
        [$scope, $owner] = $visibility;
        $parts = $this->db->query("SELECT first, last, body, digest FROM {$this->table}
            WHERE location = ?{$scope} ORDER BY last", [$location, ...$owner]);
        $next = 1;
        while ($part = $parts->fetch(PDO::FETCH_NUM)) {
            [$first, $last, $body, $digest] = $part;
            if ($first !== $next || $digest !== hash('xxh128', "{$location}:{$first}:{$last}:{$body}")) {
                return;
            }
            foreach (explode("\n", substr($body, 0, -1)) as $row) {
                yield $next++ => $row === '' ? null : json_decode($row, true, flags: JSON_THROW_ON_ERROR);
            }
        }
    }
}

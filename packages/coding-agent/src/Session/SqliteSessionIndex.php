<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

use Closure;
use Pig\Agent\AgentError;
use Pig\CodingAgent\Database\Database;

/**
 * Rebuildable SQLite projections. The source lines, summaries, visible messages and
 * external-content trigrams change in the same transaction. Never hand out a DB path.
 * @internal
 */
final class SqliteSessionIndex
{
    private readonly string $sessions;
    private readonly string $lines;
    private readonly string $summary;
    private readonly string $text;
    private readonly string $fts;
    private bool $trigrams;

    public function __construct(private readonly Database $db)
    {
        $this->sessions = $db->table('sessions');
        $this->lines = $db->table('session_lines');
        $this->summary = $db->table('session_summary');
        $this->text = $db->table('session_text');
        $this->fts = $db->table('session_fts');
        $this->trigrams = $db->tableExists('session_fts');
    }

    /** Called under the schema lock, after older session formats have been migrated. */
    public function migrate(bool $rebuild = false): void
    {
        $capable = version_compare($this->db->query('SELECT sqlite_version()')->fetchColumn(), '3.34.0', '>=')
            && $this->db->query("SELECT 1 FROM pragma_module_list WHERE name = 'fts5'")->fetchColumn() !== false;
        $this->trigrams = $this->db->tableExists('session_fts');
        if ($this->trigrams && !$capable) {
            throw new AgentError('This SQLite session index needs FTS5 with the trigram tokenizer.');
        }
        if ($rebuild || !$this->db->tableExists('session_summary') || !$this->db->tableExists('session_text')) {
            if ($this->trigrams) {
                $this->db->query("DROP TABLE {$this->fts}");
                $this->trigrams = false;
            }
            $this->db->query("DROP TABLE IF EXISTS {$this->summary}");
            $this->db->query("DROP TABLE IF EXISTS {$this->text}");
            $this->db->query("CREATE TABLE {$this->summary} (location TEXT PRIMARY KEY, messages INTEGER NOT NULL, opening TEXT NOT NULL, name TEXT)");
            // Explicit INTEGER PRIMARY KEY keeps the FTS rowid stable across VACUUM.
            $this->db->query("CREATE TABLE {$this->text} (id INTEGER PRIMARY KEY, location TEXT NOT NULL,
                seq INTEGER NOT NULL, role TEXT NOT NULL, body TEXT NOT NULL, UNIQUE(location, seq))");
            $locations = $this->db->query("SELECT location FROM {$this->sessions} WHERE deleted_at IS NULL");
            while (($location = $locations->fetchColumn()) !== false) {
                $rows = $this->db->query("SELECT line FROM {$this->lines} WHERE location = ? AND deleted_at IS NULL ORDER BY seq", [$location]);
                $this->append($location, 0, $rows);
            }
        }
        if ($capable && !$this->trigrams) {
            $this->db->query("CREATE VIRTUAL TABLE {$this->fts} USING fts5(body, content='{$this->text}', content_rowid='id',
                tokenize='trigram', detail=none, columnsize=0)");
            $this->db->query("INSERT INTO {$this->fts}({$this->fts}) VALUES('rebuild')");
            $this->trigrams = true;
        }
    }

    /** @param iterable<string|array{line: string}> $lines New lines or a streaming backfill. */
    public function append(string $location, int $start, iterable $lines): void
    {
        $summary = new SessionSummary();
        if ($start !== 0) {
            $row = $this->db->query("SELECT messages, opening, name FROM {$this->summary} WHERE location = ?", [$location])->fetch();
            if ($row === false) {
                throw new AgentError('Session summary is missing. Rebuild the SQLite search index.');
            }
            $summary = new SessionSummary((int) $row['messages'], $row['opening'], $row['name']);
        }
        $seq = $start;
        $added = false;
        foreach ($lines as $line) {
            if ($seq !== 0) {
                $part = $summary->consume(is_string($line) ? $line : $line['line']);
                if ($part !== null) {
                    $this->db->query("INSERT INTO {$this->text}(location,seq,role,body) VALUES(?,?,?,?)", [$location, $seq, ...$part]);
                    $added = true;
                }
            }
            ++$seq;
        }
        $this->db->query("INSERT OR REPLACE INTO {$this->summary}(location,messages,opening,name) VALUES(?,?,?,?)",
            [$location, $summary->messages, $summary->opening, $summary->name]);
        if ($added && $this->trigrams) {
            $this->db->query("INSERT INTO {$this->fts}(rowid,body) SELECT id,body FROM {$this->text} WHERE location = ? AND seq >= ?", [$location, $start]);
        }
    }

    public function forget(string $location): void
    {
        if ($this->trigrams) {
            $this->db->query("INSERT INTO {$this->fts}({$this->fts},rowid,body) SELECT 'delete',id,body FROM {$this->text} WHERE location = ?", [$location]);
        }
        $this->db->query("DELETE FROM {$this->text} WHERE location = ?", [$location]);
        $this->db->query("DELETE FROM {$this->summary} WHERE location = ?", [$location]);
    }

    /** @param array{string,list<string>} $scope */
    public function describe(string $location, array $scope, ?Closure $checkpoint): ?SessionInfo
    {
        [$mine, $owner] = $scope;
        $rows = $this->db->query("SELECT s.updated_at, h.line, m.messages, m.opening, m.name, t.body
            FROM {$this->sessions} s JOIN {$this->lines} h ON h.location=s.location AND h.seq=0
            JOIN {$this->summary} m ON m.location=s.location LEFT JOIN {$this->text} t ON t.location=s.location
            WHERE s.location=? AND s.deleted_at IS NULL AND h.deleted_at IS NULL{$mine} ORDER BY t.seq", [$location, ...$owner]);
        $row = $rows->fetch();
        if ($row === false) {
            return null;
        }
        $header = json_decode($row['line'], true);
        if (($header['type'] ?? null) !== 'session') {
            return null;
        }
        $summary = new SessionSummary((int) $row['messages'], $row['opening'], $row['name']);
        $modified = $this->db->timestamp($row['updated_at']);
        $said = [];
        $bytes = 0;
        do {
            $checkpoint?->__invoke();
            if ($row['body'] !== null) {
                $said[] = $row['body'];
                $bytes += strlen($row['body']);
            }
        } while ($bytes < SessionSummary::PREVIEW_BYTES && ($row = $rows->fetch()) !== false);

        return $summary->info($location, $header, implode(' ', $said), $modified);
    }

    /**
     * A literal, not an FTS program or a LIKE pattern. LIKE with ESCAPE cannot use
     * the trigram index. Short terms and literal wildcards scan only visible text.
     * @param array{string,list<string>} $scope
     * @return iterable<array<string, mixed>> Unique locations, or ranked memory candidates.
     */
    public function matches(string $term, array $scope, ?string $cwd = null, ?string $exclude = null): iterable
    {
        if ($term === '' || str_contains($term, "\0")) {
            return;
        }
        [$mine, $owner] = $scope;
        $useFts = $this->trigrams && mb_strlen($term, 'UTF-8') >= 3 && strlen($term) <= 4096 && strpbrk($term, '%_') === false;
        $from = $useFts ? "{$this->fts} f JOIN {$this->text} t ON t.id=f.rowid" : "{$this->text} t";
        $predicate = $useFts ? 'f.body LIKE ?' : 'instr(lower(t.body),lower(?)) > 0';
        $params = [$useFts ? "%{$term}%" : $term, ...$owner];
        if ($cwd !== null) {
            $mine .= ' AND s.cwd = ?';
            $params[] = $cwd;
        }
        if ($exclude !== null) {
            $mine .= ' AND s.id <> ?';
            $params[] = $exclude;
        }
        $matches = "FROM {$from} JOIN {$this->sessions} s ON s.location=t.location
            WHERE {$predicate} AND s.deleted_at IS NULL{$mine}";
        if ($cwd === null) {
            // A rename replaces, rather than adds to, what the user can search for.
            yield from $this->db->query("SELECT t.location {$matches}
                UNION SELECT m.location FROM {$this->summary} m JOIN {$this->sessions} s ON s.location=m.location
                WHERE instr(lower(m.name),lower(?)) > 0 AND s.deleted_at IS NULL{$mine}", [...$params, $term, ...$owner]);
            return;
        }

        // Sort keys, not the bodies of every matching message.
        yield from $this->db->query("SELECT s.id, t.seq, t.role, t.id AS row_id {$matches}
            ORDER BY s.updated_at DESC, t.location DESC, t.seq DESC", $params);
    }

    private const int EXCERPTS = 8;

    /**
     * Take the newest distinct hit per conversation and speaker first. Fill the
     * remaining slots in recency order, so a lone thread can still supply all eight.
     * @param array{string,list<string>} $scope
     * @return list<array{session:string,seq:int,role:string,excerpt:string}>
     */
    public function excerpts(string $term, array $scope, string $cwd, string $current): array
    {
        $first = $later = $seen = [];
        $read = null;
        foreach ($this->matches($term, $scope, $cwd, $current) as $row) {
            $repeat = isset($seen[$row['id']][$row['role']]);
            if ($repeat && count($first) + count($later) >= self::EXCERPTS) {
                continue;
            }

            // The scoped cursor pins the same SQLite snapshot for the body lookups.
            if ($read === null) {
                $read = $this->db->query("SELECT body FROM {$this->text} WHERE id = ?", [$row['row_id']]);
            } else {
                $read->execute([$row['row_id']]);
            }
            $body = $read->fetchColumn();
            $read->closeCursor();
            $at = mb_stripos($body, $term, 0, 'UTF-8');
            if ($at === false) {
                continue;
            }

            $excerpt = mb_substr($body, max(0, $at - 160), 400, 'UTF-8');
            $key = $row['role'] . ':' . $excerpt;
            if (isset($first[$key]) || isset($later[$key])) {
                continue;
            }
            $hit = ['session' => $row['id'], 'seq' => (int) $row['seq'], 'role' => $row['role'], 'excerpt' => $excerpt];
            if ($repeat) {
                $later[$key] = $hit;
            } else {
                $seen[$row['id']][$row['role']] = true;
                $first[$key] = $hit;
                if (count($first) === self::EXCERPTS) {
                    break;
                }
            }
        }

        return array_slice(array_values($first + $later), 0, self::EXCERPTS);
    }
}

<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

use Closure;
use OmniPHP\Query\QueryBuilder;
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
            && $this->db->from('pragma_module_list')->where('name', 'fts5')->exists();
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
            $locations = $this->db->from($this->sessions)->select('location')->whereNull('deleted_at')->statement();
            while (($location = $locations->fetchColumn()) !== false) {
                $rows = $this->db->from($this->lines)->select('line')->where('location', $location)
                    ->whereNull('deleted_at')->orderBy('seq')->statement();
                $this->append($location, 0, $rows);
            }
        }
        if ($capable && !$this->trigrams) {
            $this->db->query("CREATE VIRTUAL TABLE {$this->fts} USING fts5(body, content='{$this->text}', content_rowid='id',
                tokenize='trigram', detail=none, columnsize=0)");
            $this->db->from($this->fts)->insert([$this->fts => 'rebuild']);
            $this->trigrams = true;
        }
    }

    /** @param iterable<string|array{line: string}> $lines New lines or a streaming backfill. */
    public function append(string $location, int $start, iterable $lines): void
    {
        $summary = new SessionSummary();
        if ($start !== 0) {
            $row = $this->db->from($this->summary)->where('location', $location)->first(['messages', 'opening', 'name']);
            if ($row === null) {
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
                    $this->db->from($this->text)->insert(['location' => $location, 'seq' => $seq, 'role' => $part[0], 'body' => $part[1]]);
                    $added = true;
                }
            }
            ++$seq;
        }
        $this->db->from($this->summary)->upsert([
            'location' => $location, 'messages' => $summary->messages, 'opening' => $summary->opening, 'name' => $summary->name,
        ], 'location', ['messages', 'opening', 'name']);
        if ($added && $this->trigrams) {
            $new = $this->db->from($this->text)->select('id', 'body')->where('location', $location)->where('seq', '>=', $start);
            $this->db->from($this->fts)->insertUsing(['rowid', 'body'], $new);
        }
    }

    public function forget(string $location): void
    {
        if ($this->trigrams) {
            $old = $this->db->from($this->text)->selectRaw("'delete', id, body")->where('location', $location);
            $this->db->from($this->fts)->insertUsing([$this->fts, 'rowid', 'body'], $old);
        }
        $this->db->from($this->text)->where('location', $location)->delete();
        $this->db->from($this->summary)->where('location', $location)->delete();
    }

    public function describe(string $location, QueryBuilder $scope, ?Closure $checkpoint): ?SessionInfo
    {
        $rows = $scope->select('s.updated_at', 'h.line', 'm.messages', 'm.opening', 'm.name', 't.body')
            ->join($this->lines . ' as h', 'h.location', '=', 's.location')
            ->join($this->summary . ' as m', 'm.location', '=', 's.location')
            ->leftJoin($this->text . ' as t', 't.location', '=', 's.location')
            ->where('h.seq', 0)->where('s.location', $location)->whereNull('h.deleted_at')->orderBy('t.seq')->statement();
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
     * @return iterable<array<string, mixed>> Unique locations, or ranked memory candidates.
     */
    public function matches(string $term, QueryBuilder $scope, ?string $cwd = null, ?string $exclude = null): iterable
    {
        if ($term === '' || str_contains($term, "\0")) {
            return;
        }
        $useFts = $this->trigrams && mb_strlen($term, 'UTF-8') >= 3 && strlen($term) <= 4096 && strpbrk($term, '%_') === false;
        if ($exclude !== null) {
            $scope->where('s.id', '<>', $exclude);
        }
        $matches = (clone $scope)->join($this->text . ' as t', 's.location', '=', 't.location');
        if ($useFts) {
            $matches->join($this->fts . ' as f', 't.id', '=', 'f.rowid')->where('f.body', 'LIKE', "%{$term}%");
        } else {
            $matches->whereRaw('instr(lower(t.body),lower(?)) > 0', [$term]);
        }
        if ($cwd === null) {
            $matches->select('t.location');
            $names = $scope->select('m.location')->join($this->summary . ' as m', 's.location', '=', 'm.location')
                ->whereRaw('instr(lower(m.name),lower(?)) > 0', [$term]);
            yield from $this->db->query(
                $matches->toSql() . ' UNION ' . $names->toSql(),
                [...$matches->getBindings(), ...$names->getBindings()],
            );
            return;
        }
        yield from $matches->select('s.id', 't.seq', 't.role', 't.id as row_id')->where('s.cwd', $cwd)
            ->orderBy('s.updated_at', 'desc')->orderBy('t.location', 'desc')->orderBy('t.seq', 'desc')->cursor();
    }

    private const int EXCERPTS = 8;

    /**
     * Take the newest distinct hit per conversation and speaker first. Fill the
     * remaining slots in recency order, so a lone thread can still supply all eight.
     * @return list<array{session:string,seq:int,role:string,excerpt:string}>
     */
    public function excerpts(string $term, QueryBuilder $scope, string $cwd, string $current): array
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
                $read = $this->db->from($this->text)->select('body')->where('id', $row['row_id'])->statement();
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

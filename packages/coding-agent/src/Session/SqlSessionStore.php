<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

use OmniPHP\Query\QueryBuilder;
use PDO;
use PDOException;
use Pig\Agent\AgentError;
use Pig\CodingAgent\Database\Database;
use Pig\CodingAgent\Database\Databases;

/**
 * Sessions in a SQL database — MySQL through `pdo_mysql`, or SQLite through `pdo_sqlite` — for a
 * server, or several users, rather than a directory of files (docs/dev/design/storage.md, phase 3).
 *
 * What is kept is still pi's session file, line for line: `session_lines` holds each line as it
 * would be in the `.jsonl`, in order, so a session exports back to the exact file pi reads. Three
 * tables, each with the `created_at` / `updated_at` / `deleted_at` every table has (`Database`):
 *
 * - `sessions`: one row per session — its location, the id and the `cwd` its header names, the
 *   `owner` (null until accounts come, phase 4), how many lines and bytes; its `updated_at` is when
 *   it was last written
 * - `session_lines`: the lines, by location and position
 * - `session_sidecars`: `ToolProgress`' running output and the like, by location and name
 *
 * Removing a session deletes it the soft way: its rows get a `deleted_at` and nothing reads them
 * again. A session started again at that location (an append after a remove, as a file would be
 * written again) clears what was left first. `replace()` rewrites the lines outright: they are the
 * file's contents, not records of their own.
 *
 * **Owners** (phase 4): `withOwner()` is a store whose new sessions are that account's — what
 * `pig --mode rpc` uses when the web shell starts it for somebody (`PIG_SESSION_OWNER`) — and
 * `visibleTo()` one that finds only that account's sessions, which the web shell lists through for
 * everybody — an admin's own list included, with the sessions that have no owner (from before
 * accounts, the admin's); an admin asks for somebody else's, or everybody's, by name. A session
 * belongs to whoever started it, and a fork to whoever owns what it was forked from.
 *
 * A location is `sql:<timestamp>_<id>.jsonl`: unique by the session id in it, and with pi's file
 * name at the end, so what shows a session by its file name (the web sidebar, an export's default
 * name) shows the same name as for a file.
 *
 * Each append is one transaction; the line count is read and moved in it, under the write lock
 * (`Database::transaction()`), so two processes appending to one session cannot take the same
 * position.
 */
final class SqlSessionStore implements SessionStore
{
    /** What every location starts with. */
    public const string SCHEME = 'sql:';

    // Same envelope as SessionManager::lastSessionName(). SQLite can answer "never named"
    // from an empty range instead of reading every line of a long conversation backwards.
    private const string NAME_ROW = "line GLOB '{\"type\":\"session_info\"*'";

    /** The tables, without the prefix. */
    private const array TABLES = ['sessions', 'session_lines', 'session_sidecars'];

    private readonly string $sessions;

    private readonly string $lines;

    private readonly string $sidecars;

    private readonly ?SqliteSessionIndex $index;

    private readonly ?SqliteSessionOutline $outline;

    /** The account new sessions are written for; null for none. */
    private ?string $writer = null;

    /** The account whose sessions are found; null for everybody's. */
    private ?string $reader = null;

    /** Whether the reader also finds the sessions nobody owns. */
    private bool $unowned = false;

    /** Only stores opened from a persistent DSN can be reopened in a Web history reader. */
    private ?\SensitiveParameterValue $connection = null;

    public function __construct(private readonly Database $db, bool $migrate = true)
    {
        $this->sessions = $db->table('sessions');
        $this->lines = $db->table('session_lines');
        $this->sidecars = $db->table('session_sidecars');
        $this->index = $db->dialect() === 'sqlite' ? new SqliteSessionIndex($db) : null;
        $this->outline = $this->index !== null && ($migrate || $db->tableExists('session_outline'))
            ? new SqliteSessionOutline($db) : null;
        if ($migrate) {
            $this->migrate();
        }
    }

    /**
     * A store on `$dsn` — `mysql:host=…;dbname=…` or `sqlite:/path/to/pig.db`.
     *
     * @throws AgentError saying what is missing when the driver is not installed or the database
     *         cannot be reached; never a quiet fall back to files
     */
    public static function open(string $dsn, ?string $user = null, ?string $password = null, string $prefix = 'pig_'): self
    {
        $store = new self(Databases::open($dsn, $user, $password, $prefix));
        if (!in_array($dsn, ['sqlite:', 'sqlite::memory:'], true)) {
            $store->connection = new \SensitiveParameterValue([$dsn, $user, $password, $prefix]);
        }
        return $store;
    }

    /** Pass only over a private pipe. Never reread settings: they might now name another database. */
    public function workerConnection(): ?\SensitiveParameterValue
    {
        return $this->connection;
    }

    /** This store, starting sessions as `$owner`'s (an account id). */
    public function withOwner(?string $owner): self
    {
        $store = clone $this;
        $store->writer = $owner === '' ? null : $owner;

        return $store;
    }

    /**
     * This store, finding only `$owner`'s sessions — and with `$unowned` the ones nobody owns, an
     * admin's own list — or everybody's for null.
     */
    public function visibleTo(?string $owner, bool $unowned = false): self
    {
        $store = clone $this;
        $store->reader = $owner;
        $store->unowned = $unowned;

        return $store;
    }

    /** Whose session `$location` is: an account id, or null for none (or no such session). */
    public function ownerOf(string $location): ?string
    {
        $owner = $this->metadata($location, 'owner');

        return is_string($owner) && $owner !== '' ? $owner : null;
    }

    /** Start every session read with the account boundary, including derived and correlated reads. */
    private function mine(): QueryBuilder
    {
        $query = $this->db->from($this->sessions . ' as s')->whereNull('s.deleted_at');
        if ($this->reader === null) {
            return $query;
        }
        if ($this->unowned) {
            return $query->where(fn (QueryBuilder $q) => $q->where('s.owner', $this->reader)->orWhereNull('s.owner'));
        }

        return $query->where('s.owner', $this->reader);
    }

    private function metadata(string $location, string $column): mixed
    {
        return $this->mine()->select($column)->where('location', $location)->statement()->fetchColumn();
    }

    /** Check the owner in the same statement that reads a line or sidecar, even after exists(). */
    private function visibleRow(string $table, string $location): QueryBuilder
    {
        $query = $this->db->from($table)->where('location', $location);
        if ($this->reader !== null) {
            $query->whereExists($this->mine()->select('s.id')->whereColumn('s.location', '=', $table . '.location'));
        }

        return $query;
    }

    /** The database the sessions are in, for what is kept beside them (the web accounts). */
    public function database(): Database
    {
        return $this->db;
    }

    /**
     * Make the tables, moving 1.9.9's over first: those had `modified_at` (milliseconds) and no
     * timestamps. Each old table is renamed `…_v1`, the new ones made, the rows copied in one
     * transaction, the old tables dropped; a start that stopped half way picks up where it was.
     * One process at a time: pig started twice on a new database makes the tables once.
     */
    private function migrate(): void
    {
        $this->db->exclusively('migrate', $this->makeTables(...));
    }

    private function makeTables(): void
    {
        foreach (self::TABLES as $table) {
            if ($this->db->tableExists($table) && !in_array('created_at', $this->db->columns($table), true)) {
                $this->db->renameTable($table, "{$table}_v1");
            }
        }

        $this->db->createTable('sessions', [
            'location' => 'string',
            'id' => 'string',
            'cwd' => 'text',
            'owner' => '?string',
            'line_count' => 'integer',
            'bytes' => 'bigint',
        ], ['location'], ['id' => ['id']]);
        $this->db->createTable('session_lines', [
            'location' => 'string',
            'seq' => 'integer',
            'line' => 'text',
        ], ['location', 'seq']);
        $this->db->createTable('session_sidecars', [
            'location' => 'string',
            'name' => 'string',
            'contents' => 'text',
        ], ['location', 'name']);

        if ($this->db->dialect() === 'sqlite') {
            $this->query("CREATE INDEX IF NOT EXISTS {$this->sessions}_recent ON {$this->sessions} (updated_at, location) WHERE deleted_at IS NULL");
            $this->query("CREATE INDEX IF NOT EXISTS {$this->sessions}_project ON {$this->sessions} (cwd, updated_at, location) WHERE deleted_at IS NULL");
            $this->query("CREATE INDEX IF NOT EXISTS {$this->sessions}_owner ON {$this->sessions} (owner, updated_at, location) WHERE deleted_at IS NULL");
            $this->query("CREATE INDEX IF NOT EXISTS {$this->lines}_names ON {$this->lines} (location, seq) WHERE deleted_at IS NULL AND " . self::NAME_ROW);
        }

        if ($this->db->tableExists('sessions_v1')) {
            $this->copyFromV1();
        }
        if ($this->index !== null && !$this->db->tableExists('session_summary')) {
            // Before the first SQLite backfill, correct only the old writer's last-underscore
            // truncation. The full ID must agree with both the filename and the header.
            $legacy = $this->db->from($this->sessions . ' as s')->join($this->lines . ' as h', 'h.location', '=', 's.location')
                ->select('s.location', 's.id', 's.updated_at', 'h.line')->where('h.seq', 0)
                ->whereNull('s.deleted_at')->whereNull('h.deleted_at')->whereRaw('s.location GLOB ?', ['*_*_*.jsonl'])->statement();
            foreach ($legacy->fetchAll() as $row) {
                $id = json_decode($row['line'], true)['id'] ?? null;
                $location = $row['location'];
                if (is_string($id) && SessionManager::validSessionId($id) && $id !== $row['id']
                    && str_ends_with($location, "_{$id}.jsonl") && self::idOf($location) === $row['id']) {
                    $this->db->from($this->sessions)->where('location', $location)->update(['id' => $id]);
                    // Undo the activity timestamp set by the database trigger.
                    $this->db->from($this->sessions)->where('location', $location)->update(['updated_at' => $row['updated_at']]);
                }
            }
        }
        $this->index?->migrate();
        $this->outline?->migrate();
    }

    public function indexed(): bool
    {
        return $this->index !== null;
    }

    public function rebuildSearchIndex(): void
    {
        if ($this->index === null) {
            throw new AgentError('Only SQLite has a derived session index.');
        }
        // Leave the active reader unchanged if the rebuild rolls back.
        $index = clone $this->index;
        $this->db->exclusively('migrate', function () use ($index): void {
            $index->migrate(rebuild: true);
            $this->outline?->migrate(rebuild: true);
        });
    }

    public function description(string $location, ?\Closure $checkpoint): ?SessionInfo
    {
        return $this->index?->describe($location, $this->mine(), $checkpoint);
    }

    /** @return array<string, true> */
    public function literalMatches(string $term, ?\Closure $checkpoint = null): array
    {
        $paths = [];
        foreach ($this->index?->matches($term, $this->mine()) ?? [] as $row) {
            $checkpoint?->__invoke();
            $paths[$row['location']] = true;
        }

        return $paths;
    }

    private function copyFromV1(): void
    {
        $old = fn (string $table): string => $this->db->table("{$table}_v1");

        // Copied once: a start that stopped after the copy committed finds the rows already here.
        if ($this->db->from($this->sessions)->first('id') === null) {
            $this->db->transaction(function () use ($old): void {
                $source = $this->db->from($old('sessions'))->selectRaw("location, id, cwd, NULLIF(owner, ''), line_count, bytes");
                $this->db->from($this->sessions)->insertUsing(['location', 'id', 'cwd', 'owner', 'line_count', 'bytes'], $source);

                // When a session was written is when it was written, not when it was copied.
                foreach ($this->db->from($old('sessions'))->get(['location', 'modified_at']) as $row) {
                    $at = $this->db->at((int) $row['modified_at']);
                    $this->db->from($this->sessions)->where('location', $row['location'])->update(['created_at' => $at, 'updated_at' => $at]);
                }

                if ($this->db->tableExists('session_lines_v1')) {
                    $columns = ['location', 'seq', 'line'];
                    $this->db->from($this->lines)->insertUsing($columns, $this->db->from($old('session_lines'))->select($columns));
                }

                if ($this->db->tableExists('session_sidecars_v1')) {
                    $columns = ['location', 'name', 'contents'];
                    $this->db->from($this->sidecars)->insertUsing($columns, $this->db->from($old('session_sidecars'))->select($columns));
                }
            });
        }

        foreach (self::TABLES as $table) {
            $this->db->dropTable("{$table}_v1");
        }
    }

    /** @param list<mixed> $parameters */
    private function query(string $sql, array $parameters = []): \PDOStatement
    {
        return $this->db->query($sql, $parameters);
    }

    /** The session id in a location: what follows the last `_`, without `.jsonl`. */
    private static function idOf(string $location): string
    {
        $name = str_ends_with($location, '.jsonl') ? substr($location, 0, -6) : $location;
        $at = strrpos($name, '_');

        return $at === false ? substr($name, strlen(self::SCHEME)) : substr($name, $at + 1);
    }

    #[\Override]
    public function locationFor(string $cwd, string $name): string
    {
        return self::SCHEME . $name . '.jsonl';
    }

    /** @return array{line_count: int, bytes: int}|null the session's row, locked for the transaction */
    private function locked(string $location): ?array
    {
        $row = $this->mine()->where('location', $location)->lockForUpdate()->first(['line_count', 'bytes']);

        // A scoped Web mutation can only extend an existing, still-visible conversation.
        // A concurrent delete must not turn rename into creation of a headerless session.
        if ($this->reader !== null && !is_array($row)) {
            throw new AgentError('Session no longer available.');
        }

        return is_array($row) ? ['line_count' => (int) $row['line_count'], 'bytes' => (int) $row['bytes']] : null;
    }

    /** @return list<string> the lines of `$lines`, without newlines or empty ones */
    private static function split(string $lines): array
    {
        return array_values(array_filter(explode("\n", $lines), static fn (string $line): bool => $line !== ''));
    }

    /**
     * Add `$new` after what the session holds, starting it when `$existing` is null — after clearing
     * what a removed session left at the location.
     *
     * @param array{line_count: int, bytes: int}|null $existing
     * @param list<string> $new
     */
    private function write(string $location, ?array $existing, array $new): void
    {
        if ($existing === null) {
            foreach ([$this->sidecars, $this->lines, $this->sessions] as $table) {
                $this->db->from($table)->where('location', $location)->delete();
            }
        }

        $seq = $existing['line_count'] ?? 0;
        $this->index?->append($location, $seq, $new);
        $bytes = $existing['bytes'] ?? 0;

        $cut = null;
        foreach ($new as $line) {
            $this->db->from($this->lines)->insert(['location' => $location, 'seq' => $seq++, 'line' => $line]);
            $bytes += strlen($line) + 1;
            if ($this->outline !== null && SqliteSessionOutline::isCut($line)) {
                $cut = $seq - 1;
            }
        }
        if ($cut !== null) {
            $this->outline->seal($location, $cut);
        }

        if ($existing === null) {
            $header = json_decode($new[0] ?? '', true);
            // A custom --session-id may itself contain underscores.
            $id = is_string($header['id'] ?? null) && SessionManager::validSessionId($header['id'])
                ? $header['id'] : self::idOf($location);
            $cwd = is_array($header) && is_string($header['cwd'] ?? null) ? $header['cwd'] : '';
            $this->db->from($this->sessions)->insert([
                'location' => $location, 'id' => $id, 'cwd' => $cwd, 'owner' => $this->writer, 'line_count' => $seq, 'bytes' => $bytes,
            ]);
        } else {
            $this->db->from($this->sessions)->where('location', $location)->update(['line_count' => $seq, 'bytes' => $bytes]);
        }
    }

    #[\Override]
    public function append(string $location, string $lines): void
    {
        $new = self::split($lines);

        try {
            $this->db->transaction(function () use ($location, $new): void {
                $this->write($location, $this->locked($location), $new);
            });
        } catch (PDOException $error) {
            throw new AgentError("Could not write the session to {$location}: {$error->getMessage()}", previous: $error);
        }
    }

    #[\Override]
    public function create(string $location, string $lines): void
    {
        $new = self::split($lines);

        try {
            $this->db->transaction(function () use ($location, $new): void {
                if ($this->locked($location) !== null) {
                    throw new AgentError("Could not write the forked session to {$location}: it is already there");
                }

                $this->write($location, null, $new);
            });
        } catch (PDOException $error) {
            throw new AgentError("Could not write the forked session to {$location}: {$error->getMessage()}", previous: $error);
        }
    }

    #[\Override]
    public function replace(string $location, array $lines): void
    {
        $new = array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));

        $this->db->transaction(function () use ($location, $new): void {
            if ($this->locked($location) === null) {
                return;
            }

            $this->index?->forget($location);
            $this->db->from($this->lines)->where('location', $location)->delete();
            $this->write($location, ['line_count' => 0, 'bytes' => 0], $new);
        });
    }

    #[\Override]
    public function exists(string $location): bool
    {
        return $this->metadata($location, 'location') !== false;
    }

    #[\Override]
    public function lines(string $location): ?iterable
    {
        return $this->openLines($location, false)[0];
    }

    /**
     * Keep the original viewer's scope on every deferred read. Only local SQLite
     * uses random access; avoid a round trip per retained message over MySQL.
     * @return array{?iterable<int,string|array>, ?\Closure(int): ?string}
     * @internal
     */
    public function openLines(string $location, bool $indexed = true): array
    {
        if (!$this->exists($location)) {
            return [null, null];
        }

        $from = $this->visibleRow($this->lines, $location)->whereNull('deleted_at');
        if (!$indexed || $this->index === null) {
            $rows = $from->select('line')->orderBy('seq')->statement();
            return [(static function () use ($rows): \Generator {
                while (($line = $rows->fetchColumn()) !== false) {
                    yield (string) $line;
                }
            })(), null];
        }

        $read = function (int $seq) use ($from): ?string {
            static $statement = null;
            static $parameters = [];
            if ($statement === null) {
                $one = (clone $from)->select('line')->where('seq', $seq);
                $statement = $one->statement();
                $parameters = array_slice($one->getBindings(), 0, -1);
            } else {
                $statement->execute([...$parameters, $seq]);
            }
            $line = $statement->fetchColumn();
            // An idle history handle must not pin the WAL between page requests.
            $statement->closeCursor();
            return $line === false ? null : $line;
        };

        $lines = (function () use ($from, $location, $read): \Generator {
            // Keep the header cursor positioned until the tail SELECT has begun.
            // Otherwise a replacement between the two queries could splice two trees.
            $header = (clone $from)->select('line')->where('seq', 0)->statement();
            $next = 0;
            if (($line = $header->fetchColumn()) !== false) {
                yield 0 => $line;
                $next = 1;
                if ($this->outline !== null) {
                    $visibility = $this->visibleRow($this->outline->table, $location);
                    foreach ($this->outline->prefix($location, $visibility) as $seq => $meta) {
                        yield $seq => $meta ?? $read($seq);
                        $next = $seq + 1;
                    }
                }
            }
            $rows = $from->select('seq', 'line')->where('seq', '>=', $next)->orderBy('seq')->statement();
            $header->closeCursor();
            while ($row = $rows->fetch(PDO::FETCH_NUM)) {
                yield (int) $row[0] => $row[1];
            }
        })();

        return [$lines, $read];
    }

    #[\Override]
    public function linesFromEnd(string $location, bool $namesOnly = false): iterable
    {
        $lines = $this->visibleRow($this->lines, $location)->select('line')->whereNull('deleted_at');
        if ($namesOnly && $this->db->dialect() === 'sqlite') {
            $lines->whereRaw(self::NAME_ROW);
        }
        $statement = $lines->orderBy('seq', 'desc')->statement();

        while (($line = $statement->fetchColumn()) !== false) {
            yield (string) $line;
        }
    }

    #[\Override]
    public function firstLine(string $location): ?string
    {
        $line = $this->visibleRow($this->lines, $location)->select('line')->whereNull('deleted_at')
            ->where('seq', 0)->statement()->fetchColumn();

        return $line === false ? null : (string) $line;
    }

    #[\Override]
    public function modifiedAt(string $location): ?int
    {
        $at = $this->metadata($location, 'updated_at');

        return $at === false ? null : $this->db->timestamp($at);
    }

    #[\Override]
    public function size(string $location): ?int
    {
        $bytes = $this->metadata($location, 'bytes');

        return $bytes === false ? null : (int) $bytes;
    }

    #[\Override]
    public function candidates(string $cwd): array
    {
        $rows = $this->mine()->where('cwd', $cwd)->orderBy('updated_at', 'desc')->orderBy('location', 'desc');

        return [$rows->pluck('location'), false];
    }

    /**
     * A sidebar page and its total from the same snapshot, even past the last page.
     * The tie break is the same as SessionManager::sortByTime() for SQL locations.
     *
     * @return array{list<string>, int}
     */
    public function page(int $limit, int $offset): array
    {
        $totals = $this->mine()->selectRaw('COUNT(*) AS n');
        $page = $this->mine()->select('location', 'updated_at')->orderBy('updated_at', 'desc')
            ->orderBy('location', 'desc')->limit($limit)->offset($offset);
        $rows = $this->db->query(
            "SELECT page.location, totals.n FROM ({$totals->toSql()}) AS totals
             LEFT JOIN ({$page->toSql()}) AS page ON 1 = 1 ORDER BY page.updated_at DESC, page.location DESC",
            [...$totals->getBindings(), ...$page->getBindings()],
        );
        $locations = [];
        $total = 0;
        while ($row = $rows->fetch()) {
            $total = (int) $row['n'];
            if ($row['location'] !== null) {
                $locations[] = $row['location'];
            }
        }

        return [$locations, $total];
    }

    /**
     * Background memory runs inside the session child, not the Web viewer. That child
     * has a writer but no reader filter. No account means *only* unowned transcripts.
     *
     */
    private function memoryScope(): QueryBuilder
    {
        if ($this->reader !== null) {
            return $this->mine();
        }

        return $this->mine()->where('s.owner', $this->writer);
    }

    /** @return list<array{session:string,seq:int,role:string,excerpt:string}> */
    public function excerpts(string $cwd, string $current, string $term): array
    {
        $index = $this->index ?? throw new AgentError('Session excerpts require SQLite.');
        return $index->excerpts($term, $this->memoryScope(), $cwd, $current);
    }

    /** @return list<string> */
    public function recentIds(string $cwd, int $sinceSeconds, ?string $exclude): array
    {
        // DreamLock has whole-second resolution, like the file mtimes it compares.
        $rows = $this->memoryScope()->select('id')->where('cwd', $cwd)
            ->where('updated_at', '>=', $this->db->at(($sinceSeconds + 1) * 1000))
            ->orderBy('updated_at', 'desc')->orderBy('location', 'desc')->statement();
        $ids = [];
        while (($id = $rows->fetchColumn()) !== false) {
            if ($id !== $exclude && SessionManager::validSessionId($id)) {
                $ids[$id] = (string) $id;
            }
        }

        return array_values($ids);
    }

    /** @return array<string, int> */
    public function modificationTimes(): array
    {
        $times = [];
        $rows = $this->mine()->select('location', 'updated_at')->statement();
        while ($row = $rows->fetch()) {
            $times[$row['location']] = $this->db->timestamp($row['updated_at']);
        }
        return $times;
    }

    #[\Override]
    public function every(): array
    {
        return array_map('strval', $this->mine()->pluck('location'));
    }

    #[\Override]
    public function findLocal(string $cwd, string $arg): ?string
    {
        if ($this->exists($arg)) {
            return $arg;
        }

        return $this->byId($arg, $cwd);
    }

    #[\Override]
    public function findGlobal(string $arg): ?string
    {
        return $this->byId($arg, null);
    }

    /** An exact id, then an id prefix, within `$cwd`'s sessions or everyone's. */
    private function byId(string $arg, ?string $cwd): ?string
    {
        $query = $this->mine()->select('location')->orderBy('location')->limit(1);
        if ($cwd !== null) {
            $query->where('cwd', $cwd);
        }
        $exact = (clone $query)->where('id', $arg)->statement()->fetchColumn();

        if ($exact !== false) {
            return (string) $exact;
        }

        // `!` as the escape: a backslash is read differently by MySQL's string literals and SQLite's.
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $arg);
        $prefix = $query->whereRaw("id LIKE ? ESCAPE '!'", [$escaped . '%'])->statement()->fetchColumn();

        return $prefix === false ? null : (string) $prefix;
    }

    #[\Override]
    public function projects(): array
    {
        $projects = [];

        $rows = $this->mine()->selectRaw('cwd, COUNT(*) AS sessions')->where('cwd', '<>', '')->groupBy('cwd');
        foreach ($rows->get() as $row) {
            $projects[] = ['cwd' => (string) $row['cwd'], 'sessions' => (int) $row['sessions']];
        }

        return $projects;
    }

    #[\Override]
    public function readSidecar(string $location, string $name): ?string
    {
        $contents = $this->visibleRow($this->sidecars, $location)->select('contents')->where('name', $name)
            ->whereNull('deleted_at')->statement()->fetchColumn();

        return $contents === false ? null : (string) $contents;
    }

    #[\Override]
    public function writeSidecar(string $location, string $name, string $contents): void
    {
        try {
            $this->db->transaction(function () use ($location, $name, $contents): void {
                if ($this->reader !== null) {
                    $this->locked($location);
                }
                $sidecar = $this->db->from($this->sidecars)->where(['location' => $location, 'name' => $name]);
                if ((clone $sidecar)->lockForUpdate()->first('name') === null) {
                    $this->db->from($this->sidecars)->insert(['location' => $location, 'name' => $name, 'contents' => $contents]);
                } else {
                    $sidecar->update(['contents' => $contents, 'deleted_at' => null]);
                }
            });
        } catch (PDOException $error) {
            throw new AgentError("Could not write {$name} for {$location}: {$error->getMessage()}", previous: $error);
        }
    }

    #[\Override]
    public function deleteSidecar(string $location, string $name): void
    {
        try {
            $this->db->transaction(function () use ($location, $name): void {
                if ($this->reader !== null) {
                    $this->locked($location);
                }
                $this->db->from($this->sidecars)->where(['location' => $location, 'name' => $name])
                    ->whereNull('deleted_at')->update(['deleted_at' => $this->db->at()]);
            });
        } catch (PDOException $error) {
            throw new AgentError("Could not remove {$name} for {$location}: {$error->getMessage()}", previous: $error);
        }
    }

    #[\Override]
    public function remove(string $location): ?string
    {
        try {
            $this->db->transaction(function () use ($location): void {
                if ($this->reader !== null) {
                    $this->locked($location);
                }
                $at = $this->db->at();
                $this->index?->forget($location);

                foreach ([$this->sidecars, $this->lines, $this->sessions] as $table) {
                    $this->db->from($table)->where('location', $location)->whereNull('deleted_at')->update(['deleted_at' => $at]);
                }
            });
        } catch (PDOException $error) {
            return $error->getMessage();
        }

        return null;
    }

    #[\Override]
    public function canonical(string $location): ?string
    {
        return str_starts_with($location, self::SCHEME) && $this->exists($location) ? $location : null;
    }
}

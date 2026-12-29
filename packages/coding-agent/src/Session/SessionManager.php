<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

use Pig\Agent\AgentError;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Models;
use Pig\Ai\SystemMessage;
use Pig\Ai\TextContent;
use Pig\Ai\Timestamp;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\CodingAgent\Settings;
use Pig\CodingAgent\Tools\Paths;
use Pig\Tui\Fuzzy;

/**
 * The conversation on disk, one JSON object per line — pi's session file, kept by a `SessionStore`
 * (`sessionStore()`: `JsonlSessionStore`, the files themselves, unless another was chosen).
 *
 * Appended to rather than rewritten, so a session survives whatever ends the process —
 * a crash, a closed laptop, Ctrl+C twice. Reading one back is reading the file top to
 * bottom; there is no state to reconstruct beyond the messages themselves.
 *
 * Ported from upstream's `session-manager.ts`, 1129 lines to this one's 1000-odd. What this
 * paragraph used to say was that the tree, labels, the model and thinking-level entries and the
 * format migrations were all unported and the log was a line — which was true when it was written
 * and had stopped being true of every item on the list. A docblock that inventories what is missing
 * is a docblock that goes stale silently; this one now says what is here.
 *
 * Upstream's `createBranchedSession()` — forking the path to one leaf into a **second session
 * file** — is `fork()` here, and it hands back a new instance rather than turning this one into
 * the fork, because `$path` and `$id` are readonly and `AgentSession::writeTo()` is how a session
 * changes files. Everything else in that file has a counterpart here.
 */
final class SessionManager
{
    /** Bumped when the format changes in a way an older pig could not read. */
    /**
     * pi's current format. v3 differs from v2 in one rename pig never wrote (`hookMessage` →
     * `custom` on a message's role) and in two entry kinds pig now reads and writes:
     * `context_edit` and `usage`. Writing 3 is what stops pi rewriting every pig file on open.
     */
    private const int VERSION = 3;

    /** How many to offer in a list before it stops being a list. */
    private const int LISTED = 30;

    /** Where sessions are kept; `JsonlSessionStore` (pi's files) unless `useSessionStore()` said otherwise. */
    private static ?SessionStore $sessionStore = null;

    /**
     * Keep sessions in `$store` from now on, or in pi's files again for null. Process-wide, as
     * `useSessionDir()` is: `bin/pig` chooses once, before any session is opened.
     */
    public static function useSessionStore(?SessionStore $store): void
    {
        self::$sessionStore = $store;
    }

    /**
     * Run `$work` with sessions kept by `$store`, then the store before again: the web shell
     * lists, finds and removes a user's sessions through a view of the store that sees only theirs
     * (`SqlSessionStore::visibleTo()`). `$work` must not wait on anything — another request in
     * another fiber would see the view while it waited.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function withSessionStore(SessionStore $store, \Closure $work): mixed
    {
        $before = self::$sessionStore;
        self::$sessionStore = $store;

        try {
            return $work();
        } finally {
            self::$sessionStore = $before;
        }
    }

    /** Where sessions are kept ([storage.md](../../../../docs/dev/design/storage.md)). */
    public static function sessionStore(): SessionStore
    {
        return self::$sessionStore ??= new JsonlSessionStore();
    }

    /**
     * @var array<string, array{message: mixed, parent: string|null, timestamp: ?string}> every entry, by id
     *
     * Every entry, not every entry on the current branch: going back to an earlier point
     * and taking the conversation somewhere else leaves the first attempt in the file,
     * and the whole point is that it can be gone back to.
     */
    private array $entries = [];

    /** @var \WeakMap<object,string|false>|null Provenance for actual projected message objects; false for ambiguous reuse. */
    private ?\WeakMap $messageSources = null;
    /** @var array<string,true> Legacy/malformed records whose internal ID was not present on disk. */
    private array $syntheticEntryIds = [];

    /** The end of the branch being talked on. Null in an empty session. */
    private ?string $leaf = null;

    /** @var array{leaf: ?string, change: ?ModelChangeEntry, answer: ?ModelChangeEntry, thinking: ?ThinkingLevelChangeEntry}|null */
    private ?array $selection = null;

    /** @var array{input: int, output: int, cacheRead: int, cacheWrite: int, cost: float}|null */
    private ?array $bill = null;

    /** @var array<string, string> what each named point is called, by entry id */
    private array $labels = [];

    /** The user-defined or auto-summarized session display name. */
    private ?string $sessionName = null;


    /**
     * Whether the header has been written.
     *
     * Nothing is written until an assistant message arrives. Someone who starts pig,
     * reads the banner and quits leaves no file behind — which is why the sessions
     * directory is worth opening at all.
     */
    private bool $started = false;

    private function __construct(
        public readonly string $path,
        public readonly string $id,
        public readonly string $cwd,
        private readonly int $createdAt,
        /** The file this one was forked from — pi's `parentSession` on the header. Null otherwise. */
        public readonly ?string $parentSession = null,
    ) {
    }

    /** True on a copy made by `preview()`: appended to like any session, written nowhere. */
    private bool $preview = false;

    /**
     * A copy of this session to try entries against without writing any of them — upstream's
     * `SessionManager.inMemory(cwd, undefined, [header, ...branch])` as a boundary preview. The
     * entries are copied with it, so what the copy projects is what this session would project
     * with the same things appended.
     */
    public function preview(): self
    {
        $copy = clone $this;
        $copy->preview = true;

        return $copy;
    }

    /**
     * The same for a session that is not being written down (`--no-session`): the messages the
     * agent holds, appended to a session nothing writes. An id-addressed draft — a context edit,
     * a compaction's `firstKeptEntryId` — has nothing to name here, as nothing there has an id.
     *
     * @param list<mixed> $messages
     */
    public static function previewOf(string $cwd, array $messages): self
    {
        $copy = self::create($cwd);
        $copy->preview = true;

        foreach ($messages as $message) {
            $copy->append($message);
        }

        return $copy;
    }

    /**
     * A session that will be written to $cwd's directory once it has something to say.
     *
     * @param string|null $id upstream's `NewSessionOptions.id` (`--session-id`): this id instead of a
     *        fresh one, checked by `assertValidSessionId()`
     */
    public static function create(string $cwd, ?string $path = null, ?string $parentSession = null, ?string $id = null): self
    {
        if ($id !== null) {
            self::assertValidSessionId($id);
        }

        $id ??= self::uuid();
        $now = Timestamp::nowMs();

        // pi's name: the ISO timestamp with its colons and dots turned into dashes, an
        // underscore, then the session id. Same shape so one directory can hold both
        // tools' files and sort the way either of them expects.
        $stamp = str_replace([':', '.'], '-', SessionEntries::iso($now));

        return new self(
            $path ?? self::sessionStore()->locationFor($cwd, $stamp . '_' . $id),
            $id,
            $cwd,
            $now,
            $parentSession,
        );
    }

    public static function validSessionId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9])?$/D', $id) === 1;
    }

    /**
     * Upstream's `assertValidSessionId()`: what `--session-id` (and a fork's chosen id) may be, since
     * the id ends up in a file name.
     *
     * @throws AgentError with upstream's sentence when it is not one
     */
    public static function assertValidSessionId(string $id): void
    {
        if (!self::validSessionId($id)) {
            throw new AgentError(
                "Session id must be non-empty, contain only alphanumeric characters, '-', '_', and '.', and start and end with an alphanumeric character",
            );
        }
    }

    /**
     * Upstream's `resolvePath()` with its defaults: a leading `~` is the home directory, a
     * `file://` URL its path, a relative path is taken from the working directory, and `.`, `..`
     * and doubled slashes are collapsed. Links are left as they are.
     */
    private static function resolvePath(string $path): string
    {
        $normalized = Settings::normalizePath($path);

        return Paths::collapse(str_starts_with($normalized, '/') ? $normalized : rtrim((string) getcwd(), '/') . '/' . $normalized);
    }

    /**
     * Upstream's `SessionManager.forkFrom()`: a new session in $cwd's directory holding every entry
     * of the file at $sourcePath, under a new header that names $cwd and points back at the source
     * as `parentSession`. Written at once, as upstream writes it — this is what `--fork` and the
     * cross-project `--session` offer open, so there is something to open.
     *
     * The entries are copied line for line rather than decoded and re-encoded: they are the same
     * entries, and a round trip through this class could only lose what it does not model.
     *
     * Both paths are made whole and collapsed, and no more — upstream's `resolvePath()`, which is
     * Node's `path.resolve`. **Not `realpath()`**, which this used until it was read against
     * upstream: a folder reached through a link is recorded as it was named, as `create()` and
     * every other session record it. Resolved, the fork named a different folder from the session
     * beside it — its header, and the directory it was filed under, which is made from that name.
     *
     * @param string|null $id the new session's id (`--fork … --session-id <id>`), else a fresh one
     * @throws AgentError when the source is not a session file or the new one cannot be written
     */
    public static function forkFrom(string $sourcePath, string $cwd, ?string $id = null): self
    {
        // A session kept somewhere other than a file — a database's — is named by its store with a
        // scheme of the store's own (`sql:…`), and that name is not a path to resolve. Two letters
        // at least, so a Windows drive is still a path.
        $source = preg_match('~^(?!file:)[a-z][a-z0-9+.-]+:~i', $sourcePath) === 1
            ? $sourcePath
            : self::resolvePath($sourcePath);
        $lines = self::lines($source);

        if ($lines === null || $lines === []) {
            throw new AgentError("Cannot fork: source session file is empty or invalid: {$source}");
        }

        $header = json_decode($lines[0], true);

        if (!is_array($header) || ($header['type'] ?? null) !== 'session') {
            throw new AgentError("Cannot fork: source session has no header: {$source}");
        }

        $target = self::resolvePath($cwd);
        $fork = self::create($target, parentSession: $source, id: $id);

        $newHeader = [
            'type' => 'session',
            'version' => self::VERSION,
            'id' => $fork->id,
            'timestamp' => SessionEntries::iso($fork->createdAt),
            'cwd' => $target,
            'parentSession' => $source,
        ];

        $content = self::line($newHeader);

        foreach (array_slice($lines, 1) as $line) {
            $content .= $line . "\n";
        }

        // `SessionStore::create()` refuses a session that is already there: upstream's `{ flag: "wx" }`.
        self::sessionStore()->create($fork->path, $content);

        return self::open($fork->path);
    }

    /**
     * Write the file now, with what it holds so far. pi writes a session once the model has
     * answered; a scheduled task's conversation (`ScheduleManager`) is written when the task is
     * saved, with only its name, so it is in the sidebar before its first run.
     */
    public function persist(): void
    {
        if ($this->started || $this->preview) {
            return;
        }

        $this->appendLines($this->prologue($this->entries));
        $this->started = true;
    }

    /** Whether this session has been written to disk. */
    public function isPersisted(): bool
    {
        return $this->started && self::sessionStore()->exists($this->path);
    }

    /**
     * The command to resume this session, matching upstream pi's formatResumeCommand.
     * Returns null if the session was never persisted to disk.
     */
    public function resumeCommand(): ?string
    {
        if (!$this->isPersisted()) {
            return null;
        }

        return "pig --session {$this->id}";
    }

    /**
     * A fresh session id — upstream's `createSessionId()`, for a session that has no file to be
     * named in (`--no-session`) as well as one that has.
     */
    public static function createSessionId(): string
    {
        return self::uuid();
    }

    /** A v4 UUID, which is what pi's ids are made of. */
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);

        return implode('-', [
            bin2hex(substr($bytes, 0, 4)),
            bin2hex(substr($bytes, 4, 2)),
            bin2hex(substr($bytes, 6, 2)),
            bin2hex(substr($bytes, 8, 2)),
            bin2hex(substr($bytes, 10, 6)),
        ]);
    }

    /**
     * A session's lines, all of them, or null when there is nothing readable there.
     *
     * @return list<string>|null
     */
    private static function lines(string $path): ?array
    {
        $lines = self::sessionStore()->lines($path);

        return $lines === null ? null : array_values([...$lines]);
    }

    /**
     * Read one back. Its messages are in `messages()`.
     *
     * @param string|null $cwdOverride upstream's `SessionManager.open(path, sessionDir, cwdOverride)`:
     *        the working directory to carry on in instead of the one the header names — the
     *        answer to "the session's directory is gone, continue here?" (`SessionCwd`). The file's
     *        header is left as it was.
     */
    public static function open(string $path, ?string $cwdOverride = null): self
    {
        $store = self::sessionStore();
        $read = null;
        if ($store instanceof JsonlSessionStore || ($store instanceof SqlSessionStore && $store->indexed())) {
            // With no compaction nearly every message is requested at once. Look for
            // a boundary from the tail before paying for a second decode per message.
            $compacted = false;
            foreach ($store->linesFromEnd($path) as $candidate) {
                if (str_contains($candidate, '"compaction"') && (json_decode($candidate, true)['type'] ?? null) === 'compaction') {
                    $compacted = true;
                    break;
                }
            }
            unset($candidate);
            [$lines, $read] = $store->openLines($path, $compacted);
        } else {
            $lines = $store->lines($path);
        }
        if ($lines === null) {
            throw new AgentError("Could not read the session at {$path}");
        }
        $session = null;
        $previous = null;
        $upgrade = null;

        // Read as it streams: a session of screenshots is tens of megabytes, and only a file that
        // needs migrating is held whole.
        foreach ($lines as $position => $line) {
            if ($session === null) {
                $header = json_decode(trim($line), true);

                if (!is_array($header) || ($header['type'] ?? null) !== 'session') {
                    throw new AgentError("Not a pig session file: {$path}");
                }

                // Rare migration branch for legacy v1/v2 files: read full lines array and rewrite
                if ((int) ($header['version'] ?? 1) < self::VERSION) {
                    $upgrade = $header;

                    break;
                }

                $session = new self(
                    $path,
                    (string) ($header['id'] ?? ''),
                    $cwdOverride ?? (string) ($header['cwd'] ?? ''),
                    SessionEntries::millis($header['timestamp'] ?? null),
                    is_string($header['parentSession'] ?? null) ? $header['parentSession'] : null,
                );
                $session->started = true;

                continue;
            }

            if (is_array($line)) {
                // SQLite can supply just the tree fields for a deferred message.
                [$id, $parentId, $timestamp, $metadata] = $line;
                $stored = StoredMessage::fromOutline($metadata, $read, $position);
                self::populateEntry($session, compact('id', 'parentId', 'timestamp'), $previous, $stored);
                continue;
            }
            $raw = json_decode(trim($line), true);
            if (!is_array($raw)) {
                continue;
            }

            // Keep control entries eager. Resolve the branch and compactions before
            // constructing objects for content that may never appear in this context.
            $stored = $read !== null && StoredMessage::canDefer($raw)
                ? StoredMessage::from($raw['message'], $read, $position, $line) : null;
            self::populateEntry($session, $raw, $previous, $stored);
        }

        if ($upgrade !== null) {
            $all = self::lines($path) ?? throw new AgentError("Could not read the session at {$path}");
            $upgraded = self::upgrade($all, $upgrade);

            if ($upgraded !== null) {
                $all = $upgraded;
                $upgrade = json_decode($all[0], true);
                // Put the upgraded lines back, and carry on regardless if that cannot be done
                // (`SessionStore::replace()`).
                self::sessionStore()->replace($path, $all);
            }

            return self::buildFromLines($path, $all, $upgrade, $cwdOverride);
        }

        if ($session === null) {
            throw new AgentError("Not a pig session file: {$path}");
        }

        $session->leaf = $previous;

        return $session;
    }

    /** @param list<string> $lines */
    private static function buildFromLines(string $path, array $lines, array $header, ?string $cwdOverride = null): self
    {
        $session = new self(
            $path,
            (string) ($header['id'] ?? ''),
            $cwdOverride ?? (string) ($header['cwd'] ?? ''),
            SessionEntries::millis($header['timestamp'] ?? null),
            is_string($header['parentSession'] ?? null) ? $header['parentSession'] : null,
        );

        $session->started = true;
        $previous = null;

        foreach (array_slice($lines, 1) as $line) {
            $raw = json_decode($line, true);

            if (!is_array($raw)) {
                continue;
            }

            self::populateEntry($session, $raw, $previous);
        }

        $session->leaf = $previous;

        return $session;
    }

    /**
     * Parse one entry from disk and wire it into the session tree and metadata.
     *
     * @param array<string, mixed> $raw
     */
    private static function populateEntry(self $session, array $raw, ?string &$previous, ?StoredMessage $stored = null): void
    {
        $id = (string) ($raw['id'] ?? self::newId($session->entries));
        if (!is_string($raw['id'] ?? null) || $raw['id'] === '') {
            $session->syntheticEntryIds[$id] = true;
        }
        $item = $stored ?? SessionEntries::decode($raw);

        $session->entries[$id] = [
            'message' => $item,
            'parent' => is_string($raw['parentId'] ?? null) ? $raw['parentId'] : null,
            'timestamp' => is_string($raw['timestamp'] ?? null) ? $raw['timestamp'] : null,
        ];
        if ($stored === null) {
            $session->rememberMessageSource($item, $id);
        }

        // In file order, so the last thing said about a point is what it is called —
        // including "nothing", which is how a name is taken off again.
        if ($item instanceof LabelEntry) {
            if ($item->label === null) {
                unset($session->labels[$item->targetId]);
            } else {
                $session->labels[$item->targetId] = $item->label;
            }
        } elseif ($item instanceof SessionInfoEntry) {
            $session->sessionName = self::cleanSessionName($item->name);
        }

        $previous = $id;
    }

    /**
     * A session file pi wrote before it had a tree, brought up to the shape it has now.
     *
     * v1 had no `version`, no `id` and no `parentId`: **the order of the lines was the chain**, and
     * a compaction named its cut by `firstKeptEntryIndex` — an index into the file, the header
     * counted. pig read such a file as a set of entries with no parents, which makes every one of
     * them a root, so walking back from the leaf found exactly one message: *a conversation
     * somebody had with pi before the tree existed opened as its last line and nothing else.*
     *
     * Upstream's `migrateV1ToV2()`, and like upstream the file is **rewritten**. That is the one
     * decision here worth arguing, and the argument is `Migrations`': what happens is exactly what
     * pi itself does on its next start, so running it converges rather than diverges. Leaving the
     * file alone is worse than it looks — pig would append v2 entries to a v1 file, and pi's own
     * migration then re-ids every line from the top, flattening whatever branches pig made in
     * between.
     *
     * @param list<string>         $lines  the file, line by line
     * @param array<string, mixed> $header its first line, decoded
     * @return list<string>|null the upgraded lines, or null when there was nothing to do
     */
    private static function upgrade(array $lines, array $header): ?array
    {
        $version = (int) ($header['version'] ?? 1);

        if ($version >= self::VERSION) {
            return null;
        }

        if ($version === 2) {
            return self::upgradeFromV2($lines, $header);
        }

        $decoded = [$header];
        $taken = [];

        foreach (array_slice($lines, 1) as $line) {
            $raw = json_decode($line, true);

            // A line that is not JSON is dropped rather than carried, which is the one place this
            // differs from reading: an unreadable line has no id to give the next one a parent, so
            // keeping it would leave a hole in the chain this exists to build.
            if (!is_array($raw)) {
                continue;
            }

            $decoded[] = $raw;
        }

        $previous = null;

        foreach ($decoded as $at => $raw) {
            if ($at === 0) {
                continue;
            }

            $id = self::newId($taken);
            $taken[$id] = true;
            $decoded[$at]['id'] = $id;
            $decoded[$at]['parentId'] = $previous;
            $previous = $id;
        }

        foreach ($decoded as $at => $raw) {
            if (($raw['type'] ?? null) !== 'compaction' || !is_int($raw['firstKeptEntryIndex'] ?? null)) {
                continue;
            }

            $target = $decoded[$raw['firstKeptEntryIndex']] ?? null;
            unset($decoded[$at]['firstKeptEntryIndex']);

            if (is_array($target) && ($target['type'] ?? null) !== 'session') {
                $decoded[$at]['firstKeptEntryId'] = $target['id'];
            }
        }

        $decoded[0]['version'] = self::VERSION;

        return array_map(static fn (array $raw): string => (string) json_encode($raw), $decoded);
    }

    /**
     * pi's `migrateV2ToV3()`: the one rename, and the header. A v2 file already has the tree, so
     * ids and parents are left exactly as they are — this must not re-id anything.
     *
     * @param list<string>         $lines
     * @param array<string, mixed> $header
     * @return list<string>
     */
    private static function upgradeFromV2(array $lines, array $header): array
    {
        $header['version'] = self::VERSION;
        $out = [(string) json_encode($header)];

        foreach (array_slice($lines, 1) as $line) {
            $raw = json_decode($line, true);

            if (is_array($raw) && ($raw['type'] ?? null) === 'message' && (($raw['message']['role'] ?? null) === 'hookMessage')) {
                $raw['message']['role'] = 'custom';
                $line = (string) json_encode($raw);
            }

            $out[] = $line;
        }

        return $out;
    }

    /**
     * The conversation on the branch being talked on.
     *
     * Walked from the leaf back to the root rather than read in file order, because the
     * file holds every branch and only one of them is this conversation.
     *
     * @return list<mixed>
     */
    public function messages(): array
    {
        $path = [];

        foreach ($this->pathTo($this->leaf) as $id) {
            $path[] = [$id, $this->entries[$id]['message']];
        }

        $messages = [];
        foreach (self::resolve($path) as [$id, $message]) {
            $message = StoredMessage::unwrap($message);
            $this->rememberMessageSource($message, $id);
            $messages[] = $message;
        }
        return $messages;
    }

    private function messageAt(string $id): mixed
    {
        $item = $this->entries[$id]['message'];
        if ($item instanceof StoredMessage) {
            $item = $item->load();
            $this->rememberMessageSource($item, $id);
        }
        return $item;
    }

    private function rememberMessageSource(mixed $message, ?string $id): void
    {
        if (!is_object($message) || $id === null || isset($this->syntheticEntryIds[$id])) {
            return;
        }
        $this->messageSources ??= new \WeakMap();
        $known = $this->messageSources[$message] ?? null;
        // Context edits and compaction produce new objects. Remember their actual source at
        // projection time, never guess by text or timestamp (two entries can say the same thing).
        $this->messageSources[$message] = $known === null || $known === $id ? $id : false;
    }

    /** The persisted source of this exact message or projection, if it has one. @internal */
    public function entryForMessage(object $message): ?SessionEntry
    {
        $id = $this->messageSources[$message] ?? null;
        if (!$this->started || !is_string($id) || !isset($this->entries[$id])) {
            return null;
        }
        $entry = $this->entries[$id];
        return new SessionEntry($id, $entry['parent'], $this->messageAt($id), $entry['timestamp']);
    }

    /**
     * Every message in the file, on any branch and before any compaction.
     *
     * The answer to a different question from `messages()`, and the only one that is right about
     * money: a compaction replaces what it summarises, and a branch that was walked away from is
     * still in the file — but every assistant message here came back from a provider that charged
     * for it, and neither of those two things is a refund. `messages()` is what the conversation
     * *is*; this is what happened.
     *
     * File order, not branch order, because there is no branch to walk: every entry is included,
     * so the order is the order they arrived in. Upstream's `getEntries()`, which its footer sums
     * for the same reason.
     *
     * @return list<mixed>
     */
    public function everyMessage(): array
    {
        $messages = [];
        foreach ($this->entries as $id => $_) {
            $messages[] = $this->messageAt((string) $id);
        }
        return $messages;
    }

    /** @return list<UsageEntry> Background work in file order, across all branches. @internal */
    public function usageEntries(): array
    {
        $usage = [];
        foreach ($this->entries as $entry) {
            if ($entry['message'] instanceof UsageEntry) {
                $usage[] = $entry['message'];
            }
        }
        return $usage;
    }

    /**
     * Sum in file order once. Moving to a different branch never refunds a request.
     * @return array{input: int, output: int, cacheRead: int, cacheWrite: int, cost: float}
     * @internal
     */
    public function bill(): array
    {
        return $this->bill ??= SessionStats::bill(array_column($this->entries, 'message'));
    }

    /** When this session began, in milliseconds — its header's `timestamp`. */
    public function createdAt(): int
    {
        return $this->createdAt;
    }

    /**
     * The header line, as the file opens with it — upstream's `getHeader()`, which `--mode json`
     * writes first so a reader knows which session the events that follow belong to.
     *
     * @return array<string, mixed>
     */
    public function header(): array
    {
        return self::headerOf($this->id, $this->createdAt, $this->cwd, $this->parentSession);
    }

    /**
     * The header a session nothing writes down would have — upstream's `SessionManager.inMemory()`,
     * whose `newSession()` makes the same header as a file's and keeps it in memory. pig's
     * `--no-session` has no manager to hold it (`AgentSession` holds the id), so it is built here,
     * in the one place that knows the shape.
     *
     * @return array<string, mixed>
     */
    public static function inMemoryHeader(string $id, int $createdAt, string $cwd): array
    {
        return self::headerOf($id, $createdAt, $cwd, null);
    }

    /** @return array<string, mixed> */
    private static function headerOf(string $id, int $createdAt, string $cwd, ?string $parentSession): array
    {
        $header = [
            'type' => 'session',
            'version' => self::VERSION,
            'id' => $id,
            'timestamp' => SessionEntries::iso($createdAt),
            'cwd' => $cwd,
        ];

        // Only on a fork, as pi writes it: a key that is absent and a key that is null read the
        // same, and pi's own header has no key when there is no parent.
        if ($parentSession !== null) {
            $header['parentSession'] = $parentSession;
        }

        return $header;
    }

    /**
     * Every entry, in the order it was appended, the header left out — upstream's `getEntries()`,
     * which RPC's `get_entries` answers with. Every branch and everything compacted away, as the
     * file has them, so an entry id is a cursor that outlives a compaction.
     *
     * @return list<SessionEntry>
     */
    public function entries(): array
    {
        return iterator_to_array($this->iterateEntries(), false);
    }

    /** @return iterable<SessionEntry> Append order, after a verified cursor. @internal */
    public function iterateEntries(?string $since = null, bool $outline = false): iterable
    {
        foreach ($this->entries as $id => $entry) {
            // Cast, because an all-digit id comes back out of an array key as an int.
            $id = (string) $id;
            if ($since !== null) {
                if ($id === $since) {
                    $since = null;
                }
                continue;
            }
            $message = $outline ? $entry['message'] : $this->messageAt($id);
            yield new SessionEntry($id, $entry['parent'], $message, $entry['timestamp']);
        }
    }

    /**
     * Every message somebody typed, on any branch, in file order, with the id `fork()` takes.
     *
     * @return list<array{id: string, message: UserMessage}>
     */
    public function everyUserMessage(): array
    {
        $found = [];

        foreach ($this->entries as $id => $entry) {
            $item = $entry['message'];
            if ($item instanceof UserMessage || ($item instanceof StoredMessage && $item->role === 'user')) {
                $found[] = ['id' => (string) $id, 'message' => $this->messageAt((string) $id)];
            }
        }

        return $found;
    }

    /**
     * Which entry the message at $index of `messages()` came from.
     *
     * The join between the conversation and the file, and the reason it has to exist: a
     * compaction records where the kept part *starts*, by entry id, and what decides the cut
     * is an index into the resolved conversation. Those two are not the same numbering as
     * soon as there has been one compaction already, so the translation is done here, where
     * the resolution is, rather than guessed at by the caller.
     */
    public function entryAt(int $index): ?string
    {
        $path = [];

        foreach ($this->pathTo($this->leaf) as $id) {
            $path[] = [$id, $this->entries[$id]['message']];
        }

        return self::resolve($path)[$index][0] ?? null;
    }

    /**
     * One entry: what it holds, and what it came after.
     *
     * Needed because going back to something somebody *said* means going back to before it —
     * the leaf lands on its parent and the words go into the editor to be asked differently —
     * and that is two facts about one entry rather than a message on a path.
     *
     * A parent of the entry's own id is how a root is written in a pi file; it is handed back as
     * written, and the caller reads it as a root the way `tree()` does.
     *
     * @return array{message: mixed, parent: string|null, timestamp: ?string}|null null for an id this file has not got
     */
    public function entry(string $id): ?array
    {
        $entry = $this->entries[$id] ?? null;
        if ($entry !== null) {
            $entry['message'] = $this->messageAt($id);
        }
        return $entry;
    }

    /** @internal RPC pagination keeps handles until the page is selected. */
    public function historyEntry(string $id): ?array
    {
        return $this->entries[$id] ?? null;
    }

    /**
     * Every point on this branch that could be gone back to, oldest first.
     *
     * The ids as well as the messages, because going back means naming one.
     *
     * @return list<array{id: string, message: mixed, branches: int, label: string|null}>
     */
    public function branch(): array
    {
        // Count siblings once, including off-path and non-message entries. Null is the
        // parent of roots, distinct even from an empty string in a hand-edited file.
        $children = [];
        $roots = 0;
        foreach ($this->entries as $entry) {
            $parent = $entry['parent'];
            if ($parent === null) {
                ++$roots;
            } else {
                $children[$parent] = ($children[$parent] ?? 0) + 1;
            }
        }

        $path = [];

        foreach ($this->pathTo($this->leaf) as $id) {
            $item = $this->messageAt($id);

            if (!self::isSaid($item)) {
                continue;
            }

            $parent = $this->entries[$id]['parent'];
            $path[] = [
                'id' => $id,
                'message' => $item,
                'branches' => $parent === null ? $roots : $children[$parent],
                'label' => $this->labels[$id] ?? null,
            ];
        }

        return $path;
    }

    /**
     * The whole conversation as a tree, roots first, each node's children oldest first.
     *
     * **`branch()` walks the path being talked on; this walks everything.** The difference is the
     * point of `goTo()`: nothing is deleted when a conversation goes back, so the entries that were
     * left behind are still here with their parents intact — and until this existed, `branch()` was
     * the only way to see any of them, which meant an abandoned branch could not be named and so
     * could not be gone back to. The docblock below promised it could. See docs/dev/traps/session.md.
     *
     * Upstream's `getTree()`, including the two cases it guards: an entry whose parent is itself is
     * a root, and an entry whose parent is not in the file is an **orphan treated as a root** rather
     * than dropped. A file written by something newer can hold one, and losing part of somebody's
     * conversation to keep a tidy tree is the wrong way round.
     *
     * **Children come out in file order, and neither sorted by id nor by timestamp.** An id is eight
     * characters off a UUID, so sorting by it scrambles the order — the first version of this did,
     * and the test that caught it is the one asserting which arm of a fork is first. A timestamp
     * would not do either: it is the *message's*, and the entries of one turn share it to the
     * millisecond. `$this->entries` is an insertion-ordered map, which is the file's own order, so
     * walking it once and appending is the whole sort. Upstream sorts by timestamp and gets file
     * order by luck.
     *
     * @return list<array{
     *     id: string,
     *     message: mixed,
     *     label: string|null,
     *     children: list<array<string, mixed>>,
     * }>
     */
    public function tree(): array
    {
        $children = [];

        foreach ($this->entries as $id => $entry) {
            $parent = $entry['parent'];
            // Its own parent, or a parent this file does not have: a root either way.
            $key = $parent === null || $parent === (string) $id || !isset($this->entries[$parent])
                ? ''
                : $parent;
            $children[$key][] = (string) $id;
        }

        return $this->nodesUnder('', $children);
    }

    /**
     * @param array<string, list<string>> $children
     * @return list<array{id: string, message: mixed, label: string|null, children: list<array<string, mixed>>}>
     */
    private function nodesUnder(string $parent, array $children): array
    {
        $nodes = [];

        foreach ($children[$parent] ?? [] as $id) {
            $nodes[] = [
                'id' => $id,
                'message' => $this->messageAt($id),
                'label' => $this->labels[$id] ?? null,
                'children' => $this->nodesUnder($id, $children),
            ];
        }

        return $nodes;
    }

    /**
     * Go back to an earlier point; the next thing said starts a new branch.
     *
     * Nothing is deleted and nothing is rewritten. The entries after this one are still
     * in the file with their parents intact, so the branch that was abandoned can be
     * gone back to in exactly the same way.
     *
     * @throws AgentError when there is no such point in this session
     */
    public function goTo(?string $id): void
    {
        if ($id !== null && !isset($this->entries[$id])) {
            throw new AgentError('No such point in this conversation.');
        }

        $this->leaf = $id;
    }

    public function leaf(): ?string
    {
        return $this->leaf;
    }

    /**
     * The path from the root down to $leafId, as a session file of its own — upstream's
     * `createBranchedSession()`.
     *
     * `goTo()` moves inside one file and leaves every branch where it was; this is for when one
     * branch should *become* a conversation — resumable on its own, listed on its own, with the
     * other branches no longer in it. The new file's header names this one as `parentSession`,
     * which is pi's shape, so a fork made in either tool reads in the other.
     *
     * Three things from upstream, kept because each is a file pi could not read otherwise:
     *
     * - **Labels are taken off the path and written again at the end.** A label is a real entry
     *   with children of its own, so an entry after one on the path has it as a parent; the path
     *   is re-chained around them, and every label on a kept entry is written last, hanging off
     *   the new leaf, with the timestamp it had.
     * - **A compaction's `firstKeptEntryId` follows the re-chaining.** It can name a label that is
     *   gone, in which case it names the next kept entry instead.
     * - **Written now only when the path holds a conversation**, the same rule `append()` applies
     *   to a new session: a fork of nothing but a user message is held back until something
     *   answers it, so a changed mind leaves no file behind.
     *
     * @throws AgentError when there is no such point in this session
     */
    public function fork(string $leafId): self
    {
        $path = $this->pathTo($leafId);

        if ($path === []) {
            throw new AgentError('No such point in this conversation.');
        }

        $fork = self::create($this->cwd, parentSession: $this->path);

        $previous = null;
        $replacement = [];
        $pendingLabels = [];

        foreach ($path as $id) {
            $item = $this->messageAt($id);

            if ($item instanceof LabelEntry) {
                $pendingLabels[] = $id;

                continue;
            }

            foreach ($pendingLabels as $labelId) {
                $replacement[$labelId] = $id;
            }

            $pendingLabels = [];

            if ($item instanceof CompactionEntry && $item->firstKeptEntryId !== null && $item->firstKeptEntryId !== $id) {
                $item = self::withFirstKept($item, $replacement[$item->firstKeptEntryId] ?? $item->firstKeptEntryId);
            }

            $timestamp = $this->entries[$id]['timestamp'] ?? (SessionEntries::encode($item, $id, $previous)['timestamp'] ?? null);
            $fork->entries[$id] = ['message' => $item, 'parent' => $previous, 'timestamp' => $timestamp];
            $fork->rememberMessageSource($item, (string) $id);
            $previous = $id;
        }

        $fork->leaf = $previous;
        $fork->sessionName = $this->sessionName;

        foreach ($this->labels as $targetId => $label) {
            if (!isset($fork->entries[$targetId])) {
                continue;
            }

            $labelId = self::newId($fork->entries);
            $item = new LabelEntry((string) $targetId, $label, $this->labelTimestamp((string) $targetId));
            $fork->entries[$labelId] = [
                'message' => $item,
                'parent' => $fork->leaf,
                'timestamp' => SessionEntries::iso($item->timestamp),
            ];
            $fork->labels[$targetId] = $label;
            $fork->leaf = $labelId;
        }

        foreach ($fork->entries as $entry) {
            if ($this->worthKeeping($entry['message'])) {
                $fork->appendLines($fork->prologue($fork->entries));
                $fork->started = true;

                break;
            }
        }

        return $fork;
    }

    /** When $targetId was last given the name it has, read off the entries in file order. */
    private function labelTimestamp(string $targetId): ?int
    {
        $at = null;

        foreach ($this->entries as $entry) {
            $item = $entry['message'];

            if ($item instanceof LabelEntry && $item->targetId === $targetId && $item->label !== null) {
                $at = $item->timestamp;
            }
        }

        return $at;
    }

    private static function withFirstKept(CompactionEntry $summary, string $firstKeptEntryId): CompactionEntry
    {
        return new CompactionEntry(
            $summary->summary,
            $summary->readFiles,
            $summary->modifiedFiles,
            $summary->tokensBefore,
            $firstKeptEntryId,
            $summary->replaced,
            $summary->timestamp,
            $summary->fromHook,
            $summary->systemMessage,
            $summary->usage,
        );
    }

    /**
     * What would be left behind by moving the leaf to $id, oldest first.
     *
     * The messages on the branch being talked on that the branch under $id does not
     * have. Computed by comparing the two paths rather than by taking everything after
     * $id, because $id may be on another branch entirely — in which case what is being
     * left is everything past the point the two paths last agreed.
     *
     * Unresolved: these are the entries as they were written, not the conversation they
     * stand for, so a compaction summary here is the summary and not the messages it
     * replaced. A caller looking at what is being abandoned wants the entries.
     *
     * @return list<mixed>
     */
    public function abandoning(?string $id): array
    {
        $target = [];

        foreach ($this->pathTo($id) as $entryId) {
            $target[$entryId] = true;
        }

        $left = [];

        foreach ($this->pathTo($this->leaf) as $entryId) {
            $item = $this->entries[$entryId]['message'];

            // Only what was said: a summary of an abandoned branch should not mention that
            // somebody switched model on it.
            if (!isset($target[$entryId]) && self::isSaid($item)) {
                $left[] = $this->messageAt($entryId);
            }
        }

        return $left;
    }

    /**
     * The entries from the root down to the current leaf — upstream's `getBranch()`.
     *
     * Every entry on the path, including the ones that are not part of the conversation (a model
     * change, a label, a context edit): an extension reading a branch for its own state wants
     * them, and `Compaction::prepareCompaction()` needs to know where they sit.
     *
     * @return list<SessionEntry>
     */
    public function branchEntries(): array
    {
        return $this->pathEntries($this->leaf);
    }

    /** @return list<SystemMessage> All tool declarations, including those before compaction. */
    public function systemMessages(): array
    {
        $messages = [];
        foreach ($this->pathTo($this->leaf) as $id) {
            $message = $this->entries[$id]['message'];
            if ($message instanceof SystemMessage) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * The branch being talked on as a file of its own — upstream's `serializeSessionBranch()`
     * (`core/session-export.ts`), which `/export x.jsonl`, `/share` and `/bug` all write.
     *
     * A fresh header (this session's id and cwd, the time of the export, and no `parentSession`),
     * then every entry from the root to the leaf re-chained so each one's `parentId` is the line
     * above it — the other branches are not in it, so their ids could not be pointed at — and then
     * whatever $trailing adds after the last one.
     *
     * @param (Closure(?string, string): list<array<string, mixed>>)|null $trailing given the last
     *        entry's id and the export's timestamp, as upstream's `createTrailingEntries`
     */
    public function serializeBranch(?\Closure $trailing = null): string
    {
        $timestamp = SessionEntries::iso(Timestamp::nowMs());
        $lines = self::line([
            'type' => 'session',
            'version' => self::VERSION,
            'id' => $this->id,
            'timestamp' => $timestamp,
            'cwd' => $this->cwd,
        ]);
        $parent = null;

        foreach ($this->pathTo($this->leaf) as $id) {
            $encoded = SessionEntries::encode($this->messageAt($id), $id, $parent, $this->entries[$id]['timestamp']);

            if ($encoded === null) {
                continue;
            }

            $lines .= self::line($encoded);
            $parent = $id;
        }

        foreach ($trailing === null ? [] : $trailing($parent, $timestamp) as $extra) {
            $lines .= self::line($extra);
        }

        return $lines;
    }

    /**
     * The entries from the root down to $id — upstream's `getBranch(fromId)`. Null is the empty
     * path, which is where going back to before the first message lands.
     *
     * @return list<SessionEntry>
     */
    public function pathEntries(?string $id): array
    {
        $entries = [];

        foreach ($this->pathTo($id) as $entryId) {
            $entries[] = new SessionEntry(
                (string) $entryId,
                $this->entries[$entryId]['parent'],
                $this->messageAt($entryId),
                $this->entries[$entryId]['timestamp'],
            );
        }

        return $entries;
    }

    /**
     * What the model is shown of a path, entry by entry — upstream's `buildSessionProjection()`.
     *
     * `buildContextEntries()`'s list — the newest compaction, the entries it kept (their system
     * messages left out, as the compaction carries their replay), then everything after it — each
     * with what `messages()` makes of it. Which messages those are is `resolve()`'s answer, so
     * the edits and the compaction are applied by the same code a resume uses and the two cannot
     * disagree. An older compaction inside the kept range contributes nothing, as upstream's
     * "Only the newest compaction at index zero contributes a checkpoint and summary".
     *
     * @param list<SessionEntry> $path root first
     * @return list<ProjectedSessionEntry>
     */
    public static function buildSessionProjection(array $path): array
    {
        $contributed = [];

        foreach (self::resolve(array_map(static fn (SessionEntry $entry): array => [$entry->id, $entry->message], $path)) as [$id, $message]) {
            $contributed[(string) $id][] = $message;
        }

        $compactionIndex = null;

        foreach ($path as $index => $entry) {
            if ($entry->message instanceof CompactionEntry) {
                $compactionIndex = $index;
            }
        }

        if ($compactionIndex === null) {
            $context = $path;
        } else {
            $compaction = $path[$compactionIndex];
            $context = [$compaction];
            $keeping = false;

            for ($index = 0; $index < $compactionIndex; $index++) {
                $entry = $path[$index];
                $keeping = $keeping || $entry->id === $compaction->message->firstKeptEntryId;

                if ($keeping && !$entry->message instanceof SystemMessage) {
                    $context[] = $entry;
                }
            }

            array_push($context, ...array_slice($path, $compactionIndex + 1));
        }

        $projected = [];

        foreach ($context as $index => $entry) {
            $projected[] = new ProjectedSessionEntry(
                $entry,
                $entry->message instanceof CompactionEntry && $index > 0 ? [] : ($contributed[$entry->id] ?? []),
            );
        }

        return $projected;
    }

    /**
     * Whether this entry is part of the conversation at all.
     *
     * Five things in a session file are not: a hook's private note, a model change, a
     * thinking-level change, a label, and a line pig cannot read. They are in the tree because the
     * entries after them hang off them, and they are walked past everywhere else.
     *
     * Public for `Compaction`, whose cut asks the same question of an entry upstream's
     * `sessionEntryToContextMessages()` answers.
     */
    public static function isSaid(mixed $item): bool
    {
        return $item !== null
            && !$item instanceof CustomEntry
            && !$item instanceof ModelChangeEntry
            && !$item instanceof ThinkingLevelChangeEntry
            && !$item instanceof UsageEntry
            && !$item instanceof LabelEntry
            && !$item instanceof SessionInfoEntry
            && !$item instanceof ContextEdit;
    }

    /**
     * What this branch was being talked on: the model, and how hard it was thinking.
     *
     * Walked from the leaf up, so the last one said wins. The model falls back to whatever
     * answered last, exactly as pi's does — an assistant message carries the provider and the
     * model that produced it, so a conversation records what it was had with even if nobody
     * ever changed it on purpose.
     *
     * Except under a virtual model (upstream's `getBranchSelection()`): its responses name the
     * physical models it routed to, so a virtual `ModelChangeEntry` holds over the responses after it
     * until the next `ModelChangeEntry`. One that is no longer registered does not hold, and the
     * selection falls back to the physical model that answered last. A response naming a virtual
     * model is a failed routing and never a selection.
     *
     * @return array{model: ?ModelChangeEntry, thinking: ?ThinkingLevelChangeEntry}
     */
    public function settings(): array
    {
        $change = $answer = $thinking = null;
        $cur = $this->leaf;

        // Stop at the last lookup only if it is on this branch. The entries are immutable;
        // the registry is not, so keep both the explicit selection and the later response.
        while ($cur !== null && isset($this->entries[$cur])) {
            if ($this->selection !== null && $cur === $this->selection['leaf']) {
                if ($change === null) {
                    $change = $this->selection['change'];
                    $answer ??= $this->selection['answer'];
                }
                $thinking ??= $this->selection['thinking'];
                break;
            }

            $item = $this->entries[$cur]['message'];
            if ($change === null && $answer === null && $item instanceof StoredMessage && $item->role === 'assistant') {
                $item = $this->messageAt($cur);
            }
            if ($item instanceof ModelChangeEntry) {
                $change ??= $item;
            } elseif ($item instanceof ThinkingLevelChangeEntry) {
                $thinking ??= $item;
            } elseif ($change === null && $answer === null && $item instanceof AssistantMessage && $item->model !== '' && $item->api !== Api::Virtual) {
                $answer = new ModelChangeEntry($item->provider, $item->model, $item->timestamp);
            }

            if ($change !== null && $thinking !== null) {
                break;
            }
            $cur = $this->entries[$cur]['parent'];
        }

        $this->selection = ['leaf' => $this->leaf, 'change' => $change, 'answer' => $answer, 'thinking' => $thinking];
        $model = $change;
        if ($answer !== null) {
            $selected = $change === null ? null : Models::find($change->provider, $change->modelId);
            if ($selected === null || !Models::isVirtual($selected)) {
                $model = $answer;
            }
        }

        return ['model' => $model, 'thinking' => $thinking];
    }

    /**
     * The entry ids from the root down to $id.
     *
     * @return list<string>
     */
    private function pathTo(?string $id): array
    {
        $path = [];

        // O(1) append in loop + single O(N) reverse at the end, replacing O(N^2) array_unshift.
        while ($id !== null && isset($this->entries[$id])) {
            $path[] = $id;
            $id = $this->entries[$id]['parent'];
        }

        return array_reverse($path);
    }

    /**
     * A path of entries as the conversation it stands for.
     *
     * A compaction summary replaces the messages before it rather than following them,
     * and the file still holds those messages — so the replacement happens here, on the
     * way out, every time. Doing it once at load would be wrong the moment a branch was
     * taken from before the compaction.
     *
     * @param list<array{0: string, 1: mixed}> $path
     * @return list<array{0: ?string, 1: mixed}>
     */
    private static function resolve(array $path): array
    {
        // pi's `buildSessionProjection()`: the latest `context_edit` on this path for each target
        // decides what the model is shown of it. Collected first because an edit sits *after* the
        // message it edits, and branch-relative by construction — only edits on this path count.
        $edits = [];

        foreach ($path as [, $item]) {
            if ($item instanceof ContextEdit) {
                $edits[$item->targetId] = $item;
            }
        }

        $messages = [];

        foreach ($path as [$id, $item]) {
            if (!self::isSaid($item)) {
                continue;
            }

            if ($item instanceof CompactionEntry) {
                $kept = self::edited(self::keptFrom($path, $item->firstKeptEntryId, $id), $edits);

                // Replaced, not seen: what came before minus what is being kept. Counting
                // everything before the compaction would say a summary that kept the last
                // four messages had replaced them too. System messages are prompt state rather
                // than conversation, and not counted on either side.
                $said = count(array_filter($messages, static fn (array $one): bool => !$one[1] instanceof SystemMessage));

                // pi's `sessionEntryToContextMessages()` for a compaction: the prompt and tool state
                // it recorded, then the summary — both from this one entry.
                $messages = [
                    ...($item->systemMessage !== null ? [[$id, $item->systemMessage]] : []),
                    [$id, self::withCount($item, $said - count($kept))],
                    ...$kept,
                ];

                continue;
            }

            if ($edits !== [] && isset($edits[$id])) {
                $edit = $edits[$id];

                if ($edit->replacement === null) {
                    continue;
                }

                $replaced = self::withContent($item, $edit->replacement);

                if ($replaced !== null) {
                    $messages[] = [$id, $replaced];
                }
            } else {
                $messages[] = [$id, $item];
            }
        }

        return $messages;
    }

    /**
     * Apply the edits to a run of messages: an omitted target produces nothing, a replaced one
     * keeps its role and metadata with the new content. Upstream's `projectContextEntry()`, which
     * branch summarization shares with the live context and compaction (#11680).
     *
     * @param list<array{0: string, 1: mixed}> $messages
     * @param array<string, ContextEdit>       $edits
     * @return list<array{0: string, 1: mixed}>
     */
    public static function edited(array $messages, array $edits): array
    {
        if ($edits === []) {
            return $messages;
        }

        $out = [];

        foreach ($messages as [$id, $item]) {
            $edit = $edits[$id] ?? null;

            if ($edit === null) {
                $out[] = [$id, $item];
                continue;
            }

            if ($edit->replacement === null) {
                continue;
            }

            $replaced = self::withContent($item, $edit->replacement);

            if ($replaced !== null) {
                $out[] = [$id, $replaced];
            }
        }

        return $out;
    }

    /**
     * The same message with other content. A string becomes one text block — pi's rule for the
     * roles whose content has to be an array — and a message of a kind that has no content to
     * replace is left as it was rather than guessed at.
     *
     * @param string|list<\Pig\Ai\Content> $replacement
     */
    private static function withContent(mixed $message, string|array $replacement): mixed
    {
        if ($message instanceof StoredMessage) {
            return $message->edited(static fn (object $original) => self::withContent($original, $replacement));
        }
        $content = is_string($replacement) ? [new TextContent($replacement)] : $replacement;

        return match (true) {
            $message instanceof UserMessage => new UserMessage($content, $message->timestamp),
            $message instanceof AssistantMessage => new AssistantMessage(
                $content,
                $message->api,
                $message->provider,
                $message->model,
                $message->usage,
                $message->stopReason,
                $message->errorMessage,
                $message->timestamp,
                $message->rawStopReason,
                $message->responseId,
                $message->responseModel,
                $message->endTurn,
                $message->diagnostics,
                $message->providerThinkingLevel,
                $message->deferred,
                $message->thinkingLevel,
                $message->durationMs,
            ),
            $message instanceof ToolResultMessage => new ToolResultMessage(
                $message->toolCallId,
                $message->toolName,
                $content,
                $message->isError,
                $message->details,
                $message->timestamp,
                $message->usage,
            ),
            $message instanceof CustomMessage => new CustomMessage(
                $message->customType,
                $content,
                $message->display,
                $message->details,
                $message->timestamp,
            ),
            default => $message,
        };
    }

    /**
     * What a compaction keeps: everything from `firstKeptEntryId` up to the compaction.
     *
     * pi's model, and the reason pig's changed: a count of replaced messages says the same
     * thing from the other end and is not something pi can read. Null keeps nothing, which
     * is a summary that stands in for the whole conversation before it.
     *
     * @param list<array{0: string, 1: mixed}> $path
     * @return list<array{0: string, 1: mixed}>
     */
    private static function keptFrom(array $path, ?string $firstKept, string $until): array
    {
        if ($firstKept === null) {
            return [];
        }

        $kept = [];
        $keeping = false;

        foreach ($path as [$id, $item]) {
            if ($id === $until) {
                break;
            }

            $keeping = $keeping || $id === $firstKept;

            // pi's `buildContextEntries()` leaves the kept part's system messages out: the
            // compaction's own `systemMessage` already holds their replay.
            if ($keeping && self::isSaid($item) && !$item instanceof CompactionEntry && !$item instanceof SystemMessage) {
                $kept[] = [$id, $item];
            }
        }

        return $kept;
    }

    /**
     * The same summary with `replaced` filled in.
     *
     * Derived here rather than stored, because the file holds `firstKeptEntryId` and a file
     * that held both could disagree with itself. It is only ever a line on a screen —
     * "1,204 earlier messages summarised".
     *
     */
    private static function withCount(CompactionEntry $summary, int $replaced): CompactionEntry
    {
        return new CompactionEntry(
            $summary->summary,
            $summary->readFiles,
            $summary->modifiedFiles,
            $summary->tokensBefore,
            $summary->firstKeptEntryId,
            max(0, $replaced),
            $summary->timestamp,
            $summary->fromHook,
            $summary->systemMessage,
            $summary->usage,
        );
    }

    /**
     * Add a message, and write it.
     *
     * Kept in memory as well as on disk because a resumed session hands these straight
     * to the agent, and re-reading the file to answer that would be the same list twice.
     */
    public function append(mixed $message): void
    {
        $id = self::newId($this->entries);
        $entry = SessionEntries::encode($message, $id, $this->leaf);

        if ($entry === null) {
            return;
        }

        $previousLeaf = $this->leaf;
        $wasStarted = $this->started;
        $this->entries[$id] = ['message' => $message, 'parent' => $this->leaf, 'timestamp' => $entry['timestamp']];
        $this->leaf = $id;

        try {
            if ($this->started || $this->worthKeeping($message)) {
                $this->write($entry);
            }
        } catch (\Throwable $e) {
            // A failed write must leave neither a missing parent nor a phantom charge.
            unset($this->entries[$id]);
            $this->leaf = $previousLeaf;
            $this->started = $wasStarted;

            throw $e;
        }

        if ($this->bill !== null) {
            $this->bill = SessionStats::bill([$message], $this->bill);
        }
        $this->rememberMessageSource($message, $id);
    }

    /**
     * Edit what the model is shown of an earlier entry, without touching the entry — pi's
     * `appendContextEdit()`. Null omits it; a string or content list replaces its content.
     *
     * Refused for an id this file has not got, as a label is: it would be a line nobody reads
     * back, and the mistake is in the caller.
     */
    public function appendContextEdit(string $targetId, string|array|null $replacement): void
    {
        if (!isset($this->entries[$targetId])) {
            throw new AgentError("No entry {$targetId} to edit the context of.");
        }

        $this->append(new ContextEdit($targetId, $replacement));
    }

    /**
     * The id of the entry holding exactly this message object, or null.
     *
     * Identity and not equality: two turns can say the same words, and the one being asked
     * about is the one the agent's state holds — the very object `append()` was handed.
     */
    public function entryOf(mixed $message): ?string
    {
        foreach ($this->entries as $id => $entry) {
            $item = $entry['message'];
            if ($item === $message || (is_object($message) && $item instanceof StoredMessage && $item->peek() === $message)) {
                return (string) $id;
            }
        }

        return null;
    }

    /**
     * A hook's own note, which is not part of the conversation.
     *
     * Written like anything else and read back by `customEntries()`, but kept out of the
     * tree and out of `messages()`: it costs no context and the model never sees it. What
     * it is for is state a hook wants to find again after a restart.
     *
     * It does not make the session worth keeping on its own. A hook that notes something
     * before the first answer has not turned "someone opened pig and changed their mind"
     * into a conversation, and leaving a file behind for it would fill the sessions
     * directory with sessions nobody had.
     */
    /**
     * The name somebody put on this point, if there is one.
     *
     * Collected in **file order, not branch order**, which is upstream's rule and the right
     * one: a label names an entry by id, and that entry can be on any branch. Reading them
     * off the current branch would make a label vanish and come back as you moved around.
     */
    public function labelOf(string $entryId): ?string
    {
        return $this->labels[$entryId] ?? null;
    }

    /**
     * Name a point, or clear its name with null.
     *
     * The entry has to exist: a label on an id nothing has is a line nobody will ever read
     * back, and the mistake is in the caller.
     *
     * @throws AgentError when there is no such entry
     */
    public function appendLabel(string $entryId, ?string $label): void
    {
        if (!isset($this->entries[$entryId])) {
            throw new AgentError('No such point in this conversation.');
        }

        $label = $label === null || trim($label) === '' ? null : trim($label);

        $this->append(new LabelEntry($entryId, $label));

        if ($label === null) {
            unset($this->labels[$entryId]);

            return;
        }

        $this->labels[$entryId] = $label;
    }

    /**
     * Clean a raw session name, stripping any dynamic telemetry metrics suffixes like " • ⚡ ...".
     */
    public static function cleanSessionName(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        $cleaned = (string) preg_replace('/\s*•\s*⚡.*$/u', '', $name);
        $cleaned = trim($cleaned);
        if (str_starts_with($cleaned, '⚡')) {
            return null;
        }

        return $cleaned !== '' ? $cleaned : null;
    }

    /** The friendly display name of the session, or null if unset. */
    public function sessionName(): ?string
    {
        return $this->sessionName;
    }

    public function getSessionName(): ?string
    {
        return $this->sessionName;
    }

    /**
     * Set or clear the session display name.
     * Appends a SessionInfoEntry to the file and updates memory state.
     */
    public function setSessionName(string $name): void
    {
        $clean = self::cleanSessionName($name) ?? '';
        $this->sessionName = $clean !== '' ? $clean : null;
        $this->append(new SessionInfoEntry($clean));
    }

    /**
     * A sidebar rename needs the entry ids and the last parent, not every tool result,
     * decoded image and branch. Leave migrations and synthetic ids to open().
     */
    public static function renameSaved(string $path, string $name): void
    {
        $header = self::storedHeader($path);
        if (($header['type'] ?? null) !== 'session' || ($header['version'] ?? null) !== self::VERSION) {
            self::open($path)->setSessionName($name);
            return;
        }

        $store = self::sessionStore();
        $lines = $store->lines($path) ?? throw new AgentError("Could not read the session at {$path}");
        $ids = [];
        $leaf = null;
        $first = true;
        foreach ($lines as $line) {
            if ($first) {
                $first = false;
                continue;
            }
            if (preg_match('/^\{"type":"[a-z_]+","id":"([a-zA-Z0-9-]+)",/', substr($line, 0, 128), $match) !== 1) {
                self::open($path)->setSessionName($name);
                return;
            }
            $leaf = $match[1];
            $ids[$leaf] = true;
        }

        // Do not parent the new entry to a partially written final line.
        if ($leaf !== null && (json_decode($line, true)['id'] ?? null) !== $leaf) {
            self::open($path)->setSessionName($name);
            return;
        }
        $info = new SessionInfoEntry(self::cleanSessionName($name) ?? '');
        $store->append($path, self::line(SessionEntries::encode($info, self::newId($ids), $leaf)));
    }

    /** Record that the model changed here, so resuming this conversation comes back to it. */
    public function appendModelChange(string $provider, string $modelId): void
    {
        $this->append(new ModelChangeEntry($provider, $modelId));
    }

    /** The same for the thinking level. */
    public function appendThinkingLevelChange(string $level): void
    {
        $this->append(new ThinkingLevelChangeEntry($level));
    }

    /**
     * Something a model was paid for that is not part of the conversation — upstream's
     * `appendUsage()`, which the cache warmer writes after each refresh.
     */
    public function appendUsage(string $kind, string $provider, string $model, Usage $usage, ?string $note = null): UsageEntry
    {
        $entry = new UsageEntry($kind, $provider, $model, $usage, $note);
        $this->append($entry);

        return $entry;
    }

    public function appendCustomEntry(string $customType, mixed $data = null): void
    {
        $entry = new CustomEntry($customType, $data);

        // In the tree, as pi's is: it has an id and a parent like every other line, and
        // `messages()` walks past it rather than the tree not knowing about it. pig kept
        // these outside the tree at first, which wrote a line pi could not place.
        $this->append($entry);
    }

    /**
     * Every note a hook left, oldest first, optionally just one kind.
     *
     * @return list<CustomEntry>
     */
    public function customEntries(?string $customType = null): array
    {
        $found = [];

        // Read off the branch being talked on, not off a list of its own: a note written on
        // a branch that was abandoned is not a note about this conversation, and a hook
        // reconstructing its state from it would rebuild something that was undone.
        foreach ($this->pathTo($this->leaf) as $id) {
            $entry = $this->entries[$id]['message'];

            if ($entry instanceof CustomEntry && ($customType === null || $entry->customType === $customType)) {
                $found[] = $entry;
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $taken
     */
    private static function newId(array $taken): string
    {
        // Eight characters off the front of a UUID, as upstream's `generateId()` does.
        // Short enough to read in a file and long enough that the retry almost never runs.
        do {
            $id = substr(self::uuid(), 0, 8);
        } while (isset($taken[$id]));

        return $id;
    }

    /**
     * Whether there is now enough here to be worth a file.
     *
     * The first assistant message is the line: before it, nothing has been answered and
     * the session is someone who opened pig and changed their mind.
     */
    private function worthKeeping(mixed $message): bool
    {
        return $message instanceof AssistantMessage;
    }

    /** @param array<string, mixed> $entry */
    private function write(array $entry): void
    {
        if ($this->preview) {
            return;
        }

        $lines = '';

        if (!$this->started) {
            // Everything before the first assistant message was held back; it goes out
            // now, in front, so the file reads in the order it happened.
            // Everything held back so far, in the order it was appended and with the ids
            // and parents it was given — so the tree in memory is the tree the file
            // describes. In order because that is the order it happened: notes and messages
            // go through one `append()` now, so there is nothing left to interleave.
            $lines .= $this->prologue(array_slice($this->entries, 0, -1, true));
            $this->started = true;
        }

        $lines .= self::line($entry);

        $this->appendLines($lines);
    }

    /**
     * The header line, then $entries as they stand — what the file opens with.
     *
     * @param array<string, array{message: mixed, parent: string|null, timestamp: ?string}> $entries
     */
    private function prologue(array $entries): string
    {
        $lines = self::line($this->header());

        foreach ($entries as $id => $entry) {
            // Cast, because PHP turns an array key that looks like an integer into one:
            // an id is eight hex characters and about one in forty is all digits, so
            // `"12345678"` comes back out of this loop as `12345678`. See docs/dev/traps/runtime.md.
            $encoded = SessionEntries::encode($entry['message'], (string) $id, $entry['parent'], $entry['timestamp']);

            if ($encoded !== null) {
                $lines .= self::line($encoded);
            }
        }

        return $lines;
    }

    private function appendLines(string $lines): void
    {
        self::sessionStore()->append($this->path, $lines);
    }

    /** @param array<string, mixed> $entry */
    private static function line(array $entry): string
    {
        return json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    }

    // ---- finding one again --------------------------------------------------------------

    /**
     * Upstream's `sessionDir` (`--session-dir`): one directory for every session, in place of one
     * per project. pi's files' own setting, kept by `JsonlSessionStore`; see its `useSessionDir()`.
     */
    public static function useSessionDir(?string $dir): void
    {
        JsonlSessionStore::useSessionDir($dir);
    }

    public static function sessionDir(): ?string
    {
        return JsonlSessionStore::sessionDir();
    }

    /** Where $cwd's session files live — `JsonlSessionStore::directory()`. */
    public static function directory(string $cwd, ?string $home = null): string
    {
        return JsonlSessionStore::directory($cwd, $home);
    }

    /** pi's directory name for a working directory — `JsonlSessionStore::slug()`. */
    public static function slug(string $cwd): string
    {
        return JsonlSessionStore::slug($cwd);
    }


    /** The session's header, decoded, or null when its first line is not one. */
    private static function storedHeader(string $path): ?array
    {
        $line = self::sessionStore()->firstLine($path);
        $header = $line === null ? null : json_decode($line, true);

        return is_array($header) ? $header : null;
    }

    /** Upstream's `sessionCwdMatches()`: whether the session's header names $cwd. */
    private static function namesCwd(string $path, string $cwd): bool
    {
        $header = self::storedHeader($path);
        $named = $header !== null && is_string($header['cwd'] ?? null) ? $header['cwd'] : '';

        return $named !== '' && (realpath($named) ?: $named) === (realpath($cwd) ?: $cwd);
    }

    /**
     * $paths that are still there, newest first by when each was last written to, the name breaking
     * a tie — the order every listing here uses.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private static function newestFirst(array $paths): array
    {
        $store = self::sessionStore();
        $times = [];

        foreach ($paths as $path) {
            $time = $store->modifiedAt($path);

            if ($time !== null) {
                $times[$path] = $time;
            }
        }

        return self::sortByTime($times);
    }

    /** @param array<string, int> $times @return list<string> */
    private static function sortByTime(array $times): array
    {
        $paths = array_map('strval', array_keys($times));

        usort(
            $paths,
            static fn (string $a, string $b): int
                => [$times[$b], basename($b)] <=> [$times[$a], basename($a)],
        );

        return $paths;
    }

    /** @return list<string> Newest first, by last activity rather than creation time. */
    private static function projectPaths(string $cwd): array
    {
        $store = self::sessionStore();
        [$paths, $filter] = $store->candidates($cwd);
        if ($store instanceof SqlSessionStore) {
            // Already ordered by updated_at and location; avoid a query per timestamp.
            return $paths;
        }
        if ($filter) {
            $paths = array_values(array_filter($paths, static fn (string $path): bool => self::namesCwd($path, $cwd)));
        }

        // The filename only records when the session started. Resume Monday's
        // conversation on Wednesday and it must come before Tuesday's.
        return self::newestFirst($paths);
    }

    /**
     * The sessions for $cwd, newest first.
     *
     * @return list<SessionInfo>
     */
    public static function listFor(string $cwd, ?\Closure $checkpoint = null): array
    {
        $paths = self::projectPaths($cwd);
        $sessions = [];

        foreach (array_slice($paths, 0, self::LISTED) as $path) {
            $info = self::describe($path, $checkpoint);

            if ($info !== null) {
                $sessions[] = $info;
            }
        }

        return $sessions;
    }

    /**
     * Every conversation pig can see, newest first by when it was last written to, across every project.
     *
     * `listFor()` answers for one directory; the web sidebar lists conversations the way a chat app
     * does, with no directory to choose first. Only the rows in the window are described, so a long
     * history costs a stat per file and one read per row shown.
     *
     * `$glance` describes each row with `glance()` instead: the name and the opening, without the
     * count and the words to search, which are the parts that cost reading the whole file.
     *
     * @return array{0: list<SessionInfo>, 1: int} the rows, and how many files there are altogether
     */
    public static function listAll(int $limit, int $offset = 0, bool $glance = false, ?\Closure $checkpoint = null): array
    {
        $store = self::sessionStore();
        if ($store instanceof SqlSessionStore && $limit >= 0 && $offset >= 0) {
            [$paths, $total] = $store->page($limit, $offset);
        } else {
            $paths = self::everyFile();
            $total = count($paths);
            $paths = array_slice($paths, $offset, $limit);
        }
        $sessions = [];

        foreach ($paths as $path) {
            $info = $glance ? self::glance($path, $checkpoint) : self::describe($path, $checkpoint);

            if ($info !== null) {
                $sessions[] = $info;
            }
        }

        return [$sessions, $total];
    }

    /**
     * The conversations across every project that match $query, best match first.
     *
     * `SessionList`'s search over `SessionInfo::$text`, with the label in front of it so a name
     * given with `/name` is found too. Every file is described, which is the cost of searching a
     * phrase from the middle of a conversation.
     *
     * @return list<SessionInfo>
     */
    public static function searchAll(
        string $query,
        int $limit,
        ?\Closure $checkpoint = null,
        ?JsonlSearchIndex $index = null,
    ): array {
        $sessions = [];
        $store = self::sessionStore();
        $sqlite = $store instanceof SqlSessionStore && $store->indexed();
        $paths = self::everyFile();
        if ($sqlite && strlen($query) > 2 && $query[0] === '"' && str_ends_with($query, '"')) {
            $hits = $store->literalMatches(substr($query, 1, -1), $checkpoint);
            foreach ($paths as $path) {
                if (count($sessions) >= $limit) {
                    break;
                }
                if (isset($hits[$path]) && ($info = self::describe($path, $checkpoint)) !== null) {
                    $sessions[] = $info;
                }
            }

            return $sessions;
        }
        $index?->retain($paths);

        foreach ($paths as $path) {
            $info = $index === null ? self::describe($path, $checkpoint) : $index->describe($path);

            if ($info !== null) {
                $sessions[] = $info;
            }
        }

        $matched = Fuzzy::filter($sessions, $query, static function (SessionInfo $s) use ($checkpoint): string {
            $checkpoint?->__invoke();
            return $s->opening . ' ' . $s->text;
        });

        // Subsequence matches, swapped digits and stable ties are part of the picker
        // contract. A trigram prefilter would drop them. Fill remaining places with
        // literal hits beyond the preview, still newest first and once per session.
        if ($sqlite && count($matched) < $limit && count($matched) < count($sessions)) {
            $literal = $store->literalMatches(trim($query), $checkpoint);
            foreach ($matched as $info) {
                unset($literal[$info->path]);
            }
            foreach ($sessions as $info) {
                if (isset($literal[$info->path])) {
                    $matched[] = $info;
                    if (count($matched) === $limit) {
                        break;
                    }
                }
            }
        }

        return array_slice($matched, 0, $limit);
    }

    /**
     * Every session file under pig's and pi's `sessions/` (or the one `--session-dir` names), newest
     * first by mtime, the name breaking a tie — `listFor()`'s order.
     *
     * @return list<string>
     */
    private static function everyFile(): array
    {
        $store = self::sessionStore();
        return $store instanceof SqlSessionStore
            ? self::sortByTime($store->modificationTimes())
            : self::newestFirst($store->every());
    }

    /**
     * Find the path to the newest session file for $cwd by mtime without parsing full file bodies.
     * Matches upstream pi's findMostRecentSession().
     */
    public static function latestPathFor(string $cwd): ?string
    {
        foreach (self::projectPaths($cwd) as $path) {
            if ((self::storedHeader($path)['type'] ?? null) === 'session') {
                return $path;
            }
        }

        return null;
    }

    public static function latestFor(string $cwd): ?SessionInfo
    {
        $path = self::latestPathFor($cwd);

        return $path !== null ? self::describe($path) : null;
    }

    /**
     * Find a session file by its exact ID, prefix, or path.
     *
     * Matches upstream pi's resolveSessionPath():
     * 1. Direct path: if it contains a slash or ends in .jsonl, resolve as a file path.
     * 2. Local exact or prefix match: search the project's session directory in pig and pi.
     * 3. Global match: search all projects' session directories in pig and pi.
     */
    public static function find(string $cwd, string $sessionArg): ?string
    {
        return self::locate($cwd, $sessionArg)?->path;
    }

    /**
     * `find()`, and whether the match belongs to another project — upstream's `ResolvedSession`
     * with its `global` case, which is what `--session` needs to offer a fork into this one
     * rather than opening a conversation whose working directory is somewhere else.
     *
     * A path that was typed is never "another project's": somebody who names the file has said
     * which one they mean. Only an id found by the global search is, and only when its header
     * names a different directory.
     */
    public static function locate(string $cwd, string $sessionArg): ?FoundSession
    {
        $path = self::search($cwd, $sessionArg, $global);

        if ($path === null) {
            return null;
        }

        $elsewhere = $global && !self::namesCwd($path, $cwd) ? self::headerCwd($path) : null;

        return new FoundSession($path, $elsewhere);
    }

    /** The `cwd` a session's header names, or null when it names none. */
    private static function headerCwd(string $path): ?string
    {
        $header = self::storedHeader($path);

        return $header !== null && is_string($header['cwd'] ?? null) && $header['cwd'] !== '' ? $header['cwd'] : null;
    }

    /** `find()`'s search; `$global` says whether the match came from the all-projects pass. */
    private static function search(string $cwd, string $sessionArg, ?bool &$global = false): ?string
    {
        $global = false;
        $sessionArg = trim($sessionArg);

        if ($sessionArg === '') {
            return null;
        }

        // A location as typed, then this project's sessions by exact id and by id prefix.
        $local = self::sessionStore()->findLocal($cwd, $sessionArg);

        if ($local !== null) {
            return $local;
        }

        // A path or file name that names nothing is not an id to look for further.
        if (str_contains($sessionArg, '/') || str_contains($sessionArg, '\\')) {
            return null;
        }

        // Search through recent session entries in case of custom or migrated filenames
        foreach (self::listFor($cwd) as $session) {
            if ($session->id === $sessionArg || str_starts_with($session->id, $sessionArg)) {
                return $session->path;
            }
        }

        // Every project's sessions.
        $global = true;

        return self::sessionStore()->findGlobal($sessionArg);
    }

    /**
     * Upstream's `SessionManager.findById()`: the project's session with exactly this id, or null —
     * no prefix match and no other project's, which is what `--session-id` means by "this project's
     * session". Every candidate's header is read, not `listFor()`'s newest thirty, and a
     * `sessionDir` shared by projects keeps only the files naming this one, as `listFor()` does.
     */
    public static function findById(string $cwd, string $id): ?string
    {
        [$paths, $filter] = self::sessionStore()->candidates($cwd);

        foreach ($paths as $path) {
            if ((self::storedHeader($path)['id'] ?? null) === $id && (!$filter || self::namesCwd($path, $cwd))) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Enough about a file to choose it from a list, without decoding every message.
     *
     * The first thing the person said is the label, because that is how anyone
     * remembers a conversation — not by its id or the time it started.
     */
    private static function describe(string $path, ?\Closure $checkpoint = null): ?SessionInfo
    {
        $store = self::sessionStore();
        if ($store instanceof SqlSessionStore && $store->indexed()) {
            return $store->description($path, $checkpoint);
        }
        $lines = $store->lines($path);
        if ($lines === null) {
            return null;
        }

        $header = null;
        $summary = new SessionSummary();
        $said = [];
        $bytes = 0;
        foreach ($lines as $line) {
            $checkpoint?->__invoke();
            if ($header === null) {
                $header = json_decode(trim($line), true);
                if (!is_array($header) || ($header['type'] ?? null) !== 'session') {
                    return null;
                }
                continue;
            }
            $part = $summary->consume($line, $bytes < SessionSummary::PREVIEW_BYTES);
            if ($part !== null) {
                $said[] = $part[1];
                $bytes += strlen($part[1]);
            }
        }

        return $header === null ? null : $summary->info($path, $header, implode(' ', $said), $store->modifiedAt($path) ?? 0);
    }

    /**
     * A session file as a list that only shows it needs it: its header, the first thing the person
     * said and the name it was last given — read from the two ends, not the whole file.
     *
     * `describe()` decodes every line for a message count and the words to search. For the web
     * sidebar that was the newest thirty conversations read through on every page load — 108MB on
     * the developer's machine, one session of it 63MB of screenshots — on the one thread that also
     * answers the page's WebSocket, so opening a conversation waited behind it. The opening is near
     * the top: lines are read until the first user message, and a long line that is not one is not
     * decoded. The name can be anywhere, the last one counts, so the file is searched backwards, as
     * bytes, for the last `session_info` entry, and only that line is decoded. `messages` is 0 and
     * `text` empty: nothing that glances needs them.
     */
    public static function glance(string $path, ?\Closure $checkpoint = null): ?SessionInfo
    {
        $store = self::sessionStore();
        $lines = $store->lines($path);

        if ($lines === null) {
            return null;
        }

        $header = null;
        $opening = '';

        foreach ($lines as $line) {
            $checkpoint?->__invoke();
            if ($header === null) {
                $header = json_decode(trim($line), true);

                if (!is_array($header) || ($header['type'] ?? null) !== 'session') {
                    return null;
                }

                continue;
            }

            // Every entry starts with its type, and a message with its role soon after; a
            // screenshot several megabytes long is told from a prompt without decoding it.
            $head = substr($line, 0, 200);
            if (!str_starts_with($head, '{"type":"message"') || !str_contains($head, '"role":"user"')) {
                continue;
            }

            $entry = json_decode($line, true);
            if (is_array($entry) && is_array($entry['message'] ?? null)) {
                $opening = SessionSummary::opening($entry['message']);
                if ($opening !== '') {
                    break;
                }
            }
        }

        if ($header === null) {
            return null;
        }

        $name = self::lastSessionName($path, $checkpoint);

        return new SessionInfo(
            $path,
            (string) ($header['id'] ?? ''),
            (string) ($header['cwd'] ?? ''),
            SessionEntries::millis($header['timestamp'] ?? null),
            0,
            $name ?? ($opening === '' ? 'a conversation' : $opening),
            '',
            $name,
            is_string($header['parentSession'] ?? null) && $header['parentSession'] !== '' ? $header['parentSession'] : null,
            $store->modifiedAt($path) ?? 0,
        );
    }

    /**
     * The name of the last `session_info` entry in the session, read from the end
     * (`SessionStore::linesFromEnd()`) — the last one is the name in force, and a name given with
     * `/name` is usually near the end.
     */
    private static function lastSessionName(string $path, ?\Closure $checkpoint = null): ?string
    {
        $store = self::sessionStore();
        $lines = $store instanceof SqlSessionStore ? $store->linesFromEnd($path, namesOnly: true) : $store->linesFromEnd($path);
        foreach ($lines as $line) {
            $checkpoint?->__invoke();
            if (!str_starts_with($line, '{"type":"session_info"')) {
                continue;
            }

            $entry = json_decode(trim($line), true);
            $name = is_array($entry) && is_string($entry['name'] ?? null) ? self::cleanSessionName($entry['name']) : null;

            // `describe()`'s rule: a name that cleans to nothing, or a line too broken to read,
            // leaves the one before it in force.
            if ($name !== null) {
                return $name;
            }
        }

        return null;
    }

    /**
     * One session file as a list describes it, or null when it is not one — what the picker reads
     * back after renaming a row, so the row shows the name the file now holds.
     */
    public static function info(string $path): ?SessionInfo
    {
        return self::describe($path);
    }
}

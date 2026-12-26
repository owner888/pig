<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

use Closure;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Model;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\SystemMessage;
use Pig\Ai\TextContent;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\Async\Async;
use Pig\CodingAgent\Logger;
use Throwable;

/**
 * Turn-end background memory extraction, ported from Claude Code's `extractMemories.ts`.
 *
 * Runs asynchronously after a prompt settles when the main agent did not write to memory itself:
 * - Skip only the turns the main agent saved. Retain earlier unsaved turns in the batch.
 * - Coalescing: if an extraction is already running, stashes the latest context snapshot and runs
 *   one trailing pass after the current extraction finishes.
 * - Isolation over prefix reuse: only send pending turns with a fresh worker system prompt.
 *   The parent transcript may include messages from a disabled period.
 */
final class MemoryExtractor
{
    public const int MAX_TURNS = 5;
    public const int BATCH_TURNS = 3;

    /** Direct memory requests and explicit corrections bypass ordinary batching. */
    public static function isExplicit(string $query): bool
    {
        return preg_match('/我(?:通常|平时|一直|主要|偏好|更喜欢|习惯)|\bI (?:prefer|usually|mostly)\b|记住|记一下|记下来|记到|记入|存入记忆|保存.*记忆|忘掉|忘记|删除.*记忆|以后|下次|不要再|\\b(?:remember|forget|always|never|stop|from now on|next time)\\b/iu', $query) === 1;
    }

    /** Last model-visible message processed (UserMessage|AssistantMessage). */
    private ?object $lastCursor = null;
    /** Scheduling clears the turn counter, but only advancing the cursor finishes a batch. */
    private bool $unfinished = false;
    /** @var array<string, true> Path fingerprints, never deleted topic names or contents. */
    private array $excluded = [];

    public function excludeDeletedTopic(string $path): void
    {
        $this->cancel();
        $this->excluded[MemoryPaths::topicKey($path)] = true;
    }

    /** @return list<string> */
    public function excludedTopics(): array
    {
        return array_keys($this->excluded);
    }

    private ?MemoryWorker $worker = null;

    public function __construct(private readonly ?MemoryActivity $activity = null)
    {
    }

    public function running(): bool
    {
        return $this->worker !== null;
    }

    public function hasUnfinishedBatch(): bool
    {
        return $this->unfinished;
    }

    public function cancel(): void
    {
        $this->pending = null;
        if ($this->worker !== null) {
            $this->activity?->record('Extraction', 'Cancelled');
            $this->worker->cancel();
        }
        $this->worker = null;
    }

    /** @var array{cwd: string, model: Model, apiKey: ?string, messages: list<mixed>, stream: Closure, buildOptions: Closure, recordUsage: Closure, home: ?string, onWritten: ?Closure}|null */
    private ?array $pending = null;

    /**
     * Count model-visible messages (`UserMessage` / `AssistantMessage`) strictly after `$cursor`.
     * Falls back to counting all visible messages when `$cursor` is no longer present (e.g. after
     * compaction or branch switch).
     *
     * @param list<mixed> $messages
     */
    public static function countVisibleMessagesSince(array $messages, ?object $cursor): int
    {
        $visible = self::visibleMessages($messages);

        if ($cursor === null) {
            return count($visible);
        }

        $found = false;
        $count = 0;

        foreach ($visible as $message) {
            if (!$found) {
                if ($message === $cursor) {
                    $found = true;
                }

                continue;
            }

            $count++;
        }

        return $found ? $count : count($visible);
    }

    /** @param list<mixed> $messages */
    public static function hasMemoryWritesSince(
        array $messages,
        ?object $cursor,
        string $cwd,
        ?string $home = null,
    ): bool {
        $index = $cursor === null ? false : array_search($cursor, $messages, true);
        $recent = $index === false ? $messages : array_slice($messages, $index + 1);

        return MemoryWorker::writtenPaths($recent, $cwd, $home) !== [];
    }

    /**
     * The cursor is a data boundary, not just a hint for the extraction prompt. A lost
     * cursor after compaction must never expand the window to the previous conversation.
     *
     * @param list<mixed> $messages
     * @return list<mixed>
     */
    private function pendingMessages(array $messages): array
    {
        if ($this->lastCursor === null) {
            return $messages;
        }
        $index = array_search($this->lastCursor, $messages, true);

        return $index === false ? [] : array_slice($messages, $index + 1);
    }

    /**
     * Start at a user turn, never at an orphaned tool result. Parent system patches,
     * summaries and attachments may repeat earlier content, so do not forward them.
     *
     * @param list<mixed> $messages
     * @return list<UserMessage|AssistantMessage|ToolResultMessage>
     */
    private function unsavedTurns(array $messages, string $cwd, ?string $home): array
    {
        $kept = [];
        $turn = [];
        $pending = $this->pendingMessages($messages);
        $end = count($pending);
        for ($i = 0; $i <= $end; $i++) {
            if ($i === $end || $pending[$i] instanceof UserMessage) {
                if ($turn !== [] && !self::hasMemoryWritesSince($turn, null, $cwd, $home)) {
                    array_push($kept, ...$turn);
                }
                if ($i === $end) {
                    break;
                }
                $turn = [$pending[$i]];
            } elseif ($turn !== [] && ($pending[$i] instanceof AssistantMessage || $pending[$i] instanceof ToolResultMessage)) {
                $turn[] = $pending[$i];
            }
        }

        return $kept;
    }

    /**
     * Manual /dream is delivered as a user message, including on resume. Drop its whole
     * exchange from the extraction fork, not just the prompt, and preserve system patches.
     * Use the same projection for checkpoint counts and cursor identity.
     *
     * @param list<mixed> $messages
     * @return list<mixed>
     */
    private static function withoutDreams(array $messages): array
    {
        $dream = false;
        $changed = false;
        foreach ($messages as $index => $message) {
            if ($message instanceof UserMessage) {
                $first = $message->content[0] ?? null;
                $dream = $first instanceof TextContent
                    && str_starts_with($first->text, MemoryPrompt::CONSOLIDATION_INTRO . "\n\n");
            }
            if ($dream && !$message instanceof SystemMessage) {
                unset($messages[$index]);
                $changed = true;
            }
        }

        return $changed ? array_values($messages) : $messages;
    }

    /** @param list<mixed> $messages */
    public function pendingCount(array $messages): int
    {
        return self::countVisibleMessagesSince($this->pendingMessages(self::withoutDreams($messages)), null);
    }

    /** Only rewind a known unfinished suffix of this same saved branch. */
    public function resumeBatch(array $messages, int $count, mixed $excluded = []): bool
    {
        $visible = self::visibleMessages(self::withoutDreams($messages));
        $at = count($visible) - $count;
        if ($count <= 0 || $at < 0 || !is_array($excluded)) {
            return false;
        }
        foreach ($excluded as $key) {
            if (!is_string($key) || preg_match('/^[0-9a-f]{64}$/D', $key) !== 1) {
                return false;
            }
        }
        $this->excluded = array_fill_keys($excluded, true);
        $this->lastCursor = $at === 0 ? null : $visible[$at - 1];

        return true;
    }

    /** Start from the live branch, never re-extract a resumed or previously disabled period. */
    public function reset(array $messages): void
    {
        $this->cancel();
        $this->advance(self::lastVisibleMessage(self::withoutDreams($messages)));
    }

    private function advance(?object $cursor): void
    {
        $this->lastCursor = $cursor;
        $this->unfinished = false;
        $this->excluded = [];
    }

    /**
     * Trigger background memory extraction for `$messages`.
     * Returns true when a background extraction was spawned (or stashed as a trailing run).
     *
     * @param list<mixed> $messages
     * @param Closure(Model, TranscriptContext, SimpleStreamOptions): \Pig\Ai\Utils\AssistantMessageEventStream $stream
     * @param Closure(Model, SimpleStreamOptions): SimpleStreamOptions $buildOptions
     * @param Closure(string, string, Usage): void $recordUsage
     * @param Closure(list<string>): void|null $onWritten
     */
    public function maybeRun(
        string $cwd,
        Model $model,
        ?string $apiKey,
        array $messages,
        Closure $stream,
        Closure $buildOptions,
        Closure $recordUsage,
        ?string $home = null,
        ?Closure $onWritten = null,
    ): bool {
        $params = [
            'cwd' => $cwd,
            'model' => $model,
            'apiKey' => $apiKey,
            'messages' => $messages,
            'stream' => $stream,
            'buildOptions' => $buildOptions,
            'recordUsage' => $recordUsage,
            'home' => $home,
            'onWritten' => $onWritten,
        ];

        if ($this->running()) {
            $this->pending = $params;

            return true;
        }

        $messages = self::withoutDreams($messages);
        $params['cursor'] = self::lastVisibleMessage($messages);
        $params['messages'] = $this->unsavedTurns($messages, $cwd, $home);
        $count = self::countVisibleMessagesSince($params['messages'], null);
        if ($count === 0) {
            $this->activity?->record('Extraction', 'Skipped', 'no unsaved turns');
            $this->advance($params['cursor']);

            return false;
        }

        $this->unfinished = true;
        // The batch predates the worker: another session may have deleted a topic
        // between the first eligible message and this dispatch.
        $since = $params['messages'][0]->timestamp;
        $worker = $this->worker = new MemoryWorker($since, $this->excluded);
        Async::spawn(function () use ($worker, $count, $params): void {
            try {
                if (!$worker->cancelled()) {
                    $this->extract($worker, $count, $params);
                    if (!$worker->cancelled()) {
                        $this->activity?->record('Extraction', 'Succeeded');
                    }
                }
            } catch (Throwable $error) {
                if (!$worker->cancelled()) {
                    $this->activity?->record('Extraction', 'Failed', $worker->failureStage());
                }
                // Do not move the cursor past a failed write or an incomplete model response.
                Logger::debug('MemoryExtractor failed', ['error' => $error->getMessage()]);
            } finally {
                // A previous session's worker cannot clear or start its replacement's work.
                if ($this->worker === $worker) {
                    $this->worker = null;
                    $next = $this->pending;
                    $this->pending = null;
                    if ($next !== null) {
                        $this->maybeRun(...$next);
                    }
                }
            }
        });

        return true;
    }

    private function extract(MemoryWorker $worker, int $count, array $params): void
    {
        $cwd = $params['cwd'];
        $home = $params['home'];
        $global = MemoryPaths::globalDir($home);
        $project = MemoryPaths::projectDir($cwd, $home);
        MemoryPaths::ensureDir($global);
        if ($project !== null) {
            MemoryPaths::ensureDir($project);
        }

        $prompt = static fn () => MemoryPrompt::buildExtractPrompt(
            $count,
            $global,
            $project,
            self::buildExistingManifest($global, $project),
            MemoryWorker::TOOLS,
        );
        $written = $worker->run(
            $cwd,
            $params['model'],
            $params['apiKey'],
            $params['messages'],
            $prompt,
            self::MAX_TURNS,
            $params['stream'],
            $params['buildOptions'],
            $params['recordUsage'],
            $home,
        );

        $this->advance($params['cursor']);
        if ($written !== [] && $params['onWritten'] !== null) {
            ($params['onWritten'])($written);
        }
    }

    private static function buildExistingManifest(string $globalDir, ?string $projectDir): string
    {
        if ($projectDir === null) {
            return MemoryStore::formatManifest(MemoryStore::scanFiles($globalDir));
        }

        $parts = [];
        $globalManifest = MemoryStore::formatManifest(MemoryStore::scanFiles($globalDir, 'global'));
        $projectManifest = MemoryStore::formatManifest(MemoryStore::scanFiles($projectDir, 'project'));

        if ($globalManifest !== '') {
            $parts[] = "### Global memories ({$globalDir})\n{$globalManifest}";
        }

        if ($projectManifest !== '') {
            $parts[] = "### Project memories ({$projectDir})\n{$projectManifest}";
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param list<mixed> $messages
     * @return list<UserMessage|AssistantMessage>
     */
    private static function visibleMessages(array $messages): array
    {
        $visible = [];

        foreach ($messages as $message) {
            if ($message instanceof UserMessage || $message instanceof AssistantMessage) {
                $visible[] = $message;
            }
        }

        return $visible;
    }

    /** @param list<mixed> $messages */
    private static function lastVisibleMessage(array $messages): ?object
    {
        $visible = self::visibleMessages($messages);

        return $visible === [] ? null : $visible[count($visible) - 1];
    }
}

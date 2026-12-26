<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

use Closure;
use Pig\Agent\Agent;
use Pig\Agent\AgentLoopTurnUpdate;
use Pig\Agent\AgentOptions;
use Pig\Agent\AgentTool;
use Pig\Agent\PrepareNextTurnContext;
use Pig\Agent\ThinkingLevel;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Model;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\StopReason;
use Pig\Ai\SystemMessage;
use Pig\Ai\Tool;
use Pig\Ai\ToolCall;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\Transcript;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Logger;
use Pig\CodingAgent\Prompt\SystemPrompt;
use Pig\CodingAgent\Tools\Paths;
use Pig\CodingAgent\Tools\ToolSet;
use Throwable;

/**
 * Turn-end background memory extraction, ported from Claude Code's `extractMemories.ts`.
 *
 * Runs asynchronously after a prompt settles when the main agent did not write to memory itself:
 * - Mutual exclusion: skips and advances cursor if the main agent already called `write`/`edit` on
 *   a memory path since the previous cursor.
 * - Coalescing: if an extraction is already running, stashes the latest context snapshot and runs
 *   one trailing pass after the current extraction finishes.
 * - Cache-friendly fork: seeds the subagent with the conversation's existing transcript prefix
 *   (including its system message) and enforces a hard 5-turn cap with `MemoryToolGuard`.
 */
final class MemoryExtractor
{
    public const int MAX_TURNS = 5;

    /** Last model-visible message processed (UserMessage|AssistantMessage). */
    private ?object $lastCursor = null;

    private bool $inProgress = false;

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

    /**
     * Whether any assistant message after `$cursor` issued a `write` or `edit` tool call targeting
     * a path inside either memory directory.
     *
     * @param list<mixed> $messages
     */
    public static function hasMemoryWritesSince(
        array $messages,
        ?object $cursor,
        string $cwd,
        ?string $home = null,
    ): bool {
        $visible = self::visibleMessages($messages);
        $startIndex = 0;

        if ($cursor !== null) {
            foreach ($visible as $index => $message) {
                if ($message === $cursor) {
                    $startIndex = $index + 1;

                    break;
                }
            }
        }

        for ($i = $startIndex; $i < count($visible); $i++) {
            $message = $visible[$i];

            if (!$message instanceof AssistantMessage) {
                continue;
            }

            foreach ($message->content as $block) {
                if (!$block instanceof ToolCall || ($block->name !== 'write' && $block->name !== 'edit')) {
                    continue;
                }

                $path = $block->arguments['path'] ?? null;

                if (is_string($path) && $path !== '') {
                    $absolute = Paths::resolve($path, $cwd);

                    if (MemoryPaths::isWithinMemoryDir($absolute, $cwd, $home)) {
                        return true;
                    }
                }
            }
        }

        return false;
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

        if ($this->inProgress) {
            $this->pending = $params;

            return true;
        }

        $newMessageCount = self::countVisibleMessagesSince($messages, $this->lastCursor);

        if ($newMessageCount === 0) {
            return false;
        }

        // Mutual exclusion: main agent already wrote to memory this range.
        if (self::hasMemoryWritesSince($messages, $this->lastCursor, $cwd, $home)) {
            $this->lastCursor = self::lastVisibleMessage($messages);

            return false;
        }

        $this->inProgress = true;

        Async::spawn(function () use ($params): void {
            $this->runChain($params);
        });

        return true;
    }

    /**
     * @param array{cwd: string, model: Model, apiKey: ?string, messages: list<mixed>, stream: Closure, buildOptions: Closure, recordUsage: Closure, home: ?string, onWritten: ?Closure} $params
     */
    private function runChain(array $params): void
    {
        $current = $params;

        while ($current !== null) {
            try {
                $this->executeOne($current);
            } catch (Throwable $error) {
                // Best-effort: cursor stays put so the messages are reconsidered next turn.
                Logger::debug('MemoryExtractor failed', ['error' => $error->getMessage()]);
            }

            $next = $this->pending;
            $this->pending = null;

            if ($next === null) {
                $this->inProgress = false;

                return;
            }

            // Re-check mutual exclusion and message count relative to the updated cursor.
            if (self::countVisibleMessagesSince($next['messages'], $this->lastCursor) === 0) {
                $this->inProgress = false;

                return;
            }

            if (self::hasMemoryWritesSince($next['messages'], $this->lastCursor, $next['cwd'], $next['home'])) {
                $this->lastCursor = self::lastVisibleMessage($next['messages']);
                $this->inProgress = false;

                return;
            }

            $current = $next;
        }
    }

    /**
     * @param array{cwd: string, model: Model, apiKey: ?string, messages: list<mixed>, stream: Closure, buildOptions: Closure, recordUsage: Closure, home: ?string, onWritten: ?Closure} $params
     */
    private function executeOne(array $params): void
    {
        $cwd = $params['cwd'];
        $model = $params['model'];
        $apiKey = $params['apiKey'];
        $messages = $params['messages'];
        $stream = $params['stream'];
        $buildOptions = $params['buildOptions'];
        $recordUsage = $params['recordUsage'];
        $home = $params['home'];
        $onWritten = $params['onWritten'];

        $newMessageCount = self::countVisibleMessagesSince($messages, $this->lastCursor);

        if ($newMessageCount === 0) {
            return;
        }

        $globalDir = MemoryPaths::globalDir($home);
        $projectDir = MemoryPaths::projectDir($cwd, $home);
        MemoryPaths::ensureDir($globalDir);

        if ($projectDir !== null) {
            MemoryPaths::ensureDir($projectDir);
        }

        $existingMemories = self::buildExistingManifest($globalDir, $projectDir);
        $toolNames = ['read', 'bash', 'edit', 'write'];
        $tools = MemoryToolGuard::wrap(ToolSet::create($cwd, $toolNames), $cwd, $home);

        $turns = 0;
        $agent = null;
        $agent = new Agent(new AgentOptions(
            apiKey: $apiKey,
            convertToLlm: CodingAgent::toLlm(...),
            streamFn: static function (Model $m, TranscriptContext $context, SimpleStreamOptions $options) use ($stream, $buildOptions, $apiKey): \Pig\Ai\Utils\AssistantMessageEventStream {
                $opts = $buildOptions($m, new SimpleStreamOptions(
                    maxTokens: $options->maxTokens,
                    apiKey: $options->apiKey ?? $apiKey,
                    signal: $options->signal,
                    maxRetries: 0,
                ));

                return $stream($m, $context, $opts);
            },
            prepareNextTurnWithContext: static function (PrepareNextTurnContext $turn, ?AbortSignal $signal) use (&$turns, &$agent): ?AgentLoopTurnUpdate {
                $turns++;

                if ($turns >= self::MAX_TURNS && $agent instanceof Agent) {
                    $agent->abort();
                }

                return null;
            },
        ));

        $agent->setModel($model);
        $agent->setThinkingLevel(ThinkingLevel::Off);
        $agent->setTools($tools);

        // Seed with the parent transcript prefix (preserving leading SystemMessage for cache hits),
        // or synthesize a minimal system prompt if the caller has none.
        $hasSystem = false;
        foreach ($messages as $m) {
            if ($m instanceof SystemMessage) {
                $hasSystem = true;

                break;
            }
        }

        $seed = $hasSystem
            ? $messages
            : [
                new SystemMessage(
                    '',
                    SystemPrompt::sections($cwd, $toolNames, contextFiles: [], memory: MemoryPrompt::build($cwd, $toolNames, $home)),
                    array_map(static fn (AgentTool $tool): Tool => Transcript::toToolDeclaration($tool->definition()), $tools),
                    null,
                    0,
                ),
                ...$messages,
            ];

        $startOffset = count($seed);
        $agent->replaceMessages($seed);

        $prompt = MemoryPrompt::buildExtractPrompt($newMessageCount, $globalDir, $projectDir, $existingMemories, $toolNames);
        $agent->prompt($prompt);

        $failed = false;
        $writtenPaths = [];

        foreach (array_slice($agent->state->messages, $startOffset) as $message) {
            if (!$message instanceof AssistantMessage) {
                continue;
            }

            if ($message->stopReason === StopReason::Error) {
                $failed = true;

                continue;
            }

            if ($message->usage->totalTokens > 0 || $message->usage->input > 0 || $message->usage->output > 0) {
                $recordUsage($message->provider, $message->responseModel ?? $message->model, $message->usage);
            }

            foreach ($message->content as $block) {
                if ($block instanceof ToolCall && ($block->name === 'write' || $block->name === 'edit')) {
                    $path = $block->arguments['path'] ?? null;

                    if (is_string($path) && $path !== '') {
                        $writtenPaths[] = Paths::resolve($path, $cwd);
                    }
                }
            }
        }

        if ($failed) {
            throw new \RuntimeException('MemoryExtractor model request returned an error');
        }

        // Advance cursor only after a successful run.
        $this->lastCursor = self::lastVisibleMessage($messages);
        $writtenPaths = array_values(array_unique($writtenPaths));

        if ($writtenPaths !== [] && $onWritten !== null) {
            $onWritten($writtenPaths);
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

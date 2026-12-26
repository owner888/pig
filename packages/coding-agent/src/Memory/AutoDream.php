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
use Pig\Ai\TranscriptContext;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\Transcript;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Logger;
use Pig\CodingAgent\Prompt\SystemPrompt;
use Pig\CodingAgent\Session\JsonlSessionStore;
use Pig\CodingAgent\Tools\ToolSet;
use Throwable;

/**
 * Background memory consolidation (`autoDream`), ported from Claude Code's `autoDream.ts`.
 *
 * Fires after a prompt settles when all three gates pass (cheapest first):
 *   1. Time gate: hours since `lastConsolidatedAt >= minHours` (default 24h, one `stat`)
 *   2. Session gate: touched transcripts since `lastConsolidatedAt >= minSessions` (default 5,
 *      throttled to one scan every 10 minutes)
 *   3. Lock gate: `.consolidate-lock` acquired with our PID (prevents concurrent runs across
 *      processes; rolled back on failure)
 */
final class AutoDream
{
    public const int DEFAULT_MIN_HOURS = 24;

    public const int DEFAULT_MIN_SESSIONS = 5;

    /** Scan throttle when time-gate passes but session-gate does not yet. */
    public const int SESSION_SCAN_INTERVAL_SECONDS = 600;

    /** Hard turn cap for the background consolidation subagent. */
    public const int MAX_TURNS = 15;

    private int $lastSessionScanAt = 0;

    private bool $running = false;

    /**
     * Evaluate the gates and, when open, spawn the background consolidation agent.
     * Returns true if a consolidation run was spawned, false when skipped by any gate.
     *
     * @param Closure(Model, TranscriptContext, SimpleStreamOptions): \Pig\Ai\Utils\AssistantMessageEventStream $stream
     * @param Closure(Model, SimpleStreamOptions): SimpleStreamOptions $buildOptions
     * @param Closure(string, string, Usage): void $recordUsage
     * @param Closure(): void|null $onCompleted
     * @param Closure(): int|null $clock
     */
    public function maybeRun(
        string $cwd,
        Model $model,
        ?string $apiKey,
        ?string $currentSessionId,
        Closure $stream,
        Closure $buildOptions,
        Closure $recordUsage,
        int $minHours = self::DEFAULT_MIN_HOURS,
        int $minSessions = self::DEFAULT_MIN_SESSIONS,
        ?string $home = null,
        ?Closure $onCompleted = null,
        ?Closure $clock = null,
    ): bool {
        if ($this->running) {
            return false;
        }

        $now = $clock !== null ? $clock() : time();
        $globalDir = MemoryPaths::globalDir($home);
        $projectDir = MemoryPaths::projectDir($cwd, $home);
        $lockDir = $projectDir ?? $globalDir;

        // 1. Time gate (one stat).
        $lastAt = DreamLock::readLastConsolidatedAt($lockDir);
        $hoursSince = ($now - $lastAt) / 3600.0;

        if ($lastAt > 0 && $hoursSince < $minHours) {
            return false;
        }

        // 2. Scan throttle (when time gate passes before session gate is met).
        if ($this->lastSessionScanAt > 0 && ($now - $this->lastSessionScanAt) < self::SESSION_SCAN_INTERVAL_SECONDS) {
            return false;
        }
        $this->lastSessionScanAt = $now;

        // 3. Session gate.
        $transcriptDir = JsonlSessionStore::directory($cwd, $home);
        $sessionIds = DreamLock::listSessionsTouchedSince($transcriptDir, $lastAt, $currentSessionId);

        if (count($sessionIds) < $minSessions) {
            return false;
        }

        // 4. Lock gate.
        $priorMtime = DreamLock::tryAcquire($lockDir, $now);

        if ($priorMtime === null) {
            return false;
        }

        $this->running = true;

        Async::spawn(function () use (
            $cwd,
            $model,
            $apiKey,
            $stream,
            $buildOptions,
            $recordUsage,
            $globalDir,
            $projectDir,
            $lockDir,
            $transcriptDir,
            $sessionIds,
            $priorMtime,
            $home,
            $onCompleted,
        ): void {
            try {
                $this->runSubagent(
                    $cwd,
                    $model,
                    $apiKey,
                    $stream,
                    $buildOptions,
                    $recordUsage,
                    $globalDir,
                    $projectDir,
                    $transcriptDir,
                    $sessionIds,
                    $home,
                );

                if ($onCompleted !== null) {
                    $onCompleted();
                }
            } catch (Throwable $error) {
                DreamLock::rollback($lockDir, $priorMtime);
                Logger::debug('AutoDream consolidation failed', ['error' => $error->getMessage()]);
            } finally {
                $this->running = false;
            }
        });

        return true;
    }

    /**
     * Build the consolidation prompt for manual `/dream`, stamping the lock optimistically just as
     * Claude Code's `recordConsolidation()` does.
     */
    public static function buildManualPrompt(string $cwd, ?string $currentSessionId = null, ?string $home = null): string
    {
        $globalDir = MemoryPaths::globalDir($home);
        $projectDir = MemoryPaths::projectDir($cwd, $home);
        $lockDir = $projectDir ?? $globalDir;
        $lastAt = DreamLock::readLastConsolidatedAt($lockDir);
        $transcriptDir = JsonlSessionStore::directory($cwd, $home);
        $sessionIds = DreamLock::listSessionsTouchedSince($transcriptDir, $lastAt, $currentSessionId);

        DreamLock::recordConsolidation($lockDir);

        return MemoryPrompt::buildConsolidationPrompt($globalDir, $projectDir, $transcriptDir, $sessionIds, readOnlyBash: false);
    }

    /**
     * @param Closure(Model, TranscriptContext, SimpleStreamOptions): \Pig\Ai\Utils\AssistantMessageEventStream $stream
     * @param Closure(Model, SimpleStreamOptions): SimpleStreamOptions $buildOptions
     * @param Closure(string, string, Usage): void $recordUsage
     * @param list<string> $sessionIds
     */
    private function runSubagent(
        string $cwd,
        Model $model,
        ?string $apiKey,
        Closure $stream,
        Closure $buildOptions,
        Closure $recordUsage,
        string $globalDir,
        ?string $projectDir,
        string $transcriptDir,
        array $sessionIds,
        ?string $home,
    ): void {
        $toolNames = ['read', 'bash', 'edit', 'write'];
        $tools = MemoryToolGuard::wrap(ToolSet::create($cwd, $toolNames), $cwd, $home);
        $memorySection = MemoryPrompt::build($cwd, $toolNames, $home);
        $sections = SystemPrompt::sections($cwd, $toolNames, contextFiles: [], memory: $memorySection);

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
        $agent->replaceMessages([new SystemMessage(
            '',
            $sections,
            array_map(static fn (AgentTool $tool): Tool => Transcript::toToolDeclaration($tool->definition()), $tools),
            null,
            0,
        )]);

        $prompt = MemoryPrompt::buildConsolidationPrompt($globalDir, $projectDir, $transcriptDir, $sessionIds);
        $agent->prompt($prompt);

        $failed = false;

        foreach ($agent->state->messages as $message) {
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
        }

        if ($failed) {
            throw new \RuntimeException('AutoDream model request returned an error');
        }
    }
}

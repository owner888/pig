<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Memory;

use Closure;
use Pig\Ai\Model;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Usage;
use Pig\Async\Async;
use Pig\CodingAgent\Logger;
use Pig\CodingAgent\Session\JsonlSessionStore;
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

    private ?MemoryWorker $worker = null;
    private ?Closure $rollback = null;

    public function __construct(private readonly ?MemoryActivity $activity = null)
    {
    }

    public function running(): bool
    {
        return $this->worker !== null;
    }

    public function cancel(): void
    {
        if ($this->worker !== null) {
            $this->activity?->record('Consolidation', 'Cancelled');
            $this->worker->cancel();
        }
        $this->worker = null;
        $this->rollbackLock();
    }

    private function rollbackLock(): void
    {
        if ($this->rollback !== null) {
            ($this->rollback)();
            $this->rollback = null;
        }
    }

    /**
     * Evaluate the gates and, when open, spawn the background consolidation agent.
     * Returns true if a consolidation run was spawned, false when skipped by any gate.
     *
     * @param Closure(Model, TranscriptContext, SimpleStreamOptions): \Pig\Ai\Utils\AssistantMessageEventStream $stream
     * @param Closure(Model, SimpleStreamOptions): SimpleStreamOptions $buildOptions
     * @param Closure(string, string, Usage): void $recordUsage
     * @param Closure(list<string>): void|null $onCompleted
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
        if ($this->running()) {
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
            $this->activity?->record('Consolidation', 'Skipped', "less than {$minHours}h since last run");
            return false;
        }

        // 2. Scan throttle (when time gate passes before session gate is met).
        if ($this->lastSessionScanAt > 0 && ($now - $this->lastSessionScanAt) < self::SESSION_SCAN_INTERVAL_SECONDS) {
            $this->activity?->record('Consolidation', 'Skipped', 'recent session scan');
            return false;
        }
        $this->lastSessionScanAt = $now;

        // 3. Session gate.
        $transcriptDir = JsonlSessionStore::directory($cwd, $home);
        $sessionIds = DreamLock::listSessionsTouchedSince($transcriptDir, $lastAt, $currentSessionId);

        if (count($sessionIds) < $minSessions) {
            $this->activity?->record('Consolidation', 'Skipped', count($sessionIds) . "/$minSessions other sessions");
            return false;
        }

        // 4. Lock gate.
        $priorMtime = DreamLock::tryAcquire($lockDir, $now);

        if ($priorMtime === null) {
            $this->activity?->record('Consolidation', 'Skipped', 'consolidation lock busy');
            return false;
        }

        $worker = $this->worker = new MemoryWorker($lastAt * 1000);
        $this->rollback = static fn () => DreamLock::rollback($lockDir, $priorMtime);

        Async::spawn(function () use (
            $worker,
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
            $onCompleted,
        ): void {
            if ($worker->cancelled()) {
                return;
            }

            try {
                $written = $worker->run(
                    $cwd,
                    $model,
                    $apiKey,
                    [],
                    static fn () => MemoryPrompt::buildConsolidationPrompt($globalDir, $projectDir, $transcriptDir, $sessionIds),
                    self::MAX_TURNS,
                    $stream,
                    $buildOptions,
                    $recordUsage,
                    $home,
                );
                $this->rollback = null;
                $this->activity?->record('Consolidation', 'Succeeded');

                if ($onCompleted !== null) {
                    $onCompleted($written);
                }
            } catch (Throwable $error) {
                if ($this->worker === $worker) {
                    $this->activity?->record('Consolidation', 'Failed', $worker->failureStage());
                    $this->rollbackLock();
                    Logger::debug('AutoDream consolidation failed', ['error' => $error->getMessage()]);
                }
            } finally {
                if ($this->worker === $worker) {
                    $this->worker = null;
                }
            }
        });

        return true;
    }

    /** Unlike Claude Code, only count a manual run once the session reports success. */
    public static function buildManualPrompt(string $cwd, ?string $currentSessionId = null, ?string $home = null): string
    {
        $globalDir = MemoryPaths::globalDir($home);
        $projectDir = MemoryPaths::projectDir($cwd, $home);
        $lockDir = $projectDir ?? $globalDir;
        $lastAt = DreamLock::readLastConsolidatedAt($lockDir);
        $transcriptDir = JsonlSessionStore::directory($cwd, $home);
        $sessionIds = DreamLock::listSessionsTouchedSince($transcriptDir, $lastAt, $currentSessionId);

        return MemoryPrompt::buildConsolidationPrompt($globalDir, $projectDir, $transcriptDir, $sessionIds, readOnlyBash: false);
    }
}

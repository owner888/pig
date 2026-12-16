<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web\Pty;

use Closure;
use Pig\Async\Loop;

/**
 * PtyManager — Manages PTY sessions.
 *
 * Owned per conversation/client or shared across web sessions.
 * Matches upstream pi-web-ui terminal management semantics:
 * - Cap of 16 terminals including retained history; never evict a live shell
 * - Reconnect / tab switch scrollback re-emission
 * - Clean disposal on session teardown
 */
final class PtyManager
{
    private const MAX_TERMINALS = 16;

    /** @var array<string, PtyProcess> */
    private array $terminals = [];

    /** @var array<string, string> disconnected terminal id => expiry timer */
    private array $expiry = [];

    /**
     * @param Closure(string $terminalId, string $data): void $onOutput
     * @param Closure(string $terminalId, ?int $exitCode): void $onExit
     * @param Closure(string $terminalId): void $onRemove
     */
    public function __construct(
        private readonly ?Closure $onOutput = null,
        private readonly ?Closure $onExit = null,
        private readonly ?Closure $onRemove = null,
    ) {
    }

    public function create(
        string $id,
        string $cwd,
        int $cols = 80,
        int $rows = 24,
        ?string $command = null,
    ): PtyProcess {
        // If an existing terminal with this ID is already running, return it or restart
        if (isset($this->terminals[$id])) {
            $this->cancelExpiry($id);
            $existing = $this->terminals[$id];
            if ($existing->isRunning()) {
                $existing->resize($cols, $rows);
                return $existing;
            }
            $existing->kill();
            unset($this->terminals[$id]);
        }

        // Stopped shells still hold their replay window. Make room in creation order.
        if (count($this->terminals) >= self::MAX_TERMINALS) {
            foreach ($this->terminals as $term) {
                if (!$term->isRunning()) {
                    $this->kill($term->id);
                    break;
                }
            }

            // If still full, throw
            if (count($this->terminals) >= self::MAX_TERMINALS) {
                throw new \RuntimeException(sprintf('最多同时运行 %d 个终端实例', self::MAX_TERMINALS));
            }
        }

        $process = new PtyProcess(
            $id,
            $cwd,
            $cols,
            $rows,
            $command,
            onOutput: $this->onOutput,
            onExit: $this->onExit,
        );

        $this->terminals[$id] = $process;

        return $process;
    }

    /** Leave time for a suspended phone to come back, but not an abandoned shell forever. */
    public function detach(string $id, float $grace = 1800.0): void
    {
        // Once detached there is no slow receiver: keep reading into bounded history.
        $this->get($id)?->resumeOutput();
        if (isset($this->terminals[$id]) && !isset($this->expiry[$id])) {
            $this->expiry[$id] = Loop::get()->delay($grace, function () use ($id): void {
                unset($this->expiry[$id]);
                $this->kill($id);
            });
        }
    }

    public function attach(string $id): ?PtyProcess
    {
        $this->cancelExpiry($id);
        $term = $this->get($id);
        $term?->resumeOutput();
        return $term;
    }

    private function cancelExpiry(string $id): void
    {
        if (isset($this->expiry[$id])) {
            Loop::get()->cancel($this->expiry[$id]);
            unset($this->expiry[$id]);
        }
    }

    public function input(string $id, string $data): void
    {
        ($this->terminals[$id] ?? null)?->input($data);
    }

    public function resize(string $id, int $cols, int $rows): void
    {
        ($this->terminals[$id] ?? null)?->resize($cols, $rows);
    }

    public function kill(string $id): void
    {
        if (isset($this->terminals[$id])) {
            $this->cancelExpiry($id);
            $this->terminals[$id]->kill();
            unset($this->terminals[$id]);
            if ($this->onRemove !== null) {
                ($this->onRemove)($id);
            }
        }
    }

    public function get(string $id): ?PtyProcess
    {
        return $this->terminals[$id] ?? null;
    }

    /**
     * @return list<array{id: string, cwd: string, cols: int, rows: int, running: bool}>
     */
    public function list(): array
    {
        $result = [];
        foreach ($this->terminals as $t) {
            $result[] = [
                'id' => $t->id,
                'cwd' => $t->cwd,
                'cols' => $t->cols(),
                'rows' => $t->rows(),
                'running' => $t->isRunning(),
            ];
        }

        return $result;
    }

    public function dispose(): void
    {
        foreach ($this->terminals as $t) {
            $this->kill($t->id);
        }
    }
}

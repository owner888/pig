<?php

declare(strict_types=1);

namespace Pig\Async;

use Closure;

/**
 * Cooperative Fiber mutex.
 *
 * Serializes access to a critical section across concurrent Fibers without blocking the
 * event loop. Waiting Fibers suspend on a {@see Deferred} in FIFO order.
 */
final class Mutex
{
    private bool $locked = false;

    /** @var array<int, Deferred<null>> */
    private array $waiters = [];

    public function isLocked(): bool
    {
        return $this->locked;
    }

    /**
     * Acquire the lock, suspending the current Fiber if another Fiber holds it.
     *
     * @throws AbortError when $signal aborts while waiting
     */
    public function lock(?AbortSignal $signal = null): void
    {
        $signal?->throwIfAborted();

        if (!$this->locked) {
            $this->locked = true;
            return;
        }

        /** @var Deferred<null> $deferred */
        $deferred = new Deferred();
        $id = spl_object_id($deferred);
        $this->waiters[$id] = $deferred;

        $abortListener = null;
        if ($signal !== null) {
            $abortListener = $signal->onAbort(function (string $reason) use ($id, $deferred): void {
                unset($this->waiters[$id]);
                if (!$deferred->isComplete()) {
                    $deferred->error(new AbortError($reason));
                }
            });
        }

        try {
            $deferred->future->await();
        } finally {
            unset($this->waiters[$id]);
            if ($abortListener !== null && $signal !== null) {
                $signal->removeListener($abortListener);
            }
        }
    }

    /** Release the lock and wake the next waiting Fiber, if any. */
    public function unlock(): void
    {
        if (!$this->locked) {
            throw new AsyncError('Cannot unlock a Mutex that is not locked');
        }

        while ($this->waiters !== []) {
            $id = array_key_first($this->waiters);
            $next = $this->waiters[$id];
            unset($this->waiters[$id]);
            if (!$next->isComplete()) {
                // Transfer ownership directly to the woken Fiber.
                $next->complete(null);
                return;
            }
        }

        $this->locked = false;
    }

    /**
     * Run $fn while holding the lock, releasing it automatically on return or throw.
     *
     * @template T
     * @param Closure(): T $fn
     * @return T
     */
    public function synchronized(Closure $fn, ?AbortSignal $signal = null): mixed
    {
        $this->lock($signal);
        try {
            return $fn();
        } finally {
            $this->unlock();
        }
    }
}

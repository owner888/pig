<?php

declare(strict_types=1);

namespace Pig\Async;

/**
 * Go-style cooperative FIFO channel between Fibers.
 *
 * - `capacity === 0`: unbuffered rendezvous channel (push suspends until a receiver pops).
 * - `capacity > 0`: buffered channel with backpressure (push suspends when full, pop suspends when empty).
 *
 * @template T
 */
final class Channel
{
    /** @var list<T> */
    private array $buffer = [];

    /** @var array<int, Deferred<T|null>> */
    private array $receivers = [];

    /** @var array<int, array{0: T, 1: Deferred<null>}> */
    private array $senders = [];

    private bool $closed = false;

    public function __construct(
        private readonly int $capacity = 0,
    ) {
        if ($capacity < 0) {
            throw new AsyncError("Channel capacity must be >= 0, got {$capacity}");
        }
    }

    /**
     * Send a value into the channel, suspending if no receiver is waiting and the buffer is full.
     *
     * @param T $value
     * @throws AsyncError when the channel is closed
     * @throws AbortError when $signal aborts while waiting
     */
    public function push(mixed $value, ?AbortSignal $signal = null): void
    {
        if ($this->closed) {
            throw new AsyncError('Cannot push to a closed channel');
        }
        $signal?->throwIfAborted();

        while ($this->receivers !== []) {
            $id = array_key_first($this->receivers);
            $receiver = $this->receivers[$id];
            unset($this->receivers[$id]);
            if (!$receiver->isComplete()) {
                $receiver->complete($value);
                return;
            }
        }

        if (count($this->buffer) < $this->capacity) {
            $this->buffer[] = $value;
            return;
        }

        /** @var Deferred<null> $deferred */
        $deferred = new Deferred();
        $id = spl_object_id($deferred);
        $this->senders[$id] = [$value, $deferred];

        $abortListener = null;
        if ($signal !== null) {
            $abortListener = $signal->onAbort(function (string $reason) use ($id, $deferred): void {
                unset($this->senders[$id]);
                if (!$deferred->isComplete()) {
                    $deferred->error(new AbortError($reason));
                }
            });
        }

        try {
            $deferred->future->await();
        } finally {
            unset($this->senders[$id]);
            if ($abortListener !== null && $signal !== null) {
                $signal->removeListener($abortListener);
            }
        }
    }

    /**
     * Receive the next value from the channel, suspending if empty.
     * Returns null once the channel is closed and drained.
     *
     * @return T|null
     * @throws AbortError when $signal aborts while waiting
     */
    public function pop(?AbortSignal $signal = null): mixed
    {
        $signal?->throwIfAborted();

        if ($this->buffer !== []) {
            $value = array_shift($this->buffer);
            $this->promoteOneSenderToBuffer();
            return $value;
        }

        while ($this->senders !== []) {
            $id = array_key_first($this->senders);
            [$value, $sender] = $this->senders[$id];
            unset($this->senders[$id]);
            if (!$sender->isComplete()) {
                $sender->complete(null);
                return $value;
            }
        }

        if ($this->closed) {
            return null;
        }

        /** @var Deferred<T|null> $deferred */
        $deferred = new Deferred();
        $id = spl_object_id($deferred);
        $this->receivers[$id] = $deferred;

        $abortListener = null;
        if ($signal !== null) {
            $abortListener = $signal->onAbort(function (string $reason) use ($id, $deferred): void {
                unset($this->receivers[$id]);
                if (!$deferred->isComplete()) {
                    $deferred->error(new AbortError($reason));
                }
            });
        }

        try {
            return $deferred->future->await();
        } finally {
            unset($this->receivers[$id]);
            if ($abortListener !== null && $signal !== null) {
                $signal->removeListener($abortListener);
            }
        }
    }

    /** Close the channel: pending receivers receive null, pending senders receive AsyncError. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        $receivers = $this->receivers;
        $this->receivers = [];
        foreach ($receivers as $receiver) {
            if (!$receiver->isComplete()) {
                $receiver->complete(null);
            }
        }

        $senders = $this->senders;
        $this->senders = [];
        foreach ($senders as [, $sender]) {
            if (!$sender->isComplete()) {
                $sender->error(new AsyncError('Channel closed while waiting to push'));
            }
        }
    }

    public function length(): int
    {
        return count($this->buffer);
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    private function promoteOneSenderToBuffer(): void
    {
        while ($this->senders !== [] && count($this->buffer) < $this->capacity) {
            $id = array_key_first($this->senders);
            [$pending, $sender] = $this->senders[$id];
            unset($this->senders[$id]);
            if (!$sender->isComplete()) {
                $this->buffer[] = $pending;
                $sender->complete(null);
                return;
            }
        }
    }
}

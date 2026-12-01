<?php

declare(strict_types=1);

namespace Pig\Async;

use Closure;
use Fiber;

/**
 * A value that will exist later. The read side of a Deferred.
 *
 * Stands in for the Promises upstream pi awaits. await() suspends the current
 * coroutine instead of returning a promise, so ported code keeps the shape of the
 * TypeScript it came from: `$x = f()->await();` reads like `const x = await f();`.
 *
 * @template T
 */
final class Future
{
    /** @internal Construct via Deferred::future(). */
    public function __construct(private readonly FutureState $state)
    {
    }

    /** A Future that is already complete. */
    public static function complete(mixed $value = null): self
    {
        $deferred = new Deferred();
        $deferred->complete($value);

        return $deferred->future;
    }

    public function isComplete(): bool
    {
        return $this->state->isComplete();
    }

    /**
     * Suspend this coroutine until the value arrives, then return it.
     *
     * @return T
     * @throws AsyncError when called outside a coroutine — use Async::run() or Async::spawn()
     */
    public function await(): mixed
    {
        $this->state->markObserved();

        if ($this->state->isComplete()) {
            if ($this->state->error() !== null) {
                throw $this->state->error();
            }

            return $this->state->result();
        }

        $fiber = Fiber::getCurrent();

        if ($fiber === null) {
            throw new AsyncError('Future::await() must be called inside a coroutine; wrap the entry point in Async::run()');
        }

        // Whether this await is still the one its fiber is suspended in. PHP destroys a fiber that
        // nobody references any more by running its `finally` blocks, and an await in one of them
        // gets as far as registering this callback before `Fiber::suspend()` throws `Cannot suspend
        // in a force-closed fiber`. The fiber then ends, and the callback, run when the future
        // completes, would resume a fiber that is not suspended — a FiberError out of whatever loop
        // tick that happened to be, in code that has nothing to do with it.
        $waiting = true;

        $this->state->onComplete(static function (?\Throwable $error, mixed $result) use ($fiber, &$waiting): void {
            if (!$waiting) {
                return;
            }

            if ($error !== null) {
                $fiber->throw($error);

                return;
            }

            $fiber->resume($result);
        });

        $scheduler = Loop::scheduler();
        if ($scheduler instanceof Loop) {
            $scheduler->noteSuspend();
        }

        try {
            return Fiber::suspend();
        } finally {
            $waiting = false;

            if ($scheduler instanceof Loop) {
                $scheduler->noteResume();
            }
        }
    }

    /** @param Closure(?\Throwable, T): void $callback */
    public function onComplete(Closure $callback): void
    {
        $this->state->onComplete($callback);
    }

    /**
     * The error nobody ever looked at, if there is one.
     *
     * @internal Async::run() uses this so a spawned coroutine cannot fail in silence.
     */
    public function unobservedError(): ?\Throwable
    {
        if ($this->state->isObserved()) {
            return null;
        }

        return $this->state->error();
    }
}

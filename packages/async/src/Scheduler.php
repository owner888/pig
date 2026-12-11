<?php

declare(strict_types=1);

namespace Pig\Async;

use Closure;

/** The readiness and scheduling operations needed by the async transport, independent of who runs the loop. */
interface Scheduler
{
    /** Queue a callback for a later turn; never invoke it inline. */
    public function defer(Closure $callback): void;

    /** Schedule a one-shot timer; return an id that can be cancelled. */
    public function delay(float $seconds, Closure $callback): string;

    /** Schedule a repeating timer; return an id that can be cancelled via cancel(). */
    public function repeat(float $seconds, Closure $callback): string;

    /** Register a persistent watcher. The callback receives the ready stream. */
    public function onReadable($stream, Closure $callback): string;

    /** Register a persistent watcher. The callback receives the ready stream. */
    public function onWritable($stream, Closure $callback): string;

    /** Cancel a watcher or timer. Unknown or already completed ids are no-ops. */
    public function cancel(string $id): void;
}

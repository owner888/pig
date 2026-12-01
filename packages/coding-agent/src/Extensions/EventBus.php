<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use Pig\CodingAgent\Logger;
use Throwable;

/**
 * A channel extensions talk to each other on. Upstream's `pi.events` (`event-bus.ts`).
 *
 * One bus per load: every extension `ExtensionLoader::load()` reads is handed the same one, so
 * `$pig->events()->emit('git:changed', $data)` in one file reaches `on('git:changed', …)` in
 * another, and `/reload` — which loads again — starts with an empty bus rather than one still
 * holding handlers from closures that no longer exist.
 *
 * Synchronous, where upstream's goes through Node's `EventEmitter` and an `async` wrapper: a
 * handler that wants to wait can spawn. A handler that throws is reported and the rest still
 * run: one extension's bug is not another's, and nothing a channel carries is a question anybody
 * is waiting on.
 *
 * Each extension is handed its own view of the bus (`forExtension()`), so a handler that throws is
 * reported as that extension's error — upstream 18e99051: `events:<channel>`, through the
 * runner's `onError`, in every mode, rather than a log line nobody sees (upstream's
 * `console.error` drew over the TUI). Before a runner listens, and for a handler registered on
 * the bus itself, it is `Logger::warning()` as before.
 */
final class EventBus
{
    /** @var array<string, array<int, Closure(mixed): void>> */
    private array $handlers = [];

    private int $next = 0;

    /** The bus a view registers on; null for the bus itself. */
    private ?self $shared = null;

    /** Whose handlers a view's are. */
    private string $extensionPath = '';

    /** @var (Closure(ExtensionError): void)|null set by the runner, upstream's `runtime.reportError` */
    private ?Closure $reportError = null;

    /** This bus as one extension sees it: the same channels, its throwing handlers reported as its errors. */
    public function forExtension(string $path): self
    {
        $view = new self();
        $view->shared = $this->shared ?? $this;
        $view->extensionPath = $path;

        return $view;
    }

    /**
     * Where a view's throwing handler is reported — `ExtensionRunner`, which drops it once the
     * runner is invalidated. Null goes back to the log.
     *
     * @param (Closure(ExtensionError): void)|null $report
     */
    public function reportErrorsTo(?Closure $report): void
    {
        $bus = $this->shared ?? $this;
        $bus->reportError = $report;
    }

    /**
     * @param Closure(mixed): void $handler
     * @return Closure(): void call it to stop listening
     */
    public function on(string $channel, Closure $handler): Closure
    {
        if ($this->shared !== null) {
            $bus = $this->shared;
            $path = $this->extensionPath;

            return $bus->on($channel, static function (mixed $data) use ($handler, $bus, $path, $channel): void {
                try {
                    $handler($data);
                } catch (Throwable $error) {
                    if ($bus->reportError === null) {
                        throw $error;
                    }

                    ($bus->reportError)(new ExtensionError($path, "events:{$channel}", $error::class . ': ' . $error->getMessage()));
                }
            });
        }

        $id = $this->next++;
        $this->handlers[$channel][$id] = $handler;

        return function () use ($channel, $id): void {
            unset($this->handlers[$channel][$id]);
        };
    }

    public function emit(string $channel, mixed $data = null): void
    {
        if ($this->shared !== null) {
            $this->shared->emit($channel, $data);

            return;
        }

        foreach ($this->handlers[$channel] ?? [] as $handler) {
            try {
                $handler($data);
            } catch (Throwable $error) {
                Logger::warning("Event handler error ({$channel}): " . $error::class . ': ' . $error->getMessage());
            }
        }
    }

    public function clear(): void
    {
        if ($this->shared !== null) {
            $this->shared->clear();

            return;
        }

        $this->handlers = [];
    }
}

<?php

declare(strict_types=1);

namespace Pig\Mcp;

use Closure;
use Pig\Async\Future;

/** An open `subscriptions/listen` stream of a server on the stateless revision — upstream's `McpSubscription`. */
final class McpSubscription
{
    /**
     * @param array{toolsListChanged?: bool, promptsListChanged?: bool, resourcesListChanged?: bool, resourceSubscriptions?: list<string>} $notifications
     *        the notification types the server agreed to send
     * @param Future<null> $closed settles when the subscription ends: completes when the server
     *        ended it or `close()` was called, fails when the connection or the stream failed
     * @param Closure(): void $close
     */
    public function __construct(
        public readonly array $notifications,
        public readonly Future $closed,
        private readonly Closure $close,
    ) {
    }

    public function close(): void
    {
        ($this->close)();
    }
}

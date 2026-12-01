<?php

declare(strict_types=1);

namespace Pig\Mcp;

use RuntimeException;
use Throwable;

/**
 * `connect()` failed after the server rejected `initialize`: `server/discover` on the same
 * connection failed too. Some stdio servers that only speak the stateless revision exit after
 * rejecting `initialize`, or refuse it on a process that saw `initialize`; a new process connected
 * with protocol `2026-07-28` may still work.
 */
final class McpInitializeRejectedError extends RuntimeException
{
    /**
     * @param Throwable $rejection     the server's answer to `initialize`
     * @param Throwable $discoverError why `server/discover` failed
     */
    public function __construct(
        string $message,
        public readonly Throwable $rejection,
        public readonly Throwable $discoverError,
    ) {
        parent::__construct($message);
    }
}

<?php

declare(strict_types=1);

namespace Pig\Mcp\Protocol;

/** The protocol versions — upstream's `protocol/types.ts` constants. */
final class Protocol
{
    public const string LATEST_VERSION = '2025-11-25';

    /**
     * Versions the client accepts from a server. A server that does not support the requested
     * version answers with its own latest one, so older versions stay accepted for servers built
     * on older SDKs.
     */
    public const array SUPPORTED_VERSIONS = [self::LATEST_VERSION, '2025-06-18', '2025-03-26', '2024-11-05'];

    /**
     * The stateless protocol revision: no `initialize` handshake and no session; every request
     * carries the protocol version and the client's info and capabilities in `_meta`.
     */
    public const string STATELESS_VERSION = '2026-07-28';

    /**
     * Upstream's `McpProtocolMode`: how a client picks the protocol. `auto`: `initialize` first, as
     * servers of every earlier revision expect; only when the server rejects it, `server/discover`
     * for the stateless revision. `2026-07-28` speaks only that revision.
     */
    public const array MODES = ['auto', self::STATELESS_VERSION];

    /** Upstream's `LoggingLevel`. */
    public const array LOGGING_LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];
}

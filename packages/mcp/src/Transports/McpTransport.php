<?php

declare(strict_types=1);

namespace Pig\Mcp\Transports;

use Closure;
use Pig\Async\AbortSignal;

/**
 * What the client needs of a wire — upstream's `McpTransport`.
 *
 * `start()` and `send()` suspend the calling fiber until done; messages, errors and the close
 * arrive on listeners, from the loop. A transport is started once and closed once.
 */
interface McpTransport
{
    public function start(): void;

    /**
     * @param array<string, mixed> $message
     * @param AbortSignal|null     $signal upstream's `McpTransportSendOptions.signal`: "Aborted once
     *        the sender no longer waits for a reply (the request was cancelled, timed out, answered,
     *        or the client closed). A transport must not dispatch the message after that, for example
     *        when retrying it after an authorization refresh. It does not undo a message already
     *        dispatched."
     * @param array<string, string> $headers HTTP headers for this message (`Mcp-Param-*` of MCP
     *        2026-07-28), for transports that `sendsHeaders()`
     */
    public function send(array $message, ?AbortSignal $signal = null, array $headers = []): void;

    /**
     * Upstream's `sendsHeaders`: whether this transport's messages are HTTP requests, which send
     * the `$headers` of `send()`. On MCP 2026-07-28, the client then also leaves out tools whose
     * `x-mcp-header` annotations are invalid.
     */
    public function sendsHeaders(): bool;

    public function close(): void;

    /** @param Closure(array<string, mixed>): void $listener */
    public function onMessage(Closure $listener): Closure;

    /** @param Closure(\Throwable): void $listener */
    public function onError(Closure $listener): Closure;

    /** @param Closure(): void $listener */
    public function onClose(Closure $listener): Closure;

    /**
     * The negotiated protocol version, for transports that send it with every message. Also called
     * with `2026-07-28` before the first request of the stateless revision, which some transports
     * carry differently (no session over HTTP).
     */
    public function setProtocolVersion(string $version): void;
}

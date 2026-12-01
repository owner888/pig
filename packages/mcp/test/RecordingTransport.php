<?php

declare(strict_types=1);

namespace Pig\Mcp\Test;

use Closure;
use Pig\Async\AbortSignal;
use Pig\Mcp\Transports\InMemoryTransport;
use Pig\Mcp\Transports\McpTransport;

/**
 * An in-memory transport that stands in for HTTP when `$sendsHeaders`: it records the headers the
 * client asks for with each message, which the in-memory transport itself carries none of.
 */
final class RecordingTransport implements McpTransport
{
    /** @var list<array{method: string, headers: array<string, string>}> */
    public array $sent = [];

    public function __construct(private readonly InMemoryTransport $inner, private readonly bool $sendsHeaders = true)
    {
    }

    #[\Override]
    public function start(): void
    {
        $this->inner->start();
    }

    #[\Override]
    public function send(array $message, ?AbortSignal $signal = null, array $headers = []): void
    {
        if (isset($message['method'])) {
            $this->sent[] = ['method' => $message['method'], 'headers' => $headers];
        }

        $this->inner->send($message, $signal);
    }

    #[\Override]
    public function sendsHeaders(): bool
    {
        return $this->sendsHeaders;
    }

    #[\Override]
    public function close(): void
    {
        $this->inner->close();
    }

    #[\Override]
    public function onMessage(Closure $listener): Closure
    {
        return $this->inner->onMessage($listener);
    }

    #[\Override]
    public function onError(Closure $listener): Closure
    {
        return $this->inner->onError($listener);
    }

    #[\Override]
    public function onClose(Closure $listener): Closure
    {
        return $this->inner->onClose($listener);
    }

    #[\Override]
    public function setProtocolVersion(string $version): void
    {
        $this->inner->setProtocolVersion($version);
    }
}

<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web;

use Closure;
use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\Async\Loop;
use Pig\CodingAgent\Logger;
use Pig\CodingAgent\Web\Protocols\Http;
use RuntimeException;
use Throwable;

/** Only file operations run on libeio's threads. All PHP, including socket writes, stays on Pig's loop. */
final class EioDownload
{
    /** @var resource|null The extension owns a single completion descriptor. Keep its wrapper alive. */
    private static mixed $events = null;
    private ?Deferred $drain = null;
    private bool $cancelled = false;
    private bool $started = false;

    public function __construct(private readonly TcpConnection $conn)
    {
    }

    public static function available(): bool
    {
        return self::startupWarning() === null;
    }

    public static function startupWarning(): ?string
    {
        // Native opens do not go through PHP's stream wrappers or their basedir checks.
        $fallback = function_exists('proc_open') ? 'Using PHP workers for local downloads.'
            : 'Local downloads unavailable: proc_open is disabled.';
        if (ini_get('open_basedir')) {
            return "{$fallback} Pig respects open_basedir and cannot use eio here.";
        }
        if (!extension_loaded('eio') || version_compare((string) phpversion('eio'), '4.0.2', '<')) {
            return "{$fallback} For faster file access, install and enable optional ext-eio 4.0.2+ (pecl install eio), then restart Pig Web.";
        }
        foreach (['get_event_stream', 'poll', 'realpath', 'stat', 'open', 'fstat', 'read', 'close'] as $name) {
            if (!function_exists("eio_{$name}")) {
                return "{$fallback} The PHP function eio_{$name} is disabled.";
            }
        }
        return null;
    }

    /** @param array<string, string> $headers */
    public function send(string $path, array $headers, bool $head, Closure $released): void
    {
        $this->conn->beginResponse(function (): void {
            $this->cancelled = true;
            $this->drain?->complete();
            $this->drain = null;
        });
        Async::spawn(function () use ($path, $headers, $head, $released): void {
            try {
                $this->transfer($path, $headers, $head);
                if (!$this->cancelled) {
                    $this->conn->finishResponse();
                }
            } catch (Throwable $e) {
                Logger::error('[web] asynchronous file read failed: ' . $e::class);
                if (!$this->cancelled) {
                    $this->fail(502);
                }
            } finally {
                $released();
            }
        });
    }

    private function fail(int $status): void
    {
        $this->cancelled = true;
        if ($this->started) {
            $this->conn->close('local download failed');
        } else {
            $this->conn->sendResponse($status, [], '');
        }
    }

    /** @param array<string, string> $headers */
    private function transfer(string $path, array $headers, bool $head): void
    {
        if ($this->cancelled) {
            return;
        }
        $real = $this->request('eio_realpath', $path);
        $info = is_string($real) && !$this->cancelled ? $this->request('eio_stat', $real) : null;
        $fd = is_array($info) && ($info['mode'] & 0170000) === 0100000 && !$this->cancelled
            ? $this->request('eio_open', $real, EIO_O_RDONLY | EIO_O_NONBLOCK, 0) : -1;
        try {
            $stat = $fd >= 0 && !$this->cancelled ? $this->request('eio_fstat', $fd) : null;
            if ($this->cancelled) {
                return;
            }
            $this->started = true;
            if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0100000) {
                $body = $head ? '' : 'File not found';
                $this->conn->sendRaw(Http::head(404, ['Content-Type' => 'text/plain', 'Content-Length' => (string) strlen($body)]) . $body);
                return;
            }
            [$status, $response, $offset, $left] = FileDownload::localResponse($real, $stat, $headers, $head);
            $this->conn->sendRaw(Http::head($status, $response));
            while ($left > 0 && !$this->cancelled) {
                if ($this->conn->hasBacklog()) {
                    $this->drain = new Deferred();
                    $this->conn->onDrain(function (): void {
                        $this->conn->onDrain(null);
                        $this->drain->complete();
                        $this->drain = null;
                    });
                    $this->drain->future->await();
                    continue;
                }
                $data = $this->request('eio_read', $fd, min($left, TcpConnection::WRITE_CHUNK), $offset);
                if ($this->cancelled) {
                    return;
                }
                if (!is_string($data) || $data === '') {
                    throw new RuntimeException('Local download ended early');
                }
                $this->conn->sendRaw($data);
                $offset += strlen($data);
                $left -= strlen($data);
            }
        } finally {
            // A disconnect can race a successful open. Wait for any in-flight read before closing.
            if ($fd >= 0) {
                $this->request('eio_close', $fd);
            }
        }
    }

    private function request(string $operation, mixed ...$args): mixed
    {
        $loop = Loop::scheduler();
        // The descriptor is process-wide but the registration belongs to this scheduler only.
        self::$events ??= eio_get_event_stream();
        $watch = $loop->onReadable(self::$events, static fn () => eio_poll());
        $timer = $loop->delay(60, function (): void {
            if (!$this->cancelled) {
                $this->fail(504);
            }
        });
        try {
            $result = new Deferred();
            $args[] = EIO_PRI_DEFAULT;
            $args[] = static fn ($unused, $value) => $result->complete($value);
            if ($operation(...$args) === false) {
                throw new RuntimeException('Cannot schedule file operation');
            }
            return $result->future->await();
        } finally {
            $loop->cancel($timer);
            $loop->cancel($watch);
        }
    }
}

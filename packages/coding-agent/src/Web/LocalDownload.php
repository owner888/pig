<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web;

use Closure;
use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\CodingAgent\Logger;
use Pig\CodingAgent\Web\Protocols\Http;
use RuntimeException;
use Throwable;

final class LocalDownload
{
    private ?Deferred $drain = null;
    private bool $cancelled = false;
    private bool $started = false;

    public function __construct(private readonly TcpConnection $conn)
    {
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
                Logger::error('[web] local file read failed: ' . $e::class);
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
        [$real, $file, $stat] = $this->blocking(static function () use ($path): array {
            // Another process may have replaced a symlink, including a parent directory.
            clearstatcache(true);
            $real = realpath($path);
            $file = $real !== false && is_file($real) ? fopen($real, 'rb') : false;
            return [$real, $file, $file ? fstat($file) : false];
        });
        try {
            if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0100000) {
                $body = $head ? '' : 'File not found';
                $this->started = true;
                $this->conn->sendRaw(Http::head(404, ['Content-Type' => 'text/plain', 'Content-Length' => (string) strlen($body)]) . $body);
                return;
            }
            [$status, $response, $offset, $left] = FileDownload::localResponse($real, $stat, $headers, $head);
            if ($left && $offset && $this->blocking(static fn () => fseek($file, $offset)) !== 0) {
                throw new RuntimeException('Cannot seek local file');
            }
            $this->started = true;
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
                $length = min($left, TcpConnection::WRITE_CHUNK);
                $data = $this->blocking(static fn () => fread($file, $length));
                if (!is_string($data) || $data === '') {
                    throw new RuntimeException('Local download ended early');
                }
                $this->conn->sendRaw($data);
                $left -= strlen($data);
                if ($left > 0 && !$this->cancelled && !$this->conn->hasBacklog()) {
                    // Even a fast socket must give other requests a turn between disk reads.
                    Async::delay(0);
                }
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    /** Never suspend a fiber while the process-wide alarm or error handler is installed. */
    private function blocking(Closure $operation): mixed
    {
        $expired = false;
        // Never replace a host's alarm handler or arm the default (terminate) action.
        $guard = function_exists('pcntl_alarm') && function_exists('pcntl_signal_get_handler')
            && function_exists('pcntl_signal') && function_exists('pcntl_signal_dispatch')
            && pcntl_signal_get_handler(SIGALRM) === SIG_DFL
            && pcntl_signal(SIGALRM, static function () use (&$expired): void {
                $expired = true;
            }, false);
        if ($guard) {
            pcntl_alarm(3);
        }
        // Open failures become 404; a short body must close the connection instead.
        set_error_handler(static fn (): bool => true);
        try {
            $value = $operation();
        } finally {
            restore_error_handler();
            if ($guard) {
                pcntl_alarm(0);
                try {
                    pcntl_signal_dispatch();
                } finally {
                    pcntl_signal(SIGALRM, SIG_DFL);
                }
            }
        }
        if ($expired) {
            $this->fail(504);
            throw new RuntimeException('Local file operation timed out');
        }
        return $value;
    }
}

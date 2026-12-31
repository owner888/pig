<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web;

use Closure;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Sandbox\Shell;
use Pig\CodingAgent\Web\Protocols\Http;
use Pig\Tui\Process;

/** One reader per download. The next read belongs to the loop, never to a synchronous drain. */
final class FileDownload
{
    private const float LOCAL_IDLE_SECONDS = 60.0;

    private ?string $reader = null;
    private ?string $timer = null;
    private ?string $writer = null;
    /** @var resource|null */
    private mixed $input = null;
    private bool $started = false;

    /**
     * @param resource $source The worker's stdout pipe.
     * @param array<string, string>|null $headers Null when the local worker writes the HTTP response itself.
     * @param resource $process
     */
    private function __construct(
        private readonly TcpConnection $conn,
        private readonly mixed $source,
        private readonly ?array $headers,
        private readonly mixed $process,
        private readonly ?Closure $released = null,
    ) {
        $conn->beginResponse($this->cancel(...));
    }

    /** @param array<string, string> $request */
    public static function local(TcpConnection $conn, string $path, array $request, bool $head, bool $thumbnail = false, ?Closure $released = null): ?self
    {
        // Even realpath, opening a regular file, and reading a ready file can wait in the filesystem.
        $code = <<<'PHP'
            require $argv[1];
            exit(\Pig\CodingAgent\Web\FileDownload::worker() ? 0 : 1);
            PHP;
        $vendor = dirname((new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2);
        $input = json_encode([
            base64_encode($path), array_intersect_key($request, array_flip(['if-none-match', 'if-range', 'range'])),
            $head, $thumbnail,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code, '--', $vendor . '/autoload.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            $conn->sendResponse(502, [], '');
            return null;
        }

        stream_set_blocking($pipes[1], false);
        $download = new self($conn, $pipes[1], null, $process, $released);
        $download->feed($pipes[0], $input);
        $download->resume();

        return $download;
    }

    /** @internal Runs only in the download worker; stdout is the HTTP wire, not a diagnostic stream. */
    public static function worker(): bool
    {
        [$path, $request, $head, $thumbnail] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
        $real = realpath(base64_decode($path));
        if ($real === false || !is_file($real) || !is_readable($real) || !($file = fopen($real, 'rb'))) {
            self::writeMissing($head);
            return true;
        }

        try {
            return self::writeLocal($file, $real, $request, $head, $thumbnail);
        } finally {
            fclose($file);
        }
    }

    /**
     * @param resource $file
     * @param array<string, string> $request
     */
    private static function writeLocal(mixed $file, string $real, array $request, bool $head, bool $thumbnail): bool
    {
        // The size, validator and bytes must all describe the same open file, even across rename.
        $stat = fstat($file);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            self::writeMissing($head);
            return true;
        }
        [$status, $headers, $start, $length] = self::localResponse($real, $stat, $request, $head);
        $size = $stat['size'];
        if ($thumbnail && $status === 200 && !$head && $size <= 8 * 1024 * 1024 && !isset($request['range'])
            && in_array($headers['Content-Type'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)
        ) {
            $bytes = fread($file, max(1, $size));
            $thumb = $bytes === false ? null : \Pig\CodingAgent\Utils\ImageProcess::thumbnail($bytes, $headers['Content-Type']);
            if ($thumb !== null) {
                $body = base64_decode($thumb['data']);
                echo Http::head(200, [
                    'Content-Type' => $thumb['mimeType'],
                    'Cache-Control' => 'private, no-cache',
                    'ETag' => $headers['ETag'],
                    'X-Content-Type-Options' => 'nosniff',
                    'Content-Length' => (string) strlen($body),
                ]), $body;
                return true;
            }
            if (!rewind($file)) {
                echo Http::head(500, ['Content-Length' => '0']);
                return true;
            }
        }

        if ($start && fseek($file, $start) !== 0) {
            echo Http::head(500, ['Content-Length' => '0']);
            return true;
        }
        echo Http::head($status, $headers);
        return $length === 0 || stream_copy_to_stream($file, STDOUT, $length) === $length;
    }

    /**
     * Both readers send the same headers and the same slice of the open descriptor.
     *
     * @param array{size: int, mtime: int} $stat
     * @param array<string, string> $request
     * @return array{int, array<string, string>, int, int} Status, headers, offset and body length.
     */
    public static function localResponse(string $real, array $stat, array $request, bool $head): array
    {
        $size = $stat['size'];
        $etag = sprintf('W/"%x-%x"', $stat['mtime'], $size);
        $headers = self::fileHeaders($real, $etag) + ['Accept-Ranges' => 'bytes'];
        $tags = array_map('trim', explode(',', $request['if-none-match'] ?? ''));
        if (in_array('*', $tags, true) || in_array($etag, $tags, true) || in_array(substr($etag, 2), $tags, true)) {
            return [304, $headers, 0, 0];
        }

        $start = 0;
        $status = 200;
        $length = $size;
        // If-Range requires a strong validator. Our mtime/size tag is weak: send a fresh 200.
        // Ignore unsupported units and multipart requests rather than sending just one of them.
        if (!$head && !isset($request['if-range'])
            && preg_match('/^bytes=(\d*)-(\d*)$/iD', $request['range'] ?? '', $m)
            && ($m[1] !== '' || $m[2] !== '')
        ) {
            $start = $m[1] === '' ? max(0, $size - (int) $m[2]) : (int) $m[1];
            $end = $m[1] === '' || $m[2] === '' ? $size - 1 : min($size - 1, (int) $m[2]);
            if ($start > $end) {
                return [416, $headers + ['Content-Range' => "bytes */{$size}", 'Content-Length' => '0'], 0, 0];
            }
            $status = 206;
            $length = $end - $start + 1;
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        return [$status, $headers + ['Content-Length' => (string) $length], $start, $head ? 0 : $length];
    }

    private static function writeMissing(bool $head): void
    {
        $body = $head ? '' : 'File not found';
        echo Http::head(404, ['Content-Type' => 'text/plain', 'Content-Length' => (string) strlen($body)]), $body;
    }

    public static function remote(TcpConnection $conn, Shell $shell, string $path, bool $head): void
    {
        // No host stat, even for HEAD. The length is unknown until this command has finished.
        $script = 'test -f "$1" && test -r "$1"' . ($head ? '' : ' && exec cat -- "$1"');
        $process = proc_open(
            $shell->exec(['sh', '-c', $script, 'sh', $path]),
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            $conn->sendResponse(502, [], '');
            return;
        }
        stream_set_blocking($pipes[1], false);
        $headers = self::fileHeaders($path);
        if (!$head) {
            $headers['Transfer-Encoding'] = 'chunked';
        }
        (new self($conn, $pipes[1], $headers, $process))->resume();
    }

    private static function missing(TcpConnection $conn, bool $head): void
    {
        $conn->sendResponse(404, ['Content-Type' => 'text/plain'], $head ? '' : 'File not found');
    }

    /** @param resource $pipe */
    private function feed(mixed $pipe, string $input): void
    {
        $this->input = $pipe;
        stream_set_blocking($pipe, false);
        $offset = 0;
        $this->writer = Loop::get()->onWritable($pipe, function () use ($pipe, $input, &$offset): void {
            set_error_handler(static fn (): bool => true);
            try {
                $written = fwrite($pipe, substr($input, $offset));
            } finally {
                restore_error_handler();
            }
            if ($written === false || ($offset += $written) === strlen($input)) {
                // Closing stdin lets the worker start. On a broken pipe, its exit reports the failure.
                $this->closeInput();
            }
        });
    }

    private function closeInput(): void
    {
        if ($this->writer !== null) {
            Loop::get()->cancel($this->writer);
            $this->writer = null;
            fclose($this->input);
            $this->input = null;
        }
    }

    private function resume(): void
    {
        if ($this->conn->hasBacklog()) {
            $this->conn->onDrain($this->resume(...));
            return;
        }
        $this->conn->onDrain(null);
        $this->reader = Loop::get()->onReadable($this->source, $this->read(...));
        $this->resetTimer();
    }

    private function resetTimer(): void
    {
        if ($this->headers === null) {
            $this->stopTimer();
            $this->timer = Loop::get()->delay(self::LOCAL_IDLE_SECONDS, function (): void {
                if ($this->started) {
                    $this->conn->close('local download timed out');
                } else {
                    $this->cancel();
                    $this->conn->sendResponse(504, [], '');
                }
            });
        }
    }

    private function stopTimer(): void
    {
        if ($this->timer !== null) {
            Loop::get()->cancel($this->timer);
            $this->timer = null;
        }
    }

    private function pause(): void
    {
        $this->stopTimer();
        if ($this->reader !== null) {
            Loop::get()->cancel($this->reader);
            $this->reader = null;
        }
    }

    private function read(): void
    {
        $chunk = fread($this->source, TcpConnection::WRITE_CHUNK);
        if ($chunk === false) {
            $this->conn->close('file read failed');
            return;
        }

        if ($chunk === '') {
            if (feof($this->source)) {
                $this->pause();
                $this->closeInput();
                fclose($this->source);
                Async::spawn($this->finish(...));
            }
            return;
        }
        if ($this->headers === null) {
            $this->started = true;
            $this->conn->sendRaw($chunk);
        } elseif (isset($this->headers['Transfer-Encoding'])) {
            $this->startRemote();
            $this->conn->sendRaw(dechex(strlen($chunk)) . "\r\n" . $chunk . "\r\n");
        }

        if ($this->conn->hasBacklog() && !$this->conn->isClosed()) {
            $this->pause();
            $this->conn->onDrain($this->resume(...));
        } elseif (!$this->conn->isClosed()) {
            $this->resetTimer();
        }
    }

    private function startRemote(): void
    {
        if (!$this->started) {
            $this->started = true;
            $this->conn->sendRaw(Http::head(200, $this->headers));
        }
    }

    private function reap(): int
    {
        try {
            return Process::awaitFinish($this->process);
        } finally {
            if ($this->released !== null) {
                ($this->released)();
            }
        }
    }

    private function finish(): void
    {
        $exit = $this->reap();
        if ($this->conn->isClosed()) {
            return;
        }
        if ($this->headers === null) {
            if (!$this->started) {
                $this->conn->sendResponse(502, [], '');
            } elseif ($exit !== 0) {
                // Never follow a short body with another response on the same connection.
                $this->conn->close('local download failed');
            } else {
                $this->conn->finishResponse();
            }
            return;
        }
        if ($exit !== 0) {
            // A final zero chunk would certify a partial transfer as complete.
            if ($this->started) {
                $this->conn->close('remote download failed');
            } else {
                self::missing($this->conn, !isset($this->headers['Transfer-Encoding']));
            }
            return;
        }
        $this->startRemote();
        if (isset($this->headers['Transfer-Encoding'])) {
            $this->conn->sendRaw("0\r\n\r\n");
        }
        $this->conn->finishResponse();
    }

    private function cancel(): void
    {
        $this->pause();
        $this->closeInput();
        if (is_resource($this->process)) {
            proc_terminate($this->process, 9);
            if (is_resource($this->source)) {
                // After EOF finish already owns the wait.
                Async::spawn($this->reap(...));
            }
        }
        if (is_resource($this->source)) {
            fclose($this->source);
        }
    }

    /**
     * `/api/file`'s headers. The URL's last segment is `file`, so without `Content-Disposition` a
     * browser saves a download as `file` (`file.ext` on Windows); the header carries the real name,
     * `filename*` (RFC 6266 / 5987) for any name and an ASCII `filename` for clients without it.
     * `inline` keeps images showing in the page.
     *
     * The type is what a browser needs to show a file the agent made in its own tab — a PDF in its
     * viewer, a text file as text, a video playing — and anything else downloads. An HTML page or
     * an SVG is the agent's (or a web page's) markup on this page's origin, where it could call the
     * API as the signed-in user, so it opens sandboxed. HTML previews also block subresource
     * requests; inline styles and embedded images/fonts still work in a self-contained report.
     * `nosniff` stops a browser second-guessing an octet-stream into something it runs.
     *
     * `no-cache`, not a day's `max-age`: the agent writes the same `chart.png` again, and the card
     * must show the new one. The ETag, when given, lets the browser ask cheaply.
     *
     * @return array<string, string>
     */
    private static function fileHeaders(string $path, ?string $etag = null): array
    {
        $name = basename($path);
        $ascii = preg_replace('/[^\x20-\x7e]|["\\\\]/', '_', $name);
        $text = 'text/plain; charset=utf-8';
        $type = match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'avif' => 'image/avif',
            'bmp' => 'image/bmp',
            'pdf' => 'application/pdf',
            'html', 'htm' => 'text/html; charset=utf-8',
            'mp4', 'm4v' => 'video/mp4',
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            'mkv' => 'video/x-matroska',
            'avi' => 'video/x-msvideo',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'm4a' => 'audio/mp4',
            'ogg', 'opus' => 'audio/ogg',
            'flac' => 'audio/flac',
            'txt', 'md', 'log', 'json', 'jsonl', 'yaml', 'yml', 'toml', 'ini', 'csv', 'tsv', 'xml', 'diff', 'patch' => $text,
            default => 'application/octet-stream',
        };
        $headers = [
            'Content-Type' => $type,
            'Content-Disposition' => "inline; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($name),
            'Cache-Control' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if (str_starts_with($type, 'text/html')) {
            $headers['Content-Security-Policy'] = "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:";
        } elseif ($type === 'image/svg+xml') {
            $headers['Content-Security-Policy'] = 'sandbox';
        }
        if ($etag !== null) {
            $headers['ETag'] = $etag;
        }

        return $headers;
    }

}

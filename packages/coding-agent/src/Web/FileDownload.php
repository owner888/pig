<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web;

use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Sandbox\Shell;
use Pig\CodingAgent\Web\Protocols\Http;
use Pig\Tui\Process;

/** One reader per download. The next read belongs to the loop, never to a synchronous drain. */
final class FileDownload
{
    private ?string $reader = null;
    private bool $started = false;

    /**
     * @param resource $source An open regular file, or the account's stdout pipe.
     * @param array<string, string> $headers
     * @param resource|null $process
     */
    private function __construct(
        private readonly TcpConnection $conn,
        private readonly mixed $source,
        private readonly array $headers,
        private ?int $remaining,
        private readonly mixed $process = null,
    ) {
        $conn->beginResponse($this->cancel(...));
    }

    /** @param array<string, string> $request */
    public static function local(TcpConnection $conn, string $path, array $request, bool $head, bool $thumbnail = false): void
    {
        clearstatcache(true, $path);
        $real = realpath($path);
        if ($real === false || !is_file($real) || !is_readable($real) || !($file = fopen($real, 'rb'))) {
            self::missing($conn, $head);
            return;
        }

        // The size, validator and bytes must all describe the same open file, even across rename.
        $stat = fstat($file);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            fclose($file);
            self::missing($conn, $head);
            return;
        }
        $size = $stat['size'];
        $etag = sprintf('W/"%x-%x"', $stat['mtime'], $size);
        $headers = self::fileHeaders($real, $etag) + ['Accept-Ranges' => 'bytes'];
        $tags = array_map('trim', explode(',', $request['if-none-match'] ?? ''));
        if (in_array('*', $tags, true) || in_array($etag, $tags, true) || in_array(substr($etag, 2), $tags, true)) {
            fclose($file);
            $conn->sendRaw(Http::head(304, $headers));
            $conn->finishResponse();
            return;
        }

        if ($thumbnail && !$head && $size <= 8 * 1024 * 1024 && !isset($request['range'])
            && in_array($headers['Content-Type'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)
        ) {
            $bytes = fread($file, max(1, $size));
            $thumb = $bytes === false ? null : \Pig\CodingAgent\Utils\ImageProcess::thumbnail($bytes, $headers['Content-Type']);
            if ($thumb !== null) {
                fclose($file);
                $conn->sendResponse(200, [
                    'Content-Type' => $thumb['mimeType'],
                    'Cache-Control' => 'private, no-cache',
                    'ETag' => $etag,
                    'X-Content-Type-Options' => 'nosniff',
                ], base64_decode($thumb['data']));
                return;
            }
            if (!rewind($file)) {
                fclose($file);
                $conn->sendResponse(500, [], '');
                return;
            }
        }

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
                fclose($file);
                $conn->sendResponse(416, $headers + ['Content-Range' => "bytes */{$size}"], '');
                return;
            }
            if (fseek($file, $start) !== 0) {
                fclose($file);
                $conn->sendResponse(500, [], '');
                return;
            }
            $status = 206;
            $length = $end - $start + 1;
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        $headers['Content-Length'] = (string) $length;
        $conn->sendRaw(Http::head($status, $headers));
        if ($head || $length === 0 || $conn->isClosed()) {
            fclose($file);
            $conn->finishResponse();
            return;
        }
        (new self($conn, $file, $headers, $length))->resume();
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
        (new self($conn, $pipes[1], $headers, null, $process))->resume();
    }

    private static function missing(TcpConnection $conn, bool $head): void
    {
        $conn->sendResponse(404, ['Content-Type' => 'text/plain'], $head ? '' : 'File not found');
    }

    private function resume(): void
    {
        if ($this->conn->hasBacklog()) {
            $this->conn->onDrain($this->resume(...));
            return;
        }
        $this->conn->onDrain(null);
        $this->reader = Loop::get()->onReadable($this->source, $this->read(...));
    }

    private function pause(): void
    {
        if ($this->reader !== null) {
            Loop::get()->cancel($this->reader);
            $this->reader = null;
        }
    }

    private function read(): void
    {
        $chunk = fread($this->source, min(TcpConnection::WRITE_CHUNK, $this->remaining ?? TcpConnection::WRITE_CHUNK));
        if ($chunk === false) {
            $this->conn->close('file read failed');
            return;
        }

        if ($this->remaining !== null) {
            if ($chunk === '') {
                // Never follow a short body with another response on the same connection.
                $this->conn->close('file truncated during download');
                return;
            }
            $this->remaining -= strlen($chunk);
            $this->conn->sendRaw($chunk);
            if ($this->remaining === 0 && !$this->conn->isClosed()) {
                $this->pause();
                fclose($this->source);
                $this->conn->finishResponse();
                return;
            }
        } elseif ($chunk === '') {
            if (feof($this->source)) {
                $this->pause();
                fclose($this->source);
                Async::spawn($this->finishRemote(...));
            }
            return;
        } elseif (isset($this->headers['Transfer-Encoding'])) {
            $this->startRemote();
            $this->conn->sendRaw(dechex(strlen($chunk)) . "\r\n" . $chunk . "\r\n");
        }

        if ($this->conn->hasBacklog()) {
            $this->pause();
            $this->conn->onDrain($this->resume(...));
        }
    }

    private function startRemote(): void
    {
        if (!$this->started) {
            $this->started = true;
            $this->conn->sendRaw(Http::head(200, $this->headers));
        }
    }

    private function finishRemote(): void
    {
        $exit = Process::awaitFinish($this->process);
        if ($this->conn->isClosed()) {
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
        if (is_resource($this->process)) {
            proc_terminate($this->process, 9);
            if (is_resource($this->source)) {
                // After EOF finishRemote already owns the wait.
                Async::spawn(fn () => Process::awaitFinish($this->process));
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

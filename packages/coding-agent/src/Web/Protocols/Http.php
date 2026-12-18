<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web\Protocols;

use Pig\CodingAgent\Web\TcpConnection;

/**
 * Pure PHP HTTP/1.1 protocol framing, parser and serializer.
 */
final class Http implements ProtocolInterface
{
    private const MAX_HEADER_SIZE = 16384;

    public static function input(string $buffer, TcpConnection $connection): int|false
    {
        $headEnd = strpos($buffer, "\r\n\r\n");

        if ($headEnd === false) {
            if (strlen($buffer) > self::MAX_HEADER_SIZE) {
                return false; // Malicious or malformed header too large
            }

            return 0; // Incomplete header, wait for more data
        }

        if ($headEnd > self::MAX_HEADER_SIZE) {
            return false;
        }

        // Framing precedes login. Do not collect an unbounded body, or let two different
        // lengths (including chunked, which this parser cannot decode) disagree.
        $contentLength = null;
        foreach (explode("\r\n", substr($buffer, 0, $headEnd)) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $name = strtolower(trim($name));
            if ($name === 'transfer-encoding') {
                return false;
            }
            if ($name === 'content-length') {
                $value = trim($value);
                if ($contentLength !== null || !preg_match('/^\d+$/D', $value)) {
                    return false;
                }
                $contentLength = (int) $value;
                if ($contentLength > $connection->maxRequestBody) {
                    $connection->sendResponse(413, ['Connection' => 'close'], '');
                    return false;
                }
            }
        }

        $totalLength = $headEnd + 4 + ($contentLength ?? 0);

        if (strlen($buffer) < $totalLength) {
            return 0; // Incomplete body, wait for more data
        }

        return $totalLength;
    }

    /**
     * @return array{method: string, uri: string, path: string, query: array<string, string>, headers: array<string, string>, body: string}|null
     */
    public static function decode(string $buffer, TcpConnection $connection): ?array
    {
        $headEnd = strpos($buffer, "\r\n\r\n");
        if ($headEnd === false) {
            return null;
        }

        $rawHead = substr($buffer, 0, $headEnd);
        $body = substr($buffer, $headEnd + 4);
        $lines = explode("\r\n", $rawHead);

        if ($lines === [] || $lines[0] === '') {
            return null;
        }

        $requestLine = array_shift($lines);
        $parts = explode(' ', $requestLine, 3);

        if (count($parts) < 2) {
            return null;
        }

        $method = strtoupper($parts[0]);
        $uri = $parts[1];

        $parsedUri = parse_url($uri);
        $path = $parsedUri['path'] ?? '/';
        $query = [];

        if (isset($parsedUri['query'])) {
            parse_str($parsedUri['query'], $query);
        }

        $headers = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon !== false) {
                $k = strtolower(trim(substr($line, 0, $colon)));
                $v = trim(substr($line, $colon + 1));
                $headers[$k] = $v;
            }
        }

        return [
            'method' => $method,
            'uri' => $uri,
            'path' => $path,
            'query' => $query,
            'headers' => $headers,
            'body' => $body,
        ];
    }

    /**
     * @param array{status?: int, headers?: array<string, string>, body?: string}|string $data
     */
    public static function encode(mixed $data, TcpConnection $connection): string
    {
        if (is_string($data)) {
            return $data;
        }

        if (!is_array($data)) {
            return '';
        }

        $status = $data['status'] ?? 200;
        $headers = $data['headers'] ?? [];
        $body = $data['body'] ?? '';

        $contentType = strtolower($headers['Content-Type'] ?? $headers['content-type'] ?? '');
        $alreadyEncoded = isset($headers['Content-Encoding']) || isset($headers['content-encoding']);
        $compressible = str_starts_with($contentType, 'text/')
            || str_starts_with($contentType, 'application/json')
            || str_starts_with($contentType, 'application/javascript')
            || str_starts_with($contentType, 'image/svg+xml');

        if ($status === 200 && !$alreadyEncoded && $compressible && strlen($body) >= 512 && $connection->httpGzip && function_exists('gzencode')) {
            $compressed = Deflate::encode($body, $connection, gzip: true);
            if ($compressed !== false && strlen($compressed) < strlen($body)) {
                $body = $compressed;
                $headers['Content-Encoding'] = 'gzip';
                $headers['Vary'] ??= 'Accept-Encoding';
            }
        }

        $headers['Content-Length'] = (string) strlen($body);

        return self::head($status, $headers) . $body;
    }

    /** @param array<string, string> $headers Includes the framing for a streamed response. */
    public static function head(int $status, array $headers): string
    {
        $headers['Connection'] ??= 'keep-alive';

        $statusText = match ($status) {
            200 => 'OK',
            101 => 'Switching Protocols',
            204 => 'No Content',
            206 => 'Partial Content',
            413 => 'Content Too Large',
            416 => 'Range Not Satisfiable',
            304 => 'Not Modified',
            400 => 'Bad Request',
            404 => 'Not Found',
            500 => 'Internal Server Error',
            default => 'Response',
        };

        $head = "HTTP/1.1 {$status} {$statusText}\r\n";
        foreach ($headers as $k => $v) {
            $head .= "{$k}: {$v}\r\n";
        }
        $head .= "\r\n";

        return $head;
    }
}

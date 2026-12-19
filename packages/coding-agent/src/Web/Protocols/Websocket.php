<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web\Protocols;

use Pig\CodingAgent\Web\TcpConnection;

/**
 * Pure PHP RFC 6455 WebSocket protocol implementation.
 *
 * Implements handshake, framing, masking/unmasking, and ping/pong keep-alive.
 */
final class Websocket implements ProtocolInterface
{
    public const OPCODE_CONTINUATION = 0x0;
    public const OPCODE_TEXT = 0x1;
    public const OPCODE_BINARY = 0x2;
    public const OPCODE_CLOSE = 0x8;
    public const OPCODE_PING = 0x9;
    public const OPCODE_PONG = 0xA;

    /** Private close code displayed by pig Web's /doctor. */
    public const CLOSE_HEARTBEAT = 4001;

    private const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    /**
     * Perform RFC 6455 WebSocket opening handshake from an HTTP upgrade request.
     *
     * @param array{headers: array<string, string>} $request
     */
    public static function handshake(array $request, TcpConnection $connection): bool
    {
        $headers = $request['headers'];
        $upgrade = strtolower($headers['upgrade'] ?? '');
        $connectionHeader = strtolower($headers['connection'] ?? '');
        $key = $headers['sec-websocket-key'] ?? null;

        if ($upgrade !== 'websocket' || !str_contains($connectionHeader, 'upgrade') || $key === null) {
            return false;
        }

        $accept = base64_encode(sha1($key . self::GUID, true));
        $extensions = strtolower($headers['sec-websocket-extensions'] ?? '');
        $deflate = str_contains($extensions, 'permessage-deflate') && function_exists('deflate_init') && function_exists('inflate_init');
        $connection->websocketDeflate = $deflate;

        $handshakeResponse = "HTTP/1.1 101 Switching Protocols\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: {$accept}\r\n"
            . ($deflate ? "Sec-WebSocket-Extensions: permessage-deflate; server_no_context_takeover; client_no_context_takeover\r\n" : '')
            . "\r\n";

        // Raw send handshake bytes, then switch connection protocol to Websocket
        $connection->sendRaw($handshakeResponse);
        $connection->setProtocol(self::class);

        return true;
    }

    /**
     * Check whether the WebSocket frame in buffer is complete.
     */
    public static function input(string $buffer, TcpConnection $connection): int|false
    {
        $len = strlen($buffer);

        if ($len < 2) {
            return 0; // Need at least 2 bytes for header
        }

        $byte2 = ord($buffer[1]);
        $hasMask = ($byte2 & 0x80) !== 0;
        $payloadLen = $byte2 & 0x7F;

        $headLen = 2;

        if ($payloadLen === 126) {
            $headLen += 2;
            if ($len < $headLen) {
                return 0;
            }
            $payloadLen = unpack('n', substr($buffer, 2, 2))[1];
        } elseif ($payloadLen === 127) {
            $headLen += 8;
            if ($len < $headLen) {
                return 0;
            }
            $payloadLen = unpack('J', substr($buffer, 2, 8))[1];
        }

        if ($hasMask) {
            $headLen += 4;
        }

        $totalLen = $headLen + $payloadLen;

        if ($len < $totalLen) {
            return 0; // Incomplete frame, wait for more data
        }

        return $totalLen;
    }

    /**
     * Decode a single complete WebSocket frame into unmasked payload data.
     * Automatically replies to PING with PONG and handles CLOSE frames.
     */
    public static function decode(string $buffer, TcpConnection $connection): ?string
    {
        $byte1 = ord($buffer[0]);
        $byte2 = ord($buffer[1]);

        $final = ($byte1 & 0x80) !== 0;
        $rsv1 = ($byte1 & 0x40) !== 0;
        $opcode = $byte1 & 0x0F;
        $hasMask = ($byte2 & 0x80) !== 0;
        $payloadLen = $byte2 & 0x7F;

        $offset = 2;

        if ($payloadLen === 126) {
            $payloadLen = unpack('n', substr($buffer, 2, 2))[1];
            $offset += 2;
        } elseif ($payloadLen === 127) {
            $payloadLen = unpack('J', substr($buffer, 2, 8))[1];
            $offset += 8;
        }

        $mask = '';
        if ($hasMask) {
            $mask = substr($buffer, $offset, 4);
            $offset += 4;
        }

        $payload = substr($buffer, $offset, $payloadLen);

        if ($hasMask && $mask !== '') {
            // One string XOR rather than a byte at a time: a screenshot is megabytes.
            $payload ^= substr(str_repeat($mask, intdiv($payloadLen, 4) + 1), 0, $payloadLen);
        }

        // Automatic ping/pong keep-alive handling
        if ($opcode === self::OPCODE_PING) {
            $connection->sendRaw(self::createFrame($payload, self::OPCODE_PONG));

            return null;
        }

        // Pong frame response to server-initiated ping (keep-alive acknowledged)
        if ($opcode === self::OPCODE_PONG) {
            return null;
        }

        // Client requested connection close
        if ($opcode === self::OPCODE_CLOSE) {
            $connection->closeWebSocket();

            return null;
        }

        // A browser sends a large message as several frames: the first with its opcode and FIN
        // unset, then continuations, the last with FIN set. Control frames may come between them
        // (handled above). Each fragment on its own is not a message — handing them over one by one
        // gave the page's 6 MB screenshot to the server as three pieces of broken JSON.
        if ($opcode === self::OPCODE_CONTINUATION) {
            if ($connection->websocketDataBuffer === null) {
                $connection->close();

                return null;
            }

            $connection->websocketDataBuffer .= $payload;
        } elseif ($connection->websocketDataBuffer !== null) {
            // A new data frame before the last message finished: RFC 6455 §5.4 says fail.
            $connection->close();

            return null;
        } else {
            $connection->websocketDataBuffer = $payload;
            $connection->websocketCompressed = $rsv1 && $connection->websocketDeflate;
        }

        if (!$final) {
            return null;
        }

        $message = $connection->websocketDataBuffer;
        $compressed = $connection->websocketCompressed;
        $connection->websocketDataBuffer = null;
        $connection->websocketCompressed = false;

        if ($compressed) {
            // RFC 7692 §7.2.1 / §7.2.2: a `permessage-deflate` payload is a raw DEFLATE stream
            // flushed with `Z_SYNC_FLUSH` (`BFINAL=0`) and with the trailing `0x00 0x00 0xFF 0xFF`
            // stripped. `gzinflate()` requires a `BFINAL=1` block and fails on a browser's
            // `Z_SYNC_FLUSH` stream; `inflate_init(ZLIB_ENCODING_RAW)` + `inflate_add(..., ZLIB_SYNC_FLUSH)`
            // is the exact RFC 7692 algorithm.
            set_error_handler(static fn (): bool => true);
            try {
                $context = inflate_init(ZLIB_ENCODING_RAW);
                $inflated = $context !== false ? inflate_add($context, $message . "\x00\x00\xff\xff", ZLIB_SYNC_FLUSH) : false;
            } finally {
                restore_error_handler();
            }

            if (!is_string($inflated)) {
                $connection->close('a compressed WebSocket frame could not be inflated');

                return null;
            }

            return $inflated;
        }

        return $message;
    }

    /**
     * Send an RFC 6455 Ping control frame to client.
     */
    public static function ping(TcpConnection $connection, string $payload = ''): void
    {
        $connection->sendRaw(self::createFrame($payload, self::OPCODE_PING));
    }

    /**
     * Encode outgoing data into an RFC 6455 unmasked text frame.
     */
    public static function encode(mixed $data, TcpConnection $connection): string
    {
        $payload = self::payload($data);

        if ($connection->websocketDeflate && strlen($payload) >= 256) {
            $deflated = Deflate::encode($payload, $connection, gzip: false);
            if (is_string($deflated)) {
                if (str_ends_with($deflated, "\x00\x00\xff\xff")) {
                    $deflated = substr($deflated, 0, -4);
                }

                return self::createFrame($deflated, self::OPCODE_TEXT, compressed: true);
            }
        }

        return self::createFrame($payload, self::OPCODE_TEXT);
    }

    public static function payload(mixed $data): string
    {
        return is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * Create an unmasked WebSocket frame from server to client.
     */
    public static function createFrame(string $payload, int $opcode, bool $compressed = false): string
    {
        $firstByte = 0x80 | ($compressed ? 0x40 : 0) | ($opcode & 0x0F); // FIN = 1
        $len = strlen($payload);

        if ($len <= 125) {
            $header = chr($firstByte) . chr($len);
        } elseif ($len <= 65535) {
            $header = chr($firstByte) . chr(126) . pack('n', $len);
        } else {
            $header = chr($firstByte) . chr(127) . pack('J', $len);
        }

        return $header . $payload;
    }
}

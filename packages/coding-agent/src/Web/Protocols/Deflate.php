<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web\Protocols;

use Pig\Async\Async;
use Pig\CodingAgent\Web\TcpConnection;

/** One dictionary per HTTP body or WebSocket message, not per turn of the loop. */
final class Deflate
{
    public const int CHUNK = 64 * 1024;

    public static function encode(string $body, TcpConnection $connection, bool $gzip): string|false
    {
        $length = strlen($body);
        $last = $gzip ? ZLIB_FINISH : ZLIB_SYNC_FLUSH;
        $context = deflate_init($gzip ? ZLIB_ENCODING_GZIP : ZLIB_ENCODING_RAW, ['level' => 6]);
        if ($context === false) {
            return false;
        }
        if ($length <= self::CHUNK || \Fiber::getCurrent() === null) {
            return deflate_add($context, $body, $last);
        }

        $compressed = '';
        for ($offset = 0; $offset < $length; $offset += self::CHUNK) {
            if ($offset !== 0) {
                Async::delay(0);
                if ($connection->isClosed()) {
                    return false;
                }
            }
            $mode = $offset + self::CHUNK >= $length ? $last : ZLIB_NO_FLUSH;
            $part = deflate_add($context, substr($body, $offset, self::CHUNK), $mode);
            if ($part === false) {
                return false;
            }
            $compressed .= $part;
        }

        return $compressed;
    }
}

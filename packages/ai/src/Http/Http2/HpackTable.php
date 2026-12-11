<?php

declare(strict_types=1);

namespace Pig\Ai\Http\Http2;

use Pig\Ai\Http\HttpError;

/**
 * HPACK's indexing address space (RFC 7541 §2.3): the 61 static entries of Appendix A, then the
 * dynamic table, newest first, whose size is held under a limit by evicting the oldest.
 */
final class HpackTable
{
    /** Octets an entry costs on top of its name and value (RFC 7541 §4.1). */
    private const int ENTRY_OVERHEAD = 32;

    /** @var list<array{0: string, 1: string}> index 1 is the first */
    private const array STATIC = [
        [':authority', ''], [':method', 'GET'], [':method', 'POST'], [':path', '/'],
        [':path', '/index.html'], [':scheme', 'http'], [':scheme', 'https'], [':status', '200'],
        [':status', '204'], [':status', '206'], [':status', '304'], [':status', '400'],
        [':status', '404'], [':status', '500'], ['accept-charset', ''], ['accept-encoding', 'gzip, deflate'],
        ['accept-language', ''], ['accept-ranges', ''], ['accept', ''], ['access-control-allow-origin', ''],
        ['age', ''], ['allow', ''], ['authorization', ''], ['cache-control', ''],
        ['content-disposition', ''], ['content-encoding', ''], ['content-language', ''], ['content-length', ''],
        ['content-location', ''], ['content-range', ''], ['content-type', ''], ['cookie', ''],
        ['date', ''], ['etag', ''], ['expect', ''], ['expires', ''],
        ['from', ''], ['host', ''], ['if-match', ''], ['if-modified-since', ''],
        ['if-none-match', ''], ['if-range', ''], ['if-unmodified-since', ''], ['last-modified', ''],
        ['link', ''], ['location', ''], ['max-forwards', ''], ['proxy-authenticate', ''],
        ['proxy-authorization', ''], ['range', ''], ['referer', ''], ['refresh', ''],
        ['retry-after', ''], ['server', ''], ['set-cookie', ''], ['strict-transport-security', ''],
        ['transfer-encoding', ''], ['user-agent', ''], ['vary', ''], ['via', ''],
        ['www-authenticate', ''],
    ];

    /** @var array<string, int> O(1) lookup for first static index by header name */
    private const array STATIC_NAME_INDEX = [
        ':authority' => 1, ':method' => 2, ':path' => 4, ':scheme' => 6, ':status' => 8,
        'accept-charset' => 15, 'accept-encoding' => 16, 'accept-language' => 17, 'accept-ranges' => 18,
        'accept' => 19, 'access-control-allow-origin' => 20, 'age' => 21, 'allow' => 22,
        'authorization' => 23, 'cache-control' => 24, 'content-disposition' => 25, 'content-encoding' => 26,
        'content-language' => 27, 'content-length' => 28, 'content-location' => 29, 'content-range' => 30,
        'content-type' => 31, 'cookie' => 32, 'date' => 33, 'etag' => 34, 'expect' => 35, 'expires' => 36,
        'from' => 37, 'host' => 38, 'if-match' => 39, 'if-modified-since' => 40, 'if-none-match' => 41,
        'if-range' => 42, 'if-unmodified-since' => 43, 'last-modified' => 44, 'link' => 45, 'location' => 46,
        'max-forwards' => 47, 'proxy-authenticate' => 48, 'proxy-authorization' => 49, 'range' => 50,
        'referer' => 51, 'refresh' => 52, 'retry-after' => 53, 'server' => 54, 'set-cookie' => 55,
        'strict-transport-security' => 56, 'transfer-encoding' => 57, 'user-agent' => 58, 'vary' => 59,
        'via' => 60, 'www-authenticate' => 61,
    ];

    /** @var array<string, array<string, int>> O(1) lookup for static entries with non-empty values */
    private const array STATIC_EXACT_INDEX = [
        ':method' => ['GET' => 2, 'POST' => 3],
        ':path' => ['/' => 4, '/index.html' => 5],
        ':scheme' => ['http' => 6, 'https' => 7],
        ':status' => ['200' => 8, '204' => 9, '206' => 10, '304' => 11, '400' => 12, '404' => 13, '500' => 14],
        'accept-encoding' => ['gzip, deflate' => 16],
    ];

    /** @var list<array{0: string, 1: string}> newest first */
    private array $dynamic = [];

    private int $size = 0;

    public function __construct(private int $maxSize = 4096)
    {
    }

    /** @return array{0: string, 1: string} name and value */
    public function get(int $index): array
    {
        if ($index >= 1 && $index <= count(self::STATIC)) {
            return self::STATIC[$index - 1];
        }

        return $this->dynamic[$index - count(self::STATIC) - 1]
            ?? throw new HttpError("HPACK: index {$index} is not in the table");
    }

    public function add(string $name, string $value): void
    {
        $cost = strlen($name) + strlen($value) + self::ENTRY_OVERHEAD;

        // An entry larger than the whole table empties it and is not stored (§4.4).
        $this->evictTo($this->maxSize - $cost);

        if ($cost > $this->maxSize) {
            return;
        }

        array_unshift($this->dynamic, [$name, $value]);
        $this->size += $cost;
    }

    public function resize(int $maxSize): void
    {
        $this->maxSize = $maxSize;
        $this->evictTo($maxSize);
    }

    /**
     * The index of the entry that is $name and $value, else of one that is only $name, else 0 —
     * the static table first, as it is the cheaper to point at.
     *
     * @return array{0: int, 1: bool} the index, and whether the value matched as well
     */
    public static function findStatic(string $name, string $value): array
    {
        $nameIndex = self::STATIC_NAME_INDEX[$name] ?? 0;
        if ($nameIndex === 0) {
            return [0, false];
        }

        if ($value === '') {
            return [$nameIndex, self::STATIC[$nameIndex - 1][1] === ''];
        }

        $exact = self::STATIC_EXACT_INDEX[$name][$value] ?? null;
        if ($exact !== null) {
            return [$exact, true];
        }

        return [$nameIndex, false];
    }

    private function evictTo(int $limit): void
    {
        while ($this->size > max($limit, 0) && $this->dynamic !== []) {
            [$name, $value] = array_pop($this->dynamic);
            $this->size -= strlen($name) + strlen($value) + self::ENTRY_OVERHEAD;
        }
    }
}

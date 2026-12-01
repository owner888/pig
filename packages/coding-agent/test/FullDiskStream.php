<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

/**
 * A `full-disk://` stream wrapper for tests of what happens when a temporary file cannot be
 * written: it opens, and every write fails with ENOSPC's words, as `fwrite()` on a full disk does.
 * `$removed` lists the paths unlinked, so a test can see a partial file was cleaned up.
 */
final class FullDiskStream
{
    public const string SCHEME = 'full-disk';

    /** @var list<string> */
    public static array $removed = [];

    /** @var resource|null */
    public mixed $context = null;

    public static function register(): void
    {
        self::$removed = [];

        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
    }

    public static function unregister(): void
    {
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int|false
    {
        trigger_error('fwrite(): Write of ' . strlen($data) . ' bytes failed with errno=28 No space left on device', E_USER_WARNING);

        return false;
    }

    public function stream_close(): void
    {
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return true;
    }

    /** @return array<string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        return in_array($path, self::$removed, true) ? false : ['mode' => 0o100600, 'size' => 0];
    }

    public function unlink(string $path): bool
    {
        self::$removed[] = $path;

        return true;
    }
}

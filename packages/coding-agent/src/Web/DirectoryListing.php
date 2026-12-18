<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web;

use Pig\Async\AbortSignal;

/**
 * `/api/dirs`: a directory's subdirectories, for the page's working-directory picker — browsing
 * and completing a path before a new conversation starts there, as the terminal's `pig` simply
 * starts wherever it was run.
 *
 * Any directory this process can read: the page already has a terminal on this machine, so listing
 * folders gives it nothing it did not have. Hidden folders are left out unless asked for, and a
 * long listing is cut, so a home with ten thousand entries does not become a ten-thousand-row list.
 */
final class DirectoryListing
{
    /** More than anybody scrolls through in a picker. */
    public const int LIMIT = 500;

    /**
     * @param string $path as typed: absolute, `~` or `~/…`, or relative to `$base`; empty is `$base`
     * @return array{ok: true, path: string, parent: ?string, home: string, dirs: list<string>, truncated: bool}|array{ok: false, error: string}
     */
    public static function list(string $path, string $base, string $home, bool $hidden = false, ?AbortSignal $signal = null): array
    {
        // scandir, stat and even realpath can wait on a mounted drive. Do the whole walk
        // off the loop, returning just the picker's bounded result. No shell interpolation.
        if (\Fiber::getCurrent() !== null) {
            return self::scan(true, [$path, $base, $home, $hidden], $signal);
        }

        $real = realpath(self::wanted($path, $base, $home));
        if ($real === false || !is_dir($real)) {
            return ['ok' => false, 'error' => "Not a directory: {$path}"];
        }

        if (!is_readable($real)) {
            return ['ok' => false, 'error' => "Cannot read {$real}"];
        }

        set_error_handler(static fn (): bool => true);
        try {
            $entries = scandir($real);
        } finally {
            restore_error_handler();
        }
        if ($entries === false) {
            return ['ok' => false, 'error' => "Cannot read {$real}"];
        }

        return self::of($real, $home, array_values(array_filter($entries, static fn (string $entry): bool => is_dir("{$real}/{$entry}"))), $hidden);
    }

    /** Only filesystem completions need a scan. Command names are a fixed list. */
    private static function scan(bool $foldersOnly, array $args, ?AbortSignal $signal): array
    {
        $code = <<<'PHP'
            require $argv[1];
            [$foldersOnly, $args] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $result = $foldersOnly
                ? \Pig\CodingAgent\Web\DirectoryListing::list(...$args)
                : \Pig\CodingAgent\Web\DirectoryListing::complete(...$args);
            echo json_encode($result, JSON_THROW_ON_ERROR);
            PHP;
        $result = \Pig\Tui\Process::captureResult(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code, '--', __FILE__],
            15.0,
            null,
            $signal,
            4 * 1024 * 1024,
            json_encode([$foldersOnly, $args], JSON_THROW_ON_ERROR),
        );
        if ($result['code'] !== 0 || $result['killed']) {
            throw new \RuntimeException('Directory scan failed.');
        }
        return json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Compute terminal tab completions for command names and filesystem paths.
     *
     * @return array{prefix: string, completions: list<string>, commonPrefix: string}
     */
    public static function complete(string $line, string $cwd, string $base, ?AbortSignal $signal = null): array
    {
        $line = ltrim($line);
        if ($line === '') {
            return ['prefix' => '', 'completions' => [], 'commonPrefix' => ''];
        }

        $hasTrailingSpace = str_ends_with($line, ' ');
        $parts = preg_split('/\s+/', trim($line));
        if ($parts === false || $parts === []) {
            return ['prefix' => '', 'completions' => [], 'commonPrefix' => ''];
        }

        $tokenIndex = $hasTrailingSpace ? count($parts) : count($parts) - 1;
        $currentToken = $hasTrailingSpace ? '' : end($parts);

        $completions = [];

        // 1. Command completion at position 0
        if ($tokenIndex === 0) {
            $commonCommands = [
                'git', 'composer', 'php', 'cat', 'ls', 'cd', 'pwd', 'clear', 'rm', 'cp', 'mv',
                'mkdir', 'rmdir', 'touch', 'chmod', 'chown', 'grep', 'find', 'curl', 'wget',
                'docker', 'npm', 'node', 'yarn', 'pnpm', 'python', 'pip', 'make', 'ssh', 'tar',
                'zip', 'unzip', 'pig', 'kill', 'ps', 'top', 'df', 'du', 'head', 'tail', 'less',
                'more', 'echo', 'which', 'env', 'export', 'source'
            ];
            foreach ($commonCommands as $cmd) {
                if ($currentToken === '' || str_starts_with($cmd, $currentToken)) {
                    $completions[] = $cmd;
                }
            }
        }

        // 2. File / Path completion (at position > 0 or if token starts with ./, /, or ~)
        if ($tokenIndex > 0 || str_starts_with($currentToken, './') || str_starts_with($currentToken, '/') || str_starts_with($currentToken, '~')) {
            if (\Fiber::getCurrent() !== null) {
                return self::scan(false, [$line, $cwd, $base], $signal);
            }
            $cwd = realpath($cwd) ?: $base;
            $rawPath = $currentToken;
            $isHome = str_starts_with($rawPath, '~');
            if ($isHome) {
                $home = getenv('HOME') ?: '/';
                $expanded = $home . substr($rawPath, 1);
            } else {
                $expanded = $rawPath;
            }

            if (str_contains($expanded, '/')) {
                $lastSlash = (int) strrpos($expanded, '/');
                $dirPart = substr($expanded, 0, $lastSlash + 1);
                $filePrefix = substr($expanded, $lastSlash + 1);
                $searchDir = str_starts_with($dirPart, '/') ? $dirPart : ($cwd . '/' . $dirPart);
                $rawPrefix = substr($rawPath, 0, (int) strrpos($rawPath, '/') + 1);
            } else {
                $searchDir = $cwd;
                $filePrefix = $rawPath;
                $rawPrefix = '';
            }

            $realSearchDir = realpath($searchDir);
            if ($realSearchDir !== false && is_dir($realSearchDir) && is_readable($realSearchDir)) {
                $entries = scandir($realSearchDir) ?: [];
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    if (!str_starts_with($filePrefix, '.') && str_starts_with($entry, '.')) {
                        continue;
                    }

                    if ($filePrefix === '' || str_starts_with(strtolower($entry), strtolower($filePrefix))) {
                        $isDir = is_dir($realSearchDir . '/' . $entry);
                        $completions[] = $rawPrefix . $entry . ($isDir ? '/' : '');
                    }
                }
            }
        }

        sort($completions);
        $completions = array_values(array_unique($completions));

        $commonPrefix = '';
        if (count($completions) === 1) {
            $commonPrefix = $completions[0];
        } elseif (count($completions) > 1) {
            $first = $completions[0];
            $last = end($completions);
            $len = min(strlen($first), strlen($last));
            $i = 0;
            while ($i < $len && $first[$i] === $last[$i]) {
                $i++;
            }
            $commonPrefix = substr($first, 0, $i);
        }

        return [
            'prefix' => $currentToken,
            'completions' => $completions,
            'commonPrefix' => $commonPrefix,
        ];
    }

    /** The directory `$path` names, as typed (`list()`), before it is resolved. */
    public static function wanted(string $path, string $base, string $home): string
    {
        $path = trim($path);

        return match (true) {
            $path === '' => $base,
            $path === '~' => $home,
            str_starts_with($path, '~/') => $home . substr($path, 1),
            str_starts_with($path, '/') => $path,
            default => rtrim($base, '/') . '/' . $path,
        };
    }

    /**
     * The answer for the directory `$real` (resolved), whose subdirectories are `$dirs`: in order,
     * the hidden ones left out unless asked for, cut at `LIMIT`. Also what another machine's
     * listing is answered with (`Sandbox\SshSandbox`).
     *
     * @param list<string> $dirs
     * @return array{ok: true, path: string, parent: ?string, home: string, dirs: list<string>, truncated: bool}
     */
    public static function of(string $real, string $home, array $dirs, bool $hidden): array
    {
        $dirs = array_filter($dirs, static fn (string $entry): bool => $entry !== '.' && $entry !== '..' && ($hidden || !str_starts_with($entry, '.')));
        natcasesort($dirs);
        $dirs = array_values($dirs);

        return [
            'ok' => true,
            'path' => $real,
            'parent' => $real === '/' ? null : dirname($real),
            'home' => $home,
            'dirs' => array_slice($dirs, 0, self::LIMIT),
            'truncated' => count($dirs) > self::LIMIT,
        ];
    }
}

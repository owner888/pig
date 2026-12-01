<?php

declare(strict_types=1);

namespace Pig\Tui;

/**
 * Program Resume Protocol (OSC 7577): a program tells the terminal which command brings it back
 * after the terminal restarts. Reports are authenticated with a token the terminal puts in the
 * environment, so output that merely passes through the terminal (`cat`, logs, `ssh`) cannot
 * register commands.
 *
 * Spec: https://www.superlogical.com/rex/docs/build/program-resume
 *
 * Upstream's `program-resume.ts`: its `ProgramResumeCommand` is `$argv` and `$cwd` here, its
 * `ProgramResumeSender` the token, pid and time, and its three exports the static methods.
 */
final class ProgramResume
{
    /** Environment variable through which the terminal hands its token to the first process. */
    public const string TOKEN_ENV = 'OSC7577_TOKEN';

    /** Limits every terminal accepts. Longer reports may be ignored, which would leave an older command in place. */
    private const int MAX_SEQUENCE_BYTES = 2048;

    private const int MAX_ARGV_ELEMENTS = 64;

    /**
     * Remove the token from the environment and return it. A program that reports must not pass
     * the token on: a child that kept it could replace the parent's command or, if it runs with
     * fewer rights, register one that later runs with the user's full rights.
     */
    public static function takeToken(): ?string
    {
        $token = getenv(self::TOKEN_ENV);
        putenv(self::TOKEN_ENV);
        unset($_ENV[self::TOKEN_ENV], $_SERVER[self::TOKEN_ENV]);

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * Encode a report of the command `$argv`, run in `$cwd`. Null when the protocol cannot carry
     * the command (control characters, a relative program or cwd, or over the limits); the caller
     * then sends {@see formatClear()} so the terminal does not resume an older command in its place.
     *
     * @param list<string> $argv program and arguments; the program is a bare name looked up on PATH, or an absolute path
     * @param string|null $cwd absolute working directory to resume in
     * @param int $time seconds since the Unix epoch; terminals ignore reports far from their clock
     */
    public static function format(array $argv, ?string $cwd, string $token, int $pid, int $time): ?string
    {
        if (!self::isReportableCommand($argv, $cwd)) {
            return null;
        }

        $pairs = ['argv=' . implode(',', array_map(base64_encode(...), $argv))];

        if ($cwd !== null) {
            $pairs[] = 'cwd=' . base64_encode($cwd);
        }

        $sequence = self::formatReport($pairs, $token, $pid, $time);

        return strlen($sequence) <= self::MAX_SEQUENCE_BYTES ? $sequence : null;
    }

    /** Encode a report that removes the sender's command, for example when the user quits the program. */
    public static function formatClear(string $token, int $pid, int $time): string
    {
        return self::formatReport(['clear=1'], $token, $pid, $time);
    }

    /** @param list<string> $pairs */
    private static function formatReport(array $pairs, string $token, int $pid, int $time): string
    {
        $body = implode(':', ["pid={$pid}", "time={$time}", ...$pairs]);
        // Plain SHA-256 with the token last, not an HMAC: the spec chose it so shell scripts can report with sha256sum.
        $mac = hash('sha256', "{$body}:{$token}");

        return "\x1b]7577;{$body}:mac={$mac}\x1b\\";
    }

    private static function isReportableText(string $text): bool
    {
        // Text that is not UTF-8 has no meaning for the terminal to decode back.
        return mb_check_encoding($text, 'UTF-8') && preg_match('/[\x{0}-\x{1f}\x{7f}-\x{9f}]/u', $text) !== 1;
    }

    /** @param list<string> $argv */
    private static function isReportableCommand(array $argv, ?string $cwd): bool
    {
        $program = $argv[0] ?? null;

        if ($program === null || count($argv) > self::MAX_ARGV_ELEMENTS) {
            return false;
        }

        $isBareName = $program !== '' && !str_starts_with($program, '-') && preg_match('#[\\\\/]#', $program) !== 1;

        if (!$isBareName && !self::isAbsolute($program)) {
            return false;
        }

        if ($cwd !== null && !(self::isAbsolute($cwd) && self::isReportableText($cwd))) {
            return false;
        }

        foreach ($argv as $argument) {
            if (!self::isReportableText($argument)) {
                return false;
            }
        }

        return true;
    }

    /** Node's `path.isAbsolute()` for the platform pig runs on. */
    private static function isAbsolute(string $path): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return preg_match('#^(?:[A-Za-z]:)?[\\\\/]#', $path) === 1;
        }

        return str_starts_with($path, '/');
    }
}

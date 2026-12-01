<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Closure;
use Pig\CodingAgent\Config;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Tools\Paths;
use Pig\Tui\ProgramResume;
use Pig\Tui\Terminal;

/**
 * Tells the terminal how to resume the current session after the terminal restarts (OSC 7577).
 * Only created when the terminal supplied a token. The terminal holds one command per process; it
 * is replaced when the command changes (new, resumed or forked session, first message written) and
 * cleared when the session has no file to resume or the user quits. Ending pig through the
 * terminal (SIGHUP, SIGTERM) keeps it, because that is when the terminal needs it.
 *
 * Upstream's `program-resume-reporter.ts`, with its `getResumeArgs()` and
 * `getProgramResumeCommand()` from `interactive-mode.ts` as the static methods. A command is
 * `['argv' => list<string>, 'cwd' => string]`.
 */
final class ProgramResumeReporter
{
    /** The command the terminal holds for this process, as JSON. Null when it holds none. */
    private ?string $reported = null;

    /**
     * @param Closure(): Terminal $getTerminal
     * @param Closure(): (array{argv: list<string>, cwd: string}|null) $getResumeCommand
     */
    public function __construct(
        private readonly string $token,
        private readonly Closure $getTerminal,
        private readonly Closure $getResumeCommand,
    ) {
    }

    /**
     * Upstream's `getResumeArgs()`: the arguments that open the session in a new process, or null
     * while the session has no file to open. `--agent-dir` and `--session-dir` when those are not
     * the default, because a terminal runs the command without the environment pig was started in;
     * the session's ID, or its path when the file is not in the session directory.
     *
     * @return list<string>|null
     */
    public static function resumeArgs(?SessionManager $store): ?array
    {
        if ($store === null || !$store->isPersisted()) {
            return null;
        }

        $args = ['pig'];

        if (!Config::usesDefaultHome()) {
            $args[] = '--agent-dir';
            $args[] = Paths::resolve(Config::home(), (string) getcwd());
        }

        $sessionDir = SessionManager::sessionDir();

        if ($sessionDir !== null) {
            $args[] = '--session-dir';
            $args[] = $sessionDir;
        }

        // Upstream 9063e9d1: "An ID only finds files in the session directory; a file opened from
        // elsewhere is resumed by its path" (`pig --session /some/file.jsonl`).
        $inSessionDir = dirname($store->path) === dirname(SessionManager::sessionStore()->locationFor($store->cwd, $store->id));
        $args[] = '--session';
        $args[] = $inSessionDir ? $store->id : $store->path;

        return $args;
    }

    /** Upstream's `formatResumeCommand()`: the resume command as shell text for the person to copy. */
    public static function formatResumeCommand(?SessionManager $store): ?string
    {
        $args = self::resumeArgs($store);

        return $args === null ? null : implode(' ', array_map(self::quoteIfNeeded(...), $args));
    }

    /**
     * Upstream's `getProgramResumeCommand()`: the command printed on exit plus the restriction and
     * resource flags pig was started with, run in the session's directory. Null, so the terminal
     * clears it, when there is no session file, or when flags were typed in another directory than
     * the session's: a relative path in them would point elsewhere, and a session without its
     * restrictions must not come back.
     *
     * @param list<string> $resumeFlags `Arguments::$resumeFlags`
     * @param string $startCwd the directory pig was started in, which the flags were typed in
     * @return array{argv: list<string>, cwd: string}|null
     */
    public static function command(?SessionManager $store, array $resumeFlags, string $startCwd): ?array
    {
        $argv = self::resumeArgs($store);

        if ($argv === null || $store === null) {
            return null;
        }

        if ($resumeFlags !== [] && rtrim($store->cwd, '/') !== rtrim($startCwd, '/')) {
            return null;
        }

        return ['argv' => [...$argv, ...$resumeFlags], 'cwd' => $store->cwd];
    }

    /** Report the current command if it changed since the last report. */
    public function report(): void
    {
        $command = ($this->getResumeCommand)();

        if (self::key($command) !== $this->reported) {
            $this->send($command);
        }
    }

    /**
     * Report once the session gets a file to resume. No work while a command is reported: after
     * that it only changes on a session switch, which calls {@see report()}.
     */
    public function reportIfNone(): void
    {
        if ($this->reported === null) {
            $this->report();
        }
    }

    /**
     * Report the current command even if unchanged. A program that ran while pig was suspended may
     * have replaced pig's command in a terminal that keeps only the latest one.
     */
    public function reportAgain(): void
    {
        $command = ($this->getResumeCommand)();

        if ($command !== null || $this->reported !== null) {
            $this->send($command);
        }
    }

    /** Remove the command because the user quit. */
    public function clear(): void
    {
        if ($this->reported !== null) {
            $this->send(null);
        }
    }

    /** @param array{argv: list<string>, cwd: string}|null $command */
    private function send(?array $command): void
    {
        $pid = getmypid();
        $time = time();
        // A command the protocol cannot carry is cleared, so the terminal does not resume an older one in its place.
        $sequence = ($command === null ? null : ProgramResume::format($command['argv'], $command['cwd'], $this->token, (int) $pid, $time))
            ?? ProgramResume::formatClear($this->token, (int) $pid, $time);
        $this->reported = self::key($command);
        ($this->getTerminal)()->write($sequence);
    }

    /** @param array{argv: list<string>, cwd: string}|null $command */
    private static function key(?array $command): ?string
    {
        return $command === null ? null : json_encode($command, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Upstream's `quoteIfNeeded()`. */
    private static function quoteIfNeeded(string $value): string
    {
        if ($value !== '' && preg_match('/[^a-zA-Z0-9_\-.\/~:@]/', $value) !== 1) {
            return $value;
        }

        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}

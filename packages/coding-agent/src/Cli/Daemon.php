<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Cli;

use Pig\CodingAgent\Config;
use RuntimeException;

/**
 * A process in the background with a pid file: what `pig web start -d` does, for anything that
 * wants the same — `pig web` and an extension's own command (`CliContext::daemon()`).
 *
 * Out of `WebDaemon` rather than beside it, so the double fork, the pid file and the stop are one
 * recipe however many commands use them; the reasons for each step are `WebDaemon`'s and are
 * written there.
 *
 * - **`start()` double-forks, `setsid()`s, points the three standard streams at the log and execs
 *   the argv given** — so what runs in the background is the foreground command, byte for byte.
 * - **`<home>/<name>.pid` and `<home>/<name>.log`**: the first line of the pid file is the pid; the
 *   lines after it are the command's own notes (`pig web` keeps its host and port there).
 * - **The pid file is trusted only after `kill -0`**, and a stale one is removed on the way past.
 * - **`stop()` is SIGTERM, a bounded wait, then SIGKILL.**
 * - **`ext-posix` is probed, not required**: without it `start()` and `stop()` say so by name.
 */
final class Daemon
{
    /** How long `stop()` waits for SIGTERM before reaching for SIGKILL. */
    public const float STOP_TIMEOUT = 3.0;

    /**
     * @param string $name the pid and log files' name, `web` for `pig web`
     * @param (callable(list<string>): never)|null $exec stand-in for `pcntl_exec()` in tests
     */
    public function __construct(
        public readonly string $name,
        private readonly ?string $home = null,
        private readonly mixed $exec = null,
    ) {
    }

    public function pidFile(): string
    {
        return ($this->home ?? Config::home()) . "/{$this->name}.pid";
    }

    public function logFile(): string
    {
        return ($this->home ?? Config::home()) . "/{$this->name}.log";
    }

    /**
     * The daemon's pid, or null when there is none — a pid file naming a process that has gone
     * is removed here and reads as none, not as a running daemon.
     */
    public function runningPid(): ?int
    {
        $file = $this->pidFile();

        if (!is_file($file)) {
            return null;
        }

        $pid = (int) trim((string) file_get_contents($file));

        if ($pid <= 0 || !self::alive($pid)) {
            unlink($file);

            return null;
        }

        return $pid;
    }

    /**
     * The lines `start()` was given to keep after the pid, or `[]` when nothing runs.
     *
     * @return list<string>
     */
    public function notes(): array
    {
        if ($this->runningPid() === null) {
            return [];
        }

        $lines = explode("\n", trim((string) file_get_contents($this->pidFile())));

        return array_map(trim(...), array_slice($lines, 1));
    }

    /**
     * Double-fork into the background and exec `$argv` there; returns the daemon's pid to the
     * parent. The grandchild never returns from here.
     *
     * @param list<string> $argv the program and its arguments; a PHP script, run by `PHP_BINARY`
     * @param list<string> $notes kept in the pid file after the pid, for `notes()`
     */
    public function start(array $argv, array $notes = []): int
    {
        if (!self::hasPosix()) {
            throw new RuntimeException('running in the background needs ext-posix (for setsid)');
        }

        $home = $this->home ?? Config::home();
        if (!is_dir($home) && !mkdir($home, 0700, true) && !is_dir($home)) {
            throw new RuntimeException("cannot create {$home}");
        }

        // The pid has to travel back from the grandchild, and the parent cannot `wait()` for a
        // grandchild. A pipe is the channel: the grandchild writes its pid before exec and the
        // parent reads it after the middle child has exited.
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if ($pair === false) {
            throw new RuntimeException('Could not create a pipe to the daemon.');
        }
        [$parentEnd, $childEnd] = $pair;

        $first = pcntl_fork();
        if ($first === -1) {
            throw new RuntimeException('fork() failed.');
        }

        if ($first > 0) {
            // Parent: reap the middle child, then read the grandchild's pid.
            fclose($childEnd);
            pcntl_waitpid($first, $status);
            $pid = (int) trim((string) fgets($parentEnd));
            fclose($parentEnd);

            if ($pid <= 0) {
                throw new RuntimeException("The daemon did not start; see {$this->logFile()}.");
            }

            // The pid arrives *before* the exec, so a daemon whose exec failed has already
            // reported itself alive. Give it a moment and ask the kernel: a ✔ for a process
            // that is gone is the first version of this, and it cost a live run to find.
            usleep(300_000);
            if (!self::alive($pid)) {
                if (is_file($this->pidFile())) {
                    unlink($this->pidFile());
                }
                $tail = is_file($this->logFile()) ? trim((string) file_get_contents($this->logFile())) : '';

                throw new RuntimeException('The daemon exited at once' . ($tail !== '' ? ": {$tail}" : "; see {$this->logFile()}."));
            }

            return $pid;
        }

        // Middle child: new session, fork again, exit — so the grandchild is not a session
        // leader and can never reacquire a controlling terminal.
        //
        // Output the parent had buffered (`ob_start()`) came over with the fork, and `exit()`
        // flushes it: the parent's own lines printed a second time, by a process that never said
        // them. Dropped here, before either child can exit.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        fclose($parentEnd);
        posix_setsid();

        $second = pcntl_fork();
        if ($second === -1) {
            exit(1);
        }
        if ($second > 0) {
            exit(0);
        }

        // Grandchild: the daemon. Write the pid file and tell the parent, then point the three
        // standard streams at the log and become the command.
        $pid = getmypid();
        file_put_contents($this->pidFile(), implode("\n", [(string) $pid, ...$notes]) . "\n");
        fwrite($childEnd, $pid . "\n");
        fclose($childEnd);

        // A daemon must not hold a directory somebody wants to unmount; a command that needs its
        // directory says so in its argv (`pig web`'s `--cwd`).
        chdir('/');
        umask(0022);

        $log = $this->logFile();
        fclose(STDIN);
        fclose(STDOUT);
        fclose(STDERR);
        // Reopened in order, so they land on fds 0, 1, 2 — the ones the exec'd process inherits.
        $GLOBALS['__pig_stdin'] = fopen('/dev/null', 'r');
        $GLOBALS['__pig_stdout'] = fopen($log, 'w');
        $GLOBALS['__pig_stderr'] = fopen($log, 'a');

        $this->exec($argv);
    }

    /**
     * SIGTERM, a wait of at most `STOP_TIMEOUT`, then SIGKILL; the pid file goes. The pid that was
     * stopped, or null when nothing ran.
     */
    public function stop(): ?int
    {
        $pid = $this->runningPid();

        if ($pid === null) {
            return null;
        }

        if (!self::hasPosix()) {
            throw new RuntimeException("stopping the daemon needs ext-posix (for kill). It is pid {$pid}; `kill {$pid}` stops it.");
        }

        posix_kill($pid, SIGTERM);

        $deadline = microtime(true) + self::STOP_TIMEOUT;
        while (self::alive($pid) && microtime(true) < $deadline) {
            usleep(50_000);
        }

        if (self::alive($pid)) {
            posix_kill($pid, SIGKILL);
            usleep(100_000);
        }

        if (is_file($this->pidFile())) {
            unlink($this->pidFile());
        }

        return $pid;
    }

    /**
     * Replace this process with `$argv`; never returns on success. Separate so a test can
     * hand in a closure and watch what would have been exec'd.
     *
     * @param list<string> $argv
     */
    public function exec(array $argv): never
    {
        if ($this->exec !== null) {
            ($this->exec)($argv);
        }

        // `pcntl_exec` wants the program and its arguments apart, and PHP scripts are run through
        // the interpreter — `$argv[0]` is `bin/pig`, not an ELF.
        $php = PHP_BINARY;
        pcntl_exec($php, $argv);

        // Only reached when exec failed.
        fwrite(STDERR, "exec failed: {$php} " . implode(' ', $argv) . "\n");
        exit(127);
    }

    /**
     * `--host H` / `--host=H` and `--port N` / `--port=N` / `-p N` among a daemon command's
     * arguments, over the defaults given; the last one said wins, so a `restart` can put the
     * running daemon's in front and still be overridden. `pig web` and a package's command read
     * them alike.
     *
     * @param list<string> $args
     * @return array{string, int, ?string} host, port, and a complaint when one was malformed
     */
    public static function hostAndPort(array $args, string $host, int $port): array
    {
        for ($i = 0; $i < count($args); $i++) {
            $arg = $args[$i];

            if ($arg === '--port' || $arg === '-p') {
                $value = $args[++$i] ?? '';
                if (!ctype_digit($value) || (int) $value < 1 || (int) $value > 65535) {
                    return [$host, $port, "--port wants a number from 1 to 65535, not '{$value}'"];
                }
                $port = (int) $value;
            } elseif (str_starts_with($arg, '--port=')) {
                $value = substr($arg, 7);
                if (!ctype_digit($value) || (int) $value < 1 || (int) $value > 65535) {
                    return [$host, $port, "--port wants a number from 1 to 65535, not '{$value}'"];
                }
                $port = (int) $value;
            } elseif ($arg === '--host') {
                $host = $args[++$i] ?? '';
                if ($host === '') {
                    return [$host, $port, '--host wants an address'];
                }
            } elseif (str_starts_with($arg, '--host=')) {
                $host = substr($arg, 7);
            }
        }

        return [$host, $port, null];
    }

    public static function alive(int $pid): bool
    {
        if (self::hasPosix()) {
            return posix_kill($pid, 0) || posix_get_last_error() === 1; // EPERM: alive, not ours
        }

        // Without posix: `kill -0` through the shell. Same question, slower.
        exec('kill -0 ' . $pid . ' 2>/dev/null', $out, $code);

        return $code === 0;
    }

    public static function hasPosix(): bool
    {
        return function_exists('posix_setsid') && function_exists('posix_kill');
    }
}

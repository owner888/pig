<?php

declare(strict_types=1);

namespace Pig\Async;

use Fiber;
use Throwable;

/**
 * A host name turned into an address without holding the loop.
 *
 * `stream_socket_client()` with `STREAM_CLIENT_ASYNC_CONNECT` makes the TCP handshake
 * non-blocking but not the lookup before it: `getaddrinfo()` runs on the one thread, and a slow
 * or unreachable DNS server stopped everything — keys, Escape, the spinner — for as long as it
 * took (`PIG_STALL_LOG` caught seven seconds, and thirty at the connect timeout). PHP has no
 * asynchronous resolver, so a PHP child runs the system lookup. It returns an IPv4 or IPv6
 * literal, preferring IPv4 as before, and concurrent callers share a five-minute cache.
 *
 * A failed lookup must never hand the hostname back to `stream_socket_client()`: that would
 * repeat the lookup on the event loop. Only address literals, calls outside a coroutine and
 * hosts that explicitly opt into the blocking resolver bypass the child.
 */
final class Dns
{
    /** How long a looked-up address is used before it is asked for again, in seconds. */
    private const float TTL = 300.0;

    private const string LOOKUP = <<<'PHP'
        $host = $argv[1];
        if (function_exists('socket_addrinfo_lookup')) {
            // Leaving ai_family unset requests both families, including on PHP before it exposes AF_UNSPEC.
            $addresses = socket_addrinfo_lookup($host, null, ['ai_socktype' => SOCK_STREAM]);
            $ipv6 = '';
            foreach ($addresses ?: [] as $address) {
                $numeric = socket_addrinfo_explain($address)['ai_addr'];
                if (isset($numeric['sin_addr'])) {
                    echo $numeric['sin_addr'];
                    return;
                }
                $ipv6 = $ipv6 === '' ? ($numeric['sin6_addr'] ?? '') : $ipv6;
            }
            if ($ipv6 !== '') {
                echo $ipv6;
                return;
            }
        } else {
            $ipv4 = gethostbynamel($host);
            if ($ipv4 !== false) {
                echo $ipv4[0];
                return;
            }
        }
        // PHP without ext-sockets exposes only IPv4, and some system resolvers hide
        // AAAA when no IPv6 route is configured. Keep this last query in the child too.
        $records = function_exists('dns_get_record') ? dns_get_record($host, DNS_AAAA) : false;
        echo $records[0]['ipv6'] ?? '';
        PHP;

    private static bool $useBlockingResolver = false;

    /** @var array<string, array{0: string, 1: float}> host => address, and when it stops being used */
    private static array $cache = [];

    /** @var array<string, Future<string>> host => the lookup in flight */
    private static array $pending = [];

    /** An embedded host without a CLI can opt into resolving on the calling thread. */
    public static function useBlockingResolver(bool $enabled = true): void
    {
        self::$useBlockingResolver = $enabled;
    }

    /**
     * The numeric address to connect to, or $host itself when blocking resolution is in use.
     *
     * @throws SocketError when the lookup fails or does not answer within $timeout
     * @throws AbortError when $signal is raised first
     */
    public static function resolve(string $host, float $timeout = 30.0, ?AbortSignal $signal = null): string
    {
        $signal?->throwIfAborted();
        if (self::isLiteral($host) || Fiber::getCurrent() === null || self::$useBlockingResolver) {
            return $host;
        }

        if (PHP_BINARY === '' || !function_exists('proc_open')) {
            throw new SocketError("Cannot connect to {$host}: the DNS helper needs a PHP CLI and proc_open");
        }

        $key = strtolower($host);
        $cached = self::$cache[$key] ?? null;

        if ($cached !== null && $cached[1] > microtime(true)) {
            return $cached[0];
        }

        $lookup = self::$pending[$key] ??= self::start($host, $timeout);

        return self::wait($lookup, $host, $timeout, $signal);
    }

    /** For a test: forget every address looked up. */
    public static function forget(): void
    {
        self::$cache = [];
        self::$pending = [];
    }

    private static function isLiteral(string $host): bool
    {
        return filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false;
    }

    /** @return Future<string> */
    private static function start(string $host, float $timeout): Future
    {
        $key = strtolower($host);
        $deferred = new Deferred();

        $warning = '';
        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            // Load the CLI's existing ext-sockets when available; it is not a dependency.
            $command = [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-r', self::LOOKUP, '--', $host];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        } catch (\ValueError $error) {
            throw new SocketError("Cannot connect to {$host}: could not start the DNS helper", previous: $error);
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            $detail = $warning === '' ? '' : ": {$warning}";
            throw new SocketError("Cannot connect to {$host}: could not start the DNS helper{$detail}");
        }

        $finish = static function (string|Throwable $answer) use ($deferred, $key, $host): void {
            unset(self::$pending[$key]);

            if ($answer instanceof Throwable) {
                $deferred->error($answer);

                return;
            }

            if (!self::isLiteral($answer)) {
                $deferred->error(new SocketError("Cannot connect to {$host}: DNS lookup returned no address"));

                return;
            }

            self::$cache[$key] = [$answer, microtime(true) + self::TTL];
            $deferred->complete($answer);
        };

        stream_set_blocking($pipes[1], false);
        $loop = Loop::scheduler();
        $output = '';
        $timer = null;
        $watcher = null;

        $close = static function () use ($process, $pipes): void {
            foreach ([1, 2] as $fd) {
                if (is_resource($pipes[$fd])) {
                    fclose($pipes[$fd]);
                }
            }

            proc_close($process);
        };

        $watcher = $loop->onReadable($pipes[1], static function () use ($pipes, &$output, &$watcher, &$timer, $loop, $close, $finish): void {
            $chunk = fread($pipes[1], 4096);

            if (is_string($chunk) && $chunk !== '') {
                $output .= $chunk;
            }

            if (!feof($pipes[1])) {
                return;
            }

            $loop->cancel((string) $watcher);
            if ($timer !== null) {
                $loop->cancel($timer);
            }
            // The child has closed its output, which it does only on its way out.
            $close();
            $finish(trim($output));
        });

        if ($timeout > 0.0) {
            $timer = $loop->delay($timeout, static function () use ($process, &$watcher, $loop, $close, $finish, $host, $timeout): void {
                $loop->cancel((string) $watcher);
                proc_terminate($process, 9);
                $close();
                $finish(new SocketError(sprintf('Cannot connect to %s: looking up the address took longer than %.1fs', $host, $timeout)));
            });
        }

        return $deferred->future;
    }

    /**
     * This caller's wait for the shared lookup: its own timeout and signal, so one caller giving
     * up does not end the lookup for another.
     *
     * @param Future<string> $lookup
     */
    private static function wait(Future $lookup, string $host, float $timeout, ?AbortSignal $signal): string
    {
        $signal?->throwIfAborted();

        if ($lookup->isComplete()) {
            return $lookup->await();
        }

        $loop = Loop::scheduler();
        $mine = new Deferred();
        $timer = null;
        $listener = null;

        $settle = static function (?Throwable $error, ?string $answer = null) use ($mine, $loop, $signal, &$timer, &$listener): void {
            if ($mine->isComplete()) {
                return;
            }

            if ($timer !== null) {
                $loop->cancel($timer);
            }

            if ($listener !== null && $signal !== null) {
                $signal->removeListener($listener);
            }

            $error !== null ? $mine->error($error) : $mine->complete($answer);
        };

        $lookup->onComplete(static fn (?Throwable $error, mixed $address) => $settle($error, is_string($address) ? $address : null));

        if ($timeout > 0.0) {
            $timer = $loop->delay($timeout, static fn () => $settle(new SocketError(sprintf('Cannot connect to %s: looking up the address took longer than %.1fs', $host, $timeout))));
        }

        if ($signal !== null) {
            $listener = $signal->onAbort(static fn (string $reason) => $settle(new AbortError($reason)));
        }

        return $mine->future->await();
    }
}

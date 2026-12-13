<?php

declare(strict_types=1);

namespace Pig\Async\Test;

use PHPUnit\Framework\TestCase;
use Pig\Async\Async;
use Pig\Async\Dns;
use Pig\Async\Loop;
use Pig\Async\Socket;
use Pig\Async\SocketError;

final class DnsTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        Dns::forget();
    }

    #[\Override]
    protected function tearDown(): void
    {
        Dns::forget();
        Dns::useBlockingResolver(false);
    }

    public function testAnAddressLocalhostOrACallOutsideACoroutineIsLeftForTheConnect(): void
    {
        $this->assertSame('example.com', Dns::resolve('example.com'), 'no coroutine: resolved by the connect as before');

        Async::run(function (): void {
            $this->assertSame('127.0.0.1', Dns::resolve('127.0.0.1'));
            $this->assertSame('::1', Dns::resolve('::1'));
            $this->assertSame('[::1]', Dns::resolve('[::1]'));
        });
    }

    public function testNoAddressFailsBeforeTheSocketCanRepeatTheLookup(): void
    {
        Async::run(function (): void {
            $lookupReturned = false;
            $otherWork = Async::spawn(static function () use (&$lookupReturned): bool {
                return !$lookupReturned;
            });

            try {
                Socket::connect('pig-dns-test.invalid', 80, timeout: 10.0)->close();
                self::fail('A missing DNS answer must not reach the TCP connection');
            } catch (SocketError $error) {
                self::assertSame('Cannot connect to pig-dns-test.invalid: DNS lookup returned no address', $error->getMessage());
            } finally {
                $lookupReturned = true;
            }

            self::assertTrue($otherWork->await(), 'The loop must run other work before DNS returns');
        });
    }

    public function testLocalhostUsesTheResolverAndZeroDoesNotStartATimeout(): void
    {
        $address = Async::run(static fn (): string => Dns::resolve('localhost', 0.0));
        self::assertNotFalse(filter_var($address, FILTER_VALIDATE_IP));
    }

    public function testTheHelperStillFindsAaaaWhenTheSystemAccessorReturnsNoAddress(): void
    {
        // A machine without an IPv6 route can hide AAAA from getaddrinfo even when DNS has a record.
        // Stub only the system calls in a clean PHP child so the test needs neither public DNS nor IPv6 routing.
        $fixture = <<<'PHP'
            namespace Pig\Async\Test\ResolverFixture;
            const SOCK_STREAM = 1;
            function function_exists(string $name): bool { return true; }
            function socket_addrinfo_lookup(string $host, ?string $service, array $hints): array|false {
                if ($hints !== ['ai_socktype' => SOCK_STREAM]) {
                    throw new \LogicException('Address family must use the system default, even on PHP before AF_UNSPEC is exposed');
                }
                return $host === 'dual.test' ? ['ipv6', 'ipv4'] : false;
            }
            function socket_addrinfo_explain(string $addr): array {
                return ['ai_addr' => $addr === 'ipv4' ? ['sin_addr' => '192.0.2.8'] : ['sin6_addr' => '2001:db8::8']];
            }
            function dns_get_record(string $host, int $type): array {
                return $host === 'ipv6-only.test' && $type === DNS_AAAA ? [['ipv6' => '2001:db8::9']] : [];
            }
            PHP;
        $lookup = (new \ReflectionClass(Dns::class))->getConstant('LOOKUP');
        foreach (['dual.test' => '192.0.2.8', 'ipv6-only.test' => '2001:db8::9', 'missing.test' => ''] as $host => $expected) {
            $child = proc_open([PHP_BINARY, '-n', '-r', $fixture . "\n" . $lookup, '--', $host], [1 => ['pipe', 'w']], $pipes);
            self::assertIsResource($child);
            $answer = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame(0, proc_close($child));
            self::assertSame($expected, $answer);
        }
    }

    public function testEmbeddedHostCanExplicitlyUseTheBlockingResolver(): void
    {
        Dns::useBlockingResolver();
        self::assertSame('pig-dns-test.invalid', Async::run(static fn (): string => Dns::resolve('pig-dns-test.invalid')));
    }

    public function testALookedUpAddressIsKeptAndSharedByCallersAtOnce(): void
    {
        $host = gethostname();
        $expected = is_string($host) ? gethostbynamel($host) : false;

        if ($expected === false || $expected === []) {
            $this->markTestSkipped('this machine does not resolve its own name');
        }

        [$first, $second, $third] = Async::run(static function () use ($host): array {
            $a = Async::spawn(static fn (): string => Dns::resolve($host));
            $b = Async::spawn(static fn (): string => Dns::resolve($host));

            return [$a->await(), $b->await(), Dns::resolve($host)];
        });

        $this->assertSame($expected[0], $first);
        $this->assertSame($first, $second);
        $this->assertSame($first, $third);
    }
}

<?php

declare(strict_types=1);

namespace Pig\Async\Test;

use PHPUnit\Framework\TestCase;
use Pig\Async\AbortController;
use Pig\Async\AbortError;
use Pig\Async\Async;
use Pig\Async\AsyncError;
use Pig\Async\Channel;
use Pig\Async\Loop;
use Pig\Async\Mutex;

final class SyncTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        Loop::reset();
    }

    public function testMutexSerializesConcurrentFibersInFifoOrder(): void
    {
        $events = [];

        Async::run(static function () use (&$events): void {
            $mutex = new Mutex();
            $futures = [];
            for ($i = 1; $i <= 3; $i++) {
                $futures[] = Async::spawn(static function () use ($mutex, $i, &$events): void {
                    $mutex->synchronized(static function () use ($i, &$events): void {
                        $events[] = "enter-{$i}";
                        Async::delay(0.01);
                        $events[] = "leave-{$i}";
                    });
                });
            }
            foreach ($futures as $f) {
                $f->await();
            }
            self::assertFalse($mutex->isLocked());
        });

        self::assertSame(['enter-1', 'leave-1', 'enter-2', 'leave-2', 'enter-3', 'leave-3'], $events);
    }

    public function testMutexWaiterRespectsAbortSignal(): void
    {
        Async::run(static function (): void {
            $mutex = new Mutex();
            $mutex->lock();

            $abort = new AbortController();
            Loop::scheduler()->delay(0.01, static fn () => $abort->abort('cancelled'));

            $aborted = false;
            try {
                $mutex->lock($abort->signal);
            } catch (AbortError) {
                $aborted = true;
            }
            self::assertTrue($aborted);
            $mutex->unlock();
            self::assertFalse($mutex->isLocked());
        });
    }

    public function testUnbufferedChannelRendezvousAndClose(): void
    {
        $received = [];

        Async::run(static function () use (&$received): void {
            /** @var Channel<string> $ch */
            $ch = new Channel(0);

            $producer = Async::spawn(static function () use ($ch): void {
                $ch->push('a');
                $ch->push('b');
                $ch->close();
            });

            while (($val = $ch->pop()) !== null) {
                $received[] = $val;
            }
            $producer->await();
            self::assertTrue($ch->isClosed());
        });

        self::assertSame(['a', 'b'], $received);
    }

    public function testBufferedChannelBackpressureAndAbort(): void
    {
        $out = [];

        Async::run(static function () use (&$out): void {
            /** @var Channel<int> $ch */
            $ch = new Channel(2);
            $ch->push(1);
            $ch->push(2);
            self::assertSame(2, $ch->length());

            // 3rd push suspends until consumer pops
            $thirdDone = false;
            $sender = Async::spawn(static function () use ($ch, &$thirdDone): void {
                $ch->push(3);
                $thirdDone = true;
            });

            Async::delay(0.01);
            self::assertFalse($thirdDone);

            $out[] = $ch->pop();
            $sender->await();
            self::assertTrue($thirdDone);

            $out[] = $ch->pop();
            $out[] = $ch->pop();

            // Abort while waiting on empty channel
            $abort = new AbortController();
            Loop::scheduler()->delay(0.01, static fn () => $abort->abort('timeout'));
            $aborted = false;
            try {
                $ch->pop($abort->signal);
            } catch (AbortError) {
                $aborted = true;
            }
            self::assertTrue($aborted);

            $ch->close();
            $threw = false;
            try {
                $ch->push(4);
            } catch (AsyncError) {
                $threw = true;
            }
            self::assertTrue($threw);
        });

        self::assertSame([1, 2, 3], $out);
    }
}

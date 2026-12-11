<?php

declare(strict_types=1);

namespace Pig\Async\Test;

use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\Async\Loop;
use PHPUnit\Framework\TestCase;

final class SignalTest extends TestCase
{
    protected function setUp(): void
    {
        Loop::reset();
        if (!function_exists('pcntl_signal') || !function_exists('posix_kill')) {
            self::markTestSkipped('pcntl/posix extensions required');
        }
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    public function testOnSignalWakesIdleLoopWithoutPollingAndCleansUpOnCancel(): void
    {
        $received = [];
        $elapsed = 0.0;

        Async::run(static function () use (&$received, &$elapsed): void {
            $loop = Loop::get();
            $deferred = new Deferred();

            $sigId = $loop->onSignal(\SIGUSR2, static function (int $sig) use (&$received, $deferred, $loop, &$sigId): void {
                $received[] = $sig;
                $loop->cancel($sigId);
                if (!$deferred->isComplete()) {
                    $deferred->complete(null);
                }
            });

            $t0 = microtime(true);
            $loop->delay(0.015, static function (): void {
                posix_kill((int) getmypid(), \SIGUSR2);
            });

            $deferred->future->await();
            $elapsed = microtime(true) - $t0;
        });

        self::assertSame([\SIGUSR2], $received);
        self::assertLessThan(0.5, $elapsed, 'Signal should wake loop immediately without waiting for poll timeout');
        self::assertFalse(Loop::get()->isWatchingStreams(), 'Cancelling last signal watcher must tear down self-pipe');
        Loop::get()->turn();
        self::assertTrue(Loop::get()->isIdle(), 'Loop must return to idle after signal watcher is cancelled');
    }

    public function testMultipleListenersForSameSignalAndSelectiveCancel(): void
    {
        $hits = [];

        Async::run(static function () use (&$hits): void {
            $loop = Loop::get();
            $d1 = new Deferred();
            $d2 = new Deferred();

            $id1 = $loop->onSignal(\SIGUSR2, static function (int $sig) use (&$hits, $d1): void {
                $hits[] = "a:{$sig}";
                if (!$d1->isComplete()) {
                    $d1->complete(null);
                }
            });
            $id2 = $loop->onSignal(\SIGUSR2, static function (int $sig) use (&$hits, $d2): void {
                $hits[] = "b:{$sig}";
                if (!$d2->isComplete()) {
                    $d2->complete(null);
                }
            });

            // Cancel listener 1 before signal fires; listener 2 must still fire
            $loop->cancel($id1);
            $loop->delay(0.01, static fn () => posix_kill((int) getmypid(), \SIGUSR2));

            $d2->future->await();
            $loop->cancel($id2);
        });

        self::assertSame(['b:' . \SIGUSR2], $hits);
        self::assertFalse(Loop::get()->isWatchingStreams());
        Loop::get()->turn();
        self::assertTrue(Loop::get()->isIdle());
    }
}

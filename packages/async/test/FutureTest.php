<?php

declare(strict_types=1);

namespace Pig\Async\Test;

use Pig\Async\Async;
use Pig\Async\AsyncError;
use Pig\Async\Deferred;
use Pig\Async\Future;
use Pig\Async\Loop;
use PHPUnit\Framework\TestCase;
use Pig\Test\AssertsThrows;
use RuntimeException;

final class FutureTest extends TestCase
{
    use AssertsThrows;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
    }

    public function testAwaitOutsideACoroutineIsAnError(): void
    {
        $deferred = new Deferred();

        $this->assertThrows(
            AsyncError::class,
            fn () => $deferred->future->await(),
            'must be called inside a coroutine',
        );
    }

    public function testAnAlreadyCompleteFutureAwaitsWithoutSuspending(): void
    {
        // No Async::run(): a complete Future returns without touching the loop.
        $this->assertSame('ready', Future::complete('ready')->await());
    }

    public function testAwaitResumesWhenTheValueArrives(): void
    {
        $result = Async::run(function () {
            $deferred = new Deferred();
            Loop::get()->delay(0.01, static fn () => $deferred->complete('later'));

            return $deferred->future->await();
        });

        $this->assertSame('later', $result);
    }

    public function testAwaitRethrowsAtTheSuspensionPoint(): void
    {
        $error = $this->assertThrows(RuntimeException::class, static fn () => Async::run(function (): void {
            $deferred = new Deferred();
            Loop::get()->delay(0.01, static fn () => $deferred->error(new RuntimeException('provider exploded')));
            $deferred->future->await();
        }));

        $this->assertSame('provider exploded', $error->getMessage());
    }

    public function testCompletingTwiceIsAProgrammingError(): void
    {
        $deferred = new Deferred();
        $deferred->complete(1);

        $this->assertThrows(AsyncError::class, static fn () => $deferred->complete(2), 'already complete');
    }

    public function testCoroutinesInterleaveOnTheirOwnTimers(): void
    {
        $order = [];

        Async::run(function () use (&$order): void {
            $slow = Async::spawn(function () use (&$order): string {
                $order[] = 'slow:start';
                Async::delay(0.03);
                $order[] = 'slow:end';

                return 'SLOW';
            });

            $fast = Async::spawn(function () use (&$order): string {
                $order[] = 'fast:start';
                Async::delay(0.01);
                $order[] = 'fast:end';

                return 'FAST';
            });

            $this->assertSame('SLOW', $slow->await());
            $this->assertSame('FAST', $fast->await());
        });

        $this->assertSame(['slow:start', 'fast:start', 'fast:end', 'slow:end'], $order);
    }

    public function testAwaitingAFutureNobodyCompletesIsReportedNotHung(): void
    {
        $this->assertThrows(
            AsyncError::class,
            static fn () => Async::run(static function (): void {
                (new Deferred())->future->await();
            }),
            'ran out of work',
        );
    }

    public function testTheReportNamesWhereTheRootCoroutineWaits(): void
    {
        $line = __LINE__ + 4;

        try {
            Async::run(static function (): void {
                (new Deferred())->future->await();
            });
            $this->fail('returned');
        } catch (AsyncError $error) {
            $this->assertStringContainsString('It is suspended at: ', $error->getMessage());
            $this->assertStringContainsString(__FILE__ . ':' . $line, $error->getMessage(), 'the await that is never answered');
        }
    }

    public function testRunReturnsWhenAWatcherOutlivesTheCoroutine(): void
    {
        if (!function_exists('pcntl_alarm')) {
            self::markTestSkipped('needs ext-pcntl for the watchdog');
        }

        // A watcher on a socket nothing will ever write to — a listening server, in the
        // case that found this. The tick that finishes the coroutine used to carry on
        // into poll() and block on it forever.
        [$idle, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        Loop::get()->onReadable($idle, static function (): void {
        });

        // A regression here hangs the whole suite, so make it a failure instead.
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static fn () => throw new RuntimeException('Async::run() never returned'));
        pcntl_alarm(5);

        try {
            $result = Async::run(static function (): string {
                Async::delay(0.01);

                return 'finished';
            });
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
        }

        $this->assertSame('finished', $result);
        $this->assertTrue(is_resource($peer));
    }

    public function testARunReleasesCompletedResultsAndStillAllowsRepeatedAwaits(): void
    {
        Async::run(static function (): void {
            $future = Async::spawn(static fn () => new \stdClass());
            $ref = \WeakReference::create($future->await());
            self::assertSame($ref->get(), $future->await());
            unset($future);
            Async::delay(0);
            self::assertNull($ref->get(), 'the root is still running but the result has no readers');
        });
    }

    public function testAFailureStillBelongsToTheRunThatSpawnedIt(): void
    {
        $innerFinished = false;
        $error = $this->assertThrows(RuntimeException::class, static function () use (&$innerFinished): void {
            Async::run(static function () use (&$innerFinished): void {
                Async::spawn(static fn () => throw new RuntimeException('outer failure'));
                Async::run(static fn () => Async::delay(0));
                $innerFinished = true;
            });
        });
        self::assertTrue($innerFinished);
        self::assertSame('outer failure', $error->getMessage());
    }

    public function testACoroutineThatFailsUnobservedStillSurfaces(): void
    {
        $error = $this->assertThrows(RuntimeException::class, static fn () => Async::run(static function (): void {
            // Nobody awaits this one — upstream's floating `(async () => {...})()`.
            Async::spawn(static fn () => throw new RuntimeException('tool crashed'));
            Async::delay(0.01);
        }));

        $this->assertSame('tool crashed', $error->getMessage());
    }

    public function testAnAwaitedFailureIsNotAlsoReportedAsUnobserved(): void
    {
        $seen = null;

        Async::run(function () use (&$seen): void {
            $future = Async::spawn(static fn () => throw new RuntimeException('handled'));

            try {
                $future->await();
            } catch (RuntimeException $error) {
                $seen = $error->getMessage();
            }
        });

        $this->assertSame('handled', $seen);
    }

    public function testACallbackRegisteredAfterCompletionStillRuns(): void
    {
        // `onComplete()` has two paths and only the pending one was reached: a future that has
        // already finished defers the callback instead of queueing it, and deleting that defer
        // changed no test. A callback that never runs is whatever was waiting on it waiting for
        // ever — and `EventStream` and `Async::run()` are what register these.
        $deferred = new Deferred();
        $deferred->complete('already done');

        $seen = null;
        $deferred->future->onComplete(function (?\Throwable $error, mixed $result) use (&$seen): void {
            $seen = [$error, $result];
        });

        // Not synchronously, which is the rule the pending path is written for as well: a
        // callback must not run inside the completer's own stack.
        $this->assertNull($seen);

        Loop::get()->run();

        $this->assertSame([null, 'already done'], $seen);
    }

    /**
     * A fiber nobody references is destroyed by running its `finally` blocks, where an await cannot
     * suspend. Its callback used to stay on the future and resume the ended fiber when the future
     * completed: `Cannot resume a fiber that is not suspended`, thrown from a later, unrelated loop
     * tick — once in a while, in a full run of the suite, out of AgentSessionTest.
     */
    public function testAnAwaitInTheFinallyOfADestroyedFiberDoesNotResumeItLater(): void
    {
        $later = new Deferred();
        $reached = false;

        (static function () use ($later, &$reached): void {
            // Only the fiber and the callback it registers hold this: a cycle, for the collector.
            $never = new Deferred();
            $fiber = new \Fiber(static function () use ($never, $later, &$reached): void {
                try {
                    $never->future->await();
                } finally {
                    $reached = true;
                    $later->future->await();
                }
            });
            $fiber->start();
        })();

        // PHP's own words for an await while the fiber is being destroyed; it surfaces wherever the
        // collector happened to run.
        $error = $this->assertThrows(\FiberError::class, static fn () => gc_collect_cycles());
        $this->assertSame('Cannot suspend in a force-closed fiber', $error->getMessage());
        $this->assertTrue($reached);

        // Completing what the ended fiber was waiting for must be harmless.
        Async::run(static function () use ($later): void {
            $later->complete('done');
            Async::delay(0.001);
        });

        $this->assertTrue($later->isComplete());
    }
}

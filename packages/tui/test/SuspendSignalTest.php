<?php

declare(strict_types=1);

namespace Pig\Tui\Test;

use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\TestCase;
use Pig\Async\Loop;
use Pig\Tui\TuiMainScreen;
use Pig\Tui\TuiStopOptions;

/**
 * Upstream's `suspend-signal.test.ts` (#12272, #12339): an external SIGTSTP stopped pig without
 * restoring the terminal. The handler must be installed only while the TUI owns the terminal, so a
 * child that owns it after stop() (an external editor, an interactive command) is suspended with
 * the default action.
 */
#[RequiresFunction('pcntl_signal')]
final class SuspendSignalTest extends TestCase
{
    private ?TuiMainScreen $tui = null;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        pcntl_signal(SIGTSTP, SIG_DFL);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->tui?->stop();
        $this->tui = null;
        pcntl_signal(SIGTSTP, SIG_DFL);
        Loop::reset();
    }

    private static function listening(): bool
    {
        return pcntl_signal_get_handler(SIGTSTP) !== SIG_DFL;
    }

    public function testCallsTheHandlerOnSigtstpOnlyWhileStarted(): void
    {
        $calls = 0;
        $this->tui = new TuiMainScreen(new VirtualTerminal(40, 10));
        $this->tui->setSuspendSignalHandler(function () use (&$calls): void {
            $calls++;
        });
        $this->tui->start();
        $this->assertTrue(self::listening());

        posix_kill(posix_getpid(), SIGTSTP);
        pcntl_signal_dispatch();
        // From the loop, never from inside the signal.
        $this->assertSame(0, $calls);
        Loop::get()->tick();
        $this->assertSame(1, $calls);

        $this->tui->stop();
        $this->assertFalse(self::listening());

        $this->tui->start();
        $this->assertTrue(self::listening());
    }

    public function testDoesNotListenBeforeTheFirstStart(): void
    {
        $this->tui = new TuiMainScreen(new VirtualTerminal(40, 10));
        $this->tui->setSuspendSignalHandler(static function (): void {
        });
        $this->assertFalse(self::listening());

        $this->tui->start();
        $this->assertTrue(self::listening());
    }

    public function testKeepsListeningUntilStopHasRestoredTheTerminal(): void
    {
        $tui = new class (new VirtualTerminal(40, 10)) extends TuiMainScreen {
            /** @var list<bool> */
            public array $listeningDuringStop = [];

            #[\Override]
            protected function afterTerminalStop(TuiStopOptions $options): void
            {
                $this->listeningDuringStop[] = pcntl_signal_get_handler(SIGTSTP) !== SIG_DFL;
                parent::afterTerminalStop($options);
            }
        };
        $tui->setSuspendSignalHandler(static function (): void {
        });
        $tui->start();
        $tui->stop();

        $this->assertSame([true], $tui->listeningDuringStop);
        $this->assertFalse(self::listening());
    }

    /** A SIGTSTP that arrived while stop() restored the terminal is dropped, not run after it. */
    public function testASignalWhoseTurnComesAfterStopIsDropped(): void
    {
        $calls = 0;
        $this->tui = new TuiMainScreen(new VirtualTerminal(40, 10));
        $this->tui->setSuspendSignalHandler(function () use (&$calls): void {
            $calls++;
        });
        $this->tui->start();
        posix_kill(posix_getpid(), SIGTSTP);
        pcntl_signal_dispatch();
        $this->tui->stop();
        Loop::get()->tick();

        $this->assertSame(0, $calls);
    }

    /** Putting SIG_DFL back restores the default action, so an off/on pair would stop the process. */
    public function testDoesNotReinstallTheHandlerWhileItStaysNeeded(): void
    {
        $this->tui = new TuiMainScreen(new VirtualTerminal(40, 10));
        $this->tui->setSuspendSignalHandler(static function (): void {
        });
        $this->tui->start();
        $installed = pcntl_signal_get_handler(SIGTSTP);
        // A marker that only a reinstall would replace.
        $marker = static function (): void {
        };
        pcntl_signal(SIGTSTP, $marker);

        $this->tui->setSuspendSignalHandler(static function (): void {
        });
        $this->tui->start();

        $this->assertSame($marker, pcntl_signal_get_handler(SIGTSTP));
        pcntl_signal(SIGTSTP, $installed);
    }

    public function testAppliesAHandlerSetOrClearedWhileStartedAtOnce(): void
    {
        $this->tui = new TuiMainScreen(new VirtualTerminal(40, 10));
        $this->tui->start();
        $this->assertFalse(self::listening());

        $this->tui->setSuspendSignalHandler(static function (): void {
        });
        $this->assertTrue(self::listening());

        $this->tui->setSuspendSignalHandler(null);
        $this->assertFalse(self::listening());
    }

    public function testDoesNotListenWhenAHandlerIsSetWhileStopped(): void
    {
        $this->tui = new TuiMainScreen(new VirtualTerminal(40, 10));
        $this->tui->start();
        $this->tui->stop();
        $this->tui->setSuspendSignalHandler(static function (): void {
        });

        $this->assertFalse(self::listening());
    }
}

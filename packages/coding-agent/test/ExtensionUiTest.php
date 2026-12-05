<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Agent\AgentError;
use Pig\CodingAgent\Extensions\Events\ToolCallEvent;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionGuardedTool;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Extensions\Results\ToolCallEventResult;
use Pig\CodingAgent\Extensions\NoUi;
use Pig\CodingAgent\Interactive\BlockedStatus;
use Pig\CodingAgent\Interactive\CustomEditor;
use Pig\CodingAgent\Interactive\FooterComponent;
use Pig\CodingAgent\Interactive\TerminalUi;
use Pig\CodingAgent\Theme\Theme;
use Pig\CodingAgent\Theme\Themes;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Interactive\BorderedLoader;
use Pig\Tui\Ansi;
use Pig\Tui\Components\Editor;
use Pig\Tui\Components\SelectItem;
use Pig\Tui\Components\SelectList;
use Pig\Tui\Components\Text;
use Pig\Tui\Container;
use Pig\Tui\Test\FakeTerminal;
use Pig\Tui\TUI;
use Pig\Tui\TuiMainScreen;
use Pig\Tui\TuiError;

/**
 * Asking the person something from inside a turn.
 *
 * The interesting property is that it blocks: a handler calls `confirm()` and gets a
 * `bool` back as if nothing had happened, while underneath the fiber suspended and the
 * loop kept serving the terminal. Every test here drives that through a fake terminal —
 * spawn something that asks, type the answer, check what it was told.
 */
final class ExtensionUiTest extends TestCase
{
    use GlobalThemeFixture;

    private FakeTerminal $terminal;

    private TuiMainScreen $tui;

    private Container $chat;

    private Container $overlay;

    private CustomEditor $editor;

    private TerminalUi $ui;


    #[\Override]
    protected function setUp(): void
    {
        $this->setUpGlobalTheme();
        Loop::reset();
        $this->terminal = new FakeTerminal(80, 24);
        $this->tui = new TuiMainScreen($this->terminal);
        $this->chat = new Container();
        $this->overlay = new Container();
        $this->editor = new CustomEditor(new Editor(Themes::getEditorTheme()));

        $this->tui->addChild($this->chat);
        $this->tui->addChild($this->overlay);
        $this->tui->addChild($this->editor);
        $this->tui->setFocus($this->editor);

        $this->ui = new TerminalUi(
            $this->tui,
            $this->chat,
            $this->overlay,
            fn () => $this->editor,
            // A footer needs a session, and nothing here draws one: the keyed status is
            // what the UI writes into it, and `FooterTest` covers how that renders.
            new FooterComponent(
                new AgentSession(new Agent(new AgentOptions()), sys_get_temp_dir()),
                sys_get_temp_dir(),
            ),
        );

        // Started, because until it is the terminal does not route what is typed — and
        // what is typed is the whole subject here.
        $this->tui->start();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->tearDownGlobalTheme();
        $this->tui->stop();
    }

    private function type(string $data): void
    {
        $this->terminal->type($data);
    }

    private function screen(): string
    {
        return implode("\n", array_map(Ansi::strip(...), $this->tui->render(80)));
    }

    /** Turn the loop over until it has nothing left, so a spawned fiber can finish. */
    private function settle(): void
    {
        for ($tick = 0; $tick < 50 && !Loop::get()->isIdle(); $tick++) {
            Loop::get()->tick();
        }
    }

    // ---- select ------------------------------------------------------------------------

    public function testAChoiceComesBackAsTheStringThatWasOffered(): void
    {
        $answer = 'not asked yet';

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->select('Which one?', ['first', 'second']);
        });

        $this->settle();

        // The fiber is parked on the list, which is on screen with the keys.
        $this->assertStringContainsString('Which one?', $this->screen());
        $this->assertSame('not asked yet', $answer);

        $this->type("\x1b[B");
        $this->type("\r");
        $this->settle();

        $this->assertSame('second', $answer);
    }

    public function testEveryDialogSaysHowToAnswerIt(): void
    {
        // The one screen in pig that did not. A hook's dialog holds a *parked turn*, so "esc
        // cancels" is the line that matters most, and upstream's three components each carry
        // their own hint — `/tree`, `/resume`, `/model` and `/settings` all carry one here too.
        $dialogs = [
            'select' => fn (): mixed => $this->ui->select('Which one?', ['first', 'second']),
            'confirm' => fn (): mixed => $this->ui->confirm('Carry on?', ''),
            'input' => fn (): mixed => $this->ui->input('Ticket number?'),
            'editor' => fn (): mixed => $this->ui->editor('What should it say?'),
        ];

        foreach ($dialogs as $which => $open) {
            Async::spawn($open);
            $this->settle();

            $this->assertStringContainsString('esc to cancel', $this->screen(), $which);

            $this->type("\x1b");
            $this->settle();
        }
    }

    public function testTheMultiLineHintNamesTheKeysThatAreThere(): void
    {
        // Ctrl+G is only mentioned when there is an external editor to hand the text to, which
        // is upstream's rule: naming a key that does nothing is worse than not naming it.
        Async::spawn(fn (): mixed => $this->ui->editor('What should it say?'));
        $this->settle();

        $screen = $this->screen();

        $this->assertStringContainsString('enter to finish', $screen);
        $this->assertStringContainsString('shift+enter for a line', $screen);
        $this->assertStringNotContainsString('ctrl+g', $screen, 'no external editor was given');
    }

    public function testCtrlGIsNamedOnceThereIsSomewhereToHandTheTextTo(): void
    {
        $ui = new TerminalUi(
            $this->tui,
            $this->chat,
            $this->overlay,
            fn () => $this->editor,
            new FooterComponent(
                new AgentSession(new Agent(new AgentOptions()), sys_get_temp_dir()),
                sys_get_temp_dir(),
            ),
            static fn (string $text): string => $text,
        );

        Async::spawn(fn (): mixed => $ui->editor('What should it say?'));
        $this->settle();

        $this->assertStringContainsString('ctrl+g', $this->screen());
    }

    public function testEscapeAnswersWithNothing(): void
    {
        $answer = 'not asked yet';

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->select('Which one?', ['first', 'second']);
        });

        $this->settle();
        $this->type("\x1b");
        $this->settle();

        $this->assertNull($answer);
    }

    public function testTheDialogIsTakenDownAndTheKeysGoBackToThePrompt(): void
    {
        Async::spawn(function (): void {
            $this->ui->select('Which one?', ['first']);
        });

        $this->settle();
        $this->type("\r");
        $this->settle();

        $this->assertStringNotContainsString('Which one?', $this->screen());

        // Typing reaches the editor again rather than a list nobody can see.
        $this->type('hello');
        $this->assertSame('hello', $this->editor->text());
    }

    public function testAnEmptyListIsNotWorthOpening(): void
    {
        $answer = 'not asked yet';

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->select('Which one?', []);
        });

        $this->settle();

        $this->assertNull($answer);
        $this->assertStringNotContainsString('Which one?', $this->screen());
    }

    // ---- confirm -----------------------------------------------------------------------

    /** The case the whole thing exists for: a guard that can ask instead of guessing. */
    public function testConfirmingRunsTheAnswerBack(): void
    {
        $answer = null;

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->confirm('Run this?', 'rm -rf build');
        });

        $this->settle();
        $screen = $this->screen();

        $this->assertStringContainsString('Run this?', $screen);
        $this->assertStringContainsString('rm -rf build', $screen);

        // Yes is first, as upstream has it: Enter alone confirms, and the safe answer is escape.
        $this->type("\r");
        $this->settle();

        $this->assertTrue($answer);
    }

    /**
     * A hundred-line command in the permission gate's confirm: in fullscreen the dock cut what did
     * not fit from the bottom, which was the Yes / No — a dialog with the keys and nothing to answer.
     * The title now keeps its first and last lines within half the screen, and says what is between.
     */
    public function testALongMessageLeavesTheChoicesOnScreen(): void
    {
        $answer = null;
        $command = implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 100)));

        Async::spawn(function () use (&$answer, $command): void {
            $answer = $this->ui->confirm('Run this?', $command);
        });

        $this->settle();
        $lines = $this->tui->render(80);
        $screen = implode("\n", array_map(Ansi::strip(...), $lines));

        $this->assertMatchesRegularExpression('/→ Yes\s+No/s', $screen);
        $this->assertStringContainsString('Run this?', $screen, 'the head stays');
        $this->assertStringContainsString('line 100', $screen, 'and the tail');
        $this->assertStringNotContainsString('line 50', $screen);
        $this->assertMatchesRegularExpression('/… \d+ more lines …/', $screen);
        $this->assertLessThan(24, count($lines), 'a dialog that fits the 24-row terminal');

        $this->type("\r");
        $this->settle();

        $this->assertTrue($answer);
    }

    public function testTheDefaultChoiceIsYesAndNoIsOneKeyDown(): void
    {
        $answer = null;

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->confirm('Run this?', 'rm -rf build');
        });

        $this->settle();
        $this->assertMatchesRegularExpression('/→ Yes\s+No/s', $this->screen(), "upstream's order, [\"Yes\", \"No\"]");
        $this->type("\x1b[B");
        $this->type("\r");
        $this->settle();

        $this->assertFalse($answer);
    }

    public function testAConfirmWithATimeoutCountsDownAndRunsOutAsANo(): void
    {
        $answer = 'unanswered';

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->confirm('Run this?', 'rm -rf build', ['timeout' => 2000]);
        });

        // Upstream's `CountdownTimer`: the seconds left in the title, one fewer each second.
        Loop::get()->tick();
        $this->assertMatchesRegularExpression('/Run this\? — rm -rf build \([12]s\)/', $this->screen());
        $this->assertSame('unanswered', $answer);

        for ($tick = 0; $tick < 20 && $answer === 'unanswered'; $tick++) {
            Loop::get()->tick();
        }

        $this->assertFalse($answer, 'out of time is the escape answer');
        $this->assertStringNotContainsString('Run this?', $this->screen(), 'and the dialog is gone');
    }

    public function testAnAnswerBeforeTheTimeoutStopsTheClock(): void
    {
        $answer = null;

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->select('Which?', ['a', 'b'], ['timeout' => 5000]);
        });

        $this->settleWithoutTimers();
        $this->assertStringContainsString('Which? (5s)', $this->screen());
        $this->type("\r");
        $this->settleWithoutTimers();

        $this->assertSame('a', $answer);
        $this->assertTrue(Loop::get()->isIdle(), 'no countdown left running');
    }

    /** A few ticks with a zero-wait timer in front of each, so a pending countdown is not waited out. */
    private function settleWithoutTimers(): void
    {
        for ($tick = 0; $tick < 10; $tick++) {
            Loop::get()->delay(0.0, static fn () => null);
            Loop::get()->tick();
        }
    }

    public function testEscapingAConfirmIsANo(): void
    {
        $answer = null;

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->confirm('Run this?', 'rm -rf build');
        });

        $this->settle();
        $this->type("\x1b");
        $this->settle();

        $this->assertFalse($answer);
    }

    public function testAConfirmWithNoMessageJustAsksTheTitle(): void
    {
        Async::spawn(function (): void {
            $this->ui->confirm('Carry on?', '');
        });

        $this->settle();

        $this->assertStringContainsString('Carry on?', $this->screen());
        $this->assertStringNotContainsString('—', $this->screen());
    }

    // ---- input -------------------------------------------------------------------------

    public function testTypedTextComesBack(): void
    {
        $answer = null;

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->input('Ticket number?');
        });

        $this->settle();

        $this->assertStringContainsString('Ticket number?', $this->screen());

        $this->type('PIG-7');
        $this->type("\r");
        $this->settle();

        $this->assertSame('PIG-7', $answer);
    }

    public function testAnEmptyLineIsAnAnswerAndNotACancellation(): void
    {
        $answer = 'not asked yet';

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->input('Anything to add?');
        });

        $this->settle();
        $this->type("\r");
        $this->settle();

        $this->assertSame('', $answer);
    }

    /**
     * The reason `Input` grew a cancel handler.
     *
     * Without it there is no way out of a prompt opened in front of a suspended fiber,
     * and the session has to be killed.
     */
    public function testEscapingAnInputAnswersWithNothing(): void
    {
        $answer = 'not asked yet';

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->input('Ticket number?');
        });

        $this->settle();
        $this->type("\x1b");
        $this->settle();

        $this->assertNull($answer);
        $this->assertStringNotContainsString('Ticket number?', $this->screen());
    }

    public function testAPlaceholderIsShownWithTheTitle(): void
    {
        Async::spawn(function (): void {
            $this->ui->input('Ticket number?', 'PIG-123');
        });

        $this->settle();

        $this->assertStringContainsString('Ticket number? (PIG-123)', $this->screen());
    }

    // ---- editor ------------------------------------------------------------------------

    public function testTheMultiLineEditorComesBackWithWhatWasTyped(): void
    {
        $answer = null;

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->editor('What should it say?');
        });

        $this->settle();

        $this->assertStringContainsString('What should it say?', $this->screen());

        $this->type('a line');
        $this->type("\r");
        $this->settle();

        $this->assertSame('a line', $answer);
    }

    public function testItIsPrefilledAndTheTextCanBeAddedTo(): void
    {
        $answer = null;

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->editor('Edit this', 'the first part');
        });

        $this->settle();

        $this->assertStringContainsString('the first part', $this->screen());

        $this->type(' and the second');
        $this->type("\r");
        $this->settle();

        $this->assertSame('the first part and the second', $answer);
    }

    /** Enter finishes, so a second line needs the other key — and has to actually work. */
    public function testShiftEnterAddsALineRatherThanFinishing(): void
    {
        $answer = null;

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->editor('Edit this');
        });

        $this->settle();
        $this->type('first');
        $this->type("\x1b[13;2u");
        $this->type('second');
        $this->type("\r");
        $this->settle();

        $this->assertSame("first\nsecond", $answer);
    }

    public function testEscapingTheEditorAnswersWithNothing(): void
    {
        $answer = 'not asked yet';

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->editor('Edit this', 'something');
        });

        $this->settle();
        $this->type("\x1b");
        $this->settle();

        $this->assertNull($answer);
        $this->assertStringNotContainsString('Edit this', $this->screen());
    }

    /**
     * Ctrl+G inside the dialog is the same hand-off as Ctrl+G at the prompt.
     *
     * The real one stops the TUI and runs `$VISUAL`, which a test cannot do; what is
     * checked is the seam — the text goes out, what comes back is what is in the editor,
     * and the dialog is still open and still focused afterwards.
     */
    public function testCtrlGHandsTheTextOutAndPutsBackWhatComesIn(): void
    {
        $seen = null;
        $ui = $this->withExternalEditor(function (string $text) use (&$seen): ?string {
            $seen = $text;

            return 'what the editor saved';
        });

        $answer = null;

        Async::spawn(function () use ($ui, &$answer): void {
            $answer = $ui->editor('Edit this', 'before');
        });

        $this->settle();
        $this->type("\x07");
        $this->settle();

        $this->assertSame('before', $seen);
        $this->assertStringContainsString('what the editor saved', $this->screen());

        // Still the dialog's question, so Enter answers it rather than sending a prompt.
        $this->type("\r");
        $this->settle();

        $this->assertSame('what the editor saved', $answer);
    }

    public function testAnEditorThatCancelledLeavesTheTextAlone(): void
    {
        $ui = $this->withExternalEditor(static fn (): ?string => null);
        $answer = null;

        Async::spawn(function () use ($ui, &$answer): void {
            $answer = $ui->editor('Edit this', 'before');
        });

        $this->settle();
        $this->type("\x07");
        $this->type("\r");
        $this->settle();

        $this->assertSame('before', $answer);
    }

    public function testWithNoHandOffCtrlGDoesNothingRatherThanBreaking(): void
    {
        $answer = null;

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->editor('Edit this', 'before');
        });

        $this->settle();
        $this->type("\x07");
        $this->type("\r");
        $this->settle();

        $this->assertSame('before', $answer);
    }

    // ---- custom ------------------------------------------------------------------------

    public function testACustomDialogGetsTheScreenAndAnswersThroughDone(): void
    {
        $answer = null;

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->custom(function (TUI $tui, Theme $theme, \Pig\CodingAgent\Keybindings $keybindings, callable $done) {
                $list = new SelectList(
                    [new SelectItem('7', 'seven'), new SelectItem('8', 'eight')],
                    4,
                    Themes::getSelectListTheme(),
                );

                $list->setSelectHandler(static fn (SelectItem $item) => $done((int) $item->value));
                $list->setCancelHandler(static fn () => $done(null));

                return $list;
            });
        });

        $this->settle();

        $this->assertStringContainsString('seven', $this->screen());

        $this->type("\x1b[B");
        $this->type("\r");
        $this->settle();

        $this->assertSame(8, $answer);
    }

    public function testCustomOverlayReceivesKeybindingsAndHandleAndStaysBlockedWhileHidden(): void
    {
        $reported = [];
        $keys = new \Pig\CodingAgent\Keybindings();
        $ui = new TerminalUi($this->tui, $this->chat, $this->overlay, fn () => $this->editor,
            new FooterComponent(new AgentSession(new Agent(new AgentOptions()), sys_get_temp_dir()), sys_get_temp_dir()),
            keybindings: $keys,
            onBlocked: static function (?BlockedStatus $blocked) use (&$reported): void { $reported[] = $blocked; },
        );
        $state = (object) ['disposed' => 0];
        $done = $handle = null;
        $answer = 'waiting';
        $blocked = new BlockedStatus('question', 'Overlay waiting');
        Async::spawn(function () use ($ui, $keys, $state, $blocked, &$done, &$handle, &$answer): void {
            $answer = $ui->custom(function (TUI $tui, Theme $theme, \Pig\CodingAgent\Keybindings $keybindings, callable $finish) use ($keys, $state, &$done): \Pig\Tui\Component {
                $this->assertSame($keys, $keybindings);
                $done = $finish;
                return new class($state) implements \Pig\Tui\Component {
                    public function __construct(private readonly object $state) {}
                    public function render(int $width): array { return ['fixture overlay']; }
                    public function invalidate(): void {}
                    public function dispose(): void { $this->state->disposed++; }
                };
            }, [
                'overlay' => true,
                'overlayOptions' => static fn () => new \Pig\Tui\OverlayOptions(width: 24),
                'onHandle' => static function (\Pig\Tui\OverlayHandle $opened) use (&$handle): void { $handle = $opened; },
                'blocked' => $blocked,
            ]);
        });
        $this->settle();
        $this->assertStringContainsString('fixture overlay', Ansi::strip($this->terminal->output()));
        $this->assertInstanceOf(\Pig\Tui\OverlayHandle::class, $handle);
        $this->assertTrue($handle->isFocused());
        $this->assertSame([$blocked], $reported);
        $this->terminal->clearWrites();
        $handle->setHidden(true);
        $this->settle();
        $this->assertTrue($handle->isHidden());
        $this->assertNull($handle->getBounds());
        $this->assertStringNotContainsString('fixture overlay', Ansi::strip($this->terminal->output()));
        $this->assertSame([$blocked], $reported, 'hidden is not done');
        $handle->setHidden(false);
        $this->settle();
        $this->assertTrue($handle->isFocused());
        $done('finished');
        $done('ignored');
        $this->settle();
        $this->assertSame('finished', $answer);
        $this->assertSame(1, $state->disposed);
        $this->assertSame([$blocked, null], $reported);
        $this->assertSame($this->editor, $this->tui->getFocusedComponent());
    }

    public function testInlineConfirmRestoresFocusToTheCustomOverlayItCovered(): void
    {
        $handle = null;
        $answer = 'waiting';
        Async::spawn(function () use (&$handle, &$answer): void {
            $answer = $this->ui->custom(static function ($tui, $theme, $keys, $done): SelectList {
                $list = new SelectList([new SelectItem('chosen', 'Overlay choice')], 2, Themes::getSelectListTheme());
                $list->setSelectHandler(static fn (SelectItem $item) => $done($item->value));
                return $list;
            }, [
                'overlay' => true,
                'onHandle' => static function (\Pig\Tui\OverlayHandle $opened) use (&$handle): void { $handle = $opened; },
            ]);
        });
        $this->settle();
        $this->assertTrue($handle->isFocused());
        $confirmed = null;
        Async::spawn(function () use (&$confirmed): void { $confirmed = $this->ui->confirm('Confirm explicitly?', ''); });
        $this->settle();
        $this->assertFalse($handle->isFocused());
        $this->type("\r");
        $this->settle();
        $this->assertTrue($confirmed);
        $this->assertTrue($handle->isFocused());
        $this->type("\r");
        $this->settle();
        $this->assertSame('chosen', $answer);
    }

    public function testWithdrawingCustomOverlaysResolvesTheirWaitingFactories(): void
    {
        $result = 'waiting';
        Async::spawn(function () use (&$result): void {
            $result = $this->ui->custom(static fn () => new Text('temporary overlay', 0, 0), [
                'overlay' => true, 'overlayOptions' => new \Pig\Tui\OverlayOptions(nonCapturing: true),
            ]);
        });
        $this->settle();
        $this->assertStringContainsString('temporary overlay', Ansi::strip($this->terminal->output()));
        $this->assertSame($this->editor, $this->tui->getFocusedComponent());
        $this->terminal->clearWrites();
        $this->ui->withdrawCustomOverlays();
        $this->settle();
        $this->assertNull($result);
        $this->assertStringNotContainsString('temporary overlay', Ansi::strip($this->terminal->output()));
    }

    /** Upstream's `custom(..., { blocked })`: reported while it is on screen, and only when asked. */
    public function testACustomDialogReportsBlockedOnlyWhenItSaysSo(): void
    {
        $reported = [];
        $ui = new TerminalUi(
            $this->tui,
            $this->chat,
            $this->overlay,
            fn () => $this->editor,
            new FooterComponent(
                new AgentSession(new Agent(new AgentOptions()), sys_get_temp_dir()),
                sys_get_temp_dir(),
            ),
            onBlocked: static function (?BlockedStatus $blocked) use (&$reported): void {
                $reported[] = $blocked;
            },
        );
        $list = static function (TUI $tui, Theme $theme, \Pig\CodingAgent\Keybindings $keybindings, callable $done): SelectList {
            $list = new SelectList([new SelectItem('a', 'only')], 2, Themes::getSelectListTheme());
            $list->setSelectHandler(static fn () => $done('a'));

            return $list;
        };

        Async::spawn(static fn (): mixed => $ui->custom($list));
        $this->settle();
        $this->type("\r");
        $this->settle();
        $this->assertSame([null, null], $reported);

        $reported = [];
        $asked = new BlockedStatus('question', 'Pick one');
        Async::spawn(static fn (): mixed => $ui->custom($list, ['blocked' => $asked]));
        $this->settle();
        $this->assertSame([$asked], $reported);
        $this->type("\r");
        $this->settle();
        $this->assertSame([$asked, null], $reported);
    }

    /** Upstream 642a705e: `blockedKind` sets the kind a dialog reports; the message is the title's first line. */
    public function testADialogReportsTheBlockedKindItIsGiven(): void
    {
        $reported = [];
        $ui = new TerminalUi(
            $this->tui,
            $this->chat,
            $this->overlay,
            fn () => $this->editor,
            new FooterComponent(
                new AgentSession(new Agent(new AgentOptions()), sys_get_temp_dir()),
                sys_get_temp_dir(),
            ),
            onBlocked: static function (?BlockedStatus $blocked) use (&$reported): void {
                $reported[] = $blocked === null ? null : [$blocked->kind, $blocked->message];
            },
        );

        Async::spawn(static fn (): ?string => $ui->select("Deploy to production?\nfrom main", ['Deploy', 'Cancel'], ['blockedKind' => 'permission']));
        $this->settle();
        $this->type("\r");
        $this->settle();
        Async::spawn(static fn (): ?string => $ui->select('Pick one', ['a', 'b']));
        $this->settle();
        $this->type("\r");
        $this->settle();
        Async::spawn(static fn (): bool => $ui->confirm('Log in?', 'to Acme', ['blockedKind' => 'auth']));
        $this->settle();
        $this->type("\r");
        $this->settle();
        Async::spawn(static fn (): bool => $ui->confirm('Allow bash?', ''));
        $this->settle();
        $this->type("\r");
        $this->settle();
        Async::spawn(static fn (): ?string => $ui->input('Token', opts: ['blockedKind' => 'auth']));
        $this->settle();
        $this->type("\r");
        $this->settle();

        $this->assertSame([
            ['permission', 'Deploy to production?'], null,
            ['question', 'Pick one'], null,
            ['auth', 'Log in?'], null,
            ['permission', 'Allow bash?'], null,
            ['auth', 'Token'], null,
        ], $reported);
    }

    public function testACustomDialogIsTakenDownWhenItIsDone(): void
    {
        Async::spawn(function (): void {
            $this->ui->custom(function (TUI $tui, Theme $theme, \Pig\CodingAgent\Keybindings $keybindings, callable $done) {
                $list = new SelectList([new SelectItem('a', 'only')], 2, Themes::getSelectListTheme());
                $list->setSelectHandler(static fn () => $done('a'));

                return $list;
            });
        });

        $this->settle();
        $this->type("\r");
        $this->settle();

        $this->assertStringNotContainsString('only', $this->screen());

        $this->type('back to the prompt');
        $this->assertSame('back to the prompt', $this->editor->text());
    }

    /** Two handlers firing on one key is a hook's mistake, not a reason to break the turn. */
    public function testCallingDoneTwiceResolvesOnce(): void
    {
        $answer = 'not asked yet';

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->custom(function (TUI $tui, Theme $theme, \Pig\CodingAgent\Keybindings $keybindings, callable $done) {
                $list = new SelectList([new SelectItem('a', 'only')], 2, Themes::getSelectListTheme());
                $list->setSelectHandler(static function () use ($done): void {
                    $done('first');
                    $done('second');
                });

                return $list;
            });
        });

        $this->settle();
        $this->type("\r");
        $this->settle();

        $this->assertSame('first', $answer);
    }

    public function testAFactoryThatReturnsSomethingElseIsRefused(): void
    {
        $thrown = null;

        Async::spawn(function () use (&$thrown): void {
            try {
                $this->ui->custom(static fn () => 'not a component');
            } catch (TuiError $error) {
                $thrown = $error;
            }
        });

        $this->settle();

        $this->assertStringContainsString('must return a component, got string', (string) $thrown?->getMessage());
    }

    /** And the refusal must not leave the UI thinking a dialog is still open. */
    public function testARefusedFactoryDoesNotWedgeTheNextQuestion(): void
    {
        Async::spawn(function (): void {
            try {
                $this->ui->custom(static fn () => 'not a component');
            } catch (TuiError) {
                // The point is what happens next.
            }
        });

        $this->settle();

        $answer = null;

        Async::spawn(function () use (&$answer): void {
            $answer = $this->ui->confirm('Still working?', '');
        });

        $this->settle();
        $this->type("\x1b[B");
        $this->type("\r");
        $this->settle();

        $this->assertFalse($answer, 'the next question works, and was answered no');
    }

    // ---- one on top of another (upstream #11166) -----------------------------------------

    /**
     * A second dialog goes on top of the first, and answering it brings the first back. pig used
     * to refuse the second, which lost the question; upstream's used to replace the first, which
     * left its promise pending for ever.
     */
    public function testASecondDialogStacksAndTheFirstComesBackWhenItIsAnswered(): void
    {
        $first = 'not answered';
        $second = 'not answered';

        Async::spawn(function () use (&$first): void {
            $first = $this->ui->confirm('First?', '');
        });
        $this->settle();

        Async::spawn(function () use (&$second): void {
            $second = $this->ui->select('Second?', ['a', 'b']);
        });
        $this->settle();

        $this->assertStringContainsString('Second?', $this->screen());
        $this->assertStringNotContainsString('First?', $this->screen(), 'only the top one shows');

        $this->type("\x1b[B");
        $this->type("\r");
        $this->settle();

        $this->assertSame('b', $second);
        $this->assertSame('not answered', $first);
        $this->assertStringContainsString('First?', $this->screen());

        $this->type("\r");
        $this->settle();

        $this->assertTrue($first);
        $this->type('back to the prompt');
        $this->assertSame('back to the prompt', $this->editor->text());
    }

    public function testSelectAndConfirmBothDismissOnTheirOptionSignal(): void
    {
        foreach (['select', 'confirm'] as $kind) {
            $abort = new \Pig\Async\AbortController();
            $answer = 'not answered';
            Async::spawn(function () use ($kind, $abort, &$answer): void {
                $opts = ['signal' => $abort->signal];
                $answer = $kind === 'select'
                    ? $this->ui->select('Signal choice?', ['a', 'b'], $opts)
                    : $this->ui->confirm('Signal choice?', 'Confirm explicitly', $opts);
            });
            $this->settle();
            $this->assertStringContainsString('Signal choice?', $this->screen());
            $abort->abort();
            $this->settle();
            $this->assertSame($kind === 'select' ? null : false, $answer);
            $this->assertStringNotContainsString('Signal choice?', $this->screen());
        }
    }

    public function testAHiddenDialogWhoseSignalAbortsIsTakenOutAndTheVisibleOneStays(): void
    {
        $abort = new \Pig\Async\AbortController();
        $first = 'not answered';
        $second = 'not answered';

        Async::spawn(function () use (&$first, $abort): void {
            $first = $this->ui->input('First?', opts: ['signal' => $abort->signal]);
        });
        $this->settle();

        Async::spawn(function () use (&$second): void {
            $second = $this->ui->confirm('Second?', '');
        });
        $this->settle();

        $abort->abort();
        $this->settle();

        $this->assertNull($first);
        $this->assertStringContainsString('Second?', $this->screen());

        $this->type("\r");
        $this->settle();

        $this->assertTrue($second);
        $this->assertStringNotContainsString('First?', $this->screen(), 'the aborted one does not come back');
    }

    public function testAConfirmOpenedOverACustomComponentGivesItBackAfterwards(): void
    {
        $custom = 'not done';
        $confirmed = 'not answered';
        $finish = null;

        Async::spawn(function () use (&$custom, &$finish): void {
            $custom = $this->ui->custom(static function (TUI $tui, Theme $theme, \Pig\CodingAgent\Keybindings $keybindings, callable $done) use (&$finish) {
                $finish = $done;

                return new Text('custom form');
            });
        });
        $this->settle();

        Async::spawn(function () use (&$confirmed): void {
            $confirmed = $this->ui->confirm('Discard?', '');
        });
        $this->settle();

        $this->assertStringContainsString('Discard?', $this->screen());

        $this->type("\x1b");
        $this->settle();

        $this->assertFalse($confirmed);
        $this->assertStringContainsString('custom form', $this->screen());

        $finish('kept');
        $this->settle();

        $this->assertSame('kept', $custom);
        $this->assertStringNotContainsString('custom form', $this->screen());
    }

    public function testADialogIsRefusedWhileSomethingElseHoldsTheOverlay(): void
    {
        // What `/settings` and the pickers put there. `TerminalUi` cannot tell what it is and
        // does not need to: something with the focus is in the way.
        $this->overlay->addChild(new Text('Settings — enter to change, esc when done'));

        $answered = 'not asked yet';

        Async::spawn(function () use (&$answered): void {
            $answered = $this->ui->select('Which one?', ['a', 'b']);
        });

        $this->settle();

        // Refused, not stacked: opening on top used to clear the container and take the
        // person's screen away under them. Null is what escape answers, so the turn carries
        // on as if they had declined.
        $this->assertNull($answered);
        $this->assertStringContainsString('Settings —', $this->screen());
        $this->assertStringNotContainsString('Which one?', $this->screen());
    }

    public function testARefusedDialogSaysWhyRatherThanFailingQuietly(): void
    {
        $this->overlay->addChild(new Text('Pick a model — enter to switch, esc to cancel'));

        Async::spawn(function (): void {
            $this->ui->confirm('Force push?', '');
        });

        $this->settle();

        // A tool that was denied with nothing on screen about it is a tool that looks broken.
        $this->assertStringContainsString('Something is open on screen', $this->screen());
    }

    public function testTheOverlayBeingFreeAgainLetsTheNextOneThrough(): void
    {
        $this->overlay->addChild(new Text('in the way'));
        $this->overlay->clear();

        $answered = 'not asked yet';

        Async::spawn(function () use (&$answered): void {
            $answered = $this->ui->select('Which one?', ['a', 'b']);
        });

        $this->settle();

        // The refusal must not be sticky: the overlay is the state, so nothing has to be
        // reset for this to work.
        $this->assertSame('not asked yet', $answered, 'still waiting on an answer');
        $this->assertStringContainsString('Which one?', $this->screen());
    }

    public function testAnotherDialogCanBeOpenedOnceTheFirstIsAnswered(): void
    {
        $answers = [];

        Async::spawn(function () use (&$answers): void {
            $answers[] = $this->ui->confirm('First?', '');
            $answers[] = $this->ui->confirm('Second?', '');
        });

        $this->settle();
        $this->type("\x1b[B");
        $this->type("\r");
        $this->settle();

        $this->assertStringContainsString('Second?', $this->screen());

        $this->type("\x1b[B");
        $this->type("\r");
        $this->settle();

        $this->assertSame([false, false], $answers);
    }

    // ---- the rest ----------------------------------------------------------------------

    public function testNotifyPutsALineInTheTranscript(): void
    {
        $this->ui->notify('the deploy finished');

        $this->assertStringContainsString('the deploy finished', $this->screen());
    }

    public function testAWarningAndAnErrorAreLabelled(): void
    {
        $this->ui->notify('slow', 'warning');
        $this->ui->notify('broken', 'error');
        $screen = $this->screen();

        $this->assertStringContainsString('Warning: slow', $screen);
        $this->assertStringContainsString('Error: broken', $screen);
    }

    public function testTheEditorCanBeReadAndWritten(): void
    {
        $this->ui->setEditorText('a prompt someone else wrote');

        $this->assertSame('a prompt someone else wrote', $this->ui->getEditorText());
        $this->assertSame('a prompt someone else wrote', $this->editor->text());
    }

    public function testTheThemeIsTheOneOnNow(): void
    {
        $this->assertSame(Themes::theme(), $this->ui->theme());

        Themes::setTheme('light');

        $this->assertSame(Themes::theme(), $this->ui->theme());
        $this->assertSame('light', $this->ui->theme()->name);
    }

    // ---- no terminal -------------------------------------------------------------------

    public function testWithNoUiNothingIsChosenAndNothingIsConfirmed(): void
    {
        $ui = new NoUi();

        $this->assertNull($ui->select('Which one?', ['a']));
        $this->assertNull($ui->input('Anything?'));
        $this->assertSame('', $ui->getEditorText());
        $this->assertSame(Themes::theme(), $ui->theme());
    }

    /** A guard nobody can answer has not been answered yes. */
    public function testWithNoUiConfirmIsNo(): void
    {
        $this->assertFalse((new NoUi())->confirm('Run this?', 'rm -rf /'));
    }

    public function testNoUiIsAHookUi(): void
    {
        $this->assertInstanceOf(ExtensionUi::class, new NoUi());
        $this->assertInstanceOf(ExtensionUi::class, $this->ui);
    }

    // ---- the whole chain ---------------------------------------------------------------

    /**
     * The thing this was built for: a guard that asks.
     *
     * Tool call → `tool_call` hook → `confirm()` → the fiber parks on a dialog → a
     * keystroke → the answer → the tool runs or does not. Every layer is the real one; only
     * the terminal is fake.
     */
    public function testAGuardCanAskBeforeLettingAToolRun(): void
    {
        $tool = new RecordingTool();
        $wrapped = $this->guarded($tool);
        $result = null;

        Async::spawn(function () use ($wrapped, &$result): void {
            $result = $wrapped->execute('1', ['path' => 'build']);
        });

        $this->settle();

        // Parked mid-call: nothing has run and the question is on screen.
        $this->assertSame(0, $tool->calls);
        $this->assertStringContainsString('Let read run?', $this->screen());

        $this->type("\r");
        $this->settle();

        $this->assertSame(1, $tool->calls);
        $this->assertSame('read build', $result?->content[0]->text);
    }

    public function testSayingNoBlocksTheCallWithAReasonTheModelCanRead(): void
    {
        $tool = new RecordingTool();
        $wrapped = $this->guarded($tool);
        $error = null;

        Async::spawn(function () use ($wrapped, &$error): void {
            try {
                $wrapped->execute('1', ['path' => 'build']);
            } catch (AgentError $thrown) {
                $error = $thrown;
            }
        });

        $this->settle();
        $this->type("\x1b[B");
        $this->type("\r");
        $this->settle();

        $this->assertSame(0, $tool->calls);
        $this->assertSame('You said no.', $error?->getMessage());
    }

    /** Escape is a no, so walking away from the question does not wave the tool through. */
    public function testEscapingTheQuestionBlocksTheCall(): void
    {
        $tool = new RecordingTool();
        $wrapped = $this->guarded($tool);

        Async::spawn(function () use ($wrapped): void {
            try {
                $wrapped->execute('1', ['path' => 'build']);
            } catch (AgentError) {
                // The point is that it threw.
            }
        });

        $this->settle();
        $this->type("\x1b");
        $this->settle();

        $this->assertSame(0, $tool->calls);
    }

    /** A second UI over the same screen, with a stand-in for the `$VISUAL` hand-off. */
    private function withExternalEditor(\Closure $externalEditor): TerminalUi
    {
        return new TerminalUi(
            $this->tui,
            $this->chat,
            $this->overlay,
            fn () => $this->editor,
            new FooterComponent(
                new AgentSession(new Agent(new AgentOptions()), sys_get_temp_dir()),
                sys_get_temp_dir(),
            ),
            $externalEditor,
        );
    }

    /** A hook wrapped around $tool that asks the person before every call. */
    private function guarded(RecordingTool $tool): ExtensionGuardedTool
    {
        $api = new ExtensionApi('.', 'ask.php');
        $api->on('tool_call', static function (ToolCallEvent $event, ExtensionContext $ctx) {
            return $ctx->ui->confirm("Let {$event->toolName} run?", (string) ($event->input['path'] ?? ''))
                ? null
                : new ToolCallEventResult(block: true, reason: 'You said no.');
        });

        $runner = new ExtensionRunner([new LoadedExtension('ask.php', 'ask.php', 'ask', $api)], '.');
        $runner->initialize(getModel: static fn () => null, ui: $this->ui);

        return new ExtensionGuardedTool($tool, $runner);
    }

    // ---- ui_prompt_start / ui_prompt_end (upstream's wrapUIPromptContext) -----------------

    public function testAQuestionIsAnnouncedToTheHooksAndSoIsItsAnswer(): void
    {
        $heard = [];
        $api = new ExtensionApi('.', 'ask.php');
        $api->on('tool_call', static function (ToolCallEvent $event, ExtensionContext $ctx) {
            return $ctx->ui->confirm("Let {$event->toolName} run?", 'x') ? null : new ToolCallEventResult(block: true, reason: 'no');
        });
        $api->on('ui_prompt_start', static function (mixed $event) use (&$heard): null {
            $heard[] = ['start', $event->kind, $event->title, $event->reason];

            return null;
        });
        $api->on('ui_prompt_end', static function (mixed $event) use (&$heard): null {
            $heard[] = ['end', $event->kind, $event->title, $event->reason];

            return null;
        });

        $runner = new ExtensionRunner([new LoadedExtension('ask.php', 'ask.php', 'ask', $api)], '.');
        $runner->initialize(getModel: static fn () => null, ui: $this->ui);
        $tool = new ExtensionGuardedTool(new RecordingTool(), $runner);

        $result = null;
        Async::spawn(static function () use ($tool, &$result): void {
            $result = $tool->execute('1', ['path' => 'a'], null, null);
        });
        $this->settle();

        // Said while the dialog is up, so a terminal can show the wait before the answer.
        $this->assertSame([['start', 'confirm', 'Let read run?', 'ui_prompt']], $heard);

        $this->type("\r");
        $this->settle();

        $this->assertSame(['end', 'confirm', 'Let read run?', 'ui_prompt'], $heard[1] ?? null);
        $this->assertNotNull($result);
    }

    public function testNoUiAnnouncesNoPromptBecauseItAsksNobody(): void
    {
        $heard = 0;
        $api = new ExtensionApi('.', 'ask.php');
        $api->on('tool_call', static fn (ToolCallEvent $event, ExtensionContext $ctx) => $ctx->ui->confirm('?', '') ? null : new ToolCallEventResult(block: true, reason: 'no'));
        $api->on('ui_prompt_start', static function () use (&$heard): null {
            $heard++;

            return null;
        });

        $runner = new ExtensionRunner([new LoadedExtension('ask.php', 'ask.php', 'ask', $api)], '.');
        $runner->initialize(getModel: static fn () => null, ui: new NoUi());

        // Nobody to ask, so the guard's safe answer blocks the call — and no prompt was ever up.
        $this->expectException(AgentError::class);

        try {
            (new ExtensionGuardedTool(new RecordingTool(), $runner))->execute('1', ['path' => 'a'], null, null);
        } finally {
            $this->settle();
            $this->assertSame(0, $heard);
        }
    }

    // ---- a loader a hook can put up ------------------------------------------------------

    public function testABorderedLoaderDrawsItsRulesAroundTheSpinner(): void
    {
        $loader = new BorderedLoader($this->tui, 'Fetching the thing…');

        try {
            $lines = array_map(Ansi::strip(...), $loader->render(30));
            $drawn = implode("\n", $lines);

            $this->assertStringStartsWith('─', $lines[0]);
            $this->assertStringStartsWith('─', $lines[count($lines) - 1]);
            $this->assertStringContainsString('Fetching the thing…', $drawn);
            // What the rules are for: this is a wait, and a wait with nothing around it reads
            // as output that stopped.
            $this->assertStringContainsString('esc cancel', $drawn);
        } finally {
            $loader->dispose();
        }
    }

    public function testEscapeOnABorderedLoaderAbortsWhatItIsWaitingOn(): void
    {
        $loader = new BorderedLoader($this->tui, 'Waiting…');

        try {
            $signal = $loader->signal();
            $this->assertFalse($signal->aborted());

            $loader->handleInput("\x1b");

            // The lesson from `SelectSubmenu`: a `Container` forwards drawing and nothing
            // else, so one given the focus eats every key — and here the key it would eat is
            // the only one that stops the wait.
            $this->assertTrue($signal->aborted());
        } finally {
            $loader->dispose();
        }
    }

    public function testARunningBorderedLoaderNeverLetsTheLoopSettleAndADisposedOneDoes(): void
    {
        $loader = new BorderedLoader($this->tui, 'Waiting…');

        // The spinner reschedules itself, so there is always another timer pending — the loop
        // can be ticked forever and never run out of work. A loader nobody disposed of is a
        // `bin/pig` that never exits, which is why `dispose()` is not a nicety.
        $this->assertFalse($this->settles(), 'still ticking');

        $loader->dispose();

        $this->assertTrue($this->settles(), 'and now there is nothing left to do');
    }

    /**
     * Whether the loop runs out of work if left to itself.
     *
     * Not `isIdle()` on its own, which was the first version of this and was wrong: a pending
     * render counts as work, so the answer is false for a moment after anything asks to be
     * drawn — including a loader that has just been disposed of. The question worth asking is
     * whether the work *ends*.
     */
    private function settles(int $ticks = 40): bool
    {
        for ($tick = 0; $tick < $ticks && !Loop::get()->isIdle(); $tick++) {
            Loop::get()->tick();
        }

        return Loop::get()->isIdle();
    }
}

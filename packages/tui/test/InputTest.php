<?php

declare(strict_types=1);

namespace Pig\Tui\Test;

use PHPUnit\Framework\TestCase;
use Pig\Tui\Ansi;
use Pig\Tui\Components\Input;
use Pig\Tui\FakeCursor;
use Pig\Tui\Width;

final class InputTest extends TestCase
{
    private Input $input;

    #[\Override]
    protected function setUp(): void
    {
        \Pig\Tui\Keybindings::reset();
        $this->input = new Input();
    }

    #[\Override]
    protected function tearDown(): void
    {
        \Pig\Tui\Keybindings::reset();
    }

    public function testUndoTakesBackAWordAtATime(): void
    {
        foreach (str_split('one two') as $char) {
            $this->input->handleInput($char);
        }

        $this->input->handleInput("\x1f"); // ctrl+- (ctrl+_ without the protocol): tui.editor.undo
        $this->assertSame('one', $this->input->value());
        $this->input->handleInput("\x1f");
        $this->assertSame('', $this->input->value());
    }

    public function testKilledTextYanksBackAndYankPopCyclesIt(): void
    {
        $this->given('alpha beta');
        $this->type("\x17"); // ctrl+w: beta
        $this->type("\x15"); // ctrl+u: alpha, accumulated into the same kill
        $this->assertSame('', $this->input->value());
        $this->type("\x19"); // ctrl+y
        $this->assertSame('alpha beta', $this->input->value());

        $this->given('one two');
        $this->type(["\x01", "\x1bd"]); // home, then alt+d: deleteWordForward
        $this->assertSame(' two', $this->input->value());
        $this->type(["\x05", "\x19", "\x1by"]); // end, yank `one`, then yank-pop to the older kill
        $this->assertSame(' twoalpha beta', $this->input->value());
    }

    public function testTheKeysAreTheRegistrys(): void
    {
        \Pig\Tui\Keybindings::setKeybindings(new \Pig\Tui\KeybindingsManager(\Pig\Tui\Keybindings::definitions(), ['tui.input.submit' => ['ctrl+o']]));
        $submitted = null;
        $this->input->setSubmitHandler(static function (string $value) use (&$submitted): void {
            $submitted = $value;
        });

        $this->type(['h', 'i', "\r"]);
        $this->assertNull($submitted, 'enter is no longer submit');
        $this->type("\x0f");
        $this->assertSame('hi', $submitted);
    }

    /** @param list<string> $keys */
    private function type(array|string $keys): void
    {
        foreach ((array) $keys as $key) {
            $this->input->handleInput($key);
        }
    }

    /** Set the value and put the cursor at the end, the way typing would leave it. */
    private function given(string $value): void
    {
        $this->input->setValue($value);
        $this->input->handleInput("\x05");
    }

    /** The rendered line with escape codes taken out. */
    private function visible(int $width = 40): string
    {
        return rtrim(Ansi::strip($this->input->render($width)[0]));
    }

    public function testTypingBuildsTheValue(): void
    {
        $this->type(['h', 'i']);

        $this->assertSame('hi', $this->input->value());
        $this->assertSame('> hi', $this->visible());
    }

    public function testControlBytesAreNotInserted(): void
    {
        $this->type(["\x00", "\x1b", "\x7f", 'a']);

        // A stray escape byte in the buffer is text the user can neither see nor delete.
        $this->assertSame('a', $this->input->value());
    }

    public function testEnterSubmitsTheValueAndLeavesIt(): void
    {
        $submitted = null;
        $this->input->setSubmitHandler(static function (string $value) use (&$submitted): void {
            $submitted = $value;
        });

        $this->type(['h', 'i', "\r"]);

        $this->assertSame('hi', $submitted);
        $this->assertSame('hi', $this->input->value());
    }

    public function testBackspaceRemovesAWholeGrapheme(): void
    {
        $this->given("ab👨‍👩‍👧‍👦");
        $this->type("\x7f");

        // One press, one family — not one of its four people and half a joiner.
        $this->assertSame('ab', $this->input->value());
    }

    public function testArrowsStepByGraphemeNotByByte(): void
    {
        $this->given('中文');
        $this->type("\x1b[D");

        $this->assertSame(3, $this->input->cursor());

        $this->type("\x1b[D");
        $this->assertSame(0, $this->input->cursor());

        // Off the left edge is a no-op, not a negative offset.
        $this->type("\x1b[D");
        $this->assertSame(0, $this->input->cursor());
    }

    public function testDeleteWordBeforeStopsAtChinesePunctuation(): void
    {
        $this->given('你好，世界！');
        // Press Ctrl+W once to delete "！"
        $this->type("\x17");
        $this->assertSame('你好，世界', $this->input->value());

        // Press Ctrl+W second time to delete "世界", stopping at "，"
        $this->type("\x17");
        $this->assertSame('你好，', $this->input->value());

        // Press Ctrl+W third time to delete "，"
        $this->type("\x17");
        $this->assertSame('你好', $this->input->value());
    }

    public function testDeleteRemovesForwards(): void
    {
        $this->given('abc');
        $this->type(["\x1b[D", "\x1b[3~"]);

        $this->assertSame('ab', $this->input->value());
    }

    public function testCtrlAAndCtrlEJumpToTheEnds(): void
    {
        $this->given('hello');
        $this->type("\x01");
        $this->assertSame(0, $this->input->cursor());

        $this->type("\x05");
        $this->assertSame(5, $this->input->cursor());
    }

    public function testCtrlUAndCtrlKCutEitherSideOfTheCursor(): void
    {
        $this->given('hello world');
        $this->type(["\x01", "\x1b[C", "\x1b[C", "\x1b[C", "\x1b[C", "\x1b[C", "\x0b"]);
        $this->assertSame('hello', $this->input->value());

        $this->type("\x15");
        $this->assertSame('', $this->input->value());
    }

    public function testCtrlWStopsWhereTheKindOfCharacterChanges(): void
    {
        $this->given('cd src/pig');
        $this->type("\x17");
        $this->assertSame('cd src/', $this->input->value());

        // The separator is its own run, so a path comes off a piece at a time.
        $this->type("\x17");
        $this->assertSame('cd src', $this->input->value());
    }

    public function testCtrlWSkipsTrailingSpacesFirst(): void
    {
        $this->given('hello world   ');
        $this->type("\x17");

        $this->assertSame('hello ', $this->input->value());
    }

    public function testWordMovementGoesBothWays(): void
    {
        $this->given('one two three');
        $this->type("\x1b[1;5D");
        $this->assertSame(8, $this->input->cursor());

        $this->type("\x1b[1;5D");
        $this->assertSame(4, $this->input->cursor());

        $this->type("\x1b[1;5C");
        $this->assertSame(7, $this->input->cursor());
    }

    public function testAPasteArrivesAsOneInsertion(): void
    {
        $this->type("\x1b[200~pasted text\x1b[201~");

        $this->assertSame('pasted text', $this->input->value());
    }

    public function testAPasteSplitAcrossChunksIsStillOneInsertion(): void
    {
        $this->type(["\x1b[200~one ", 'two ', "three\x1b[201~"]);

        $this->assertSame('one two three', $this->input->value());
    }

    public function testNewlinesInAPasteDoNotSubmit(): void
    {
        $submitted = 0;
        $this->input->setSubmitHandler(static function () use (&$submitted): void {
            $submitted++;
        });

        $this->type("\x1b[200~line one\nline two\x1b[201~");

        $this->assertSame('line oneline two', $this->input->value());
        $this->assertSame(0, $submitted);
    }

    public function testInputAfterAPasteIsStillRead(): void
    {
        $this->type("\x1b[200~pasted\x1b[201~!");

        $this->assertSame('pasted!', $this->input->value());
    }

    public function testTwoPastesInOneReadBothArrive(): void
    {
        // Paste twice in quick succession and the terminal writes both bracketed blocks before
        // anything reads: one chunk, two complete pastes. Stripping *every* start marker ran them
        // together, so the first end marker closed the pair and the second paste's text was
        // dropped — silently, which is the worst way for a paste to go missing.
        $this->type("\x1b[200~first \x1b[201~\x1b[200~second\x1b[201~");

        $this->assertSame('first second', $this->input->value());
    }

    public function testAStartMarkerInsideAPasteIsNotTextAndIsNotTheEndOfIt(): void
    {
        // xterm does not escape the markers in what it sends, so a paste can carry one. Upstream
        // inserts it verbatim — an escape sequence in the prompt, which is exactly what
        // `Chars::isPrintable()` keeps out of every other door — and if it arrives in a later
        // chunk, upstream's check runs before its in-paste branch and throws away everything
        // collected so far.
        $this->type("\x1b[200~before \x1b[200~after\x1b[201~");
        $this->assertSame('before after', $this->input->value());

        $this->input = new Input();
        $this->type(["\x1b[200~first half ", "\x1b[200~second half\x1b[201~"]);
        $this->assertSame('first half second half', $this->input->value());
    }

    /** Upstream #12676: a shorter value replacing a longer one puts the cursor at its end, a boundary. */
    public function testSettingAShorterValuePutsTheCursorAtItsEnd(): void
    {
        $this->given('abcdef');
        $this->type(["\x1b[D", "\x1b[D"]);

        $this->input->setValue('你好');

        $this->assertSame(strlen('你好'), $this->input->cursor());
        $this->type("\x7f");
        $this->assertSame('你', $this->input->value());
    }

    /** Upstream 1baa4244: setValue is an undo step and ends the typing before it. */
    public function testSetValueIsAnUndoStepAndEndsTheEditBeforeIt(): void
    {
        $this->type(str_split('abc'));
        $this->input->setValue('');
        $this->type(str_split('xyz'));

        $this->type("\x1f");
        $this->assertSame('', $this->input->value(), 'undo removes what was typed after the clear');
        $this->type("\x1f");
        $this->assertSame('abc', $this->input->value(), 'and then brings back the cleared value');
    }

    public function testTheLineIsAlwaysExactlyTheTerminalWidth(): void
    {
        $this->given(str_repeat('中', 30));

        foreach ([10, 21, 40] as $width) {
            $this->assertSame($width, Width::visible($this->input->render($width)[0]), "at width {$width}");
        }
    }

    public function testLongTextScrollsToKeepTheCursorInView(): void
    {
        $this->given(str_repeat('a', 50) . 'END');

        $line = $this->visible(20);

        // The cursor is at the end, so the end is what has to be on screen.
        $this->assertStringEndsWith('END', $line);
    }

    public function testScrollingBacksUpWhenTheCursorMovesLeft(): void
    {
        $this->input->setValue('START' . str_repeat('a', 50));
        $this->type("\x01");

        $this->assertStringContainsString('START', $this->visible(20));
    }

    public function testTheCursorIsDrawnAsAReversedCell(): void
    {
        $this->input->setValue('ab');
        $this->type("\x01");

        // Reverse video, not a real cursor: the terminal's own cursor is hidden, because
        // one cursor that the renderer controls is easier than two that disagree.
        $this->assertStringContainsString(FakeCursor::renderFakeCursor('a'), $this->input->render(20)[0]);
    }

    /**
     * Upstream #12740: Shift+Backspace and Shift+Delete delete here as in the editor. Only the kitty
     * encoding: pig does not turn on xterm's modifyOtherKeys, whose `\e[27;2;127~` upstream also tests.
     */
    public function testShiftBackspaceAndShiftDeleteDelete(): void
    {
        $this->given('abc');
        $this->type("\x1b[127;2u");
        $this->assertSame('ab', $this->input->value());

        $this->type("\x01");
        $this->type("\x1b[3;2~");
        $this->assertSame('b', $this->input->value());
    }

    /** Upstream #12676: typing and Backspace continue a prefilled value. */
    public function testSetValuePutsTheCursorAfterTheValue(): void
    {
        $this->input->setValue('son');
        $this->type(str_split('net'));
        $this->assertSame('sonnet', $this->input->value());

        $this->type("\x7f");
        $this->assertSame('sonne', $this->input->value());
    }

    public function testACursorPastTheEndStillGetsACell(): void
    {
        $this->given('ab');

        $this->assertStringContainsString(FakeCursor::renderFakeCursor(' '), $this->input->render(20)[0]);
    }

    // ---- the way out -------------------------------------------------------------------

    public function testEscapeCancels(): void
    {
        $cancelled = 0;
        $this->input->setCancelHandler(static function () use (&$cancelled): void {
            $cancelled++;
        });

        $this->type("\x1b");

        $this->assertSame(1, $cancelled);
    }

    public function testCtrlCCancelsToo(): void
    {
        $cancelled = 0;
        $this->input->setCancelHandler(static function () use (&$cancelled): void {
            $cancelled++;
        });

        $this->type("\x03");

        $this->assertSame(1, $cancelled);
    }

    /** Cancelling is not submitting: whoever asked gets no value, not an empty one. */
    public function testCancellingDoesNotSubmit(): void
    {
        $submitted = null;
        $this->input->setCancelHandler(static fn () => null);
        $this->input->setSubmitHandler(static function (string $value) use (&$submitted): void {
            $submitted = $value;
        });

        $this->type(['a', "\x1b"]);

        $this->assertNull($submitted);
        $this->assertSame('a', $this->input->value());
    }

    /**
     * With nobody listening, escape is not text.
     *
     * Every input pig opened before this was one somebody had asked for, so there was no
     * handler and no escape key; what there must not be is an escape character inserted
     * into the value.
     */
    public function testWithNoHandlerEscapeIsIgnoredRatherThanTyped(): void
    {
        $this->type(['a', "\x1b", 'b']);

        $this->assertSame('ab', $this->input->value());
    }

    public function testAnArrowKeyStillMovesRatherThanCancelling(): void
    {
        $cancelled = 0;
        $this->input->setCancelHandler(static function () use (&$cancelled): void {
            $cancelled++;
        });

        $this->type(['a', 'b', "\x1b[D"]);

        $this->assertSame(0, $cancelled);
        $this->assertSame(1, $this->input->cursor());
    }

    public function testAWidthWithNoRoomForTextIsJustThePrompt(): void
    {
        $this->given('hello');

        $this->assertSame(['> '], $this->input->render(2));
    }

    // ---- where the terminal's own cursor goes -------------------------------------------

    public function testTheCaretIsAfterThePromptWhenNothingHasBeenTyped(): void
    {
        // Row 0 always: this component is one line. The column is the prompt's width, which
        // is where an input method has to draw for the composing text to appear in the box.
        $this->assertSame([0, 2], self::cursorAt($this->input, 40));
    }

    public function testTheCaretFollowsTheText(): void
    {
        $this->given('hello');

        $this->assertSame([0, 7], self::cursorAt($this->input, 40));

        $this->type("\x1b[D");

        $this->assertSame([0, 6], self::cursorAt($this->input, 40));
    }

    public function testTheCaretIsMeasuredInColumnsNotCharacters(): void
    {
        // Two characters, four columns. Reporting 2 would put the candidate list half way
        // back along what was already typed — which is the whole bug the interface exists
        // for, one component over.
        $this->given('你好');

        $this->assertSame([0, 6], self::cursorAt($this->input, 40));
    }

    public function testTheCaretStaysInsideAScrolledWindow(): void
    {
        $this->given('0123456789abcdef');

        [$row, $column] = self::cursorAt($this->input, 10);

        $this->assertSame(0, $row);
        $this->assertLessThan(10, $column);
        $this->assertGreaterThanOrEqual(2, $column);
    }

    public function testThereIsNoCaretWhenThereIsNoRoomForText(): void
    {
        // The same width at which `render()` gives up and draws the prompt alone.
        $this->assertNull(self::cursorAt($this->input, 2));
    }

    /**
     * Where the component puts `TUI::CURSOR_MARKER` while focused — the hardware cursor, which is
     * where an input method composes.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function cursorAt(\Pig\Tui\Components\Input $component, int $width): ?array
    {
        $wasFocused = $component->focused;
        $component->focused = true;
        $lines = $component->render($width);
        $component->focused = $wasFocused;
        foreach ($lines as $row => $line) {
            $at = strpos($line, \Pig\Tui\TUI::CURSOR_MARKER);
            if ($at !== false) {
                return [$row, \Pig\Tui\Width::visible(substr($line, 0, $at))];
            }
        }

        return null;
    }
}

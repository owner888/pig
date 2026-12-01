<?php

declare(strict_types=1);

namespace Pig\Tui\Test;

use PHPUnit\Framework\TestCase;
use Pig\Tui\Ansi;
use Pig\Tui\Autocomplete\AutocompleteItem;
use Pig\Tui\Autocomplete\CombinedAutocompleteProvider;
use Pig\Tui\Autocomplete\SlashCommand;
use Pig\Tui\Components\Editor;
use Pig\Tui\FakeCursor;
use Pig\Tui\Keybindings;
use Pig\Tui\KeybindingsManager;
use Pig\Tui\Width;

final class EditorTest extends TestCase
{
    private Editor $editor;

    #[\Override]
    protected function setUp(): void
    {
        Keybindings::reset();
        $this->editor = new Editor();
    }

    #[\Override]
    protected function tearDown(): void
    {
        Keybindings::reset();
    }

    private function type(string ...$keys): void
    {
        foreach ($keys as $key) {
            $this->editor->handleInput($key);
        }
    }

    private function typeText(string $text): void
    {
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $this->editor->handleInput($char);
        }
    }

    /** The drawn rows between the two rules, with escape codes taken out. */
    private function rows(int $width = 40): array
    {
        $lines = array_map(Ansi::strip(...), $this->editor->render($width));

        return array_map(rtrim(...), array_slice($lines, 1, -1));
    }

    public function testAnEmptyEditorIsARuleACursorAndARule(): void
    {
        $lines = $this->editor->render(10);

        $this->assertCount(3, $lines);
        $this->assertSame(str_repeat('─', 10), Ansi::strip($lines[0]));
        $this->assertStringContainsString(FakeCursor::renderFakeCursor(' '), $lines[1]);
    }

    public function testTypingLandsInTheText(): void
    {
        $this->typeText('hello');

        $this->assertSame('hello', $this->editor->text());
        $this->assertSame(['hello'], $this->rows());
    }

    public function testEnterSubmitsAndClearsTheEditor(): void
    {
        $submitted = null;
        $this->editor->setSubmitHandler(static function (string $text) use (&$submitted): void {
            $submitted = $text;
        });

        $this->typeText('  hello  ');
        $this->type("\r");

        $this->assertSame('hello', $submitted);
        $this->assertSame('', $this->editor->text());
    }

    public function testUndoIsAWordAtATimeAndCoversDeletions(): void
    {
        $this->typeText('one two');
        $this->type("\x17"); // ctrl+w
        $this->assertSame('one ', $this->editor->text());

        $this->type("\x1f"); // ctrl+-: undo the kill
        $this->assertSame('one two', $this->editor->text());
        // Upstream's fish-style steps: a space starts one, so ` two` goes in one.
        $this->type("\x1f");
        $this->assertSame('one', $this->editor->text());
        $this->type("\x1f");
        $this->assertSame('', $this->editor->text());
    }

    public function testKillRingYankAndYankPop(): void
    {
        $this->typeText('alpha beta');
        $this->type("\x17", "\x17"); // two kills accumulate: "alpha beta"
        $this->typeText('x');
        $this->type("\x15"); // ctrl+u: a separate kill, "x"
        $this->assertSame('', $this->editor->text());

        $this->type("\x19"); // ctrl+y: the newest
        $this->assertSame('x', $this->editor->text());
        $this->type("\x1by"); // alt+y: swapped for the one before
        $this->assertSame('alpha beta', $this->editor->text());
    }

    public function testDeleteWordForwardAndTheJumps(): void
    {
        $this->typeText('foo bar baz');
        $this->type("\x01"); // ctrl+a
        $this->type("\x1bd"); // alt+d
        $this->assertSame(' bar baz', $this->editor->text());

        $this->type("\x1d", 'z'); // ctrl+]: jump forward to `z`
        $this->assertSame(['line' => 0, 'col' => 7], $this->editor->cursor());
        $this->type("\x1b\x1d", 'b'); // ctrl+alt+]: jump back to `b`
        $this->assertSame(['line' => 0, 'col' => 5], $this->editor->cursor());
    }

    public function testTheDedicatedHistoryKeysWorkWhenBound(): void
    {
        Keybindings::setKeybindings(new KeybindingsManager(Keybindings::definitions(), ['tui.editor.historyPrevious' => ['ctrl+p']]));
        $this->editor->addToHistory('earlier');
        $this->typeText('draft');

        // Mid-text, where Up would only move the cursor: the history key browses anyway.
        $this->type("\x10");
        $this->assertSame('earlier', $this->editor->text());
    }

    public function testCommandEnterSubmitsOnlyWhenItIsBoundToSubmit(): void
    {
        $submitted = null;
        $this->editor->setSubmitHandler(static function (string $text) use (&$submitted): void {
            $submitted = $text;
        });

        $this->typeText('  command enter message  ');
        // Kitty protocol Command+Enter is \x1b[13;9u (modifier 8 + 1 = 9). Upstream's
        // `tui.input.submit` is `enter` alone, so by default it does nothing.
        $this->type("\x1b[13;9u");
        $this->assertNull($submitted);

        Keybindings::setKeybindings(new KeybindingsManager(Keybindings::definitions(), ['tui.input.submit' => ['enter', 'command+enter']]));
        $this->type("\x1b[13;9u");

        $this->assertSame('command enter message', $submitted);
        $this->assertSame('', $this->editor->text());
    }

    public function testSubmitCanBeTurnedOffWhileTheAgentIsBusy(): void
    {
        $submitted = 0;
        $this->editor->setSubmitHandler(static function () use (&$submitted): void {
            $submitted++;
        });
        $this->editor->disableSubmit = true;

        $this->typeText('hello');
        $this->type("\r");

        $this->assertSame(0, $submitted);
        $this->assertSame('hello', $this->editor->text());
    }

    public function testShiftEnterBreaksTheLineInsteadOfSubmitting(): void
    {
        $submitted = 0;
        $this->editor->setSubmitHandler(static function () use (&$submitted): void {
            $submitted++;
        });

        $this->typeText('one');
        // Every terminal spells this differently; all of them mean a new line.
        $this->type("\x1b[13;2u");
        $this->typeText('two');

        $this->assertSame("one\ntwo", $this->editor->text());
        $this->assertSame(0, $submitted);
    }

    public function testTheOtherSpellingsOfShiftEnterAlsoBreakTheLine(): void
    {
        foreach (["\n", "\x1b\r", "\x1b[13;2~", "\\\r"] as $key) {
            $editor = new Editor();
            $editor->handleInput('a');
            $editor->handleInput($key);
            $editor->handleInput('b');

            $this->assertSame("a\nb", $editor->text(), 'for ' . json_encode($key));
        }
    }

    public function testChangesAreReported(): void
    {
        $seen = [];
        $this->editor->setChangeHandler(static function (string $text) use (&$seen): void {
            $seen[] = $text;
        });

        $this->typeText('hi');

        $this->assertSame(['h', 'hi'], $seen);
    }

    public function testBackspaceAtTheStartOfALineJoinsItToThePrevious(): void
    {
        $this->editor->setText("one\ntwo");
        $this->type("\x01", "\x7f");

        $this->assertSame('onetwo', $this->editor->text());
        $this->assertSame(['line' => 0, 'col' => 3], $this->editor->cursor());
    }

    public function testBackspaceRemovesAWholeGrapheme(): void
    {
        $this->editor->setText("ab👨‍👩‍👧‍👦");
        $this->type("\x7f");

        $this->assertSame('ab', $this->editor->text());
    }

    public function testForwardDeleteAtTheEndOfALinePullsTheNextOneUp(): void
    {
        $this->editor->setText("one\ntwo");
        $this->type("\x1b[A", "\x05", "\x1b[3~");

        $this->assertSame('onetwo', $this->editor->text());
    }

    public function testCtrlWTakesOffOneSegmentOfAPath(): void
    {
        $this->typeText('cd src/pig');
        $this->type("\x17");

        $this->assertSame('cd src/', $this->editor->text());
    }

    public function testCtrlUAndCtrlKCutEitherSideOfTheCursor(): void
    {
        $this->typeText('hello world');
        $this->type("\x1b[1;5D", "\x15");
        $this->assertSame('world', $this->editor->text());

        $this->type("\x05", "\x1b[1;5D", "\x0b");
        $this->assertSame('', $this->editor->text());
    }

    public function testLeftAtTheStartOfALineWrapsToTheEndOfThePrevious(): void
    {
        $this->editor->setText("one\ntwo");
        $this->type("\x01", "\x1b[D");

        $this->assertSame(['line' => 0, 'col' => 3], $this->editor->cursor());
    }

    public function testUpAndDownMoveBetweenLines(): void
    {
        $this->editor->setText("first\nsecond");
        $this->type("\x01", "\x1b[A");

        $this->assertSame(0, $this->editor->cursor()['line']);

        $this->type("\x1b[B");
        $this->assertSame(1, $this->editor->cursor()['line']);
    }

    public function testUpMovesByDrawnRowsNotLogicalLines(): void
    {
        $this->editor->setText(str_repeat('a', 30));
        // Ten columns: thirty characters is three rows of one logical line.
        $this->editor->render(10);
        $this->type("\x1b[A");

        // Still on the only logical line, but a row higher.
        $this->assertSame(0, $this->editor->cursor()['line']);
        $this->assertSame(20, $this->editor->cursor()['col']);
    }

    public function testALongLineIsDrawnAsSeveralRows(): void
    {
        $this->editor->setText(str_repeat('a', 25));

        $this->assertSame(['aaaaaaaaaa', 'aaaaaaaaaa', 'aaaaa'], $this->rows(10));
    }

    public function testAWideCharacterIsNeverSplitAcrossRows(): void
    {
        $this->editor->setText(str_repeat('中', 4));

        // Five columns hold two CJK characters and could not hold half a third.
        $this->assertSame(['中中', '中中'], $this->rows(5));
    }

    public function testEveryDrawnRowIsExactlyTheWidth(): void
    {
        $this->editor->setText("short\n" . str_repeat('中', 12));

        foreach ($this->editor->render(11) as $line) {
            $this->assertSame(11, Width::visible($line));
        }
    }

    public function testTheCursorSitsOnTheCharacterItIsBefore(): void
    {
        $this->editor->setText('ab');
        $this->type("\x01");

        $this->assertStringContainsString(FakeCursor::renderFakeCursor('a'), $this->editor->render(20)[1]);
    }

    public function testAFullRowPutsTheCursorOnItsLastCharacter(): void
    {
        // No cell is left to add one to, and adding one would wrap the row.
        $this->editor->setText('abcde');

        $this->assertStringContainsString(FakeCursor::renderFakeCursor('e'), $this->editor->render(5)[1]);
        $this->assertSame(5, Width::visible($this->editor->render(5)[1]));
    }

    public function testUpOnAnEmptyEditorBringsBackTheLastPrompt(): void
    {
        $this->editor->addToHistory('first thing');
        $this->editor->addToHistory('second thing');

        $this->type("\x1b[A");
        $this->assertSame('second thing', $this->editor->text());

        $this->type("\x1b[A");
        $this->assertSame('first thing', $this->editor->text());

        $this->type("\x1b[B");
        $this->assertSame('second thing', $this->editor->text());

        // Down past the newest entry returns to the empty line it started from.
        $this->type("\x1b[B");
        $this->assertSame('', $this->editor->text());
    }

    public function testHistoryIgnoresBlanksAndConsecutiveRepeats(): void
    {
        $this->editor->addToHistory('same');
        $this->editor->addToHistory('same');
        $this->editor->addToHistory('   ');

        $this->type("\x1b[A", "\x1b[A");

        $this->assertSame('same', $this->editor->text());
    }

    public function testANonConsecutiveRepeatMovesToTheMostRecentPosition(): void
    {
        $this->editor->addToHistory('first');
        $this->editor->addToHistory('second');
        $this->editor->addToHistory('first');

        $seen = [];
        foreach (range(1, 3) as $ignored) {
            $this->type("\x1b[A");
            $seen[] = $this->editor->text();
        }

        // Stays at "second": there is no older "first" left.
        $this->assertSame(['first', 'second', 'second'], $seen);
    }

    /** Upstream #12279: re-rendering a session branch re-adds its prompts on every tree navigation. */
    public function testHistoryDoesNotGrowWhenTheSamePromptsAreReAdded(): void
    {
        foreach (['p1', 'p2', 'p3', 'p4', 'p5'] as $prompt) {
            $this->editor->addToHistory($prompt);
        }
        // Navigating back to p4 re-renders the branch p1..p3.
        foreach (['p1', 'p2', 'p3'] as $prompt) {
            $this->editor->addToHistory($prompt);
        }

        $seen = [];
        foreach (range(1, 6) as $ignored) {
            $this->type("\x1b[A");
            $seen[] = $this->editor->text();
        }

        $this->assertSame(['p3', 'p2', 'p1', 'p5', 'p4', 'p4'], $seen);
    }

    public function testTypingLeavesHistoryBrowsing(): void
    {
        $this->editor->addToHistory('older');
        $this->editor->addToHistory('newer');

        $this->type("\x1b[A");
        $this->typeText('!');
        // Up now moves the cursor inside the edited text, not back through history.
        $this->type("\x1b[A");

        $this->assertSame('newer!', $this->editor->text());
    }

    public function testASmallPasteGoesInAsText(): void
    {
        $this->type("\x1b[200~one\ntwo\x1b[201~");

        $this->assertSame("one\ntwo", $this->editor->text());
        $this->assertSame(['line' => 1, 'col' => 3], $this->editor->cursor());
    }

    public function testAPasteSplitAcrossChunksIsStillOnePaste(): void
    {
        $this->type("\x1b[200~one ", 'two ', "three\x1b[201~");

        $this->assertSame('one two three', $this->editor->text());
    }

    public function testAPasteIsMergedIntoTheLineTheCursorIsOn(): void
    {
        $this->typeText('a|b');
        $this->type("\x1b[D", "\x1b[D");
        $this->type("\x1b[200~X\nY\x1b[201~");

        $this->assertSame("aX\nY|b", $this->editor->text());
    }

    public function testABigPasteIsHeldAsideBehindAMarker(): void
    {
        $pasted = implode("\n", array_fill(0, 20, 'line'));
        $this->type("\x1b[200~{$pasted}\x1b[201~");

        // A wall of text would bury the prompt, so the prompt shows one line instead.
        $this->assertSame('[paste #1 +20 lines]', $this->editor->text());

        $submitted = null;
        $this->editor->setSubmitHandler(static function (string $text) use (&$submitted): void {
            $submitted = $text;
        });
        $this->type("\r");

        // What gets sent is the text, not the marker.
        $this->assertSame($pasted, $submitted);
    }

    public function testTheExpandedTextHasThePasteWhereItsMarkerIs(): void
    {
        $pasted = implode("\n", array_fill(0, 20, 'line'));
        $this->type('before ');
        $this->type("\x1b[200~{$pasted}\x1b[201~");
        $this->type(' after $1');

        $this->assertSame('before [paste #1 +20 lines] after $1', $this->editor->text());
        $this->assertSame("before {$pasted} after \$1", $this->editor->expandedText());
    }

    public function testAPastedDollarSignSurvivesTheMarkerSubstitution(): void
    {
        $pasted = implode("\n", array_fill(0, 20, 'cost is $1 and \\0'));
        $this->type("\x1b[200~{$pasted}\x1b[201~");

        $submitted = null;
        $this->editor->setSubmitHandler(static function (string $text) use (&$submitted): void {
            $submitted = $text;
        });
        $this->type("\r");

        // Substituted through a callback: as a replacement string, `$1` would have been
        // read as a backreference and the paste would come back mangled.
        $this->assertSame($pasted, $submitted);
    }

    public function testAPastedPathAfterAWordGetsASpace(): void
    {
        $this->typeText('read');
        $this->type("\x1b[200~/etc/hosts\x1b[201~");

        $this->assertSame('read /etc/hosts', $this->editor->text());
    }

    public function testPastedTabsBecomeSpacesAndControlBytesAreDropped(): void
    {
        $this->type("\x1b[200~a\tb\x00c\x1b[201~");

        $this->assertSame('a    bc', $this->editor->text());
    }

    public function testSlashOpensTheCommandListAndTabTakesTheSelection(): void
    {
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider([
            new SlashCommand('model', 'Choose a model'),
            new SlashCommand('quit'),
        ]));

        $this->typeText('/mo');
        $this->assertTrue($this->editor->isShowingSuggestions());

        $this->type("\t");

        $this->assertSame('/model ', $this->editor->text());
        $this->assertFalse($this->editor->isShowingSuggestions());
    }

    /** Upstream #7629: PageDown pages an open list, and the list says it takes the fullscreen viewport keys. */
    public function testPageKeysPageTheCommandListWhileItIsOpen(): void
    {
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider(
            array_map(static fn (int $index): SlashCommand => new SlashCommand("command-{$index}"), range(0, 11)),
        ));
        $this->assertFalse($this->editor->capturesViewportInput());

        $this->typeText('/');
        $this->assertTrue($this->editor->capturesViewportInput());
        $this->type("\x1b[6~", "\t");

        $this->assertSame('/command-5 ', $this->editor->text());
        $this->assertFalse($this->editor->capturesViewportInput());
    }

    public function testTheCommandListIsDrawnUnderTheEditor(): void
    {
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider([
            new SlashCommand('model'),
            new SlashCommand('mode'),
        ]));

        $this->typeText('/mo');
        $lines = array_map(Ansi::strip(...), $this->editor->render(40));

        $this->assertStringContainsString('model', $lines[3]);
        $this->assertStringContainsString('mode', $lines[4]);
    }

    public function testTheCommandListShowsAsManyRowsAsItIsToldAndNoMore(): void
    {
        $commands = array_map(static fn (int $i): SlashCommand => new SlashCommand("cmd{$i}"), range(1, 30));
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider($commands));
        $rowsFor = function (): int {
            $this->typeText('/cmd');
            $rows = count(array_filter(array_map(Ansi::strip(...), $this->editor->render(40)), static fn (string $l): bool => preg_match('/\bcmd\d+\b/', $l) === 1 && !str_contains($l, '/cmd')));
            $this->editor->setText('');

            return $rows;
        };

        $this->assertSame(5, $this->editor->autocompleteMaxVisible(), "upstream's default");
        $this->assertSame(5, $rowsFor());

        $this->editor->setAutocompleteMaxVisible(8);
        $this->assertSame(8, $rowsFor());

        $this->editor->setAutocompleteMaxVisible(99);
        $this->assertSame(20, $this->editor->autocompleteMaxVisible());
        $this->editor->setAutocompleteMaxVisible(0);
        $this->assertSame(3, $this->editor->autocompleteMaxVisible());
    }

    public function testArrowKeysMoveThroughTheListInsteadOfTheText(): void
    {
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider([
            new SlashCommand('model'),
            new SlashCommand('mode'),
        ]));

        $this->typeText('/mo');
        $this->type("\x1b[B", "\t");

        $this->assertSame('/mode ', $this->editor->text());
    }

    public function testEnterOnACommandCompletesItAndSubmits(): void
    {
        $submitted = null;
        $this->editor->setSubmitHandler(static function (string $text) use (&$submitted): void {
            $submitted = $text;
        });
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider([new SlashCommand('quit')]));

        $this->typeText('/qu');
        $this->type("\r");

        $this->assertSame('/quit', $submitted);
    }

    /** Upstream #12309: Enter on a Tab menu for an absolute path completed it and sent the half-written prompt. */
    public function testEnterOnATabPathMenuWithASlashPrefixCompletesWithoutSubmitting(): void
    {
        $dir = sys_get_temp_dir() . '/pig-editor-' . bin2hex(random_bytes(4));
        mkdir($dir);
        touch("{$dir}/file-one.md");

        try {
            $submitted = [];
            $this->editor->setSubmitHandler(static function (string $text) use (&$submitted): void {
                $submitted[] = $text;
            });
            $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider([new SlashCommand('model')], getcwd()));
            $this->editor->setText("look at {$dir}/fi");

            $this->type("\t");
            $this->assertTrue($this->editor->isShowingSuggestions());
            $this->type("\r");

            $this->assertSame([], $submitted);
            $this->assertStringStartsWith("look at {$dir}/file-one.md", $this->editor->text());
        } finally {
            unlink("{$dir}/file-one.md");
            rmdir($dir);
        }
    }

    public function testEnterOnAnArgumentMenuWithASlashPrefixCompletesWithoutSubmitting(): void
    {
        $submitted = [];
        $this->editor->setSubmitHandler(static function (string $text) use (&$submitted): void {
            $submitted[] = $text;
        });
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider([
            new SlashCommand('open', null, static fn (string $prefix): array
                => str_starts_with($prefix, '/') ? [new AutocompleteItem('/tmp/alpha', 'alpha')] : []),
        ]));

        $this->typeText('/open /tm');
        $this->assertTrue($this->editor->isShowingSuggestions());
        $this->type("\r");

        $this->assertSame([], $submitted);
        $this->assertSame('/open /tmp/alpha', $this->editor->text());
    }

    public function testEnterOnATabSlashCommandMenuSubmitsTheCommand(): void
    {
        $submitted = [];
        $this->editor->setSubmitHandler(static function (string $text) use (&$submitted): void {
            $submitted[] = $text;
        });
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider(
            [new SlashCommand('model'), new SlashCommand('session')],
            getcwd(),
        ));
        $this->editor->setText('/mo');

        $this->type("\t");
        $this->assertTrue($this->editor->isShowingSuggestions());
        $this->type("\r");

        $this->assertSame(['/model'], $submitted);
    }

    public function testEscapeClosesTheListAndLeavesTheText(): void
    {
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider([new SlashCommand('model')]));

        $this->typeText('/mo');
        $this->type("\x1b");

        $this->assertFalse($this->editor->isShowingSuggestions());
        $this->assertSame('/mo', $this->editor->text());
    }

    public function testTypingPastEveryMatchClosesTheList(): void
    {
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider([new SlashCommand('model')]));

        $this->typeText('/mozz');

        $this->assertFalse($this->editor->isShowingSuggestions());
    }

    public function testBackspaceBringsTheListBackOnceThereAreMatchesAgain(): void
    {
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider([new SlashCommand('model')]));

        $this->typeText('/mozz');
        $this->type("\x7f", "\x7f");

        // Deleting can turn "no matches" back into matches, so the list returns without
        // the user having to press Tab again.
        $this->assertTrue($this->editor->isShowingSuggestions());
    }

    public function testDeletingTheSlashLeavesNoListBehind(): void
    {
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider([new SlashCommand('model')], getcwd()));

        $this->typeText('/');
        $this->assertTrue($this->editor->isShowingSuggestions(), 'the command list, while the slash is there');

        $this->type("\x7f");

        // The line is empty: nothing is being completed, so nothing is offered. The reopen-after-
        // delete rule asked the provider, and the provider answered with the whole directory —
        // upstream's own comment on this case is "Empty text should not trigger file suggestions".
        $this->assertSame('', $this->editor->text());
        $this->assertFalse($this->editor->isShowingSuggestions());

        // Tab on that empty line is still the way to ask for files, which is a different gesture.
        $this->type("\t");
        $this->assertTrue($this->editor->isShowingSuggestions());
    }

    public function testNoProviderMeansTabDoesNothing(): void
    {
        $this->typeText('/mo');
        $this->type("\t");

        $this->assertSame('/mo', $this->editor->text());
        $this->assertFalse($this->editor->isShowingSuggestions());
    }

    public function testACompletionIsAppliedThroughTheProvider(): void
    {
        $this->editor->setAutocompleteProvider(new CombinedAutocompleteProvider([
            new SlashCommand('model', null, static fn (string $typed): array => [new AutocompleteItem('opus')]),
        ]));

        $this->typeText('/model o');
        $this->type("\t");

        $this->assertSame('/model opus', $this->editor->text());
    }

    public function testCtrlCIsLeftToWhoeverIsHostingTheEditor(): void
    {
        $this->typeText('hello');
        $this->type("\x03");

        // At an empty prompt Ctrl+C means quit, and only the application knows that.
        $this->assertSame('hello', $this->editor->text());
    }

    // ---- where the terminal's cursor should sit -------------------------------------

    public function testTheCaretIsOneRowDownForTheBorder(): void
    {
        $editor = new Editor();

        $this->assertSame([1, 0], self::cursorAt($editor, 40));
    }

    public function testTheCaretFollowsTypingAcrossTheLine(): void
    {
        $editor = new Editor();
        $editor->setText('hello');

        $this->assertSame([1, 5], self::cursorAt($editor, 40));
    }

    public function testTheCaretIsMeasuredInColumnsNotCharacters(): void
    {
        // Two columns a character, which is the whole reason this cannot be a count of
        // characters: an input method draws its candidates at the terminal's cursor.
        $editor = new Editor();
        $editor->setText('你好');

        $this->assertSame([1, 4], self::cursorAt($editor, 40));
    }

    public function testTheCaretFollowsAWrappedLineDown(): void
    {
        $editor = new Editor();
        $editor->setText(str_repeat('x', 25));

        $this->assertSame([2, 5], self::cursorAt($editor, 20));
    }

    public function testTheCaretFollowsSeveralLinesDown(): void
    {
        $editor = new Editor();
        $editor->setText("one\ntwo\nthree");

        $this->assertSame([3, 5], self::cursorAt($editor, 40));
    }

    public function testUpFromALongerLineLandsOnACharacterAndNotInsideOne(): void
    {
        // 你 is three bytes and `ab` is two characters, so carrying that 2 across as a byte
        // offset lands between 你's first and second byte.
        $this->editor->setText("你\nab");
        $this->type("\x05", "\x1b[A");

        $column = $this->editor->cursor()['col'];

        $this->assertSame(0, $this->editor->cursor()['line']);
        $this->assertTrue(
            mb_check_encoding(substr($this->editor->lines()[0], 0, $column), 'UTF-8'),
            'the cursor is inside a character rather than on the boundary of one',
        );
    }

    public function testACursorMovedUpOntoAWideCharacterCanStillBeDrawn(): void
    {
        $this->editor->setText("你\nab");
        $this->type("\x05", "\x1b[A");

        // render() runs inside the loop's own input callback, so a throw here is the session.
        $this->assertSame(str_repeat('─', 20), Ansi::strip($this->editor->render(20)[0]));
    }

    public function testTypingAfterMovingUpDoesNotSplitTheCharacterUnderTheCursor(): void
    {
        $this->editor->setText("wide 你好世界 mix\nsecond");
        $this->type("\x05", "\x1b[A", 'Z');

        $this->assertTrue(mb_check_encoding($this->editor->text(), 'UTF-8'), 'the buffer is no longer UTF-8');
        $this->assertStringContainsString('你', $this->editor->lines()[0]);
    }

    public function testUpAndDownKeepTheSameCharacterOffsetAcrossWideLines(): void
    {
        // Upstream carries the offset in UTF-16 code units, which for these lines is the
        // character count, so the port has to carry characters and not bytes to agree with it.
        $this->editor->setText("你好世界\nabcd");
        $this->type("\x01", "\x1b[B", "\x1b[C", "\x1b[C", "\x1b[A");

        $this->assertSame(['line' => 0, 'col' => strlen('你好')], $this->editor->cursor());

        $this->type("\x1b[B");

        $this->assertSame(['line' => 1, 'col' => 2], $this->editor->cursor());
    }

    public function testLayoutIsCachedAcrossRenderAndCaretAndClearedOnInvalidate(): void
    {
        $this->editor->setText("line one\nline two");
        $first = $this->editor->render(40);
        $caret = self::cursorAt($this->editor, 40);

        $this->assertNotEmpty($first);
        $this->assertNotNull($caret);

        // Invalidate clears cache
        $this->editor->invalidate();
        $second = $this->editor->render(40);
        $this->assertSame($first, $second);
    }

    public function testAStatusGoesIntoTheTopRuleAndTheRuleStaysTheWidth(): void
    {
        // Upstream's `renderTopBorder()` with `embedWorkingStatus`: `── status ────`, and the
        // bottom rule untouched. Truncated to fit, never wider than the terminal, and a status
        // with nothing to say is a plain rule again.
        $this->editor->setBorderStatus(static fn (int $room): string => 'Working... (esc to interrupt)');

        foreach ([80, 30, 12] as $width) {
            $lines = $this->editor->render($width);
            $top = Ansi::strip($lines[0]);

            $this->assertSame($width, Width::visible($lines[0]));
            $this->assertStringStartsWith('── Working', $top);
            $this->assertStringEndsWith('─', $top);
            $this->assertSame(str_repeat('─', $width), Ansi::strip($lines[count($lines) - 1]));
        }

        $this->assertSame(str_repeat('─', 5), Ansi::strip($this->editor->render(5)[0]), 'too narrow for any of it');

        $this->editor->setBorderStatus(static fn (int $room): string => '');
        $this->assertSame(str_repeat('─', 40), Ansi::strip($this->editor->render(40)[0]));

        $this->editor->setBorderStatus(null);
        $this->assertSame(str_repeat('─', 40), Ansi::strip($this->editor->render(40)[0]));
    }

    /**
     * Where the component puts `TUI::CURSOR_MARKER` while focused — the hardware cursor, which is
     * where an input method composes.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function cursorAt(\Pig\Tui\Components\Editor $component, int $width): ?array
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

<?php

declare(strict_types=1);

namespace Pig\Tui\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pig\Tui\Ansi;
use Pig\Tui\Graphemes;
use Pig\Tui\Width;

final class WidthTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Width::clearCache();
    }

    /**
     * PCRE2 10.42's `\X` joins adjacent emoji into one cluster; these are the clusters
     * `Intl.Segmenter` answers, which a ZWJ sequence, a skin tone and a flag pair keep whole.
     *
     * @return iterable<string, array{string, list<string>, int}>
     */
    public static function emojiRuns(): iterable
    {
        yield 'three in a row' => ["🙂🙂🙂", ["🙂", "🙂", "🙂"], 6];
        yield 'with skin tones' => ["👍🏽👍🏽", ["👍🏽", "👍🏽"], 4];
        yield 'two ZWJ families' => ["👨‍👩‍👧👨‍👩‍👧", ["👨‍👩‍👧", "👨‍👩‍👧"], 4];
        yield 'text presentation then emoji' => ["⚠️🙂", ["⚠️", "🙂"], 4];
        yield 'two flags' => ["🇯🇵🇺🇸", ["🇯🇵", "🇺🇸"], 4];
    }

    /** @param list<string> $clusters */
    #[DataProvider('emojiRuns')]
    public function testARunOfEmojiIsOneClusterEach(string $text, array $clusters, int $width): void
    {
        $this->assertSame($clusters, Graphemes::split($text));
        $this->assertSame($width, Width::visible($text));
    }

    /** @return list<array{string, int, string}> */
    public static function widths(): array
    {
        return [
            ['', 0, 'nothing'],
            ['hello', 5, 'ascii'],
            ['中文字', 6, 'CJK takes two columns each'],
            ['ab中', 4, 'mixed'],
            ["e\u{0301}", 1, 'a combining accent adds no width'],
            ["\u{00e9}", 1, 'the precomposed form is the same width'],
            ['👍', 2, 'an emoji takes two'],
            ['👨‍👩‍👧‍👦', 2, 'a ZWJ family is one emoji, not four'],
            ['👍🏽', 2, 'a skin tone modifier adds nothing'],
            ['🇨🇳', 2, 'a flag is two regional indicators drawn as one'],
            ["\u{26a0}", 1, 'a pictograph with text presentation is narrow'],
            ["\u{26a0}\u{fe0f}", 2, 'the same pictograph with VS16 is an emoji'],
            ['→', 1, 'an arrow is narrow'],
            ["x\u{200b}y", 2, 'a zero-width space takes no column'],
            ["\x1b[31mred\x1b[0m", 3, 'colour codes are invisible'],
            ["\x1b]8;;http://example.com\x07link\x1b]8;;\x07", 4, 'an OSC 8 hyperlink is invisible'],
            ["a\tb", 5, 'a tab is three spaces'],
            ["a\nb", 2, 'a newline is not a column'],
            ["abc\n", 3, 'and it is still not one at the end — see the trailing-newline trap'],
            ["\n", 0, 'on its own it is nothing'],
            ["hello world\n", 11, 'the ascii fast path has to agree with the slow one'],
        ];
    }

    #[DataProvider('widths')]
    public function testVisibleWidth(string $text, int $expected, string $why): void
    {
        $this->assertSame($expected, Width::visible($text), $why);
    }

    public function testATrailingNewlineIsNotAColumnAnywhereItIsMeasured(): void
    {
        // PCRE's `$` matches *before* a trailing newline, so the printable-ASCII fast path
        // accepted `"abc\n"` and answered `strlen()` — four columns for three. The slow path
        // disagreed (a newline is `\p{Cc}`, which is zero), so the same string measured 4 alone
        // and 3 inside a longer one.
        $this->assertSame(Width::visible('abc'), Width::visible("abc\n"));

        // What that bought, where it shows: a padded line one space short of the width.
        $padded = Width::background("abc\n", 6, static fn (string $text): string => $text);

        $this->assertSame("abc\n   ", $padded);
    }

    public function testAStyledAsciiLineIsMeasuredWithoutSegmentingIt(): void
    {
        // Every line of a transcript carries a colour, so a styled line of printable ASCII is
        // the common case, and it used to go through grapheme segmentation because the escape
        // in it failed the plain-ASCII fast path. 12,800 such lines at a new width were 236ms
        // of a resize frame — spent measuring lines whose every character is one column wide.
        // The answer is the same; what this pins is that it is reached without the walk, which
        // only a time can show. A ratio, because a number is a fact about the machine.
        $styled = [];
        $wide = [];

        for ($index = 0; $index < 3000; $index++) {
            $styled[] = "\e[38;2;1;2;3mline {$index} of plain text that is styled\e[39m";
            $wide[] = "\e[38;2;1;2;3mline {$index} of text with a 你 in it\e[39m";
        }

        $plain = self::milliseconds(static function () use ($styled): void {
            foreach ($styled as $line) {
                Width::visible($line);
            }
        });
        $segmented = self::milliseconds(static function () use ($wide): void {
            foreach ($wide as $line) {
                Width::visible($line);
            }
        });

        $this->assertSame(35, Width::visible("\e[38;2;1;2;3mline 0 of plain text that is styled\e[39m"));
        $this->assertLessThan($segmented / 3, $plain, 'a styled ASCII line was segmented');
    }

    private static function milliseconds(\Closure $work): float
    {
        $start = microtime(true);
        $work();

        return (microtime(true) - $start) * 1000;
    }

    public function testTheCacheReturnsTheSameAnswerTwice(): void
    {
        $text = '中文 👍';

        $this->assertSame(Width::visible($text), Width::visible($text));
    }

    public function testGraphemesAreSplitTheWayATerminalDrawsThem(): void
    {
        $this->assertSame(['a', "e\u{0301}", '👨‍👩‍👧‍👦', '🇨🇳'], Graphemes::split("ae\u{0301}👨‍👩‍👧‍👦🇨🇳"));
        $this->assertSame([], Graphemes::split(''));
    }

    public function testTruncateLeavesShortTextAlone(): void
    {
        $this->assertSame('hello', Width::truncate('hello', 10));
        $this->assertSame('hello', Width::truncate('hello', 5));
    }

    public function testTruncateCutsToFitIncludingTheEllipsis(): void
    {
        $this->assertSame("hell\x1b[0m...", Width::truncate('hello world', 7));
        $this->assertSame(7, Width::visible(Width::truncate('hello world', 7)));
    }

    public function testTruncateNeverSplitsAWideCharacter(): void
    {
        // Six columns of CJK cut to five, minus three for the ellipsis, leaves one whole
        // character — half of the second would be a column the terminal cannot draw.
        $cut = Width::truncate('中文字', 5);

        $this->assertSame("中\x1b[0m...", $cut);
        $this->assertSame(5, Width::visible($cut));
    }

    public function testTruncateKeepsTheStylingItPassedThrough(): void
    {
        $cut = Width::truncate("\x1b[31mhello world\x1b[0m", 7);

        $this->assertStringStartsWith("\x1b[31m", $cut);
        $this->assertSame(7, Width::visible($cut));
    }

    public function testTruncateWithNoRoomForTextGivesBackTheEllipsisAlone(): void
    {
        $this->assertSame('..', Width::truncate('hello', 2));
    }

    public function testBackgroundPadsToWidthBeforeColouring(): void
    {
        $painted = Width::background('hi', 5, static fn (string $text): string => "[{$text}]");

        $this->assertSame('[hi   ]', $painted);
    }

    public function testBackgroundDoesNotPadWhatAlreadyFills(): void
    {
        $painted = Width::background('hello', 3, static fn (string $text): string => "[{$text}]");

        $this->assertSame('[hello]', $painted);
    }
    /** @return array<string, array{0: string, 1: int}> */
    public static function names(): array
    {
        return [
            'ascii' => ['review', 6],
            'chinese' => ['代码审查', 8],
            'japanese' => ['データ整理', 10],
            'a combining mark' => ["e\u{0301}tude", 5],
            'an emoji' => ['ship 🚀', 7],
            'already wider' => ['a-very-long-name-indeed', 23],
        ];
    }

    /**
     * Padding is measured in columns, which `str_pad()` cannot do.
     *
     * Every one of these is a name that can be in a `/skills` listing or a `models.json`, and every
     * one but the first is padded short by `str_pad()` — so the column after it starts early and
     * the table reads as broken.
     */
    #[DataProvider('names')]
    public function testPadFillsToTheColumnAndNotToTheByte(string $text, int $columns): void
    {
        $padded = Width::pad($text, 12);

        $this->assertSame(max(12, $columns), Width::visible($padded));
        $this->assertStringStartsWith($text, $padded);
    }

    public function testPadCutsNothingThatIsAlreadyTooWide(): void
    {
        // As `str_pad()` cuts nothing. A caller that needs it to fit asks `truncate()` first.
        $this->assertSame('hello', Width::pad('hello', 3));
    }

    public function testPadCountsWhatIsDrawnAndNotTheEscapes(): void
    {
        $padded = Width::pad("\e[32mhi\e[0m", 5);

        $this->assertSame(5, Width::visible($padded));
        $this->assertSame("\e[32mhi\e[0m   ", $padded);
    }

    public function testASliceDoesNotCarryACursorMarkerFromBeforeIt(): void
    {
        // Upstream #9441: an APC is a command at its place, not a style the slice inherits.
        $line = "a\x1b_pi:c\x07b\x1b[1mcd";
        $this->assertSame("\x1b[1mc", Width::sliceByColumn($line, 2, 1));
    }

    public function testSliceByColumnExtractsVisibleColumnRange(): void
    {
        $text = "hello \e[31mworld\e[0m!";
        $this->assertSame('world!', Ansi::strip(Width::sliceByColumn($text, 6)));
        $this->assertSame('wor', Ansi::strip(Width::sliceByColumn($text, 6, 3)));

        $cjk = "你好\e[32m世界\e[0m";
        $this->assertSame('世界', Ansi::strip(Width::sliceByColumn($cjk, 4)));
    }

    public function testCompositeOverlaysTextAtColumn(): void
    {
        $base = "--------------------";
        $overlay = "[JUMP]";
        $composited = Width::composite($base, $overlay, 7, 6, 20);
        $this->assertSame("-------[JUMP]-------", Ansi::strip($composited));
        $this->assertSame(20, Width::visible($composited));
    }

    /** The jump-to-latest pill over CJK text crashed pig: a wide char straddling its left edge made the row one column too wide. */
    public function testCompositeNeverWidensALineWhenAWideCharStraddlesTheOverlayEdge(): void
    {
        $base = Width::pad(str_repeat('中', 85), 171);
        $composited = Width::composite($base, '[JUMP]', 67, 6, 171);

        $this->assertSame(171, Width::visible($composited));
        $this->assertStringContainsString('[JUMP]', Ansi::strip($composited));
    }

    public function testStrictSliceDropsAWideCharCrossingTheEnd(): void
    {
        $this->assertSame('中', Width::sliceByColumn('中文', 0, 3, true));
        $this->assertSame('中文', Width::sliceByColumn('中文', 0, 3));
    }

    /** Upstream's `regression-overlay-cjk-boundary.test.ts`. */
    public function testExtractSegmentsExcludesAWideGraphemeFromBeforeWhenTheOverlayStartsInsideIt(): void
    {
        $segments = Width::extractSegments('abcd让EFGH', 5, 9, 11, true);

        $this->assertSame('abcd', $segments['before']);
        $this->assertSame(4, $segments['beforeWidth']);
        $this->assertSame($segments['beforeWidth'], Width::visible($segments['before']));
        $this->assertSame('H', $segments['after']);
        $this->assertSame(1, $segments['afterWidth']);
    }

    public function testExtractSegmentsKeepsAsciiBeforeSegmentAtTheSameBoundary(): void
    {
        $segments = Width::extractSegments('abcdG EFGH', 5, 9, 11, true);

        $this->assertSame('abcdG', $segments['before']);
        $this->assertSame(5, $segments['beforeWidth']);
        $this->assertSame($segments['beforeWidth'], Width::visible($segments['before']));
    }

    public function testTheCursorMarkerRightAfterAnOverlayIsKept(): void
    {
        // Upstream 1cedd3272: an overlay ending just left of the cursor dropped CURSOR_MARKER, which
        // sat at the start of "after" before any visible character had opened it, and the hardware
        // cursor lost its place.
        $line = "abcd\x1b[31m" . \Pig\Tui\TUI::CURSOR_MARKER . 'EFGH';
        $segments = Width::extractSegments($line, 2, 4, 4);

        $this->assertStringStartsWith(\Pig\Tui\TUI::CURSOR_MARKER, $segments['after']);
        $this->assertSame(4, $segments['afterWidth']);
        // The SGR code before "after" started still arrives as the inherited styling, once.
        $this->assertSame(1, substr_count($segments['after'], "\x1b[31m"));
    }

    public function testCompositeAtTheRequestedColumnWhenItStartsInsideAWideGrapheme(): void
    {
        $out = Width::composite('abcd让EFGH', '│XX│', 5, 4, 20);
        $prefix = Width::sliceByColumn($out, 0, 5, true);
        $overlay = Width::sliceByColumn($out, 5, 4, true);

        $this->assertStringNotContainsString('让', $out);
        $this->assertSame(20, Width::visible($out));
        $this->assertSame(5, Width::visible($prefix));
        $this->assertSame(4, Width::visible($overlay));
        $this->assertStringContainsString('│XX│', $overlay);
    }

    public function testCompositeWhenItStartsAtAWideGraphemeBoundary(): void
    {
        $out = Width::composite('abcd让EFGH', '│XX│', 4, 4, 20);
        $overlay = Width::sliceByColumn($out, 4, 4, true);

        $this->assertStringNotContainsString('让', $out);
        $this->assertSame(20, Width::visible($out));
        $this->assertSame(4, Width::visible($overlay));
        $this->assertStringContainsString('│XX│', $overlay);
    }

    /** Upstream's `compositeTuiLine()`: an image line passes through, for every caller (HStack, Layout, alt screen). */
    public function testCompositeLeavesAnImageLineAsItIs(): void
    {
        $kitty = "\x1b_Ga=T,f=100;iVBORw0KGgo=\x1b\\";
        $iterm = "\x1b[2A\x1b]1337;File=inline=1:iVBORw0KGgo=\x07";

        $this->assertSame($kitty, Width::composite($kitty, '[JUMP]', 2, 6, 20));
        $this->assertSame($iterm, Width::composite($iterm, '[JUMP]', 2, 6, 20));
    }

    public function testSlicesBoxDrawingArrowsAndCjkByCell(): void
    {
        // Upstream #11968: standalone characters are split without grapheme segmentation.
        $line = '│ a → 中文 ✓ │';
        $this->assertSame('│ a → ', Width::sliceByColumn($line, 0, 6, true));
        $this->assertSame('中文', Width::sliceByColumn($line, 6, 4, true));
        $this->assertSame('文', Width::sliceByColumn($line, 7, 3, true));
        $this->assertSame(['start' => 6, 'end' => 8], Width::graphemeCellRange($line, 7));
    }

    public function testSlicingKeepsClustersThatJoinStandaloneCharacters(): void
    {
        // A ZWJ joins the heart to the emoji before it; the combining accent joins its base letter.
        $this->assertSame("👨\u{200D}❤", Width::sliceByColumn("x👨\u{200D}❤y", 1, 2, true));
        $accented = "→e\u{0301}→";
        $this->assertSame("e\u{0301}", Width::sliceByColumn($accented, 1, 1, true));
        $this->assertSame(['start' => 2, 'end' => 3], Width::graphemeCellRange($accented, 2));
    }

    public function testSlicesAStyledAsciiRunAsASubstring(): void
    {
        $line = "\x1b[31mhello\x1b[0m world";
        $this->assertSame("\x1b[31mllo\x1b[0m w", Width::sliceByColumn($line, 2, 5));
        $this->assertSame(['start' => 7, 'end' => 8], Width::graphemeCellRange($line, 7));
    }

    /** Upstream's `truncateToWidth()`: a link cut off part-way is closed before the ellipsis. */
    public function testTruncatingALinkClosesItBeforeTheEllipsis(): void
    {
        $line = Width::truncate("\x1b]8;;https://example.com\x07a long link text\x1b]8;;\x07", 8);

        $this->assertSame('a lon...', Ansi::strip($line));
        $this->assertSame('https://example.com', Width::getOsc8LinkAtColumn($line, 0));
        $this->assertNull(Width::getOsc8LinkAtColumn($line, 6), 'the ellipsis is not part of the link');
        // Closed with the terminator it was opened with.
        $this->assertStringContainsString("a lon\x1b]8;;\x07", $line);
    }
}

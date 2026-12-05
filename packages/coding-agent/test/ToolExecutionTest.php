<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Theme\Theme;
use Pig\CodingAgent\Theme\Themes;
use Pig\Agent\AgentToolResult;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\CodingAgent\Interactive\ToolExecutionComponent;
use Pig\CodingAgent\Tools\EditDiff;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Extensions\ToolRenderContext;
use Pig\CodingAgent\Extensions\ToolRenderResultOptions;
use Pig\Tui\Ansi;
use Pig\Tui\Component;
use Pig\Tui\Components\Text;
use Pig\Tui\Width;
use Closure;
use RuntimeException;

/** One tool call drawn as it happens: heading, state, and output cut to size. */
final class ToolExecutionTest extends TestCase
{
    use GlobalThemeFixture;

    private const int WIDTH = 76;


    /** @var list<string> scratch directories made by `project()` */
    private array $scratch = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->setUpGlobalTheme();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->tearDownGlobalTheme();
        foreach ($this->scratch as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($directory);
        }

        $this->scratch = [];
    }

    /** A directory holding one file, for the edit preview to read. */
    private function project(string $name, string $contents): string
    {
        $directory = sys_get_temp_dir() . '/pig-preview-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($directory, 0o700, true);
        file_put_contents($directory . '/' . $name, $contents);
        $this->scratch[] = $directory;

        return $directory;
    }

    /** @param array<string, mixed> $arguments */
    private function tool(string $name, array $arguments = []): ToolExecutionComponent
    {
        return new ToolExecutionComponent($name, $arguments);
    }

    private function text(ToolExecutionComponent $tool): string
    {
        return implode("\n", array_map(Ansi::strip(...), $tool->render(self::WIDTH)));
    }

    private function raw(ToolExecutionComponent $tool): string
    {
        return implode("\n", $tool->render(self::WIDTH));
    }

    private function said(string $text): AgentToolResult
    {
        return new AgentToolResult([new TextContent($text)]);
    }

    /** A 1x1 PNG, which is enough for anything that reads a header. */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    // ---- images in the result ----------------------------------------------------------

    public function testAnImageInAResultIsDrawnRatherThanNamedTwice(): void
    {
        $tool = $this->tool('screenshot', []);
        $tool->updateResult(new AgentToolResult([
            new TextContent('captured the window'),
            new ImageContent(self::PNG, 'image/png'),
        ]));

        $shown = $this->text($tool);

        $this->assertStringContainsString('captured the window', $shown);

        // On a terminal that cannot draw one, `Image` labels it itself — so the text
        // half must not label it as well.
        $this->assertSame(1, substr_count($shown, 'image'));
    }

    public function testAResultThatArrivesTwiceDoesNotDrawTheImageTwice(): void
    {
        $tool = $this->tool('screenshot', []);
        $result = new AgentToolResult([new ImageContent(self::PNG, 'image/png')]);

        // A running tool reports its result again on every update.
        $tool->updateResult($result, false, true);
        $tool->updateResult($result, false, true);
        $tool->updateResult($result);

        $this->assertSame(1, substr_count($this->text($tool), 'image'));
    }

    public function testWithPicturesTurnedOffAnImageIsNamedInstead(): void
    {
        $tool = new ToolExecutionComponent('screenshot', [], showImages: false);
        $tool->updateResult(new AgentToolResult([
            new TextContent('captured the window'),
            new ImageContent(self::PNG, 'image/png'),
        ]));

        $shown = $this->text($tool);

        // Named, not dropped: a result that came back with a picture in it still says so.
        // And named once, the same as when the terminal cannot draw it — the label comes
        // from the same function, with the size read from the same header.
        $this->assertStringContainsString('captured the window', $shown);
        $this->assertStringContainsString('[Image: [image/png] 1x1]', $shown);
        $this->assertSame(1, substr_count($shown, 'image/png'));
    }

    public function testTurningPicturesOffRedrawsWhatIsAlreadyOnScreen(): void
    {
        $tool = $this->tool('screenshot', []);
        $tool->updateResult(new AgentToolResult([new ImageContent(self::PNG, 'image/png')]));

        $tool->setShowImages(false);

        // The setting is changed from `/settings` while a transcript is already drawn, so a
        // component that kept the answer from construction would apply it to nothing.
        $this->assertStringContainsString('[Image: [image/png] 1x1]', $this->text($tool));
    }

    public function testAResultWithNoImageDrawsNothingExtra(): void
    {
        $tool = $this->tool('ls', ['path' => '.']);
        $tool->updateResult($this->said("one\ntwo"));

        $lines = explode("\n", rtrim($this->text($tool)));

        // Every tool now carries an image container; an empty one must cost no rows.
        $this->assertStringNotContainsString('image', $this->text($tool));
        $this->assertSame('two', trim($lines[count($lines) - 1]));
    }

    // ---- what state it is in ---------------------------------------------------------

    public function testTheBackgroundGoesFromPendingToDoneToFailed(): void
    {
        // The state has to be readable without reading anything, because that is what
        // someone scrolling past a hundred tool calls is doing.
        $pendingBg = Themes::theme()->getBgAnsi('toolPendingBg');
        $successBg = Themes::theme()->getBgAnsi('toolSuccessBg');
        $errorBg = Themes::theme()->getBgAnsi('toolErrorBg');

        $tool = $this->tool('ls', ['path' => '.']);
        $this->assertStringContainsString($pendingBg, $this->raw($tool));

        $tool->updateResult($this->said('a.php'));
        $this->assertStringContainsString($successBg, $this->raw($tool));

        $tool->updateResult($this->said('boom'), true);
        $this->assertStringContainsString($errorBg, $this->raw($tool));
    }

    public function testAPartialResultIsStillPending(): void
    {
        $tool = $this->tool('bash', ['command' => 'sleep 1']);
        $tool->updateResult($this->said('halfway'), false, true);

        $this->assertStringContainsString(Themes::theme()->getBgAnsi('toolPendingBg'), $this->raw($tool));
    }

    // ---- the heading -------------------------------------------------------------------

    public function testEachToolSaysWhatItDidToWhat(): void
    {
        $this->assertStringContainsString('read /a/b.php', $this->text($this->tool('read', ['path' => '/a/b.php'])));
        $this->assertStringContainsString('ls src', $this->text($this->tool('ls', ['path' => 'src'])));
        $this->assertStringContainsString(
            'find *.php in src',
            $this->text($this->tool('find', ['pattern' => '*.php', 'path' => 'src'])),
        );
        $this->assertStringContainsString(
            'grep /needle/ in . (*.php)',
            $this->text($this->tool('grep', ['pattern' => 'needle', 'glob' => '*.php'])),
        );
    }

    public function testAPathStillArrivingShowsAPlaceholder(): void
    {
        // Arguments stream in, so for a moment there is a tool name and nothing else.
        // An empty line there reads as a tool that did nothing.
        $this->assertStringContainsString('read ...', $this->text($this->tool('read')));
    }

    public function testALineRangeIsShownNextToThePath(): void
    {
        $tool = $this->tool('read', ['path' => 'a.php', 'offset' => 10, 'limit' => 5]);

        $this->assertStringContainsString('a.php:10-14', $this->text($tool));
    }

    public function testAnUnknownToolShowsItsArgumentsRatherThanNothing(): void
    {
        $tool = $this->tool('weather', ['city' => 'Singapore']);
        $tool->updateResult($this->said('31°C'));

        $this->assertStringContainsString('weather', $this->text($tool));
        $this->assertStringContainsString('Singapore', $this->text($tool));
        $this->assertStringContainsString('31°C', $this->text($tool));
    }

    // ---- how much of the output --------------------------------------------------------

    public function testLongOutputIsCutAndSaysHowMuchIsLeft(): void
    {
        $tool = $this->tool('ls', ['path' => '.']);
        $tool->updateResult($this->said(implode("\n", array_map(static fn (int $i): string => "f{$i}.php", range(1, 30)))));

        $text = $this->text($tool);

        $this->assertStringContainsString('f20.php', $text);
        $this->assertStringNotContainsString('f21.php', $text);
        $this->assertStringContainsString('... (10 more lines, ctrl+o to expand)', $text);
    }

    public function testExpandingShowsAllOfIt(): void
    {
        $tool = $this->tool('ls', ['path' => '.']);
        $tool->updateResult($this->said(implode("\n", array_map(static fn (int $i): string => "f{$i}.php", range(1, 30)))));
        $tool->setExpanded(true);

        $text = $this->text($tool);

        $this->assertStringContainsString('f30.php', $text);
        $this->assertStringNotContainsString('more lines', $text);
    }

    public function testWhatTheToolCutIsSaidWhereCollapsingCannotHideIt(): void
    {
        // The tool puts its notice at the *end* of the output, for the model to read last —
        // and the collapsed view keeps the *front* of it, so that one line is exactly the
        // line that gets cut. Upstream's ls says it again from the details, for the person:
        // `[Truncated: 200 entries limit]`.
        $listing = implode("\n", array_map(static fn (int $i): string => "f{$i}.php", range(1, 30)));
        $notice = '200 entry limit reached. Use limit=400 for more';

        $tool = $this->tool('ls', ['path' => '.']);
        $tool->updateResult(new AgentToolResult(
            [new TextContent($listing . "\n\n[{$notice}]")],
            ['notice' => $notice, 'entryLimitReached' => 200],
        ));

        $text = $this->text($tool);

        $this->assertStringContainsString('... (12 more lines, ctrl+o to expand)', $text);
        $this->assertStringContainsString('[Truncated: 200 entries limit]', $text);
    }

    public function testItIsNotSaidTwiceWhenTheWholeOutputIsOnScreen(): void
    {
        // Expanded, the output's own notice is right there — a second copy of the same
        // sentence under it reads as a rendering fault rather than as a warning.
        $notice = '200 entry limit reached. Use limit=400 for more';

        $tool = $this->tool('ls', ['path' => '.']);
        $tool->updateResult(new AgentToolResult(
            [new TextContent("f1.php\nf2.php\n\n[{$notice}]")],
            ['notice' => $notice],
        ));

        $this->assertSame(1, substr_count($this->text($tool), $notice));

        $tool->setExpanded(true);

        $this->assertSame(1, substr_count($this->text($tool), $notice));
    }

    public function testATruncatedReadSaysSoUnderThePreview(): void
    {
        $notice = 'Showing lines 1-2000 of 8431. Use offset=2001 to continue';

        $tool = $this->tool('read', ['path' => '/tmp/big.txt']);
        $tool->updateResult(new AgentToolResult(
            [new TextContent(implode("\n", array_fill(0, 40, 'x')) . "\n\n[{$notice}]")],
            ['notice' => $notice, 'truncation' => ['truncated' => true, 'truncatedBy' => 'lines', 'outputLines' => 2000, 'totalLines' => 8431, 'maxLines' => 2000]],
        ));
        $tool->setExpanded(true);

        // Upstream's own words, from the details, under the file.
        $this->assertStringContainsString('[Truncated: showing 2000 of 8431 lines (2000 line limit)]', $this->text($tool));
    }

    public function testAToolThatCutNothingAddsNoLine(): void
    {
        $tool = $this->tool('ls', ['path' => '.']);
        $tool->updateResult($this->said(implode("\n", array_map(static fn (int $i): string => "f{$i}.php", range(1, 30)))));

        $this->assertStringNotContainsString('[', $this->text($tool));
    }

    public function testEscapesInAToolsOutputAreStripped(): void
    {
        // A command that prints its own colours would otherwise paint over the box —
        // including the background that says whether it succeeded.
        $tool = $this->tool('ls', ['path' => '.']);
        $tool->updateResult($this->said("\e[31mred.php\e[0m\e[2J"));

        $raw = $this->raw($tool);

        $this->assertStringContainsString('red.php', Ansi::strip($raw));
        $this->assertStringNotContainsString("\e[31m", $raw);
        $this->assertStringNotContainsString("\e[2J", $raw);
    }

    // ---- the ones with a view of their own ----------------------------------------------

    public function testAReadIsSyntaxColouredByItsFileName(): void
    {
        $tool = $this->tool('read', ['path' => 'a.php']);
        $tool->updateResult($this->said("<?php\nreturn 1;\n"));
        $tool->setExpanded(true);

        // dark's syntaxKeyword.
        $this->assertStringContainsString(Themes::theme()->getFgAnsi('syntaxKeyword') . 'return', $this->raw($tool));
    }

    public function testAFileWithNoKnownLanguageIsShownPlain(): void
    {
        $tool = $this->tool('read', ['path' => 'notes.txt']);
        $tool->updateResult($this->said("return 1;\n"));
        $tool->setExpanded(true);

        $this->assertStringNotContainsString(Themes::theme()->getFgAnsi('syntaxKeyword'), $this->raw($tool));
        $this->assertStringContainsString('return 1;', $this->text($tool));
    }

    public function testAWriteIsDrawnFromItsArgumentsNotItsResult(): void
    {
        // The point of watching a write is seeing what is about to be written; by the
        // time the result arrives it is too late to care.
        $tool = $this->tool('write', ['path' => 'a.php', 'content' => "<?php\nreturn 2;\n"]);

        $this->assertStringContainsString('return 2;', $this->text($tool));
    }

    public function testAStreamedWriteIsHighlightedLineByLineAndAsAFileOnceWhole(): void
    {
        // Upstream's write cache (#10971): while the content streams, each new line is highlighted
        // alone and the first fifty together, so a comment opened up there colours its lines
        // and one opened further down does not yet; the whole call is highlighted as a file.
        $comment = Themes::theme()->getFgAnsi('syntaxComment');
        $body = implode("\n", array_map(static fn (int $i): string => "\$v{$i} = {$i};", range(1, 55)));
        $content = "<?php\n/* top\n";
        $tool = $this->tool('write', ['path' => 'a.php', 'content' => $content]);
        $tool->setExpanded(true);

        foreach (["inside top\n*/\n", "{$body}\n/* low\n", "inside low\n", "*/\n"] as $delta) {
            $content .= $delta;
            $tool->updateArgs(['path' => 'a.php', 'content' => $content]);
        }

        $line = function (string $text) use ($tool): string {
            foreach (explode("\n", $this->raw($tool)) as $row) {
                if (str_contains(Ansi::strip($row), $text)) {
                    return $row;
                }
            }

            return '';
        };
        $this->assertStringContainsString($comment, $line('inside top'));
        $this->assertStringNotContainsString($comment, $line('inside low'));

        $tool->setArgsComplete();
        $this->assertStringContainsString($comment, $line('inside low'));
    }

    public function testACutWriteSaysHowManyLinesTheWholeFileHas(): void
    {
        // Upstream's write says `(N more lines, M total)` where every other tool says only
        // `(N more lines)`, and the extra number is the one that matters here: the content is
        // the whole file, so how big it is about to be is the thing being decided.
        $content = implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 25)));
        $tool = $this->tool('write', ['path' => 'notes.txt', 'content' => $content]);

        $this->assertStringContainsString('... (15 more lines, 25 total, ctrl+o to expand)', $this->text($tool));
    }

    public function testACollapsedReadIsItsHeadingAlone(): void
    {
        // Upstream's: the file is a ctrl+o away, not ten lines of it in the transcript.
        $lines = implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 25)));
        $tool = $this->tool('read', ['path' => 'notes.txt', 'offset' => 5, 'limit' => 25]);
        $tool->updateResult($this->said($lines));

        $text = $this->text($tool);

        $this->assertStringContainsString('read notes.txt:5-29', $text);
        $this->assertStringNotContainsString('line 1', $text);

        $tool->setExpanded(true);

        $this->assertStringContainsString('line 25', $this->text($tool));
    }

    public function testASkillOrAgentsFileIsReadAsOneLine(): void
    {
        $skill = $this->tool('read', ['path' => '/tmp/skills/deploy/SKILL.md']);
        $skill->updateResult($this->said('# Deploy'));

        $this->assertStringContainsString('[skill] deploy (ctrl+o to expand)', $this->text($skill));

        $agents = $this->tool('read', ['path' => '/tmp/AGENTS.md']);

        $this->assertStringContainsString('read resource', $this->text($agents));
        $this->assertStringContainsString('AGENTS.md (ctrl+o to expand)', $this->text($agents));
    }

    public function testAnEditShowsTheDiffTheToolActuallyWrote(): void
    {
        [$diff, $line] = EditDiff::render("a\nold\nc\n", "a\nnew\nc\n");

        $tool = $this->tool('edit', ['path' => 'a.php']);
        $tool->updateResult(new AgentToolResult(
            [new TextContent('Successfully replaced 1 block(s) in a.php.')],
            ['diff' => $diff, 'firstChangedLine' => $line],
        ));

        $text = $this->text($tool);

        $this->assertStringNotContainsString('a.php:2', $text);
        $this->assertStringContainsString('-2 old', $text);
        $this->assertStringContainsString('+2 new', $text);
    }

    public function testAFailedEditShowsWhyAndNoDiff(): void
    {
        $tool = $this->tool('edit', ['path' => 'a.php']);
        $tool->updateResult($this->said('Could not find that exact text in a.php.'), true);

        $this->assertStringContainsString('Could not find that exact text', $this->text($tool));
    }

    // ---- bash ----------------------------------------------------------------------------

    public function testBashSaysItsTimeoutAndWhereTheFullOutputIs(): void
    {
        $tool = $this->tool('bash', ['command' => 'make', 'timeout' => 30]);
        $tool->updateResult(new AgentToolResult(
            [new TextContent("built\n\n[Showing lines 1-1 of 9000. Full output: /tmp/out.log]")],
            [
                'truncation' => ['truncated' => true, 'truncatedBy' => 'lines', 'outputLines' => 2000, 'totalLines' => 9000],
                'fullOutputPath' => '/tmp/out.log',
            ],
        ));
        $text = $this->text($tool);

        // Upstream's: the timeout on the title, the tool's own footer replaced by one warning.
        $this->assertStringContainsString('$ make (timeout 30s)', $text);
        $this->assertStringContainsString('[Full output: /tmp/out.log. Truncated: showing 2000 of 9000 lines]', $text);
        $this->assertSame(1, substr_count($text, '/tmp/out.log'));
    }

    public function testGrepWritesItsLimitAsUpstreamDoesAndSaysWhatItCut(): void
    {
        $tool = $this->tool('grep', ['pattern' => 'todo', 'limit' => 5]);
        $tool->updateResult(new AgentToolResult([new TextContent("a.php:1: todo")], ['matchLimitReached' => 5, 'linesTruncated' => true]));
        $text = $this->text($tool);

        $this->assertStringContainsString('grep /todo/ in . limit 5', $text);
        $this->assertStringContainsString('[Truncated: 5 matches limit, some lines truncated]', $text);
    }

    public function testAToolWithNoViewShowsItsArgumentsOnALineUntilExpanded(): void
    {
        $tool = $this->tool('weather', ['city' => 'Singapore', 'days' => 3]);

        $this->assertStringContainsString('weather city="Singapore" days=3', $this->text($tool));

        $tool->setExpanded(true);
        $text = $this->text($tool);

        $this->assertStringContainsString('city: Singapore', $text);
        $this->assertStringContainsString('days: 3', $text);
    }


    /** pig's own: a running update's `details.progress` is a bar with the update's first line. */
    public function testARunningToolsProgressIsABarWithItsFirstLine(): void
    {
        $tool = $this->tool('web_search', ['query' => 'pig']);
        $tool->updateResult(new AgentToolResult([new TextContent("Searching 2/4\nmore")], ['progress' => 0.5]), false, true);

        $this->assertStringContainsString('[█████░░░░░] Searching 2/4', $this->text($tool));
        $this->assertStringNotContainsString('more', $this->text($tool));

        $tool->updateResult(new AgentToolResult([new TextContent('done')], ['progress' => 1]));
        $this->assertStringNotContainsString('█', $this->text($tool), 'the result is the result, not a full bar');

        $tool = $this->tool('web_search', ['query' => 'pig']);
        $tool->updateResult(new AgentToolResult([new TextContent('Searching')], ['progress' => 'half']), false, true);
        $this->assertStringNotContainsString('[', $this->text($tool), 'not a fraction: the text alone');
    }

    public function testBashShowsTheCommandAndTheEndOfItsOutput(): void
    {
        $tool = $this->tool('bash', ['command' => 'make test']);
        $tool->updateResult($this->said(implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 12)))));

        $text = $this->text($tool);

        // The end, not the beginning: a build says what happened when it finished.
        $this->assertStringContainsString('$ make test', $text);
        $this->assertStringContainsString('line 12', $text);
        $this->assertStringNotContainsString('line 1 ', $text);
        $this->assertStringContainsString('... (7 earlier lines, ctrl+o to expand)', $text);
    }

    /** @return array<string, array{string}> */
    public static function binaryOutputs(): array
    {
        return [
            'a stray continuation byte' => ["hello \x80 world"],
            'a truncated multi-byte sequence' => ["prefix \xe4\xbd suffix"],
            'a lone 0xff' => ["\xff\xfe binary header"],
            'a surrogate encoded as UTF-8' => ["a \xed\xa0\x80 b"],
        ];
    }

    /**
     * `cat` on anything that is not UTF-8 used to kill the session.
     *
     * `Graphemes::split()` is `preg_match_all('/\X/u')`, which answers false on malformed
     * UTF-8 and therefore throws — out of `render()`, in the loop's own input callback.
     */
    #[DataProvider('binaryOutputs')]
    public function testOutputThatIsNotUtf8IsDrawnRatherThanFatal(string $output): void
    {
        $tool = $this->tool('bash', ['command' => 'cat thing']);
        $tool->updateResult($this->said($output));

        $lines = $tool->render(60);

        $this->assertNotSame([], $lines);
        $this->assertTrue(mb_check_encoding(implode("\n", $lines), 'UTF-8'), 'the drawn frame is not UTF-8');
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> */
    public static function cursorMovers(): iterable
    {
        yield 'a backspace' => ["progress 100%\x08\x08\x08 50%", "\x08", 'progress 100% 50%'];
        yield 'a form feed' => ["one\x0ctwo", "\x0c", 'onetwo'];
        yield 'a bell' => ["compile failed\x07", "\x07", 'compile failed'];
        yield 'a nul' => ["field\x00value", "\x00", 'fieldvalue'];
        yield 'a vertical tab' => ["up\x0bdown", "\x0b", 'updown'];
    }

    /**
     * A control character in a tool's output moves the real cursor and measures as nothing.
     *
     * Which is the failure `TuiBase::checkWidth()` exists to prevent, arriving by the one route it
     * cannot see: `\p{Cc}` is zero columns wide, so the line passes every width check and the
     * terminal then acts on it — a form feed or a vertical tab drops a row, so every later
     * cursor move is one row low, and a backspace leaves the padding measuring a column that
     * is no longer there. A bell is worse in a different way: the transcript is redrawn as the
     * conversation grows, so one `\x07` in a build log beeps again on every redraw.
     */
    #[DataProvider('cursorMovers')]
    public function testAControlCharacterInToolOutputNeverReachesTheTerminal(
        string $output,
        string $forbidden,
        string $survives,
    ): void {
        $tool = $this->tool('bash', ['command' => 'go build']);
        $tool->updateResult($this->said($output));

        $frame = implode("\n", $tool->render(40));

        $this->assertStringNotContainsString($forbidden, $frame);
        // Stripped, not swallowed: a lone ESC is `Ansi::strip()`'s already, and the rest of
        // the line has to survive or a build log with one stray byte in it goes blank.
        $this->assertStringContainsString($survives, Ansi::strip($frame));
    }

    /**
     * The same killer through the one path `Utf8::sanitize()` did not cover.
     *
     * `edit`'s diff is built from the file's own bytes and drawn through `DiffView` rather
     * than through `output()`, so editing any file with one byte that is not UTF-8 in it
     * took the session down — no tool output involved, and nothing on screen to say why.
     */
    #[DataProvider('binaryOutputs')]
    public function testAnEditDiffThatIsNotUtf8IsDrawnRatherThanFatal(string $content): void
    {
        $tool = $this->tool('edit', ['path' => 'notes.txt']);
        $tool->updateResult(new AgentToolResult(
            [new TextContent('Successfully replaced 1 block(s) in notes.txt.')],
            ['diff' => " 1 keep\n-2 {$content}\n+2 {$content} changed\n", 'firstChangedLine' => 2],
        ));

        $lines = $tool->render(60);

        $this->assertNotSame([], $lines);
        $this->assertTrue(mb_check_encoding(implode("\n", $lines), 'UTF-8'), 'the drawn frame is not UTF-8');
    }

    // ---- an edit shown before it happens -----------------------------------------------

    /** @param array<string, mixed> $arguments */
    private function editing(string $directory, array $arguments): ToolExecutionComponent
    {
        return new ToolExecutionComponent('edit', $arguments, cwd: $directory);
    }

    public function testAnEditIsShownAsADiffBeforeItHappens(): void
    {
        $directory = $this->project('notes.txt', "one\ntwo\nthree\n");
        $tool = $this->editing($directory, ['path' => 'notes.txt', 'edits' => [['oldText' => 'two', 'newText' => 'TWO']]]);

        $tool->setArgsComplete();
        $shown = $this->text($tool);

        // No result yet: this is the file as it still stands, read to answer "what is this
        // call about to do" while a hook may be asking whether to let it.
        $this->assertStringContainsString('-2 two', $shown);
        $this->assertStringContainsString('+2 TWO', $shown);
        $this->assertStringContainsString('edit notes.txt', $shown);
        $this->assertSame("one\ntwo\nthree\n", file_get_contents($directory . '/notes.txt'));
    }

    public function testAnEditThatCannotBeMadeSaysSoBeforeItIsTried(): void
    {
        $directory = $this->project('notes.txt', "same\nsame\n");
        $tool = $this->editing($directory, ['path' => 'notes.txt', 'edits' => [['oldText' => 'same', 'newText' => 'other']]]);

        $tool->setArgsComplete();

        // The tool's own words, from the tool's own check — worth reading before the call
        // runs rather than after it has failed.
        $this->assertStringContainsString('Found 2 occurrences', $this->text($tool));
    }

    public function testTheToolsOwnDiffReplacesThePreviewOnceItHasRun(): void
    {
        $directory = $this->project('notes.txt', "one\ntwo\n");
        $tool = $this->editing($directory, ['path' => 'notes.txt', 'edits' => [['oldText' => 'two', 'newText' => 'TWO']]]);

        $tool->setArgsComplete();
        $tool->updateResult(new AgentToolResult(
            [new TextContent('Successfully replaced 1 block(s) in notes.txt.')],
            ['diff' => " 1 one\n-2 two\n+2 WROTE\n", 'firstChangedLine' => 2],
        ));

        // The preview read the file as it was; the result was built from the file actually
        // written, and that is the one on disk.
        $shown = $this->text($tool);
        $this->assertStringContainsString('+2 WROTE', $shown);
        $this->assertStringNotContainsString('+2 TWO', $shown);
    }

    public function testThereIsNoPreviewWithoutSomewhereToReadFrom(): void
    {
        $this->project('notes.txt', "one\ntwo\n");
        $tool = $this->tool('edit', ['path' => 'notes.txt', 'edits' => [['oldText' => 'two', 'newText' => 'TWO']]]);

        $tool->setArgsComplete();

        // No cwd given, so a relative path names nothing — answering from the process's own
        // directory would preview an edit to whichever file happened to be there.
        $this->assertStringNotContainsString('+2', $this->text($tool));
        $this->assertStringNotContainsString('Could not find', $this->text($tool));
    }

    public function testArgumentsThatNeverFinishedArrivingAreNotPreviewed(): void
    {
        $directory = $this->project('notes.txt', "one\ntwo\n");

        // A turn can end on a half-written call; there is nothing to preview and nothing
        // to complain about either — in the shape a saved session has, or in `edits[]`.
        foreach ([
            ['path' => 'notes.txt', 'oldText' => 'two'],
            ['path' => 'notes.txt', 'edits' => [['oldText' => 'two', 'newText' => 'TWO'], ['oldText' => 'one']]],
            ['path' => 'notes.txt', 'edits' => []],
        ] as $arguments) {
            $tool = $this->editing($directory, $arguments);
            $tool->setArgsComplete();

            $this->assertStringNotContainsString('Could not find', $this->text($tool));
            $this->assertStringNotContainsString('+2', $this->text($tool));
            $this->assertStringContainsString('notes.txt', $this->text($tool));
        }
    }

    public function testEveryEditOfACallIsPreviewedAsItsOwnHunk(): void
    {
        $lines = array_map(static fn (int $n): string => "line{$n}", range(1, 30));
        $directory = $this->project('notes.txt', implode("\n", $lines) . "\n");
        $tool = $this->editing($directory, ['path' => 'notes.txt', 'edits' => [
            ['oldText' => 'line25', 'newText' => 'LINE25'],
            ['oldText' => "line3\n", 'newText' => "LINE3\n"],
        ]]);

        $tool->setArgsComplete();
        $shown = $this->text($tool);

        $this->assertStringContainsString('- 3 line3', $shown);
        $this->assertStringContainsString('+ 3 LINE3', $shown);
        $this->assertStringContainsString('-25 line25', $shown);
        $this->assertStringContainsString('+25 LINE25', $shown);
        // The lines between the two are not drawn as removed and added again.
        $this->assertStringNotContainsString('14 line14', $shown);
    }

    /**
     * A session saved before `edit` took `edits[]` has calls with top-level `oldText` and
     * `newText`, and a model may send `edits` as a JSON string; both still draw their diff.
     *
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('editArgumentShapes')]
    public function testAnEditInAnyShapeTheToolAcceptsIsPreviewed(array $arguments): void
    {
        $directory = $this->project('notes.txt', "one\ntwo\nthree\n");
        $tool = $this->editing($directory, ['path' => 'notes.txt', ...$arguments]);

        $tool->setArgsComplete();
        $shown = $this->text($tool);

        $this->assertStringContainsString('-2 two', $shown);
        $this->assertStringContainsString('+2 TWO', $shown);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function editArgumentShapes(): array
    {
        return [
            'edits[]' => [['edits' => [['oldText' => 'two', 'newText' => 'TWO']]]],
            'top-level oldText/newText, as a saved session has it' => [['oldText' => 'two', 'newText' => 'TWO']],
            'edits as a JSON string' => [['edits' => '[{"oldText":"two","newText":"TWO"}]']],
            'edits as one object' => [['edits' => ['oldText' => 'two', 'newText' => 'TWO']]],
        ];
    }

    public function testTheEarlierLinesNoteFitsANarrowTerminal(): void
    {
        // Every line a component hands back has to fit, because `TuiBase::checkWidth()` throws on
        // one that does not. `... (35 earlier lines)` is 22 columns and was never cut to the
        // width, so a narrow pane took the session down as soon as any output was truncated.
        $tool = $this->tool('bash', ['command' => 'make']);
        $tool->updateResult($this->said(implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 40)))));

        for ($width = 8; $width <= 60; $width++) {
            foreach ($tool->render($width) as $index => $line) {
                $this->assertLessThanOrEqual(
                    $width,
                    Width::visible($line),
                    "line {$index} at width {$width}: " . Ansi::strip($line),
                );
            }
        }
    }

    public function testBashCountsRowsOnScreenNotNewlines(): void
    {
        // One 400-character line is several rows. Counting it as one row pushes
        // everything else off the bottom of the box.
        $tool = $this->tool('bash', ['command' => 'cat long.txt']);
        $tool->updateResult($this->said(str_repeat('x', 400) . "\nlast line"));

        $lines = $tool->render(self::WIDTH);

        // Spacer, command, blank, the note, five kept rows, and the box's own padding.
        $this->assertLessThan(14, count($lines));
        $this->assertStringContainsString('last line', implode("\n", array_map(Ansi::strip(...), $lines)));
    }

    public function testAnExpandedBashShowsEverything(): void
    {
        $tool = $this->tool('bash', ['command' => 'make test']);
        $tool->updateResult($this->said(implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 12)))));
        $tool->setExpanded(true);

        $text = $this->text($tool);

        $this->assertStringContainsString('line 1', $text);
        $this->assertStringNotContainsString('earlier lines', $text);
    }

    public function testACommandStillArrivingShowsAPlaceholder(): void
    {
        $this->assertStringContainsString('$ ...', $this->text($this->tool('bash')));
    }

    public function testACommandTypedWithABangKeepsFourTimesAsMuch(): void
    {
        $output = implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 30)));

        $model = $this->tool('bash', ['command' => 'make test']);
        $model->updateResult($this->said($output));

        // Upstream's `BASH_PREVIEW_LINES = 5` for a command the model ran. A command the person
        // typed is `BashExecutionComponent` now, with upstream's 20 — see
        // `InteractiveModeTest::testATypedCommandKeepsTwentyLinesAndCountsTheRest`.
        $this->assertStringContainsString('... (25 earlier lines, ctrl+o to expand)', $this->text($model));
    }

    // ---- a tool that draws itself ------------------------------------------------------

    public function testACustomToolWithNoRenderersIsDrawnLikeAnyOther(): void
    {
        $tool = $this->custom();
        $tool->updateResult($this->said('done'), partial: false);

        $this->assertStringContainsString('done', $this->text($tool));
    }

    public function testARenderCallReplacesTheHeading(): void
    {
        $tool = $this->custom(
            renderCall: static fn (array $arguments, Theme $theme): Component => new Text(
                'counting ' . ($arguments['path'] ?? '?'),
                0,
                0,
            ),
        );

        $this->assertStringContainsString('counting notes.md', $this->text($tool));
    }

    public function testARenderResultReplacesTheOutput(): void
    {
        $tool = $this->custom(
            renderResult: static fn (AgentToolResult $result, ToolRenderResultOptions $options): Component => new Text(
                'drawn by the tool',
                0,
                0,
            ),
        );

        $tool->updateResult($this->said('the raw text'), partial: false);
        $shown = $this->text($tool);

        $this->assertStringContainsString('drawn by the tool', $shown);
        $this->assertStringNotContainsString('the raw text', $shown);
    }

    /** Two independent halves: a tool may draw one and leave the other to the default. */
    public function testDrawingOnlyTheHeadingLeavesTheDefaultOutput(): void
    {
        $tool = $this->custom(
            renderCall: static fn (): Component => new Text('my own heading', 0, 0),
        );

        $tool->updateResult($this->said('the raw text'), partial: false);
        $shown = $this->text($tool);

        $this->assertStringContainsString('my own heading', $shown);
        $this->assertStringContainsString('the raw text', $shown);
    }

    public function testDrawingOnlyTheResultLeavesTheCallAsTheHeading(): void
    {
        $tool = $this->custom(
            renderResult: static fn (): Component => new Text('my own result', 0, 0),
        );

        $tool->updateResult($this->said('raw'), partial: false);
        $shown = $this->text($tool);

        // Upstream's `createCallFallback()`: the name and its arguments.
        $this->assertStringContainsString('wc path="notes.md"', $shown);
        $this->assertStringContainsString('my own result', $shown);
    }

    public function testTheResultRendererIsToldWhetherItIsExpandedAndStillRunning(): void
    {
        $seen = [];
        $tool = $this->custom(
            renderResult: static function (AgentToolResult $result, ToolRenderResultOptions $options) use (&$seen): Component {
                $seen[] = [$options->expanded, $options->isPartial];

                return new Text('drawn', 0, 0);
            },
        );

        $tool->updateResult($this->said('half'), partial: true);
        $tool->setExpanded(true);
        $tool->updateResult($this->said('all of it'), partial: false);

        $this->assertContains([false, true], $seen);
        $this->assertContains([true, false], $seen);
    }

    public function testTheResultRendererIsToldTheOutputPad(): void
    {
        // Upstream #10557: `context.outputPad`, for a renderer that lays out its own lines.
        $pads = [];
        $tool = $this->custom(
            renderResult: static function (AgentToolResult $result, ToolRenderResultOptions $options, Theme $theme, ToolRenderContext $context) use (&$pads): Component {
                $pads[] = $context->outputPad;

                return new Text('drawn', 0, 0);
            },
        );

        $tool->updateResult($this->said('one'), partial: false);
        $tool->setOutputPad(0);

        $this->assertSame(1, $pads[0]);
        $this->assertSame(0, end($pads));
    }

    public function testRenderContextsShareStateAndReuseEachSlotsComponent(): void
    {
        $calls = [];
        $results = [];
        $frames = 0;
        $definition = new ToolDefinition('fixture', 'Fixture', 'Fixture renderer', ['type' => 'object'],
            execute: static fn () => throw new \LogicException('Rendering never executes a tool'),
            renderCall: static function (array $args, Theme $theme, ToolRenderContext $context) use (&$calls): Component {
                $calls[] = $context;
                $context->state->title = $args['title'];
                $component = $context->lastComponent ?? new Text('', 0, 0);
                $component->setText($context->state->title);
                return $component;
            },
            renderResult: static function (AgentToolResult $result, ToolRenderResultOptions $options, Theme $theme, ToolRenderContext $context) use (&$results): Component {
                $results[] = $context;
                $component = $context->lastComponent ?? new Text('', 0, 0);
                $component->setText($context->state->title . ': ' . ($context->state->suffix ?? 'result'));
                return $component;
            },
            renderShell: 'self',
        );
        $tool = new ToolExecutionComponent('fixture', ['title' => 'initial'], $definition,
            cwd: '/project', toolCallId: 'call-1', requestRender: static function () use (&$frames): void { $frames++; });
        $this->assertNull($calls[0]->lastComponent);
        $this->assertFalse($calls[0]->argsComplete);
        $this->assertFalse($calls[0]->executionStarted);
        $tool->updateArgs(['title' => 'intermediate']);
        $tool->updateArgs(['title' => 'final']);
        $this->assertCount(1, $calls, 'streamed args coalesce until a frame');
        $this->assertStringContainsString('final', $this->text($tool));
        $this->assertCount(2, $calls);
        $callComponent = $calls[1]->lastComponent;
        $this->assertInstanceOf(Text::class, $callComponent);
        $tool->setArgsComplete();
        $this->assertTrue(end($calls)->argsComplete);
        $this->assertFalse(end($calls)->executionStarted);
        $tool->markExecutionStarted();
        $tool->updateResult($this->said('partial'), partial: true);
        $this->assertTrue($results[0]->executionStarted);
        $this->assertTrue($results[0]->isPartial);
        $this->assertNull($results[0]->lastComponent);
        $this->assertSame($calls[0]->state, $results[0]->state);
        $tool->setExpanded(true);
        $tool->setShowImages(false);
        $tool->setOutputPad(4);
        $tool->updateResult($this->said('failed'), failed: true, durationMs: 123);
        $last = end($results);
        $this->assertSame('call-1', $last->toolCallId);
        $this->assertSame('/project', $last->cwd);
        $this->assertSame(['title' => 'final'], $last->args);
        $this->assertSame(123, $last->durationMs);
        $this->assertSame(4, $last->outputPad);
        $this->assertTrue($last->expanded);
        $this->assertTrue($last->isError);
        $this->assertFalse($last->isPartial);
        $this->assertFalse($last->showImages);
        $this->assertSame($callComponent, end($calls)->lastComponent);
        $this->assertNotSame($callComponent, $last->lastComponent);
        $this->assertSame($results[1]->lastComponent, $last->lastComponent);
        $this->assertStringNotContainsString(Themes::theme()->getBgAnsi('toolErrorBg'), $this->raw($tool));
        $this->assertSame('final', rtrim($tool->render(60)[1]), 'self shell has no host padding');
        $last->state->suffix = 'redrawn';
        $before = $frames;
        ($last->invalidate)();
        $this->assertSame($before + 1, $frames);
        $this->assertStringContainsString('final: redrawn', $this->text($tool));
        $other = new ToolExecutionComponent('fixture', ['title' => 'other'], $definition, toolCallId: 'call-2');
        $this->assertNotSame($last->state, end($calls)->state);
        $this->assertNull(end($calls)->lastComponent);
    }

    public function testSelfShellWithAnEmptyComponentDoesNotLeaveABlankCard(): void
    {
        $tool = new ToolExecutionComponent('fixture', [], toolRenderers: [
            'renderShell' => 'self',
            'renderCall' => static fn () => new \Pig\Tui\Container(),
            'renderResult' => static fn () => new \Pig\Tui\Container(),
        ]);
        $this->assertSame([], $tool->render(60));
        $tool->updateResult($this->said('no visible body'));
        $this->assertSame([], $tool->render(60));
    }

    public function testRendererOverrideWorksWithoutACustomToolDeclaration(): void
    {
        $tool = new ToolExecutionComponent('fixture', [], toolRenderers: [
            'renderShell' => 'self',
            'renderCall' => static fn () => new Text('overridden call', 0, 0),
            'renderResult' => static fn () => new Text('overridden result', 0, 0),
        ]);
        $tool->updateResult($this->said('raw result'));
        $this->assertStringContainsString('overridden call', $this->text($tool));
        $this->assertStringContainsString('overridden result', $this->text($tool));
        $this->assertStringNotContainsString('raw result', $this->text($tool));
    }

    /** A picture that silently turns into plain text is a bug nobody reports. */
    public function testARendererThatThrowsFallsBackAndSaysSo(): void
    {
        $problems = [];
        $tool = $this->custom(
            renderCall: static function (): Component {
                throw new RuntimeException('no colour for that');
            },
            onError: static function (string $problem) use (&$problems): void {
                $problems[] = $problem;
            },
        );

        $tool->updateResult($this->said('still shown'), partial: false);
        $shown = $this->text($tool);

        // The call, which is what a tool with no renderer would have shown.
        $this->assertStringContainsString('wc path="notes.md"', $shown);
        $this->assertStringContainsString('still shown', $shown);
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('renderCall failed', $problems[0]);
        $this->assertStringContainsString('no colour for that', $problems[0]);
    }

    /** `draw()` runs on every update, and a broken renderer would fill the transcript. */
    public function testABrokenRendererIsReportedOnceRatherThanEveryFrame(): void
    {
        $problems = [];
        $tool = $this->custom(
            renderResult: static function (): Component {
                throw new RuntimeException('still broken');
            },
            onError: static function (string $problem) use (&$problems): void {
                $problems[] = $problem;
            },
        );

        $tool->updateResult($this->said('one'), partial: true);
        $tool->updateResult($this->said('two'), partial: true);
        $tool->updateResult($this->said('three'), partial: false);
        $tool->setExpanded(true);

        $this->assertCount(1, $problems);
    }

    public function testARendererThatReturnsSomethingElseIsReported(): void
    {
        $problems = [];
        $tool = $this->custom(
            renderCall: static fn (): mixed => 'a string, not a component',
            onError: static function (string $problem) use (&$problems): void {
                $problems[] = $problem;
            },
        );

        $this->assertStringContainsString('wc path="notes.md"', $this->text($tool));
        $this->assertStringContainsString('returned string, expected a component', $problems[0]);
    }

    /** Returning null is a renderer saying "nothing here", not a failure. */
    public function testARendererThatDrawsNothingIsNotAComplaint(): void
    {
        $problems = [];
        $tool = $this->custom(
            renderResult: static fn (): ?Component => null,
            onError: static function (string $problem) use (&$problems): void {
                $problems[] = $problem;
            },
        );

        $tool->updateResult($this->said('the raw text'), partial: false);

        $this->assertStringContainsString('the raw text', $this->text($tool));
        $this->assertSame([], $problems);
    }

    public function testACustomToolStillCarriesTheStateColour(): void
    {
        $tool = $this->custom(renderCall: static fn (): Component => new Text('mine', 0, 0));
        $tool->fail('it broke');

        $this->assertStringContainsString(Themes::theme()->getBgAnsi('toolErrorBg'), $this->raw($tool));
    }

    private function custom(
        ?Closure $renderCall = null,
        ?Closure $renderResult = null,
        ?Closure $onError = null,
    ): ToolExecutionComponent {
        $declaration = new ToolDefinition(
            name: 'wc',
            label: 'Count lines',
            description: 'Counts the lines in a file.',
            parameters: ['type' => 'object', 'properties' => []],
            execute: static fn () => new AgentToolResult([new TextContent('ran')]),
            renderCall: $renderCall,
            renderResult: $renderResult,
        );

        return new ToolExecutionComponent(
            'wc',
            ['path' => 'notes.md'],
            $declaration,
            $onError,
        );
    }

    // ---- a tool that never finished --------------------------------------------------------

    public function testAToolCutOffMidRunSaysSoInRed(): void
    {
        $tool = $this->tool('bash', ['command' => 'sleep 100']);
        $tool->fail('Operation aborted');

        $this->assertStringContainsString('Operation aborted', $this->text($tool));
        $this->assertStringContainsString(Themes::theme()->getBgAnsi('toolErrorBg'), $this->raw($tool));
    }

    public function testTookIsTheRecordedDurationAlsoAfterAReload(): void
    {
        // Live: the end event's duration wins over the row's own clock.
        $live = new ToolExecutionComponent('bash', ['command' => 'make'], startedAt: microtime(true) - 53.14);
        $live->updateResult(new AgentToolResult([new TextContent('built')]), false, false, durationMs: 1200);
        $this->assertStringContainsString('Took 1.2s', $this->text($live));

        // Reloaded: no start time, and the saved result still says how long it took.
        $reloaded = new ToolExecutionComponent('bash', ['command' => 'make']);
        $reloaded->updateResult(new AgentToolResult([new TextContent('built')]), false, false, durationMs: 2500);
        $this->assertStringContainsString('Took 2.5s', $this->text($reloaded));

        // A result saved before durations were recorded shows no timer at all.
        $legacy = new ToolExecutionComponent('bash', ['command' => 'make']);
        $legacy->updateResult(new AgentToolResult([new TextContent('built')]), false, false);
        $this->assertStringNotContainsString('Took', $this->text($legacy));
    }

    public function testBashShowsElapsedWhileRunningAndTookWhenComplete(): void
    {
        $now = microtime(true);
        $tool = new ToolExecutionComponent(
            'bash',
            ['command' => 'php test/lint.php'],
            startedAt: $now - 53.14,
        );

        // While running (partial result)
        $tool->updateResult(new AgentToolResult([new TextContent("running...")]), false, true);
        $this->assertStringContainsString('Elapsed 53.1s', $this->text($tool));

        // When completed
        $tool->updateResult(new AgentToolResult([new TextContent("637 files linted")]), false, false);
        $this->assertStringContainsString('Took 53.1s', $this->text($tool));
        // A blank line between the output and `Took`, as upstream's `\nTook …`.
        $this->assertMatchesRegularExpression('/637 files linted\s*\n\s*\n\s*Took 53\.1s/', $this->text($tool));

        // Format duration helper
        $this->assertSame('0.5s', ToolExecutionComponent::formatDuration(0.5));
        $this->assertSame('53.1s', ToolExecutionComponent::formatDuration(53.1));
        $this->assertSame('3m 42s', ToolExecutionComponent::formatDuration(222.0));
        $this->assertSame('1h 15m 30s', ToolExecutionComponent::formatDuration(4530.0));
    }

    public function testABashCallRecoloursOnAThemeChange(): void
    {
        // The command's output sits in `BashOutputComponent`'s cache and the status line in a `Text`
        // built by `draw()`; a theme change reaches both only through `invalidate()`.
        Themes::initTheme('dark');
        $tool = new ToolExecutionComponent('bash', ['command' => 'make']);
        $tool->updateResult(new AgentToolResult([new TextContent("built\nlinked")], ['exitCode' => 3]), true);
        $tokens = ['toolTitle', 'toolOutput'];
        $dark = array_map(static fn (string $token): string => Themes::theme()->getFgAnsi($token), $tokens);
        $darkBg = Themes::theme()->getBgAnsi('toolErrorBg');
        $this->assertStringContainsString($darkBg, implode("\n", $tool->render(self::WIDTH)));

        Themes::initTheme('light');
        $tool->invalidate();
        $after = implode("\n", $tool->render(self::WIDTH));

        foreach ($tokens as $index => $token) {
            $this->assertStringContainsString(Themes::theme()->getFgAnsi($token), $after, "{$token} in the new theme");
            $this->assertStringNotContainsString($dark[$index], $after, "{$token} left in the old theme");
        }
        $this->assertStringContainsString(Themes::theme()->getBgAnsi('toolErrorBg'), $after);
        $this->assertStringNotContainsString($darkBg, $after);
    }
}

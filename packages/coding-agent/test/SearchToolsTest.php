<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Pig\Agent\AgentError;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Tools\ExternalTool;
use Pig\CodingAgent\Tools\FindTool;
use Pig\CodingAgent\Tools\GrepTool;
use Pig\CodingAgent\Tools\Truncate;
use Pig\Test\AssertsThrows;

/**
 * `find` and `grep`, which are `fd` and `rg` with the output shaped for a model.
 *
 * Both are skipped where the tool is not installed, since there is nothing of ours left
 * to test without it — that is the point of requiring them rather than reimplementing.
 */
final class SearchToolsTest extends ToolTestCase
{
    use AssertsThrows;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Nothing here may reach GitHub: a test that downloads is a test that fails for
        // reasons unrelated to the code.
        putenv('PIG_OFFLINE=1');
        ExternalTool::forget();
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('PIG_OFFLINE');
        ExternalTool::forget();
        parent::tearDown();
    }

    private function needsFd(): void
    {
        if (!ExternalTool::has('fd')) {
            $this->markTestSkipped('fd is not installed');
        }
    }

    private function needsRipgrep(): void
    {
        if (!ExternalTool::has('rg')) {
            $this->markTestSkipped('ripgrep is not installed');
        }
    }

    private function project(): void
    {
        $this->file('src/Main.php', "<?php\nclass Main {}\n");
        $this->file('src/Tools/Walk.php', "<?php\nclass Walk {}\n");
        $this->file('src/Tools/Read.php', "<?php\nclass Read {}\n");
        $this->file('test/MainTest.php', "<?php\nclass MainTest {}\n");
        $this->file('README.md', "# Project\n");
    }

    /** @return list<string> */
    private function lines(string $output): array
    {
        return explode("\n", explode("\n\n[", $output)[0]);
    }

    // ---- the tools being missing ---------------------------------------------------

    /**
     * Run $work on a machine that has neither tool, anywhere.
     *
     * **Emptying the PATH is not enough, and that is the whole reason this helper exists.**
     * `ExternalTool::locate()` looks in pig's *own* tools directory first — deliberately, so a
     * downloaded copy beats one the PATH later shadows — so on any machine where pig has ever
     * fetched `fd` or `rg` into `~/.pig/agent/bin`, these two tests found the tool and nothing threw.
     * It passed in a container with no tools and failed on a machine that had used pig, which is
     * the wrong way round for a test about something being absent. `PIG_CODING_AGENT_DIR` points that lookup
     * at an empty directory, as `ToolInstallerTest` already does in its `setUp`.
     */
    private function withNoToolInstalled(Closure $work): void
    {
        $path = getenv('PATH');
        $home = getenv('PIG_CODING_AGENT_DIR');
        $empty = $this->cwd . '/no-tools-here';

        mkdir($empty . '/tools', 0o755, true);
        putenv('PATH=/nonexistent');
        putenv('PIG_CODING_AGENT_DIR=' . $empty);
        ExternalTool::forget();

        try {
            $work();
        } finally {
            putenv('PATH=' . $path);
            putenv($home === false ? 'PIG_CODING_AGENT_DIR' : 'PIG_CODING_AGENT_DIR=' . $home);
            ExternalTool::forget();
        }
    }

    public function testAMissingToolSaysHowToInstallIt(): void
    {
        $this->withNoToolInstalled(function (): void {
            // With downloading off, what the model gets is one command a person can run.
            $error = $this->assertThrows(
                AgentError::class,
                fn () => $this->execute(new FindTool($this->cwd), ['pattern' => '*']),
                'not installed',
            );

            $this->assertStringContainsString('Install it with:', $error->getMessage());
            $this->assertStringContainsString('github.com/sharkdp/fd', $error->getMessage());
        });
    }

    public function testRipgrepIsNamedInItsOwnMessage(): void
    {
        $this->withNoToolInstalled(function (): void {
            $error = $this->assertThrows(
                AgentError::class,
                fn () => $this->execute(new GrepTool($this->cwd), ['pattern' => 'x']),
                'ripgrep',
            );

            $this->assertStringContainsString('BurntSushi/ripgrep', $error->getMessage());
        });
    }

    // ---- find ----------------------------------------------------------------------

    public function testFindMatchesANameAtAnyDepth(): void
    {
        $this->needsFd();
        $this->project();

        $found = $this->lines($this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => '*.php'])));
        sort($found);

        $this->assertSame(['src/Main.php', 'src/Tools/Read.php', 'src/Tools/Walk.php', 'test/MainTest.php'], $found);
    }

    public function testAPatternWithASlashMatchesThePathNotTheName(): void
    {
        $this->needsFd();
        $this->project();

        // fd matches a glob against the file name unless told otherwise, so this shipped
        // once matching nothing at all: every pattern the model wrote with a directory in
        // it came back "No files found", and it fell back to walking the tree with `ls`.
        $found = $this->lines($this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => 'src/*.php'])));

        $this->assertSame(['src/Main.php'], $found);
    }

    public function testASingleStarDoesNotCrossADirectoryButTwoDo(): void
    {
        $this->needsFd();
        $this->project();

        $shallow = $this->lines($this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => 'src/*.php'])));
        $deep = $this->lines($this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => 'src/**/*.php'])));
        sort($deep);

        $this->assertNotContains('src/Tools/Read.php', $shallow);
        $this->assertSame(['src/Main.php', 'src/Tools/Read.php', 'src/Tools/Walk.php'], $deep);
    }

    public function testASlashPatternIsRelativeToTheSearchDirectory(): void
    {
        $this->needsFd();
        $this->project();
        $this->file('vendor-ish/src/Deep.php');

        // Upstream #12116: 'src/*.php' means "in the src directory at the root", as grep's glob
        // and a shell read it; '**/src/*.php' is "in any src directory".
        $found = $this->lines($this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => 'src/*.php'])));
        $anywhere = $this->lines($this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => '**/src/*.php'])));
        sort($anywhere);

        $this->assertSame(['src/Main.php'], $found);
        $this->assertSame(['src/Main.php', 'vendor-ish/src/Deep.php'], $anywhere);
    }

    public function testAnAlreadyAnchoredPatternIsNotAnchoredTwice(): void
    {
        $this->needsFd();
        $this->project();

        $found = $this->lines($this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => '**/Tools/*.php'])));
        sort($found);

        $this->assertSame(['src/Tools/Read.php', 'src/Tools/Walk.php'], $found);
    }

    public function testABadPatternIsReportedRatherThanReadAsNoMatches(): void
    {
        $this->needsFd();
        $this->project();

        // fd exits 0 when it found nothing, so a failure that was read as "no matches"
        // hid every real error behind an answer the model had no reason to doubt.
        $error = $this->assertThrows(
            AgentError::class,
            fn () => $this->execute(new FindTool($this->cwd), ['pattern' => '[unclosed']),
            'unclosed character class',
        );

        $this->assertStringNotContainsString('No files found', $error->getMessage());
    }

    public function testPathsComeBackRelativeToTheSearchDirectory(): void
    {
        $this->needsFd();
        $this->project();

        foreach ($this->lines($this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => '*.php']))) as $line) {
            // fd prints absolute paths because it was given one; the model wants them
            // the way it would type them.
            $this->assertStringStartsNotWith('/', $line);
        }
    }

    public function testFindSearchesFromAGivenDirectory(): void
    {
        $this->needsFd();
        $this->project();

        $found = $this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => '*.php', 'path' => 'test']));

        $this->assertSame('MainTest.php', $found);
    }

    public function testNoMatchesSaysSoRatherThanReturningNothing(): void
    {
        $this->needsFd();
        $this->project();

        $this->assertSame(
            'No files found matching pattern',
            $this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => '*.rs'])),
        );
    }

    public function testFindSaysWhenItStoppedEarly(): void
    {
        $this->needsFd();

        for ($index = 0; $index < 10; $index++) {
            $this->file("f{$index}.php");
        }

        $result = $this->execute(new FindTool($this->cwd), ['pattern' => '*.php', 'limit' => 4]);

        $this->assertStringContainsString('[4 result limit reached. Use limit=8 for more', $this->textOf($result));

        // And as data, for the collapsed tool view, which keeps the front of the output and
        // never shows the line at the end of it. `resultLimitReached` is upstream's key, which
        // pi reads out of the session file pig wrote.
        $this->assertStringStartsWith('4 result limit reached', $result->details['notice']);
        $this->assertSame(4, $result->details['resultLimitReached']);
    }

    /** Upstream #7121: exactly as many as the limit is not "more than the limit". */
    public function testFindWithExactlyTheLimitSaysNothingWasLeftOut(): void
    {
        $this->needsFd();

        for ($index = 0; $index < 4; $index++) {
            $this->file("f{$index}.php");
        }

        $result = $this->execute(new FindTool($this->cwd), ['pattern' => '*.php', 'limit' => 4]);

        $this->assertCount(4, $this->lines($this->textOf($result)));
        $this->assertNull($result->details);
        $this->assertCount(3, $this->lines(strstr($this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => '*.php', 'limit' => 3])), "\n\n[", true) ?: ''), 'one past the limit is cut');
    }

    /** Upstream #12020: fd matches nothing for a leading "./", so the tool drops it. */
    public function testFindIgnoresALeadingDotSlashInThePattern(): void
    {
        $this->needsFd();

        $this->file('src/a.ts', 'a');
        $this->file('package.json', '{}');

        foreach (['./src/*.ts', './src/**/*.ts', '././src/*.ts'] as $pattern) {
            $this->assertSame('src/a.ts', $this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => $pattern])), $pattern);
        }

        // Without a "/" left, "./*.json" matches names at any depth, like "*.json".
        $this->file('src/b.json', '{}');
        $found = $this->lines($this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => './*.json'])));
        sort($found);
        $this->assertSame(['package.json', 'src/b.json'], $found);
    }

    /** Upstream #5960: inside a repository, its .gitignore stops at a nested repository. */
    public function testFindInsideARepositoryLetsANestedOneKeepItsOwnFiles(): void
    {
        $this->needsFd();

        $this->file('.git/HEAD', "ref: refs/heads/main\n");
        $this->file('.gitignore', "*.log\n");
        $this->file('sub/.git/HEAD', "ref: refs/heads/main\n");
        $this->file('sub/a.log');
        $this->file('b.log');

        $found = $this->lines($this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => '*.log'])));

        $this->assertSame(['sub/a.log'], $found, 'the outer *.log rule is the outer repository\'s alone');
    }

    public function testFindOnAMissingDirectoryIsAnError(): void
    {
        $this->needsFd();

        $this->assertThrows(
            AgentError::class,
            fn () => $this->execute(new FindTool($this->cwd), ['pattern' => '*', 'path' => 'nope']),
            'No such directory',
        );
    }

    public function testGitignoredFilesAreNotFound(): void
    {
        $this->needsFd();
        $this->file('.gitignore', "vendor/\n*.log\n");
        $this->file('src/Main.php');
        $this->file('vendor/huge/thing.php');
        $this->file('debug.log');

        $found = $this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => '*']));

        $this->assertStringNotContainsString('vendor', $found);
        $this->assertStringNotContainsString('debug.log', $found);
        $this->assertStringContainsString('src/Main.php', $found);
    }

    public function testANestedGitignoreAppliesOutsideAGitRepositoryToo(): void
    {
        $this->needsFd();
        $this->file('src/.gitignore', "generated/\n");
        $this->file('src/Main.php');
        $this->file('src/generated/Big.php');
        $this->file('other/generated/Kept.php');

        // fd honours nested .gitignore files on its own only inside a repository;
        // --no-require-git makes it do so anywhere, with the ordinary nesting rules.
        $found = $this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => '*.php']));

        $this->assertStringNotContainsString('src/generated', $found);
        $this->assertStringContainsString('other/generated/Kept.php', $found);
    }

    public function testHiddenFilesAreSearchedButIgnoredOnesAreNot(): void
    {
        $this->needsFd();
        $this->file('.config.php');
        $this->file('.gitignore', "secret.php\n");
        $this->file('secret.php');

        $found = $this->textOf($this->execute(new FindTool($this->cwd), ['pattern' => '*.php']));

        // A dotfile is often exactly what is being looked for; an ignored file never is.
        $this->assertStringContainsString('.config.php', $found);
        $this->assertStringNotContainsString('secret.php', $found);
    }

    // ---- grep ----------------------------------------------------------------------

    public function testGrepReportsFileLineAndText(): void
    {
        $this->needsRipgrep();
        $this->file('src/Main.php', "<?php\n\nclass Main\n{\n}\n");

        $output = $this->textOf($this->execute(new GrepTool($this->cwd), ['pattern' => 'class Main']));

        $this->assertSame('src/Main.php:3: class Main', $this->lines($output)[0]);
    }

    public function testGrepTakesARegularExpression(): void
    {
        $this->needsRipgrep();
        $this->file('a.txt', "foo123\nbar\nfoo456\n");

        $found = $this->lines($this->textOf($this->execute(new GrepTool($this->cwd), ['pattern' => 'foo\d+'])));

        $this->assertCount(2, $found);
    }

    public function testALiteralSearchDoesNotTreatThePatternAsARegex(): void
    {
        $this->needsRipgrep();
        $this->file('a.txt', "price is \$5.00\nprice is 1x00\n");

        $found = $this->lines($this->textOf(
            $this->execute(new GrepTool($this->cwd), ['pattern' => '$5.00', 'literal' => true]),
        ));

        // As a regex, `$5.00` would match neither; as text it matches one.
        $this->assertCount(1, $found);
        $this->assertStringContainsString('$5.00', $found[0]);
    }

    public function testCaseCanBeIgnored(): void
    {
        $this->needsRipgrep();
        $this->file('a.txt', "Hello\nHELLO\nhello\n");

        $this->assertCount(1, $this->lines($this->textOf(
            $this->execute(new GrepTool($this->cwd), ['pattern' => 'hello']),
        )));

        $this->assertCount(3, $this->lines($this->textOf(
            $this->execute(new GrepTool($this->cwd), ['pattern' => 'hello', 'ignoreCase' => true]),
        )));
    }

    public function testAGlobNarrowsWhichFilesAreSearched(): void
    {
        $this->needsRipgrep();
        $this->file('a.php', "needle\n");
        $this->file('b.txt', "needle\n");

        $found = $this->textOf($this->execute(new GrepTool($this->cwd), ['pattern' => 'needle', 'glob' => '*.php']));

        $this->assertSame('a.php:1: needle', $found);
    }

    /**
     * Upstream #11895: rg roots `--glob` at its working directory, so a folder glob was matched
     * from the session's folder rather than from `path` and found nothing. Through a symlinked
     * `path` too, which is why the search names `.` rather than the absolute root.
     */
    public function testAGlobIsMatchedRelativeToThePath(): void
    {
        $this->needsRipgrep();
        $this->file('repo/migrations/main/a.js', "hello\n");
        $this->file('repo/nested/migrations/main/b.js', "hello\n");
        symlink($this->cwd . '/repo', $this->cwd . '/link');

        foreach (['repo', 'link'] as $path) {
            $grep = fn (string $glob): array => $this->lines($this->textOf(
                $this->execute(new GrepTool($this->cwd), ['pattern' => 'hello', 'path' => $path, 'glob' => $glob]),
            ));

            $this->assertSame(['migrations/main/a.js:1: hello'], $grep('migrations/main/*.js'), $path);
            $this->assertSame(['migrations/main/a.js:1: hello'], $grep('./migrations/main/*.js'), $path);
            $this->assertSame(['nested/migrations/main/b.js:1: hello'], $grep('!./migrations/**'), $path);
            $found = $grep('**/migrations/main/*.js');
            sort($found);
            $this->assertSame(['migrations/main/a.js:1: hello', 'nested/migrations/main/b.js:1: hello'], $found, $path);
        }
    }

    public function testAPatternStartingWithADashIsNotReadAsAFlag(): void
    {
        $this->needsRipgrep();
        $this->file('a.txt', "-v here\n");

        $this->assertSame('a.txt:1: -v here', $this->textOf($this->execute(new GrepTool($this->cwd), ['pattern' => '-v'])));
    }

    public function testContextLinesAreMarkedDifferentlyFromTheMatch(): void
    {
        $this->needsRipgrep();
        $this->file('a.txt', "one\ntwo\nNEEDLE\nfour\nfive\n");

        $found = $this->lines($this->textOf(
            $this->execute(new GrepTool($this->cwd), ['pattern' => 'NEEDLE', 'context' => 1]),
        ));

        // `:` for the match and `-` for context, the way grep has always done it.
        $this->assertSame(['a.txt-2- two', 'a.txt:3: NEEDLE', 'a.txt-4- four'], $found);
    }

    /** Upstream #11705: rg merges overlapping context, so a shared line is shown once. */
    public function testOverlappingContextIsShownOnce(): void
    {
        $this->needsRipgrep();
        $this->file('a.txt', "one\nhit a\ntwo\nhit b\nthree\n");

        $found = $this->lines($this->textOf($this->execute(new GrepTool($this->cwd), ['pattern' => 'hit', 'path' => 'a.txt', 'context' => 1])));

        $this->assertSame(['a.txt-1- one', 'a.txt:2: hit a', 'a.txt-3- two', 'a.txt:4: hit b', 'a.txt-5- three'], $found);
    }

    /**
     * Upstream #11705: the last allowed match keeps its trailing context, a match inside it is
     * shown as context, and only a match past it says the limit was reached.
     */
    public function testTheLastMatchKeepsItsContextAndTheLimitWaitsForOneMore(): void
    {
        $this->needsRipgrep();
        $this->file('a.txt', "hit 1\nctx\nhit 2\nctx\nctx\nctx\nhit 3\n");

        $result = $this->execute(new GrepTool($this->cwd), ['pattern' => 'hit', 'path' => 'a.txt', 'context' => 2, 'limit' => 1]);

        $this->assertSame(['a.txt:1: hit 1', 'a.txt-2- ctx', 'a.txt-3- hit 2'], $this->lines($this->textOf($result)));
        $this->assertSame(1, $result->details['matchLimitReached'] ?? null);

        foreach ([0, 2] as $context) {
            $exact = $this->execute(new GrepTool($this->cwd), ['pattern' => 'hit', 'path' => 'a.txt', 'context' => $context, 'limit' => 3]);
            $this->assertArrayNotHasKey('matchLimitReached', $exact->details ?? [], "exactly the limit, context {$context}");
            $this->assertStringNotContainsString('limit reached', $this->textOf($exact));
        }
    }

    /** Upstream #11705: rg decodes the file, so UTF-16 with a BOM reads right with context too. */
    public function testContextOfAUtf16FileIsDecodedByRipgrep(): void
    {
        $this->needsRipgrep();
        $this->file('wide.txt', "\xFF\xFE" . mb_convert_encoding("before\nneedle\nafter\n", 'UTF-16LE', 'UTF-8'));

        $found = $this->lines($this->textOf($this->execute(new GrepTool($this->cwd), ['pattern' => 'needle', 'path' => 'wide.txt', 'context' => 1])));

        $this->assertSame(['wide.txt-1- before', 'wide.txt:2: needle', 'wide.txt-3- after'], $found);
    }

    public function testACrlfLineEndingIsNotPartOfTheLineAndAHugeContextIsTaken(): void
    {
        $this->needsRipgrep();
        $this->file('crlf.txt', "before\r\nneedle\r\nafter\r\n");

        $found = $this->lines($this->textOf($this->execute(new GrepTool($this->cwd), ['pattern' => 'needle', 'path' => 'crlf.txt', 'context' => 1_000_000_000_000])));

        $this->assertSame(['crlf.txt-1- before', 'crlf.txt:2: needle', 'crlf.txt-3- after'], $found);
    }

    public function testALoneCarriageReturnDoesNotPutContextLinesOneOffFromRipgrep(): void
    {
        $this->needsRipgrep();
        $this->file('lone-cr.txt', "before\rprogress\nneedle\nafter");

        $found = $this->lines($this->textOf(
            $this->execute(new GrepTool($this->cwd), ['pattern' => 'needle', 'path' => 'lone-cr.txt', 'context' => 1]),
        ));

        // rg counts lines at LF only; splitting on the CR too showed `progress` as the match. The
        // lone CR is content and stays (upstream #11705), as the read tool keeps it.
        $this->assertSame(["lone-cr.txt-1- before\rprogress", 'lone-cr.txt:2: needle', 'lone-cr.txt-3- after'], $found);
    }

    public function testNoMatchesSaysSo(): void
    {
        $this->needsRipgrep();
        $this->file('a.txt', "nothing here\n");

        $this->assertSame('No matches found', $this->textOf($this->execute(new GrepTool($this->cwd), ['pattern' => 'zzz'])));
    }

    public function testGrepStopsOnceItHasEnough(): void
    {
        $this->needsRipgrep();
        $this->file('a.txt', str_repeat("needle\n", 500));

        $result = $this->execute(new GrepTool($this->cwd), ['pattern' => 'needle', 'limit' => 5]);
        $output = $this->textOf($result);

        $this->assertCount(5, $this->lines($output));
        $this->assertStringContainsString('[5 match limit reached. Use limit=10 for more', $output);
        $this->assertStringStartsWith('5 match limit reached', $result->details['notice']);
        $this->assertSame(5, $result->details['matchLimitReached']);
    }

    public function testALongLineIsShortenedAndTheModelIsTold(): void
    {
        $this->needsRipgrep();
        $this->file('bundle.js', 'x' . str_repeat('y', 2000) . "needle\n");

        $result = $this->execute(new GrepTool($this->cwd), ['pattern' => 'needle']);
        $output = $this->textOf($result);

        $chars = Truncate::MAX_MATCH_CHARS;
        $this->assertStringContainsString('... [truncated]', $output);
        $this->assertStringContainsString("Some lines shortened to {$chars} characters", $output);

        // Upstream's key for the same fact, since `details` is written to pi's session file.
        $this->assertTrue($result->details['linesTruncated']);
    }

    public function testSearchingOneFileNamesItWithoutAPath(): void
    {
        $this->needsRipgrep();
        $this->file('src/deep/a.txt', "needle\n");

        $output = $this->textOf($this->execute(new GrepTool($this->cwd), [
            'pattern' => 'needle',
            'path' => 'src/deep/a.txt',
        ]));

        $this->assertSame('a.txt:1: needle', $output);
    }

    public function testGitignoredFilesAreNotSearched(): void
    {
        $this->needsRipgrep();
        $this->file('.gitignore', "vendor/\n");
        $this->file('src/Main.php', "needle\n");
        $this->file('vendor/dep.php', "needle\n");

        $this->assertSame('src/Main.php:1: needle', $this->textOf(
            $this->execute(new GrepTool($this->cwd), ['pattern' => 'needle']),
        ));
    }

    public function testGrepOnAMissingPathIsAnError(): void
    {
        $this->needsRipgrep();

        $this->assertThrows(
            AgentError::class,
            fn () => $this->execute(new GrepTool($this->cwd), ['pattern' => 'x', 'path' => 'nope']),
            'No such file or directory',
        );
    }

    public function testABadRegexIsReportedRatherThanReadAsNoMatches(): void
    {
        $this->needsRipgrep();
        $this->file('a.txt', "text\n");

        // rg exits 2 for this. Reading that as "no matches" would send the model off
        // looking for why its search found nothing — and telling it "exited with code 2"
        // is barely better, because the thing it has to fix is a character in its pattern.
        // rg names that character, so rg's own sentence is what gets passed on. This used to
        // assert the code-number message, which is what there was rather than what was wanted.
        $error = $this->assertThrows(
            AgentError::class,
            fn () => $this->execute(new GrepTool($this->cwd), ['pattern' => '[unclosed']),
            'unclosed character class',
        );

        $this->assertStringNotContainsString('exited with code', $error->getMessage());
    }

    // ---- neither of them may stop the loop ------------------------------------------------

    /**
     * A search runs on the loop, so everything else keeps running while it does.
     *
     * **The end of the wire that the `Process` tests cannot see.** `ProcessTest` proves
     * `streamAsync()` and `runAsync()` leave the loop free; it says nothing about whether these
     * two tools call them, and swapping either back to the blocking runner broke no test at all
     * until this one — which is the *wired at one end only* shape, in the fix for a bug of
     * exactly that shape.
     *
     * The assertion is on a timer ticking during the search, because time and output are
     * identical either way: what a blocking `rg` costs is the keyboard, the spinner and escape
     * for as long as it runs. Over this repository both searches take 10–20ms and tick a 1ms
     * timer six to ten times; blocked, they tick none.
     *
     * @param 'grep'|'find' $tool
     */
    #[DataProvider('bothSearchTools')]
    public function testASearchDoesNotStopTheLoopWhileItRuns(string $tool, array $arguments): void
    {
        $tool === 'grep' ? $this->needsRipgrep() : $this->needsFd();
        Loop::reset();

        $ticks = 0;
        $arm = function () use (&$arm, &$ticks): void {
            Loop::get()->delay(0.001, function () use (&$arm, &$ticks): void {
                $ticks++;
                $arm();
            });
        };
        $arm();

        $root = dirname(__DIR__, 3);
        $search = $tool === 'grep' ? new GrepTool($root) : new FindTool($root);
        $result = null;

        Async::run(static function () use ($search, $arguments, &$result): void {
            $result = $search->execute('t', $arguments);
        });

        // It really did search, so this cannot pass by failing to run.
        $this->assertNotNull($result);
        $this->assertGreaterThan(0, $ticks, "the loop was blocked while {$tool} ran");
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function bothSearchTools(): array
    {
        return [
            'grep' => ['grep', ['pattern' => 'function']],
            'find' => ['find', ['pattern' => '*.php']],
        ];
    }
}

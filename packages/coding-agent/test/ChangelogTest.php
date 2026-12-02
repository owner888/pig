<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Changelog;

/** `CHANGELOG.md`, read for `/changelog` and for the note shown once after an upgrade. */
final class ChangelogTest extends TestCase
{
    private string $path;

    #[\Override]
    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/pig-changelog-' . bin2hex(random_bytes(6)) . '.md';
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    /** @return list<Changelog> */
    private function parse(string $markdown): array
    {
        file_put_contents($this->path, $markdown);

        return Changelog::parse($this->path);
    }

    /** @param list<Changelog> $entries */
    private static function versions(array $entries): array
    {
        return array_map(static fn (Changelog $e): string => $e->version, $entries);
    }

    public function testEachVersionHeadingStartsAnEntryAndKeepsWhatFollowsIt(): void
    {
        $entries = $this->parse(
            "# Changelog\n\n## [0.2.0] — 2026-03-01\n\n- Added a thing.\n- And another.\n\n## 0.1.0\n\n- The first one.\n",
        );

        $this->assertSame(['0.2.0', '0.1.0'], self::versions($entries), 'in the order the file writes them');
        $this->assertStringContainsString('- Added a thing.', $entries[0]->content);
        $this->assertStringContainsString('- And another.', $entries[0]->content);
        $this->assertStringNotContainsString('The first one', $entries[0]->content, 'the next heading ends it');

        // The heading itself is part of the content, because what is rendered is the section.
        $this->assertStringStartsWith('## [0.2.0]', $entries[0]->content);
    }

    /** After an upgrade, startup shows the newest version in full and counts the rest in one line. */
    public function testStartupShowsTheNewestVersionAndCountsTheRest(): void
    {
        $entries = $this->parse("## [0.4.0]\n\n- Four.\n\n## [0.3.0]\n\n- Three.\n\n## [0.2.0]\n\n- Two.\n\n## [0.1.0]\n\n- One.\n");

        $shown = Changelog::forStartup(Changelog::newerThan($entries, '0.1.0'));
        $this->assertStringContainsString('- Four.', $shown);
        $this->assertStringNotContainsString('Three', $shown);
        $this->assertStringNotContainsString('Two', $shown);
        $this->assertStringEndsWith('*2 earlier versions since v0.2.0 not shown — `/changelog` has them all.*', $shown);

        $this->assertStringEndsWith('*1 earlier version since v0.3.0 not shown — `/changelog` has them all.*', Changelog::forStartup(Changelog::newerThan($entries, '0.2.0')));
        $this->assertSame($entries[0]->content, Changelog::forStartup(Changelog::newerThan($entries, '0.3.0')), 'one version behind: just it');
        $this->assertSame('', Changelog::forStartup([]));
    }

    public function testBothSpellingsOfAVersionHeadingWork(): void
    {
        // The brackets are Keep a Changelog's and optional, here as upstream.
        $this->assertSame(['1.0.0', '0.9.0'], self::versions($this->parse("## [1.0.0]\n\nx\n\n## 0.9.0\n\ny\n")));
    }

    public function testAPreReleaseHeadingKeepsItsSuffix(): void
    {
        $entries = $this->parse("## [1.0.0]\n\nfinal\n\n## [1.0.0-rc.1] - 2026-10-26\n\ncandidate\n\n## 0.12.1\n\nold\n");

        $this->assertSame(['1.0.0', '1.0.0-rc.1', '0.12.1'], self::versions($entries));
        // On the candidate, the release is news and the candidate's own notes are not.
        $this->assertSame(['1.0.0'], self::versions(Changelog::newerThan($entries, '1.0.0-rc.1')));
    }

    public function testAHeadingWithNoVersionEndsTheEntryAndStartsNothing(): void
    {
        $entries = $this->parse("## [0.2.0]\n\n- Released.\n\n## Unreleased\n\n- Not versioned.\n");

        // Upstream's behaviour and the right one for a file people edit by hand: folding an
        // `## Unreleased` section into the release above it would file unreleased notes under a
        // released number.
        $this->assertSame(['0.2.0'], self::versions($entries));
        $this->assertStringNotContainsString('Not versioned', $entries[0]->content);
    }

    public function testTextBeforeTheFirstVersionIsNotPartOfAnything(): void
    {
        $entries = $this->parse("# Changelog\n\nAll notable changes, etc.\n\n## 0.1.0\n\n- First.\n");

        $this->assertCount(1, $entries);
        $this->assertStringNotContainsString('All notable changes', $entries[0]->content);
    }

    public function testAMissingFileIsNotAProblem(): void
    {
        // Most installations have no changelog, and a warning on every start is how people
        // learn to skip warnings.
        $this->assertSame([], Changelog::parse($this->path . '-nope'));
    }

    public function testAFileWithNoVersionsInItYieldsNothing(): void
    {
        $this->assertSame([], $this->parse("# Changelog\n\nNothing here yet.\n"));
    }

    // ---- what is new ----------------------------------------------------------------------

    public function testVersionsAreComparedAsVersionsAndNotAsText(): void
    {
        $entries = $this->parse("## 0.10.0\n\nx\n\n## 0.9.0\n\ny\n");

        // `"0.10.0" > "0.9.0"` is false as strings, so a text comparison decides the newest
        // release is older than the one before it. `version_compare()` is what answers this.
        $this->assertSame(['0.10.0'], self::versions(Changelog::newerThan($entries, '0.9.0')));
        $this->assertSame([], self::versions(Changelog::newerThan($entries, '0.10.0')), 'not newer than itself');
    }

    public function testAShortOrPreReleaseVersionIsNotTreatedAsTheReleaseItResembles(): void
    {
        $entries = $this->parse("## 0.2.0\n\nx\n");

        // Both of these are what the hand-rolled comparison got wrong before `version_compare()`
        // replaced it: splitting on dots and reading each part with `intval` made `0.2` and
        // `0.2.0-beta` both *equal* to `0.2.0`, so somebody on a pre-release saw nothing after
        // upgrading to the release it preceded.
        $this->assertCount(1, Changelog::newerThan($entries, '0.2'));
        $this->assertCount(1, Changelog::newerThan($entries, '0.2.0-beta'));
    }

    public function testEveryPartOfTheVersionIsCompared(): void
    {
        $entries = $this->parse("## 1.0.0\n\na\n\n## 0.3.1\n\nb\n\n## 0.3.0\n\nc\n");

        $this->assertSame(['1.0.0', '0.3.1'], self::versions(Changelog::newerThan($entries, '0.3.0')));
    }

    public function testAVersionThatIsNotOneMeansEverythingIsNew(): void
    {
        $entries = $this->parse("## 0.2.0\n\na\n\n## 0.1.0\n\nb\n");

        // A string that is no kind of version sorts below every release. Same end as upstream's
        // `Number()` of a missing part, and the right way round: showing the whole file once
        // beats silently showing nothing because a settings file had a typo in it.
        $this->assertCount(2, Changelog::newerThan($entries, 'nonsense'));
        $this->assertCount(2, Changelog::newerThan($entries, ''));
    }

    public function testJoiningPutsABlankLineBetweenEntries(): void
    {
        $entries = $this->parse("## 0.2.0\n\na\n\n## 0.1.0\n\nb\n");

        $this->assertSame("## 0.2.0\n\na\n\n## 0.1.0\n\nb", Changelog::join($entries));
    }

    public function testPigsOwnPathIsBesideTheReadme(): void
    {
        $this->assertSame(dirname(__DIR__, 3) . '/CHANGELOG.md', Changelog::path());

        // **This used to assert `[]`, on the grounds that pig had no releases and therefore no
        // file.** So the one test of the default path was pinning the absence of a file, and it
        // would have gone green for a `path()` pointing anywhere else at all. What it asserts now is
        // that the path names a file this parser can read and gets versions out of it — the pair
        // `/changelog` and the upgrade note both rest on. Which version this build *is* is not
        // asked here: that comes from the git tag rather than from anything in the tree, so a
        // checkout has no number to match against and `UpdateCheckTest` is where the release case
        // lives. The empty answer keeps its own case above, against a path that is not there.
        $entries = Changelog::parse();

        $this->assertNotSame([], $entries);
        // A release or a pre-release (`1.0.0-rc.2`): whatever a tag can be.
        $this->assertMatchesRegularExpression(\Pig\CodingAgent\Version::A_RELEASE, $entries[0]->version);
    }
}

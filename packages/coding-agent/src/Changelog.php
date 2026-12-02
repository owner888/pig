<?php

declare(strict_types=1);

namespace Pig\CodingAgent;

/**
 * What changed, read out of `CHANGELOG.md`.
 *
 * Upstream's `utils/changelog.ts`. Two readers: `/changelog` shows everything, and startup shows
 * only what is newer than the version this person last saw — which is the part that has to be
 * right, because a tool that greets you with its whole history every morning is a tool whose
 * greeting you stop reading.
 *
 * **A `##` heading with a version in it starts an entry**, and everything until the next `##`
 * belongs to it. A `##` without a parseable version does not start one, and **discards whatever
 * was being collected**: that is upstream's behaviour and it is the right one for a file people
 * edit by hand — an `## Unreleased` section is a section nobody has versioned yet, and folding it
 * into the release above would put unreleased notes under a released number.
 *
 * **There is a `CHANGELOG.md` now**, at the root, and `Cli\UpdateCheck` is the other half of it:
 * the version in `composer.json` decides which entries are new here and is what Packagist is asked
 * about. This paragraph said the file did not exist for as long as it did not, which is how the one
 * test of `/changelog` came to be pinning that absence rather than the command — see the entry in
 * `docs/dev/traps/testing.md`. The empty answer is still a real one: it is what somebody who deleted theirs gets.
 */
final readonly class Changelog
{
    /**
     * @param string $version as the heading wrote it, `0.10.0` — compared with
     *        `version_compare()`, never as text
     */
    private function __construct(
        public string $version,
        public string $content,
    ) {
    }

    /**
     * Where pig's own lives: beside the README, at the root of the package — upstream's
     * `getChangelogPath()`, `join(getPackageDir(), "CHANGELOG.md")`, so `PIG_PACKAGE_DIR` moves it.
     */
    public static function path(): string
    {
        return Config::packageDir() . '/CHANGELOG.md';
    }

    /**
     * Every entry in the file, oldest first — the order they are written in is newest first,
     * and this hands them back as they came.
     *
     * A file that is not there is not a problem: most installations have no changelog and a
     * warning on every start is how people learn to skip warnings.
     *
     * @return list<self>
     */
    public static function parse(?string $path = null): array
    {
        $path ??= self::path();

        if (!is_file($path) || !is_readable($path)) {
            return [];
        }

        $raw = file_get_contents($path);

        if ($raw === false) {
            return [];
        }

        $entries = [];
        $version = null;
        $collected = [];

        foreach (explode("\n", $raw) as $line) {
            if (!str_starts_with($line, '## ')) {
                if ($version !== null) {
                    $collected[] = $line;
                }

                continue;
            }

            // A heading ends whatever was being collected, whether or not it starts something
            // new — so the flush happens first and unconditionally.
            $entries = self::flush($entries, $version, $collected);
            [$version, $collected] = self::heading($line);
        }

        return self::flush($entries, $version, $collected);
    }

    /**
     * The entries newer than a version, which is what a startup banner is allowed to say.
     *
     * **`version_compare()` does the comparing**, which is the platform answering a question this
     * file has no business answering itself. Upstream splits the number into three and subtracts,
     * because JavaScript has nothing else; the first version here copied that and was worse than
     * the platform call in two ways that only showed up against real input — `0.2` read as
     * `0.2.0` and `0.2.0-beta` read as `0.2.0`, so both compared *equal* to a release they are
     * not. `version_compare` gets those right and `0.10.0 > 0.9.0` too, which is the one the
     * hand-rolled version existed for.
     *
     * A string that is no kind of version — an empty setting, a typo — comes out below every
     * release, so everything is new: showing the whole file once beats silently showing nothing
     * because a settings file had a typo in it. Upstream (#11753) now ignores a pre-release suffix
     * and shows nothing for such a string; the developer keeps this (`docs/dev/decisions.md`,
     * "Changelog versions").
     *
     * @param list<self> $entries
     * @return list<self>
     */
    public static function newerThan(array $entries, string $version): array
    {
        return array_values(array_filter(
            $entries,
            static fn (self $entry): bool => $entry->isNewerThan($version),
        ));
    }

    public function isNewerThan(string $version): bool
    {
        return version_compare($this->version, $version, '>');
    }

    /**
     * What startup shows of the entries an upgrade has not shown yet: the newest one in full, and
     * the rest as one line that counts them and points at `/changelog`.
     *
     * **pig's own.** Upstream shows every unseen entry, so someone fifty versions behind got fifty
     * of them before their prompt; `collapseChangelog` is upstream's way out, and it hides the
     * newest one too. The developer asked for the newest only.
     *
     * @param list<self> $unseen newest first, as `parse()` and `newerThan()` give them
     */
    public static function forStartup(array $unseen): string
    {
        if ($unseen === []) {
            return '';
        }

        $earlier = count($unseen) - 1;

        if ($earlier === 0) {
            return $unseen[0]->content;
        }

        $oldest = $unseen[$earlier]->version;
        $versions = $earlier === 1 ? 'version' : 'versions';

        return $unseen[0]->content . "

*{$earlier} earlier {$versions} since v{$oldest} not shown — `/changelog` has them all.*";
    }

    /**
     * Several entries as one piece of markdown.
     *
     * @param list<self> $entries
     */
    public static function join(array $entries): string
    {
        return implode("\n\n", array_map(static fn (self $entry): string => $entry->content, $entries));
    }

    /**
     * The version a `##` line names, and the line itself as the start of its content.
     *
     * `## [0.2.0] — 2026-01-02` and `## 0.2.0` both work: the brackets are Keep a Changelog's
     * and optional here, as they are upstream. A pre-release keeps its suffix — `## [1.0.0-rc.1]`
     * is `1.0.0-rc.1`, not `1.0.0`, or somebody on the release candidate would be shown its notes
     * again as news when the release came, as an entry newer than the one they were on.
     *
     * @return array{0: self|null, 1: list<string>}
     */
    private static function heading(string $line): array
    {
        if (preg_match('/##\s+\[?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?)\]?/', $line, $match) !== 1) {
            return [null, []];
        }

        return [new self($match[1], ''), [$line]];
    }

    /**
     * @param list<self>   $entries
     * @param list<string> $collected
     * @return list<self>
     */
    private static function flush(array $entries, ?self $version, array $collected): array
    {
        if ($version === null || $collected === []) {
            return $entries;
        }

        $entries[] = new self($version->version, trim(implode("\n", $collected)));

        return $entries;
    }
}

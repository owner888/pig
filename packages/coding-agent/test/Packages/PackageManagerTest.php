<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Packages;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Packages\PackageError;
use Pig\CodingAgent\Packages\PackageFilter;
use Pig\CodingAgent\Packages\PackageInstallFailure;
use Pig\CodingAgent\Packages\PackageManager;
use Pig\CodingAgent\Packages\ResolvedPaths;
use Pig\CodingAgent\Settings;

/**
 * Upstream's `package-manager.test.ts`, the cases that survive without npm: local packages,
 * the manifest, the filters, the settings in both scopes, and a git package against a bare
 * repository on disk — no network, and `git` on the PATH or the git cases are skipped.
 */
final class PackageManagerTest extends TestCase
{
    private string $root;

    private string $home;

    private string $cwd;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/pig-packages-' . bin2hex(random_bytes(4));
        $this->home = "{$this->root}/home";
        $this->cwd = "{$this->root}/project";
        mkdir($this->home, 0o700, true);
        mkdir("{$this->cwd}/.pig", 0o700, true);
        putenv("PIG_CODING_AGENT_DIR={$this->home}");
    }

    protected function tearDown(): void
    {
        putenv('PIG_CODING_AGENT_DIR');
        putenv('GIT_CONFIG_COUNT');
        putenv('GIT_CONFIG_KEY_0');
        putenv('GIT_CONFIG_VALUE_0');
        putenv('COMPOSER_HOME');
        putenv('COMPOSER_NO_AUDIT');
        putenv('COMPOSER_ALLOW_SUPERUSER');
        self::rm($this->root);
    }

    // ---- local packages ---------------------------------------------------------------------

    public function testAPackageWithTheConventionalDirectoriesIsDiscovered(): void
    {
        $package = $this->package('tools', [
            'extensions/hello.php' => '<?php return static fn () => null;',
            'extensions/sub/index.php' => '<?php return static fn () => null;',
            'skills/review/SKILL.md' => "---\ndescription: review\n---\n",
            'prompts/plan.md' => 'plan',
            'themes/mono.json' => '{}',
            'vendor/dep/thing.php' => '<?php',
            '.hidden/x.php' => '<?php',
        ], inHome: true);

        $resolved = $this->manager(['packages' => ["./tools"]])->resolve();

        $this->assertSame(["{$package}/extensions/hello.php", "{$package}/extensions/sub/index.php"], $resolved->enabled('extensions'));
        $this->assertSame(["{$package}/skills/review/SKILL.md"], $resolved->enabled('skills'));
        $this->assertSame(["{$package}/prompts/plan.md"], $resolved->enabled('prompts'));
        $this->assertSame(["{$package}/themes/mono.json"], $resolved->enabled('themes'));
        $this->assertSame('./tools', $resolved->extensions[0]->metadata->source);
        $this->assertSame('package', $resolved->extensions[0]->metadata->origin);
        $this->assertSame($package, $resolved->extensions[0]->metadata->packageRoot);
    }

    public function testAManifestNamesTheResourcesAndTheDirectoriesAreThenIgnored(): void
    {
        $package = $this->package('manifest', [
            'composer.json' => json_encode(['extra' => ['pig' => [
                'extensions' => ['./src/Ext.php', 'src/more/*.php', '!src/more/skip.php'],
                'skills' => ['resources/skills'],
            ]]]),
            'src/Ext.php' => '<?php',
            'src/more/a.php' => '<?php',
            'src/more/skip.php' => '<?php',
            'resources/skills/one/SKILL.md' => "---\ndescription: one\n---\n",
            'extensions/ignored.php' => '<?php',
            'themes/ignored.json' => '{}',
        ], inHome: true);

        $resolved = $this->manager(['packages' => ['./manifest']])->resolve();

        $this->assertSame(["{$package}/src/Ext.php", "{$package}/src/more/a.php"], $resolved->enabled('extensions'));
        $this->assertSame(["{$package}/resources/skills/one/SKILL.md"], $resolved->enabled('skills'));
        $this->assertSame([], $resolved->enabled('themes'), 'a manifest replaces the conventional directories');
    }

    /** Upstream b4b72a3: an `extra.pig` that lists no resources left the package with none at all. */
    public function testAManifestWithOnlyAChangelogPathKeepsTheConventionalDirectories(): void
    {
        $package = $this->package('notes', [
            'composer.json' => json_encode(['extra' => ['pig' => ['changelogPath' => './docs/CHANGES.md']]]),
            'docs/CHANGES.md' => "## 1.0.0\n",
            'extensions/a.php' => '<?php',
        ], inHome: true);

        $resolved = $this->manager(['packages' => ['./notes']])->resolve();

        $this->assertSame(["{$package}/extensions/a.php"], $resolved->enabled('extensions'));
        $this->assertSame("{$package}/docs/CHANGES.md", $resolved->extensions[0]->metadata->changelogPath);
    }

    public function testTheChangelogIsCHANGELOGmdInsideThePackageAndAnEmptyPathTurnsItOff(): void
    {
        $default = $this->package('default', ['extensions/a.php' => '<?php', 'CHANGELOG.md' => "## 1.0.0\n"], inHome: true);
        $off = $this->package('off', [
            'extensions/a.php' => '<?php',
            'CHANGELOG.md' => "## 1.0.0\n",
            'composer.json' => json_encode(['extra' => ['pig' => ['changelogPath' => '']]]),
        ], inHome: true);
        $outside = $this->package('outside', [
            'extensions/a.php' => '<?php',
            'composer.json' => json_encode(['extra' => ['pig' => ['changelogPath' => '../default/CHANGELOG.md']]]),
        ], inHome: true);
        $linked = $this->package('linked', [
            'extensions/a.php' => '<?php',
            'composer.json' => json_encode(['extra' => ['pig' => ['changelogPath' => 'LINKED.md']]]),
        ], inHome: true);
        symlink("{$default}/CHANGELOG.md", "{$linked}/LINKED.md");

        $resolved = $this->manager(['packages' => ['./default', './off', './outside', './linked']])->resolve();
        $changelogs = [];

        foreach ($resolved->extensions as $resource) {
            $changelogs[$resource->metadata->source] = $resource->metadata->changelogPath;
        }

        $this->assertSame([
            './default' => "{$default}/CHANGELOG.md",
            './off' => null,
            './outside' => null,
            './linked' => null,
        ], $changelogs);
    }

    public function testASettingsFilterNarrowsAPackageAndAnEmptyListTurnsATypeOff(): void
    {
        $package = $this->package('filtered', [
            'extensions/a.php' => '<?php',
            'extensions/b.php' => '<?php',
            'extensions/legacy.php' => '<?php',
            'skills/s/SKILL.md' => "---\ndescription: s\n---\n",
            'prompts/p.md' => 'p',
        ], inHome: true);

        $resolved = $this->manager(['packages' => [[
            'source' => './filtered',
            'extensions' => ['extensions/*.php', '!extensions/legacy.php'],
            'skills' => [],
        ]]])->resolve();

        $this->assertSame(["{$package}/extensions/a.php", "{$package}/extensions/b.php"], $resolved->enabled('extensions'));
        $this->assertCount(3, $resolved->extensions, 'the excluded file is listed, off');
        $this->assertSame([], $resolved->enabled('skills'));
        $this->assertCount(1, $resolved->skills, 'listed and off, so a screen can show it');
        $this->assertSame(["{$package}/prompts/p.md"], $resolved->enabled('prompts'), 'an omitted type loads everything');
    }

    public function testPlusAndMinusAreExactAndWinOverTheGlobs(): void
    {
        $base = '/pkg';
        $all = ['/pkg/extensions/a.php', '/pkg/extensions/b.php', '/pkg/extensions/c.php'];

        $this->assertSame(['/pkg/extensions/b.php'], PackageFilter::apply($all, ['!extensions/*', '+extensions/b.php'], $base));
        $this->assertSame(['/pkg/extensions/a.php', '/pkg/extensions/c.php'], PackageFilter::apply($all, ['-extensions/b.php'], $base));
        $this->assertSame(['/pkg/extensions/a.php'], PackageFilter::apply($all, ['a.php'], $base), 'a bare name matches by basename');
        $this->assertSame(['/pkg/extensions/a.php', '/pkg/extensions/c.php'], PackageFilter::apply($all, ['*', '!b.php'], $base));
    }

    public function testASkillAnswersToItsDirectory(): void
    {
        $this->assertTrue(PackageFilter::matchesAny('/pkg/skills/review/SKILL.md', ['skills/review'], '/pkg'));
        $this->assertTrue(PackageFilter::matchesAnyExact('/pkg/skills/review/SKILL.md', ['skills/review'], '/pkg'));
        $this->assertFalse(PackageFilter::matchesAnyExact('/pkg/skills/review/SKILL.md', ['skills/rev'], '/pkg'));
    }

    public function testAProjectEntryReplacesTheUsersUnlessItIsADelta(): void
    {
        $package = $this->package('shared', [
            'extensions/a.php' => '<?php',
            'extensions/b.php' => '<?php',
        ]);
        // The same package from both files: relative to each file's directory.
        $user = ['packages' => [['source' => '../project/shared', 'extensions' => ['extensions/a.php']]]];

        file_put_contents("{$this->cwd}/.pig/settings.json", json_encode(['packages' => ['../shared']]));
        $resolved = $this->manager($user)->resolve();
        $this->assertSame(["{$package}/extensions/a.php", "{$package}/extensions/b.php"], $resolved->enabled('extensions'), 'the project entry, unfiltered, wins');
        $this->assertSame('project', $resolved->extensions[0]->metadata->scope);

        file_put_contents("{$this->cwd}/.pig/settings.json", json_encode(['packages' => [['source' => '../shared', 'autoload' => false, 'extensions' => ['-extensions/a.php']]]]));
        $resolved = $this->manager($user)->resolve();
        $this->assertSame([], $resolved->enabled('extensions'), "the delta took the user's one file away and added none");
    }

    public function testADirectoryWithNoneOfTheShapesIsOneExtension(): void
    {
        $dir = $this->package('bare', ['index.php' => '<?php return static fn () => null;'], inHome: true);

        $resolved = $this->manager(['packages' => ['./bare']])->resolve();

        $this->assertSame([$dir], $resolved->enabled('extensions'));
    }

    // ---- the settings -------------------------------------------------------------------------

    public function testInstallAndRemoveWriteTheSettingsOfTheScopeAsked(): void
    {
        $this->package('local', ['extensions/a.php' => '<?php']);
        $manager = $this->manager();

        $manager->installAndPersist('./local');
        $this->assertSame(['../project/local'], $this->userPackages(), "relative to the settings file's directory, as upstream writes it");

        $manager->installAndPersist('./local', local: true);
        $this->assertSame(['../local'], json_decode((string) file_get_contents("{$this->cwd}/.pig/settings.json"), true)['packages']);

        $this->assertFalse($manager->addSourceToSettings('./local'), 'already there');
        $this->assertTrue($manager->removeAndPersist('./local'));
        $this->assertSame([], $this->userPackages());
        $this->assertFalse($manager->removeAndPersist('./local'), 'nothing left to remove');
    }

    public function testRemovingAPackageTakesBackWhatItsInstallAndItsSwitchesWroteToTheSettings(): void
    {
        $this->package('local', ['extensions/a.php' => '<?php', 'extensions/b/index.php' => '<?php']);
        $manager = $this->manager(['theme' => 'dark', 'disabledExtensions' => ['a', 'other'], 'yw123' => ['userId' => '7']]);

        $manager->installAndPersist('./local');
        $this->assertSame(['a', 'b'], $manager->extensionNamesOf('./local', 'user'));
        $this->assertTrue($manager->removeAndPersist('./local'));

        // The entry, the emptied key and the package's own name in `disabledExtensions` are gone;
        // everything the install did not write is as it was, in its order.
        $this->assertSame(
            ['theme' => 'dark', 'disabledExtensions' => ['other'], 'yw123' => ['userId' => '7']],
            json_decode((string) file_get_contents("{$this->home}/settings.json"), true),
        );
    }

    public function testTheLastDisabledNameTakesTheKeyWithIt(): void
    {
        $this->package('local', ['extensions/a.php' => '<?php']);
        $manager = $this->manager(['disabledExtensions' => ['a']]);

        $manager->installAndPersist('./local');
        $manager->removeAndPersist('./local');

        $this->assertSame([], json_decode((string) file_get_contents("{$this->home}/settings.json"), true));
    }

    public function testInstallingAPathThatDoesNotExistIsRefused(): void
    {
        $this->expectException(PackageError::class);
        $this->expectExceptionMessage('Path does not exist');

        $this->manager()->install('./nowhere');
    }

    public function testAnUntrustedProjectCannotBeWrittenTo(): void
    {
        $this->package('local', ['extensions/a.php' => '<?php']);
        $manager = new PackageManager($this->cwd, Settings::load($this->cwd, $this->home, projectTrusted: false), $this->home);

        $this->expectException(PackageError::class);
        $this->expectExceptionMessage('not trusted');

        $manager->install('./local', local: true);
    }

    public function testListNamesBothScopesAndWhetherAnEntryIsFiltered(): void
    {
        $this->package('one', ['extensions/a.php' => '<?php']);
        file_put_contents("{$this->cwd}/.pig/settings.json", json_encode(['packages' => [['source' => '../one', 'skills' => []]]]));

        $listed = $this->manager(['packages' => ['git:github.com/user/repo']])->listConfiguredPackages();

        $this->assertSame('git:github.com/user/repo', $listed[0]['source']);
        $this->assertSame('user', $listed[0]['scope']);
        $this->assertFalse($listed[0]['filtered']);
        $this->assertNull($listed[0]['installedPath'], 'never cloned');
        $this->assertSame('../one', $listed[1]['source']);
        $this->assertSame('project', $listed[1]['scope']);
        $this->assertTrue($listed[1]['filtered']);
        $this->assertSame("{$this->cwd}/one", $listed[1]['installedPath']);
    }

    public function testUpdatingAPackageNobodyConfiguredSaysSoAndSuggestsTheNearest(): void
    {
        $manager = $this->manager(['packages' => ['git:github.com/user/repo@v1']]);

        try {
            $manager->update('github.com/user/repo');
            $this->fail('matched nothing, yet');
        } catch (PackageError $error) {
            $this->assertSame('No matching package found for github.com/user/repo. Did you mean git:github.com/user/repo@v1?', $error->getMessage());
        }

        try {
            $manager->update('github.com/user/other');
            $this->fail('matched nothing');
        } catch (PackageError $error) {
            $this->assertStringStartsWith('No matching package found for github.com/user/other', $error->getMessage());
        }
    }

    // ---- git ----------------------------------------------------------------------------------

    public function testAGitPackageIsClonedUnderTheHostAndPathAndRemovedWithThem(): void
    {
        $repo = $this->bareRepository(['extensions/from-git.php' => '<?php']);
        $manager = $this->manager();

        $manager->installAndPersist("git:{$repo}");

        $installed = "{$this->home}/git/localhost/pig-test/repo";
        $this->assertFileExists("{$installed}/extensions/from-git.php");
        $this->assertFileExists("{$this->home}/git/.gitignore", 'the install root ignores itself');
        $this->assertSame(["git:{$repo}"], $this->userPackages());

        $resolved = $manager->resolve();
        $this->assertSame(["{$installed}/extensions/from-git.php"], $resolved->enabled('extensions'));

        $this->assertTrue($manager->removeAndPersist("git:{$repo}"));
        $this->assertDirectoryDoesNotExist($installed);
        $this->assertDirectoryDoesNotExist("{$this->home}/git/localhost", 'empty parents are pruned');
    }

    /**
     * Upstream b513b64d: ssh runs in batch mode unless `GIT_SSH_COMMAND` is set, and a git that
     * failed for want of a prompt says what to set up.
     */
    public function testGitNeverPromptsAndAFailedPromptSaysWhatToSetUp(): void
    {
        // A `git` that reports its environment and fails as a password prompt would.
        $bin = "{$this->root}/bin";
        mkdir($bin, 0o700, true);
        file_put_contents("{$bin}/git", "#!/bin/sh\necho \"ssh=[\$GIT_SSH_COMMAND] prompt=[\$GIT_TERMINAL_PROMPT]\" >&2\necho \"fatal: could not read Username for 'https://example.test': terminal prompts disabled\" >&2\nexit 128\n");
        chmod("{$bin}/git", 0o700);
        $path = (string) getenv('PATH');
        $sshCommand = getenv('GIT_SSH_COMMAND');
        putenv("PATH={$bin}:{$path}");
        $failure = static function (\Closure $install): string {
            try {
                $install();
            } catch (PackageError $error) {
                return $error->getMessage();
            }

            self::fail('the install did not fail');
        };

        try {
            putenv('GIT_SSH_COMMAND');
            $message = $failure(fn () => $this->manager()->install('git:https://example.test/acme/private'));
            $this->assertStringContainsString('ssh=[ssh -o BatchMode=yes] prompt=[0]', $message);
            $this->assertStringEndsWith("terminal prompts disabled\ngit cannot ask for a password or passphrase while pig runs. Set up a git credential helper or an ssh agent.", $message);

            putenv('GIT_SSH_COMMAND=ssh -i /Users/dev/.ssh/acme');
            $message = $failure(fn () => $this->manager()->install('git:https://example.test/acme/private'));
            $this->assertStringContainsString('ssh=[ssh -i /Users/dev/.ssh/acme]', $message, "the user's own command is kept");
        } finally {
            putenv("PATH={$path}");
            putenv($sshCommand === false ? 'GIT_SSH_COMMAND' : "GIT_SSH_COMMAND={$sshCommand}");
        }
    }

    public function testResolveClonesAPackageThatIsConfiguredAndNotInstalled(): void
    {
        $repo = $this->bareRepository(['extensions/a.php' => '<?php']);
        $asked = [];

        $resolved = $this->manager(['packages' => ["git:{$repo}"]])->resolve(static function (string $source) use (&$asked): string {
            $asked[] = $source;

            return 'install';
        });

        $this->assertSame(["git:{$repo}"], $asked);
        $this->assertCount(1, $resolved->enabled('extensions'));

        putenv('PIG_OFFLINE=1');
        try {
            $offline = $this->manager(['packages' => ['git:localhost/pig-test/missing']])->resolve();
            $this->assertSame([], $offline->enabled('extensions'), 'offline, a missing package is skipped');
        } finally {
            putenv('PIG_OFFLINE');
        }
    }

    public function testAPackageThatWillNotInstallIsLeftOutAndTheOthersStillLoad(): void
    {
        // Upstream #11088: one configured package that could not be installed — a registry down,
        // a repository gone — took every package's resources with it, because the whole
        // resolution threw and the caller fell back to nothing.
        $repo = $this->bareRepository(['extensions/a.php' => '<?php']);
        $gone = 'git:localhost/pig-test/gone';

        $resolved = $this->manager(['packages' => [$gone, "git:{$repo}"]])->resolve();

        $this->assertCount(1, $resolved->enabled('extensions'), 'the package that installed still loads');
        $this->assertCount(1, $resolved->installFailures);
        $failure = $resolved->installFailures[0];
        $this->assertSame($gone, $failure->source);
        $this->assertSame('user', $failure->scope);
        $this->assertStringStartsWith("Extension package \"{$gone}\": failed to install (", $failure->warning());
        $this->assertStringEndsWith("Run `pig remove {$gone}` to remove it from settings.json.", $failure->warning());

        $this->assertStringEndsWith('`pig remove x --local` to remove it from settings.json.', (new PackageInstallFailure('x', 'project', 'm'))->warning());
        $this->assertStringEndsWith('Check the source and try again.', (new PackageInstallFailure('x', 'temporary', 'm'))->warning());

        // `pig install` still fails out loud: only resolving forgives.
        $this->expectException(PackageError::class);
        $this->manager()->install($gone);
    }

    public function testUpdateFollowsTheBranchAndAPinnedRefStaysPut(): void
    {
        $repo = $this->bareRepository(['extensions/a.php' => '<?php // one']);
        $pinned = trim((string) shell_exec('git -C ' . escapeshellarg($this->work) . ' rev-parse HEAD'));
        $installed = "{$this->home}/git/localhost/pig-test/repo";

        $following = $this->manager(['packages' => ["git:{$repo}"]]);
        $following->install("git:{$repo}");
        $this->commit(['extensions/a.php' => '<?php // two']);

        $this->assertTrue($following->hasAvailableUpdate($installed));
        $results = [];
        $following->setProgressCallback(static function (string $type, string $action, string $source, ?string $message) use (&$results): void {
            if ($type === 'result') {
                $results[] = $message;
            }
        });
        $second = substr(trim((string) shell_exec('git -C ' . escapeshellarg($this->work) . ' rev-parse HEAD')), 0, 7);
        $following->update("git:{$repo}");
        $this->assertSame('<?php // two', file_get_contents("{$installed}/extensions/a.php"));
        $this->assertFalse($following->hasAvailableUpdate($installed));
        // Upstream #11707: what changed, with the commits either side.
        $this->assertSame(["git:{$repo} " . substr($pinned, 0, 7) . " -> {$second}"], $results);

        // Nothing new: nothing reported.
        $results = [];
        $following->update("git:{$repo}");
        $this->assertSame([], $results);

        // The same repository pinned to the first commit: one identity, one directory, and
        // `update` reconciles the checkout to the configured ref rather than past it.
        $pinnedManager = $this->manager(['packages' => ["git:{$repo}@{$pinned}"]]);
        $pinnedManager->update("git:{$repo}");
        $this->assertSame('<?php // one', file_get_contents("{$installed}/extensions/a.php"));
    }

    /** Upstream bec60c5: `-e git:…@main` stayed on its first checkout, since a ref read as pinned. */
    public function testATemporarySourceOnABranchIsRefreshedAndOneOnItsCommitIsNotAsked(): void
    {
        $repo = $this->bareRepository(['extensions/a.php' => '<?php // one']);
        $first = trim((string) shell_exec('git -C ' . escapeshellarg($this->work) . ' rev-parse HEAD'));
        $manager = $this->manager();

        $extension = $manager->resolveExtensionSources(["git:{$repo}@main"], temporary: true)->enabled('extensions')[0];
        $this->commit(['extensions/a.php' => '<?php // two']);
        $manager->resolveExtensionSources(["git:{$repo}@main"], temporary: true);
        $this->assertSame('<?php // two', file_get_contents($extension));

        $pulled = [];
        $manager->setProgressCallback(static function (string $type, string $action) use (&$pulled): void {
            $pulled[] = "{$type} {$action}";
        });
        $short = substr($first, 0, 7);
        $extension = $manager->resolveExtensionSources(["git:{$repo}@{$short}"], temporary: true)->enabled('extensions')[0];
        $this->assertSame('<?php // one', file_get_contents($extension));
        $pulled = [];
        $manager->resolveExtensionSources(["git:{$repo}@{$short}"], temporary: true);
        $this->assertSame([], $pulled, 'a commit already checked out is not fetched again');
    }

    /** Upstream e3da248: a clean that fails (a file another session holds) no longer stops the update. */
    public function testAFailedCleanIsAWarningAndTheUpdateGoesOn(): void
    {
        $repo = $this->bareRepository(['extensions/a.php' => '<?php // one']);
        $installed = "{$this->home}/git/localhost/pig-test/repo";
        $manager = $this->manager(['packages' => ["git:{$repo}"]]);
        $manager->install("git:{$repo}");
        $this->commit(['extensions/a.php' => '<?php // two']);

        // A `git` whose `clean` fails, ahead of the real one on the PATH.
        $bin = "{$this->root}/bin";
        mkdir($bin, 0o700, true);
        $real = trim((string) shell_exec('command -v git'));
        file_put_contents("{$bin}/git", "#!/bin/sh\nfor a in \"\$@\"; do [ \"\$a\" = clean ] && { echo 'warning: failed to remove x' >&2; exit 1; }; done\nexec {$real} \"\$@\"\n");
        chmod("{$bin}/git", 0o700);
        $path = (string) getenv('PATH');
        putenv("PATH={$bin}:{$path}");

        $told = [];
        $manager->setProgressCallback(static function (string $type, string $action, string $source, ?string $message) use (&$told): void {
            if ($type === 'progress') {
                $told[] = $message;
            }
        });

        try {
            $manager->update();
        } finally {
            putenv("PATH={$path}");
        }

        $this->assertSame('<?php // two', file_get_contents("{$installed}/extensions/a.php"));
        $this->assertCount(1, $told);
        $this->assertStringStartsWith("Could not remove all untracked files in {$installed} (git clean -fdx failed: warning: failed to remove x).", (string) $told[0]);
    }

    // ---- composer -----------------------------------------------------------------------------

    public function testAComposerPackageIsRequiredIntoTheSharedProjectAndRemovedFromIt(): void
    {
        $this->composerRepository([
            ['acme/tools', '1.2.0', ['extensions/tools.php' => '<?php']],
            ['acme/needs-pig', '0.1.0', ['skills/s/SKILL.md' => "---\ndescription: s\n---\n"], ['pigagent/pig' => '^0.6', 'acme/tools' => '^1.0']],
        ]);
        $manager = $this->manager();
        $root = "{$this->home}/composer";

        $manager->installAndPersist('composer:acme/needs-pig');

        $this->assertSame(['composer:acme/needs-pig'], $this->userPackages());
        $this->assertDirectoryExists("{$root}/vendor/acme/needs-pig");
        $this->assertDirectoryExists("{$root}/vendor/acme/tools", 'its dependency, in the same vendor/');
        $this->assertDirectoryDoesNotExist("{$root}/vendor/pigagent", 'pig is the host, never a second copy');
        $this->assertFileExists("{$root}/.gitignore");
        $this->assertSame("{$root}/vendor/acme/needs-pig", $manager->installedPath('composer:acme/needs-pig', 'user'));

        $resolved = $manager->resolve();
        $this->assertSame(["{$root}/vendor/acme/needs-pig/skills/s/SKILL.md"], $resolved->enabled('skills'));
        $this->assertSame("{$root}/vendor/acme/needs-pig", $resolved->skills[0]->metadata->packageRoot);

        $this->assertTrue($manager->removeAndPersist('composer:acme/needs-pig'));
        $this->assertSame([], $this->userPackages());
        $this->assertDirectoryDoesNotExist("{$root}/vendor/acme/needs-pig");
        $this->assertDirectoryDoesNotExist("{$root}/vendor/acme/tools", 'nothing else required it');
    }

    public function testTwoConstraintsOfOnePackageAreOneEntry(): void
    {
        $this->composerRepository([['acme/tools', '1.2.0', ['extensions/a.php' => '<?php']]]);
        $manager = $this->manager();

        $manager->installAndPersist('composer:acme/tools');
        $manager->installAndPersist('composer:acme/tools@^1.0');

        $this->assertSame(['composer:acme/tools@^1.0'], $this->userPackages(), 'replaced, not appended');
    }

    public function testResolveRequiresWhatIsConfiguredAndAConstraintTheProjectWasNotAskedFor(): void
    {
        $this->composerRepository([
            ['acme/tools', '1.2.0', ['extensions/one.php' => '<?php']],
            ['acme/tools', '2.0.0', ['extensions/two.php' => '<?php']],
        ]);
        $root = "{$this->home}/composer";

        $first = $this->manager(['packages' => ['composer:acme/tools@1.2.0']])->resolve();
        $this->assertSame(["{$root}/vendor/acme/tools/extensions/one.php"], $first->enabled('extensions'), 'missing, so required');

        // The settings now ask for another version: upstream re-installs when the installed one
        // does not match, and here the project's `require` is what is compared.
        $second = $this->manager(['packages' => ['composer:acme/tools@2.0.0']])->resolve();
        $this->assertSame(["{$root}/vendor/acme/tools/extensions/two.php"], $second->enabled('extensions'));

        putenv('PIG_OFFLINE=1');
        try {
            $offline = $this->manager(['packages' => ['composer:acme/missing']])->resolve();
            $this->assertSame([], $offline->enabled('extensions'), 'offline, a missing package is skipped');
        } finally {
            putenv('PIG_OFFLINE');
        }
    }

    public function testUpdateMovesAnUnpinnedPackageAndLeavesAPinnedOneWhereItIs(): void
    {
        $this->composerRepository([
            ['acme/tools', '1.2.0', ['extensions/a.php' => '<?php']],
            ['acme/tools', '1.3.0', ['extensions/a.php' => '<?php']],
            ['acme/tools', '2.0.0', ['extensions/a.php' => '<?php']],
        ]);
        $pinned = $this->manager(['packages' => ['composer:acme/tools@1.2.0']]);
        $pinned->install('composer:acme/tools@1.2.0');

        $this->assertFalse($pinned->composerHasAvailableUpdate('composer:acme/tools@1.2.0', 'user'));
        $updated = [];
        $pinned->setProgressCallback(static function (string $type, string $action, string $source) use (&$updated): void {
            $updated[] = "{$type} {$action} {$source}";
        });
        $pinned->update();
        $this->assertSame([], $updated, 'pinned: update does not even ask Composer');
        $this->assertSame('1.2.0', $this->installedComposerVersion('acme/tools'));

        $ranged = $this->manager(['packages' => ['composer:acme/tools@^1.2']]);
        $ranged->install('composer:acme/tools@^1.2');
        $this->assertSame('1.3.0', $this->installedComposerVersion('acme/tools'));
        $this->assertFalse($ranged->composerHasAvailableUpdate('composer:acme/tools@^1.2', 'user'), '2.0.0 is outside ^1.2');

        $unconstrained = $this->manager(['packages' => ['composer:acme/tools']]);
        $this->assertTrue($unconstrained->composerHasAvailableUpdate('composer:acme/tools', 'user'), 'a newer release, and no constraint holding it back');
        $unconstrained->update('composer:acme/tools');
        $this->assertSame('2.0.0', $this->installedComposerVersion('acme/tools'));
        $this->assertFalse($unconstrained->composerHasAvailableUpdate('composer:acme/tools', 'user'));
    }

    /** Upstream cd6a8f7: an unpinned `-e composer:…` was installed once and kept forever. */
    public function testATemporaryUnpinnedComposerSourceIsRefreshedWhenThereIsANewerRelease(): void
    {
        $this->composerRepository([
            ['acme/tools', '1.2.0', ['extensions/one.php' => '<?php']],
        ]);
        $manager = $this->manager();
        $first = $manager->resolveExtensionSources(['composer:acme/tools'], temporary: true);
        $this->assertStringEndsWith('/vendor/acme/tools/extensions/one.php', $first->enabled('extensions')[0]);

        $this->package('../repository/1', [
            'extensions/two.php' => '<?php',
            'composer.json' => json_encode(['name' => 'acme/tools', 'version' => '1.3.0']),
        ]);
        $second = $manager->resolveExtensionSources(['composer:acme/tools'], temporary: true);
        $this->assertStringEndsWith('/vendor/acme/tools/extensions/two.php', $second->enabled('extensions')[0]);
    }

    public function testUpdatingByTheBareNameSuggestsTheConfiguredSource(): void
    {
        try {
            $this->manager(['packages' => ['composer:acme/tools@^1.2']])->update('acme/tools');
            $this->fail('matched nothing');
        } catch (PackageError $error) {
            $this->assertSame('No matching package found for acme/tools. Did you mean composer:acme/tools@^1.2?', $error->getMessage());
        }
    }

    public function testAProjectComposerPackageGoesIntoTheProjectsOwnComposerProject(): void
    {
        $this->composerRepository([['acme/tools', '1.2.0', ['extensions/a.php' => '<?php']]]);
        $manager = $this->manager();

        $manager->installAndPersist('composer:acme/tools', local: true);

        $this->assertDirectoryExists("{$this->cwd}/.pig/composer/vendor/acme/tools");
        $this->assertDirectoryDoesNotExist("{$this->home}/composer");
    }

    // ---- plumbing -----------------------------------------------------------------------------

    private string $work = '';

    /**
     * A Composer repository on disk, and Packagist switched off: `COMPOSER_HOME`'s own
     * `config.json` is read by every Composer this process starts, the way `GIT_CONFIG_*` is
     * read by every git, so the install root pig writes stays an ordinary one.
     *
     * @param list<array{0: string, 1: string, 2: array<string, string>, 3?: array<string, string>}> $packages
     *        name, version, files, require
     */
    private function composerRepository(array $packages): void
    {
        if (trim((string) shell_exec('command -v composer')) === '') {
            $this->markTestSkipped('composer is not on the PATH');
        }

        foreach ($packages as $index => $package) {
            [$name, $version, $files] = $package;
            $this->package("../repository/{$index}", $files + ['composer.json' => json_encode(array_filter([
                'name' => $name,
                'version' => $version,
                'require' => $package[3] ?? null,
            ]))]);
        }

        // One repository for every directory: Composer treats each repository as canonical, so
        // two versions of one package in two repositories would hide the second.
        $repositories = [
            ['type' => 'path', 'url' => "{$this->root}/repository/*", 'options' => ['symlink' => false]],
            ['packagist.org' => false],
        ];
        mkdir("{$this->root}/composer-home", 0o700, true);
        file_put_contents("{$this->root}/composer-home/config.json", json_encode(['repositories' => $repositories]));
        putenv("COMPOSER_HOME={$this->root}/composer-home");
        putenv('COMPOSER_NO_AUDIT=1');
        putenv('COMPOSER_ALLOW_SUPERUSER=1');
    }

    private function installedComposerVersion(string $name): ?string
    {
        $installed = json_decode((string) file_get_contents("{$this->home}/composer/vendor/composer/installed.json"), true);

        foreach ($installed['packages'] ?? [] as $package) {
            if ($package['name'] === $name) {
                return $package['version'];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $user */
    private function manager(array $user = []): PackageManager
    {
        file_put_contents("{$this->home}/settings.json", json_encode($user));

        return new PackageManager($this->cwd, Settings::load($this->cwd, $this->home), $this->home);
    }

    /** @return list<mixed> */
    private function userPackages(): array
    {
        return json_decode((string) file_get_contents("{$this->home}/settings.json"), true)['packages'] ?? [];
    }

    /** @param array<string, string> $files relative path => content */
    private function package(string $name, array $files, bool $inHome = false): string
    {
        $root = ($inHome ? $this->home : $this->cwd) . "/{$name}";

        foreach ($files as $path => $content) {
            if (!is_dir(dirname("{$root}/{$path}"))) {
                mkdir(dirname("{$root}/{$path}"), 0o700, true);
            }

            file_put_contents("{$root}/{$path}", $content);
        }

        if (!is_dir($root)) {
            mkdir($root, 0o700, true);
        }

        return $root;
    }

    /**
     * A bare repository that `git:localhost/pig-test/repo` reaches without a network: git's
     * `url.<base>.insteadOf` — through the `GIT_CONFIG_*` environment, which every git this
     * process starts reads — rewrites `https://localhost/` to a directory here. So the source
     * string is an ordinary one, the checkout lands under `<home>/git/localhost/pig-test/repo`,
     * and `ls-remote` for the update check goes the same way.
     *
     * @param array<string, string> $files
     */
    private function bareRepository(array $files): string
    {
        if (trim((string) shell_exec('command -v git')) === '') {
            $this->markTestSkipped('git is not on the PATH');
        }

        $remote = "{$this->root}/remote";
        $bare = "{$remote}/pig-test/repo";
        $this->work = "{$this->root}/work";
        mkdir($bare, 0o700, true);
        mkdir($this->work, 0o700, true);
        putenv('GIT_CONFIG_COUNT=1');
        putenv("GIT_CONFIG_KEY_0=url.{$remote}/.insteadOf");
        putenv('GIT_CONFIG_VALUE_0=https://localhost/');
        shell_exec('git init -q --bare -b main ' . escapeshellarg($bare));
        shell_exec('git -C ' . escapeshellarg($this->work) . ' init -q -b main');
        shell_exec('git -C ' . escapeshellarg($this->work) . ' remote add origin ' . escapeshellarg($bare));
        $this->commit($files);

        return 'localhost/pig-test/repo';
    }

    /** @param array<string, string> $files */
    private function commit(array $files): void
    {
        foreach ($files as $path => $content) {
            if (!is_dir(dirname("{$this->work}/{$path}"))) {
                mkdir(dirname("{$this->work}/{$path}"), 0o700, true);
            }

            file_put_contents("{$this->work}/{$path}", $content);
        }

        $git = 'git -C ' . escapeshellarg($this->work) . ' -c user.name=dev -c user.email=dev@example';
        shell_exec("{$git} add -A && {$git} commit -q -m change && {$git} push -q origin main");
    }

    private static function rm(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::rm("{$path}/{$entry}");
            }
        }

        if (is_dir($path)) {
            rmdir($path);
        }
    }
}

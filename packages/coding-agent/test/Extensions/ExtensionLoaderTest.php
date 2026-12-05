<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Extensions;

use PHPUnit\Framework\TestCase;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Packages\PathMetadata;
use Pig\CodingAgent\Packages\ResolvedResource;

final class ExtensionLoaderTest extends TestCase
{
    private string $tempDir;
    private string $homeDir;
    private string $cwd;

    #[\Override]
    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/pig-ext-loader-test-' . bin2hex(random_bytes(6));
        $this->homeDir = $this->tempDir . '/home';
        $this->cwd = $this->tempDir . '/project';

        mkdir($this->homeDir . '/extensions', 0755, true);
        mkdir($this->cwd . '/.pig/extensions', 0755, true);
        mkdir($this->cwd . '/extensions', 0755, true);

        putenv("PIG_CODING_AGENT_DIR={$this->homeDir}");
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('PIG_CODING_AGENT_DIR');
        $this->removeDirectory($this->tempDir);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $path = $dir . '/' . $file;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    public function testLoadsFileAndDirectoryExtensions(): void
    {
        // 1. Single file extension
        $fileExt = $this->homeDir . '/extensions/single.php';
        file_put_contents($fileExt, <<<'PHP'
<?php
use Pig\CodingAgent\Extensions\ExtensionApi;
return function (ExtensionApi $pig): void {
    $pig->registerCommand('greet', ['handler' => fn ($args, $ctx) => null, 'description' => 'Say hello']);
};
PHP);

        // 2. Directory extension with index.php
        $dirExt = $this->cwd . '/.pig/extensions/bundled';
        mkdir($dirExt, 0755, true);
        file_put_contents($dirExt . '/index.php', <<<'PHP'
<?php
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
return function (ExtensionApi $pig): void {
    $pig->registerTool(new ToolDefinition(
        name: 'sample_tool',
        label: 'Sample Tool',
        description: 'Sample description',
        parameters: ['type' => 'object', 'properties' => []],
        execute: fn () => new AgentToolResult([new TextContent('ok')]),
    ));
};
PHP);

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, home: $this->homeDir);

        $this->assertSame([], $errors);
        $this->assertCount(2, $loaded);

        $names = array_map(static fn ($ext) => $ext->name, $loaded);
        $this->assertContains('single', $names);
        $this->assertContains('bundled', $names);

        $bundled = $loaded[$names[0] === 'bundled' ? 0 : 1];
        $this->assertCount(1, $bundled->api->tools());
        $this->assertSame('sample_tool', $bundled->api->tools()[0]->name);
        $this->assertSame(['path' => $dirExt . '/index.php', 'source' => 'auto', 'scope' => 'project', 'origin' => 'top-level', 'baseDir' => $this->cwd . '/.pig'], $bundled->sourceInfo);
        $single = $loaded[$names[0] === 'single' ? 0 : 1];
        $this->assertSame(['path' => $fileExt, 'source' => 'auto', 'scope' => 'user', 'origin' => 'top-level', 'baseDir' => $this->homeDir], $single->sourceInfo);
        $this->assertSame($single->sourceInfo, $single->api->commands()['greet']->sourceInfo);
    }

    /**
     * A project that is itself a pig package — the repository of one, opened to work on it — loads
     * what its manifest names, as installing it would, and not every file in `extensions/`: those
     * beside the entry are its helpers, and `require`ing one the entry had already
     * `require_once`d redeclared its class, a fatal error that took pig down at startup.
     */
    public function testAProjectThatIsAPackageLoadsTheExtensionsItsManifestNames(): void
    {
        $ns = 'PigLoaderHelper' . bin2hex(random_bytes(4));
        file_put_contents($this->cwd . '/composer.json', json_encode(['name' => 'me/thing', 'extra' => ['pig' => ['extensions' => ['./extensions/entry.php']]]]));
        file_put_contents($this->cwd . '/extensions/Alpha.php', "<?php\nnamespace {$ns};\nrequire_once __DIR__ . '/Beta.php';\nfinal class Alpha {}\n");
        file_put_contents($this->cwd . '/extensions/Beta.php', "<?php\nnamespace {$ns};\nfinal class Beta {}\n");
        file_put_contents($this->cwd . '/extensions/entry.php', "<?php\nrequire_once __DIR__ . '/Alpha.php';\nreturn static function (\\Pig\\CodingAgent\\Extensions\\ExtensionApi \$pig): void {\n    \$pig->registerCommand('entry', ['handler' => static fn () => null, 'description' => 'the entry']);\n};\n");

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, home: $this->homeDir, projectTrusted: true);

        $this->assertSame([], $errors);
        $this->assertSame(['entry'], array_map(static fn ($extension): string => $extension->name, $loaded));
        $this->assertSame([$this->cwd . '/extensions/entry.php'], ExtensionLoader::inProjectFolder($this->cwd));
    }

    public function testAFileAnotherExtensionAlreadyIncludedIsReportedRatherThanRedeclared(): void
    {
        // No manifest, so every file is tried — `Alpha` first, which pulls `Beta` in. `Beta`'s own
        // turn must not `require` it again: that fatal error is beyond any `catch`.
        $ns = 'PigLoaderHelper' . bin2hex(random_bytes(4));
        file_put_contents($this->cwd . '/extensions/Alpha.php', "<?php\nnamespace {$ns};\nrequire_once __DIR__ . '/Beta.php';\nreturn static function (\$pig): void {};\n");
        file_put_contents($this->cwd . '/extensions/Beta.php', "<?php\nnamespace {$ns};\nfinal class Beta {}\n");

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, home: $this->homeDir, projectTrusted: true);

        $this->assertSame(['Alpha'], array_map(static fn ($extension): string => $extension->name, $loaded));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Beta.php', $errors[0]->path);
        $this->assertStringContainsString('Extension does not export a valid factory function', $errors[0]->message);
    }

    /**
     * The checkout of a package opened as the project, and the same package installed: two entries
     * at two paths that each `require_once` their own helper. The second redeclared the first's
     * class — a fatal error — because the entry itself declares nothing. Its helpers are its
     * declarations now, so a different copy is refused by name and an identical one is the same
     * extension.
     */
    public function testTwoCopiesOfAnEntryWithHelpersAreToldApartByWhatTheHelpersDeclare(): void
    {
        $ns = 'PigLoaderHelper' . bin2hex(random_bytes(4));
        $write = static function (string $dir, string $version) use ($ns): string {
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($dir . '/Helper.php', "<?php\nnamespace {$ns};\ninterface Helper {}\n// {$version}\n");
            file_put_contents($dir . '/entry.php', "<?php\nrequire_once __DIR__ . '/Helper.php';\nreturn static function (\$pig): void {};\n");

            return $dir . '/entry.php';
        };

        $write($this->cwd . '/extensions', 'checkout');
        file_put_contents($this->cwd . '/composer.json', json_encode(['name' => 'me/thing', 'extra' => ['pig' => ['extensions' => ['./extensions/entry.php']]]]));
        $installed = $write($this->tempDir . '/installed', 'installed');

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, cliPaths: [$installed], home: $this->homeDir, projectTrusted: true);

        $this->assertCount(1, $loaded);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString("{$ns}\\Helper", $errors[0]->message);
        $this->assertStringContainsString('two different copies of one extension cannot both be loaded', $errors[0]->message);

        // The same files at a third path are the extension already loaded, not a conflict.
        $same = $this->tempDir . '/same';
        mkdir($same);
        copy(dirname($installed) . '/Helper.php', $same . '/Helper.php');
        // Under another name: two extensions called `entry` would be one by name before content.
        copy($installed, $same . '/copy.php');

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, cliPaths: [$installed, $same . '/copy.php'], home: $this->homeDir, projectTrusted: false);

        $this->assertSame([], $errors);
        $this->assertCount(2, $loaded);
    }

    public function testFaultIsolationCatchesThrowsAndDoesNotCrash(): void
    {
        $broken = $this->homeDir . '/extensions/broken.php';
        file_put_contents($broken, <<<'PHP'
<?php
return function ($pig): void {
    throw new RuntimeException('Intentional extension failure');
};
PHP);

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, home: $this->homeDir);

        $this->assertCount(0, $loaded);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Intentional extension failure', $errors[0]->message);
    }

    public function testCapturesAccidentalEchoOutputAsError(): void
    {
        $noisy = $this->homeDir . '/extensions/noisy.php';
        file_put_contents($noisy, <<<'PHP'
<?php
echo "corrupt terminal output";
return function ($pig): void {};
PHP);

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, home: $this->homeDir);

        $this->assertCount(0, $loaded);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('printed to standard output', $errors[0]->message);
    }

    public function testExplicitCliPathsAreLoaded(): void
    {
        $custom = $this->tempDir . '/outside.php';
        file_put_contents($custom, <<<'PHP'
<?php
use Pig\CodingAgent\Extensions\ExtensionApi;
return function (ExtensionApi $pig): void {
    $pig->registerCommand('custom_cmd', ['handler' => fn () => null]);
};
PHP);

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, cliPaths: [$custom], home: $this->homeDir);

        $this->assertSame([], $errors);
        $this->assertCount(1, $loaded);
        $this->assertSame('outside', $loaded[0]->name);
        $this->assertSame(['path' => $custom, 'source' => 'cli', 'scope' => 'temporary', 'origin' => 'top-level', 'baseDir' => $this->cwd], $loaded[0]->sourceInfo);
    }

    public function testAComposerPackagesExtensionGetsTheSharedProjectsAutoloader(): void
    {
        // `pig install composer:acme/tools` puts the package at `<root>/vendor/acme/tools`, and its
        // libraries are `<root>/vendor` — three directories above `extensions/`, where the
        // beside-or-one-up rule for a git package's own `vendor/` would never look.
        $root = $this->tempDir . '/composer';
        $constant = 'PIG_TEST_AUTOLOADED_' . bin2hex(random_bytes(4));
        mkdir("{$root}/vendor/acme/tools/extensions", 0755, true);
        file_put_contents("{$root}/vendor/autoload.php", "<?php define('{$constant}', true);");
        file_put_contents("{$root}/vendor/acme/tools/extensions/tools.php", <<<PHP
<?php
use Pig\CodingAgent\Extensions\ExtensionApi;
if (!defined('{$constant}')) {
    throw new RuntimeException('the shared vendor/autoload.php was not loaded');
}
return function (ExtensionApi \$pig): void {};
PHP);

        [$loaded, $errors] = ExtensionLoader::load(
            $this->cwd,
            home: $this->homeDir,
            packageExtensions: fn (): array => [new ResolvedResource("{$root}/vendor/acme/tools/extensions/tools.php", true, new PathMetadata('composer:acme/tools', 'user', 'package', "{$root}/vendor/acme/tools"))],
        );

        $this->assertSame([], $errors);
        $this->assertContains('tools', array_map(static fn (object $e): string => $e->name, $loaded));
        $this->assertSame('composer:acme/tools', $loaded[0]->sourceInfo['source']);
        $this->assertSame('package', $loaded[0]->sourceInfo['origin']);
        $this->assertSame("{$root}/vendor/acme/tools", $loaded[0]->sourceInfo['baseDir']);
    }

    public function testNoExtensionsStillLoadsTheOnesNamedOnTheCommandLine(): void
    {
        // Upstream's `--no-extensions`: "explicit -e paths still work".
        $extension = <<<'PHP'
<?php
use Pig\CodingAgent\Extensions\ExtensionApi;
return function (ExtensionApi $pig): void {};
PHP;
        file_put_contents($this->homeDir . '/extensions/discovered.php', $extension);
        is_dir($this->cwd . '/.pig/extensions') || mkdir($this->cwd . '/.pig/extensions', 0755, true);
        file_put_contents($this->cwd . '/.pig/extensions/project.php', $extension);
        file_put_contents($this->tempDir . '/named.php', $extension);

        [$loaded] = ExtensionLoader::load(
            $this->cwd,
            configured: [$this->tempDir . '/named.php'],
            cliPaths: [$this->tempDir . '/named.php'],
            home: $this->homeDir,
            packageExtensions: fn (): array => [new ResolvedResource($this->homeDir . '/extensions/discovered.php', true, new PathMetadata('fixture', 'user', 'package'))],
            discover: false,
        );

        $this->assertSame(['named'], array_map(static fn (object $e): string => $e->name, $loaded));
    }

    public function testOnlyTheNamedOnesLoadForAnAccountWhoseToolsRunElsewhere(): void
    {
        // A Docker or SSH account's child (`Settings::sandboxExtensions()`): by name, from the
        // person's folder, the settings, a package and the built-ins alike.
        $extension = <<<'PHP'
<?php
use Pig\CodingAgent\Extensions\ExtensionApi;
return function (ExtensionApi $pig): void {};
PHP;
        file_put_contents($this->homeDir . '/extensions/allowed.php', $extension);
        file_put_contents($this->homeDir . '/extensions/kept-out.php', $extension);
        file_put_contents($this->tempDir . '/configured.php', $extension);
        file_put_contents($this->tempDir . '/packaged.php', $extension);

        [$loaded] = ExtensionLoader::load(
            $this->cwd,
            configured: [$this->tempDir . '/configured.php'],
            home: $this->homeDir,
            packageExtensions: fn (): array => [new ResolvedResource($this->tempDir . '/packaged.php', true, new PathMetadata('fixture', 'user', 'package'))],
            only: ['allowed', 'packaged'],
        );

        $names = array_map(static fn (object $e): string => $e->name, $loaded);
        sort($names);
        $this->assertSame(['allowed', 'packaged'], $names);
    }

    public function testAFolderExtensionsClassesAreSeenInItsSiblingFilesToo(): void
    {
        // The entry `require_once`s a class file beside it, as every bundled extension does. The
        // scan covers the folder, so a reload of the entry runs the first factory rather than a
        // second `require` of the sibling — which is the fatal the `class_exists` guards used to
        // stand in front of.
        $dir = $this->homeDir . '/extensions/with-sibling';
        mkdir($dir . '/src', 0755, true);
        file_put_contents($dir . '/src/Helper.php', <<<'PHP'
<?php
namespace ExtLoaderTestA;
class Helper { public static int $runs = 0; }
PHP);
        file_put_contents($dir . '/index.php', <<<'PHP'
<?php
require_once __DIR__ . '/src/Helper.php';
return function ($pig): void { \ExtLoaderTestA\Helper::$runs++; };
PHP);

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, home: $this->homeDir);
        $this->assertCount(1, $loaded);
        $this->assertSame([], $errors);

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, home: $this->homeDir);
        $this->assertCount(1, $loaded);
        $this->assertSame([], $errors);
        $this->assertSame(2, \ExtLoaderTestA\Helper::$runs);

        file_put_contents($dir . '/src/Helper.php', "<?php\nnamespace ExtLoaderTestA;\nclass Helper { public static int \$runs = 100; }\n");

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, home: $this->homeDir);
        $this->assertCount(1, $loaded, 'still loaded, from memory');
        $this->assertCount(1, $errors);
        $this->assertSame('reload', $errors[0]->stage);
        $this->assertStringContainsString('declares ExtLoaderTestA\Helper, which PHP cannot unload', $errors[0]->message);
        $this->assertStringContainsString('restart pig', $errors[0]->message);
        $this->assertSame(3, \ExtLoaderTestA\Helper::$runs);
    }

    public function testADifferentCopyOfAnExtensionsClassIsRefusedByName(): void
    {
        // Under two names: a project copy with the person's copy's name replaces it before either
        // is loaded (see the held-back test below), so there is nothing to refuse.
        $global = $this->homeDir . '/extensions/twice';
        $project = $this->cwd . '/extensions/twice-checkout';
        mkdir($global, 0755, true);
        mkdir($project, 0755, true);
        $entry = "<?php\nnamespace ExtLoaderTestB;\nclass Shared {}\nreturn function (\$pig): void {};\n";
        file_put_contents($global . '/index.php', $entry);
        file_put_contents($project . '/index.php', $entry . "// edited in the checkout\n");

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, home: $this->homeDir);

        $this->assertCount(1, $loaded);
        $this->assertSame($global . '/index.php', $loaded[0]->path);
        $this->assertCount(1, $errors);
        $this->assertSame($project . '/index.php', $errors[0]->path);
        $this->assertStringContainsString('declares ExtLoaderTestB\Shared from ' . realpath($global) . '/index.php', $errors[0]->message);
        $this->assertStringContainsString('two different copies of one extension cannot both be loaded', $errors[0]->message);
    }

    public function testLaterExtensionWithSameNameOverridesEarlierOne(): void
    {
        // 1. Global extension: pig-antigravity
        $globalDir = $this->homeDir . '/extensions/pig-antigravity';
        mkdir($globalDir, 0755, true);
        file_put_contents($globalDir . '/index.php', <<<'PHP'
<?php
use Pig\CodingAgent\Extensions\ExtensionApi;
return function (ExtensionApi $pig): void {
    $pig->registerCommand('antigravity.usage', ['handler' => fn ($args, $ctx) => null, 'description' => 'global']);
};
PHP);

        // 2. Project-level extension with same name: pig-antigravity
        $projectDir = $this->cwd . '/extensions/pig-antigravity';
        mkdir($projectDir, 0755, true);
        file_put_contents($projectDir . '/index.php', <<<'PHP'
<?php
use Pig\CodingAgent\Extensions\ExtensionApi;
return function (ExtensionApi $pig): void {
    $pig->registerCommand('antigravity.usage', ['handler' => fn ($args, $ctx) => null, 'description' => 'project']);
};
PHP);

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, home: $this->homeDir);

        $this->assertSame([], $errors);
        $this->assertCount(1, $loaded);
        $this->assertSame('pig-antigravity', $loaded[0]->name);
        $this->assertSame('project', $loaded[0]->api->commands()['antigravity.usage']->description);
    }

    /**
     * The person's copy is not loaded at all when a trusted project has one of the same name: its
     * factory used to run and its result be thrown away. Untrusted, the person's copy loads.
     */
    public function testThePersonsCopyIsHeldBackWhenATrustedProjectHasOneOfTheSameName(): void
    {
        $marker = $this->tempDir . '/ran.txt';
        $write = static function (string $dir, string $who) use ($marker): void {
            mkdir($dir, 0755, true);
            file_put_contents($dir . '/index.php', "<?php\nreturn function (\$pig): void { file_put_contents(" . var_export($marker, true) . ", " . var_export($who . "\n", true) . ", FILE_APPEND); };\n");
        };
        $write($this->homeDir . '/extensions/same', 'home');
        $write($this->cwd . '/extensions/same', 'project');

        [$loaded, $errors] = ExtensionLoader::load($this->cwd, home: $this->homeDir, projectTrusted: true);
        $this->assertSame([], $errors);
        $this->assertSame([$this->cwd . '/extensions/same/index.php'], array_map(static fn ($e) => $e->path, $loaded));
        $this->assertSame("project\n", file_get_contents($marker));

        unlink($marker);
        [$loaded] = ExtensionLoader::load($this->cwd, home: $this->homeDir, projectTrusted: false);
        $this->assertSame([$this->homeDir . '/extensions/same/index.php'], array_map(static fn ($e) => $e->path, $loaded));
        $this->assertSame("home\n", file_get_contents($marker));

        // Decided by the trust question, which the person's other extensions may answer: held back
        // until then, and loaded after it when the answer is no.
        unlink($marker);
        [$loaded] = ExtensionLoader::load($this->cwd, home: $this->homeDir, projectTrusted: static fn (array $extensions): bool => false);
        $this->assertSame([$this->homeDir . '/extensions/same/index.php'], array_map(static fn ($e) => $e->path, $loaded));
        $this->assertSame("home\n", file_get_contents($marker));
    }
}

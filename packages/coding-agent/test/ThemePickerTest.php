<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Theme\ThemeInfo;
use Pig\CodingAgent\Theme\Themes;

/** Upstream's `theme-picker.test.ts`, plus pig's own theme directories and builtins. */
final class ThemePickerTest extends TestCase
{
    use ThemeTestEnvironment;

    #[\Override]
    protected function setUp(): void
    {
        $this->setUpThemeEnvironment();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->tearDownThemeEnvironment();
    }

    public function testUsesCustomThemeContentNamesInsteadOfFileNames(): void
    {
        $customTheme = [...self::builtinThemeJson('dark'), 'name' => 'bar'];
        $themePath = $this->customThemesDir() . '/foo.json';
        file_put_contents($themePath, json_encode($customTheme, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->assertContains('bar', Themes::getAvailableThemes());
        $this->assertNotContains('foo', Themes::getAvailableThemes());
        $this->assertContainsEquals(new ThemeInfo('bar', $themePath), Themes::getAvailableThemesWithPaths());
        $this->assertSame([], array_filter(Themes::getAvailableThemesWithPaths(), static fn (ThemeInfo $theme): bool => $theme->name === 'foo'));
    }

    // ---- pig's own ------------------------------------------------------------------

    public function testListsTheSystemThemeFirstThenBuiltinsIncludingLabra(): void
    {
        $this->assertSame(['system', 'dark', 'labra', 'light'], Themes::getAvailableThemes());
        $labra = Themes::getThemeByName('labra');
        $this->assertNotNull($labra);
        $this->assertSame('dark', $labra->appearance());
    }

    public function testFindsThemesInPigsHomeTheProjectAndTheThemesSettingAndLoadsThemByContentName(): void
    {
        $project = $this->themeTestRoot . '/project';
        mkdir("{$project}/.pig/themes", 0o777, true);
        mkdir("{$project}/.pi/themes", 0o777, true);
        mkdir($this->themeTestRoot . '/listed', 0o777, true);
        $write = static function (string $path, string $name): void {
            file_put_contents($path, json_encode([...self::builtinThemeJson('dark'), 'name' => $name], JSON_THROW_ON_ERROR));
        };
        $write($this->themeTestRoot . '/pig/themes/home.json', 'from-pig-home');
        $write("{$project}/.pig/themes/a.json", 'from-pig-project');
        $write("{$project}/.pi/themes/b.json", 'from-pi-project');
        $write($this->themeTestRoot . '/listed/c.json', 'from-the-setting');

        $this->assertNotContains('from-pig-project', Themes::getAvailableThemes());
        $settings = \Pig\CodingAgent\Settings::inMemory(['themes' => [$this->themeTestRoot . '/listed']]);
        Themes::setResolvedThemeResources((new \Pig\CodingAgent\Packages\PackageManager($project, $settings))->resolveLocalResources()->enabledResources('themes'));
        $names = Themes::getAvailableThemes();
        foreach (['from-pig-home', 'from-pig-project', 'from-the-setting'] as $name) {
            $this->assertContains($name, $names);
            $this->assertSame($name, Themes::getThemeByName($name)?->name);
        }

        // Another tool's directory is that tool's.
        $this->assertNotContains('from-pi-project', $names);
    }

    public function testResolvedThemesKeepTheWinningSourceAndDoNotRescanDisabledFiles(): void
    {
        $project = $this->themeTestRoot . '/project';
        mkdir($project . '/.pig/themes', 0755, true);
        $user = $this->customThemesDir() . '/shared.json';
        $projectFile = $project . '/.pig/themes/different-file.json';
        $blocked = $this->customThemesDir() . '/blocked.json';
        file_put_contents($user, json_encode([...self::builtinThemeJson('dark'), 'name' => 'shared'], JSON_THROW_ON_ERROR));
        file_put_contents($projectFile, json_encode([...self::builtinThemeJson('light'), 'name' => 'shared'], JSON_THROW_ON_ERROR));
        file_put_contents($blocked, json_encode([...self::builtinThemeJson('dark'), 'name' => 'blocked'], JSON_THROW_ON_ERROR));
        $settings = \Pig\CodingAgent\Settings::inMemory(['themes' => ['!themes/blocked.json']]);
        $manager = new \Pig\CodingAgent\Packages\PackageManager($project, $settings);
        Themes::setResolvedThemeResources($manager->resolveLocalResources(true)->enabledResources('themes'));
        $this->assertNotContains('blocked', Themes::getAvailableThemes());
        $this->assertNull(Themes::getThemeByName('blocked'));
        $listed = array_column(Themes::getAvailableThemesWithPaths(), null, 'name');
        $this->assertSame($projectFile, $listed['shared']->path);
        $theme = Themes::getThemeByName('shared');
        $this->assertSame($projectFile, $theme?->sourcePath);
        $this->assertSame(['path' => $projectFile, 'source' => 'auto', 'scope' => 'project', 'origin' => 'top-level', 'baseDir' => $project . '/.pig'], $theme?->sourceInfo);
        Themes::setResolvedThemeResources($manager->resolveLocalResources(false)->enabledResources('themes'));
        $this->assertSame($user, Themes::getThemeByName('shared')?->sourcePath);
        $this->assertSame('user', Themes::getThemeByName('shared')?->sourceInfo['scope']);
    }

    public function testReportsInvalidCustomThemesInsteadOfDroppingThemSilently(): void
    {
        file_put_contents($this->customThemesDir() . '/broken.json', '{ not json');

        $this->assertNotContains('broken', Themes::getAvailableThemes());
        $errors = Themes::getCustomThemeErrors();
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('broken.json', $errors[0]);
        $this->assertStringContainsString('Failed to parse theme', $errors[0]);
    }

    /** Upstream's "applies strict validation on initial load and reload" (#9880). */
    public function testHoldsCustomThemesToTheStrictSchemaEveryTimeTheyAreListed(): void
    {
        Themes::setThemeJsonValidator(\Pig\CodingAgent\Theme\ThemeJson::validateThemeJson(...));
        $path = $this->customThemesDir() . '/capability-test.json';
        $theme = [...self::builtinThemeJson('dark'), 'name' => 'capability-test'];

        try {
            file_put_contents($path, json_encode([...$theme, 'unsupported' => true], JSON_THROW_ON_ERROR));
            $this->assertNotContains('capability-test', Themes::getAvailableThemes());
            $initial = Themes::getCustomThemeErrors();
            $this->assertCount(1, $initial);
            $this->assertStringContainsString($path, $initial[0]);
            $this->assertStringContainsString('/unsupported', $initial[0]);

            file_put_contents($path, json_encode($theme, JSON_THROW_ON_ERROR));
            $this->assertContains('capability-test', Themes::getAvailableThemes());
            $this->assertSame([], Themes::getCustomThemeErrors());

            file_put_contents($path, json_encode([...$theme, 'unsupported' => true], JSON_THROW_ON_ERROR));
            $this->assertNotContains('capability-test', Themes::getAvailableThemes());
            $this->assertSame($initial, Themes::getCustomThemeErrors());
        } finally {
            Themes::setThemeJsonValidator(null);
        }
    }
}

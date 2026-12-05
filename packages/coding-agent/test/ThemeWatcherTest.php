<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Async\Loop;
use Pig\CodingAgent\Theme\Themes;
use Pig\Tui\Colors;
use RuntimeException;

/**
 * pig's own: upstream's watcher has no test. pig's polls on the event loop, so this checks it reloads
 * an edited custom theme, reports a broken edit instead of ignoring it, and stops when asked.
 */
final class ThemeWatcherTest extends TestCase
{
    use ThemeTestEnvironment;

    private int $writeSeq = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->writeSeq = 0;
        $this->setUpThemeEnvironment();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->tearDownThemeEnvironment();
    }

    /** @param array<string, mixed> $json */
    private function write(string $path, array $json): void
    {
        file_put_contents($path, json_encode($json, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        // A strictly increasing size, so a save within the same second is guaranteed to change the stamp.
        $this->writeSeq += 10;
        file_put_contents($path, str_repeat(' ', $this->writeSeq), FILE_APPEND);
    }

    private static function runFor(float $seconds): void
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until) {
            Loop::get()->tick();
        }
    }

    private static function runUntil(callable $predicate, float $timeout = 5.0): void
    {
        $until = microtime(true) + $timeout;
        while (microtime(true) < $until) {
            Loop::get()->tick();
            if ($predicate()) {
                return;
            }
        }
    }

    public function testReloadsAnEditedCustomThemeAndReportsABrokenEdit(): void
    {
        $path = $this->customThemesDir() . '/mine.json';
        $json = [...self::builtinThemeJson('dark'), 'name' => 'mine'];
        $this->write($path, $json);
        $changes = 0;
        Themes::onThemeChange(static function () use (&$changes): void {
            $changes++;
        });

        $this->assertSame(['success' => true], Themes::setTheme('mine', true));
        $this->assertSame(1, $changes);
        $sourceInfo = Themes::theme()->sourceInfo;
        $this->assertSame($path, $sourceInfo['path']);
        $this->assertSame('auto', $sourceInfo['source']);

        $json['colors']['accent'] = '#123456';
        $this->write($path, $json);
        // By reference: an arrow function takes `$changes` by value, and waited the whole five
        // seconds for a 1 that could never become 2 — the reload had long happened.
        self::runUntil(static function () use (&$changes): bool {
            return $changes >= 2;
        });
        $this->assertSame(2, $changes);
        $this->assertSame('#123456', Colors::colorToHex(Themes::theme()->colors()['accent']));
        $this->assertSame($sourceInfo, Themes::theme()->sourceInfo);

        file_put_contents($path, '{ broken');
        try {
            self::runFor(2.5);
            $this->fail('A broken edit should be reported');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Reloading theme "mine"', $error->getMessage());
        }
        $this->assertSame('mine', Themes::theme()->name, 'the last good theme stays');

        Themes::stopThemeWatcher();
        $this->assertTrue(Loop::get()->isIdle());
        Themes::setResolvedThemeResources([]);
        $this->assertNull(Themes::getThemeByName('mine'), 'the watcher must not retain a removed resource in the registry');
    }
}

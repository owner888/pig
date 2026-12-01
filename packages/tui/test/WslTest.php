<?php

declare(strict_types=1);

namespace Pig\Tui\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pig\Tui\Clipboard\SystemClipboard;

/**
 * Upstream's `wsl.test.ts` (#12634): the WSL variables are only set in shells started through
 * `wsl.exe`, so a terminal running as a systemd user service inside WSL starts shells without
 * them, and `/proc/version` is what is left.
 */
final class WslTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pig-wsl-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private function procVersion(string $contents): string
    {
        $path = $this->dir . '/version';
        file_put_contents($path, $contents);

        return $path;
    }

    private function missing(): string
    {
        return $this->dir . '/missing';
    }

    /** @return array<string, array{array<string, string>}> */
    public static function variables(): array
    {
        return [
            'WSL_DISTRO_NAME' => [['WSL_DISTRO_NAME' => 'Ubuntu']],
            'WSL_INTEROP' => [['WSL_INTEROP' => '/run/WSL/123_interop']],
            'WSLENV' => [['WSLENV' => 'WT_SESSION/u']],
        ];
    }

    /** @param array<string, string> $env */
    #[DataProvider('variables')]
    public function testAnyWslVariableMarksLinuxAsWsl(array $env): void
    {
        $this->assertTrue(SystemClipboard::isWsl('linux', $env, $this->missing()));
    }

    public function testFallsBackToProcVersionWithoutTheVariables(): void
    {
        $wsl2 = $this->procVersion('Linux version 5.15.153.1-microsoft-standard-WSL2 (root@65c757a075e2) (gcc (GCC) 11.2.0)');
        $this->assertTrue(SystemClipboard::isWsl('linux', [], $wsl2));

        $wsl1 = $this->procVersion('Linux version 4.4.0-19041-Microsoft (Microsoft@Microsoft.com) (gcc version 5.4.0 (GCC) )');
        $this->assertTrue(SystemClipboard::isWsl('linux', [], $wsl1));
    }

    public function testPlainLinuxIsNotWsl(): void
    {
        $linux = $this->procVersion('Linux version 6.8.0-45-generic (buildd@lcy02-amd64-075) (x86_64-linux-gnu-gcc-13)');
        $this->assertFalse(SystemClipboard::isWsl('linux', [], $linux));
        $this->assertFalse(SystemClipboard::isWsl('linux', ['WSL_DISTRO_NAME' => ''], $linux), 'exported without a value');
    }

    public function testAnUnreadableProcVersionIsNotWsl(): void
    {
        $this->assertFalse(SystemClipboard::isWsl('linux', [], $this->missing()));
    }

    public function testOtherPlatformsAreNeverWslEvenWithWslVariablesSet(): void
    {
        $wsl2 = $this->procVersion('Linux version 5.15.153.1-microsoft-standard-WSL2');
        $this->assertFalse(SystemClipboard::isWsl('win32', ['WSLENV' => 'WT_SESSION/u'], $wsl2));
        $this->assertFalse(SystemClipboard::isWsl('darwin', ['WSL_DISTRO_NAME' => 'Ubuntu'], $wsl2));
    }
}

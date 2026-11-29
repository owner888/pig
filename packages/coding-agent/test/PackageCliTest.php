<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Cli\CliContext;
use Pig\CodingAgent\Cli\PackageCli;
use Pig\CodingAgent\Packages\PackageManifest;
use Pig\CodingAgent\ProjectTrust;
use RuntimeException;

/**
 * `pig <name> …` for a command a package declares in its manifest (`"cli"`): found from the
 * manifests alone, the person's packages always, the project's only once the project is trusted.
 */
final class PackageCliTest extends TestCase
{
    private string $root;
    private string $home;
    private string $cwd;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/pig-cli-' . bin2hex(random_bytes(4));
        $this->home = $this->root . '/home';
        $this->cwd = $this->root . '/project';
        mkdir($this->home, 0o700, true);
        mkdir($this->cwd, 0o755, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** A package at `<root>/<name>` declaring `$cli`, with `cli/<command>.php` returning `$body`. */
    private function package(string $name, array $cli, string $body = 'return static fn (array $args, $cli): int => 0;'): string
    {
        $dir = "{$this->root}/{$name}";
        mkdir($dir . '/cli', 0o755, true);
        file_put_contents("{$dir}/composer.json", json_encode(['name' => "acme/{$name}", 'extra' => ['pig' => ['extensions' => [], 'cli' => $cli]]]));

        foreach (array_keys($cli) as $command) {
            file_put_contents("{$dir}/cli/{$command}.php", "<?php\n{$body}\n");
        }

        return $dir;
    }

    private function settings(string $where, array $packages): void
    {
        $dir = $where === 'user' ? $this->home : $this->cwd . '/.pig';
        if (!is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }

        file_put_contents("{$dir}/settings.json", json_encode(['packages' => $packages]));
    }

    public function testACommandThePersonsPackageDeclaresIsFoundAndAWordNoneDeclaresIsNot(): void
    {
        $dir = $this->package('pig-vless', ['vless' => './cli/vless.php']);
        $this->settings('user', [$dir]);

        $this->assertSame(realpath("{$dir}/cli/vless.php"), PackageCli::find('vless', $this->cwd, $this->home));
        $this->assertNull(PackageCli::find('fix', $this->cwd, $this->home), '`pig fix the bug` stays a message');
        $this->assertNull(PackageCli::find('fix the bug', $this->cwd, $this->home));
    }

    public function testTheCommandIsHandedItsArgumentsAndContextAndItsExitCodeIsTheProcesss(): void
    {
        $dir = $this->package('pig-echo', ['echo' => './cli/echo.php'], <<<'PHP'
            return static function (array $args, \Pig\CodingAgent\Cli\CliContext $cli): int {
                $GLOBALS['__pig_cli_test'] = [$args, $cli->name, $cli->cwd, $cli->daemon()->pidFile()];

                return 7;
            };
            PHP);
        $this->settings('user', [$dir]);

        $file = PackageCli::find('echo', $this->cwd, $this->home);
        $this->assertNotNull($file);
        $status = PackageCli::run($file, ['start', '-d'], new CliContext('echo', $this->cwd, '/usr/local/bin/pig', $this->home));

        $this->assertSame(7, $status);
        $this->assertSame([['start', '-d'], 'echo', $this->cwd, $this->home . '/echo.pid'], $GLOBALS['__pig_cli_test']);
        unset($GLOBALS['__pig_cli_test']);
    }

    public function testAProjectsPackageCountsOnlyOnceTheProjectIsTrusted(): void
    {
        $dir = $this->package('pig-project', ['proj' => './cli/proj.php']);
        $this->settings('project', [$dir]);

        $this->assertNull(PackageCli::find('proj', $this->cwd, $this->home), 'undecided, and nobody is asked');

        ProjectTrust::remember([$this->cwd => true], $this->home);

        $this->assertSame(realpath("{$dir}/cli/proj.php"), PackageCli::find('proj', $this->cwd, $this->home));
    }

    public function testAFileOutsideThePackageIsRefusedByName(): void
    {
        $dir = $this->package('pig-escape', []);
        file_put_contents("{$dir}/composer.json", json_encode(['extra' => ['pig' => ['cli' => ['escape' => '../outside.php']]]]));
        file_put_contents("{$this->root}/outside.php", "<?php\nreturn static fn (): int => 0;\n");
        $this->settings('user', [$dir]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('declares `pig escape` as ../outside.php, which is not a file inside the package');

        PackageCli::find('escape', $this->cwd, $this->home);
    }

    public function testAFileThatIsNotACommandOrACommandWithNoExitCodeIsSaid(): void
    {
        $err = fopen('php://memory', 'w+');
        $file = "{$this->root}/not-a-command.php";
        file_put_contents($file, "<?php\nreturn 42;\n");

        $this->assertSame(1, PackageCli::run($file, [], new CliContext('x', $this->cwd, 'pig', $this->home), $err));

        file_put_contents($file, "<?php\nreturn static fn (array \$args, \$cli) => 'done';\n");
        $this->assertSame(1, PackageCli::run($file, [], new CliContext('x', $this->cwd, 'pig', $this->home), $err));

        rewind($err);
        $said = (string) stream_get_contents($err);
        $this->assertStringContainsString('does not return a command', $said);
        $this->assertStringContainsString('`pig x` returned string, not an exit code', $said);
    }

    public function testBinPigRunsTheCommandWithItsOwnOptionsUntouched(): void
    {
        $dir = $this->package('pig-echo', ['echo' => './cli/echo.php'], <<<'PHP'
            return static function (array $args, \Pig\CodingAgent\Cli\CliContext $cli): int {
                echo json_encode([$args, $cli->name, $cli->binary]);

                return 3;
            };
            PHP);
        $this->settings('user', [$dir]);

        // `-d` is an unknown short option to pig, and an error there: it reaches the command instead.
        $pig = dirname(__DIR__, 3) . '/bin/pig';
        $command = sprintf('cd %s && PIG_CODING_AGENT_DIR=%s PIG_OFFLINE=1 %s %s echo start -d 2>&1', escapeshellarg($this->cwd), escapeshellarg($this->home), escapeshellarg(PHP_BINARY), escapeshellarg($pig));
        exec($command, $out, $status);

        $this->assertSame(3, $status, implode("\n", $out));
        $this->assertSame([['start', '-d'], 'echo', realpath($pig)], json_decode(implode("\n", $out), true));
    }

    public function testTheManifestKeepsOnlyEntriesThatCanBeCommands(): void
    {
        $dir = "{$this->root}/manifest";
        mkdir($dir);
        file_put_contents("{$dir}/composer.json", json_encode(['extra' => ['pig' => ['cli' => [
            'vless' => './cli/vless.php',
            '-d' => './cli/flag.php',
            'two words' => './cli/x.php',
            'empty' => '',
            'list' => ['./cli/a.php'],
        ]]]]));

        $manifest = PackageManifest::read($dir);

        $this->assertNotNull($manifest);
        $this->assertSame(['vless' => './cli/vless.php'], $manifest->cli);
        $this->assertFalse($manifest->hasResourceFields(), 'a command is not a resource: the conventional directories still count');
    }
}

<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Cli;

use Pig\CodingAgent\Config;
use Pig\CodingAgent\Packages\PackageManager;
use Pig\CodingAgent\Packages\PackageManifest;
use Pig\CodingAgent\ProjectTrust;
use Pig\CodingAgent\Settings;
use Pig\CodingAgent\Tools\Paths;
use Pig\Tui\Style;
use RuntimeException;

/**
 * `pig <name> …` for a command an installed package brings — pig's own; upstream's extensions add
 * slash commands and flags, never a word after `pi`.
 *
 * A package declares it in its manifest, `"extra": {"pig": {"cli": {"vless": "./cli/vless.php"}}}`
 * (`PackageManifest::$cli`), and the file returns the command:
 *
 *     return static function (array $args, \Pig\CodingAgent\Cli\CliContext $cli): int { … };
 *
 * Declared rather than registered from the extension's factory, because finding the command must
 * not run any factory: `pig fix the bug` asks here whether `fix` is a command, and the session
 * that follows loads every extension — a factory run twice is an MCP server connected twice
 * (`ExtensionLoader::load()`). Reading the packages' `composer.json` is all it costs.
 *
 * - **pig's own subcommands come first** (`auth`, the package commands, `web`, `mcp`): `bin/pig`
 *   asks here only after them, so a package cannot take one over.
 * - **The person's packages, then the project's** — the project's only when the project is already
 *   trusted. Nobody is asked: a command is not a session, and a stranger's repository does not get
 *   to name what `pig vless` runs by being the directory it was typed in.
 * - **The first package to declare a name has it**, in the settings' order.
 * - **The file must stay inside its package**, as `changelogPath` must.
 */
final class PackageCli
{
    /**
     * The file that runs `pig <name>`, or null when no installed package declares it.
     *
     * @throws RuntimeException when the package that declares it names a file it does not have
     */
    public static function find(string $name, string $cwd, ?string $home = null): ?string
    {
        if (!PackageManifest::isCommandName($name)) {
            return null;
        }

        $home ??= Config::home();
        $trusted = ProjectTrust::resolve($cwd, null, $home, default: Settings::load($cwd, $home, projectTrusted: false)->defaultProjectTrust());
        $packages = new PackageManager($cwd, Settings::load($cwd, $home, projectTrusted: $trusted), $home);

        foreach ($packages->listConfiguredPackages() as $package) {
            $root = $package['installedPath'];

            if ($root === null || !is_dir($root)) {
                continue;
            }

            $file = PackageManifest::read($root)?->cli[$name] ?? null;

            if ($file === null) {
                continue;
            }

            // Symbolic links resolved, so a package cannot point `pig <name>` at a file of the person's.
            $real = realpath(Paths::resolve($file, $root));
            $rootReal = realpath($root);

            if ($real === false || $rootReal === false || !str_starts_with($real, rtrim($rootReal, '/') . '/') || !is_file($real)) {
                throw new RuntimeException("{$package['source']} declares `pig {$name}` as {$file}, which is not a file inside the package");
            }

            return $real;
        }

        return null;
    }

    /**
     * Run the command in `$file` with `$args`; its exit code. A file that does not return a
     * callable, or a command that does not return an int, is said and is exit 1.
     *
     * @param list<string> $args the arguments after `pig <name>`
     * @param resource|null $err where a broken command is said; STDERR when null
     */
    public static function run(string $file, array $args, CliContext $cli, mixed $err = null): int
    {
        $err ??= STDERR;
        $command = (static fn (string $path): mixed => require $path)($file);

        if (!is_callable($command)) {
            fwrite($err, Style::red("Error: {$file} does not return a command (a callable taking the arguments and a CliContext)\n"));

            return 1;
        }

        $status = $command($args, $cli);

        if (!is_int($status)) {
            fwrite($err, Style::red("Error: `pig {$cli->name}` returned " . get_debug_type($status) . ", not an exit code\n"));

            return 1;
        }

        return $status;
    }
}

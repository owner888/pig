<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

/**
 * The labels of the extensions that loaded, for [Extensions] — upstream's
 * `resourceLoader.getExtensions().extensions`, less the `hidden` built-ins.
 *
 * Only what loaded: an extension in `~/.pig/agent/extensions` that a setting or `pig web`'s custom
 * session left out is not named, as it once was when every file in the folders was listed.
 */
final class ExtensionDiscovery
{
    /**
     * @param list<string> $paths the loaded extensions' entry files (`ExtensionRunner::paths()`)
     * @param array<string, string> $packages each installed package's root and its label
     *        (`packageLabel()`), so an extension from a package is named by the package
     * @return list<string> sorted unique labels: a file by its name, a folder's `index.php` by the
     *        folder, and a package's as upstream's `getCompactExtensionLabel()` names it —
     *        `pig-antigravity@0.7.2`, or `pig-web-access@1.0.0:dist` for an entry below its root
     */
    public static function discover(array $paths, array $packages = []): array
    {
        $labels = [];

        foreach ($paths as $path) {
            if (BuiltinExtensions::nameOf($path) !== null) {
                continue;
            }

            $labels[] = self::packageEntryLabel($path, $packages)
                ?? (basename($path) === 'index.php' ? basename(dirname($path)) : basename($path));
        }

        $labels = array_values(array_unique(array_filter($labels, static fn (string $s): bool => trim($s) !== '')));
        sort($labels);

        return $labels;
    }

    /**
     * Each configured package's root and its label (`packageLabel()`), for [Extensions] to name a
     * package's extensions as upstream does. Nothing is installed here, and a package that cannot
     * be read is simply not named.
     *
     * @return array<string, string>
     */
    public static function packageLabels(string $cwd, ?\Pig\CodingAgent\Settings $settings): array
    {
        if ($settings === null) {
            return [];
        }

        try {
            $packages = (new \Pig\CodingAgent\Packages\PackageManager($cwd, $settings))->listConfiguredPackages();
        } catch (\Throwable) {
            return [];
        }

        $labels = [];

        foreach ($packages as $package) {
            if ($package['installedPath'] !== null && is_dir($package['installedPath'])) {
                $labels[$package['installedPath']] = self::packageLabel($package['source'], $package['installedPath']);
            }
        }

        // The longest root first, so a package inside another's folder is named for itself.
        uksort($labels, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $labels;
    }

    /**
     * Upstream's `getCompactPackageSourceLabel()`, with the version where it can be had: a git
     * package by its repository's name, a Composer one by its name, a local one by its folder —
     * then `@` and the ref the source pins, else the `version` its `composer.json` says.
     */
    public static function packageLabel(string $source, ?string $root): string
    {
        try {
            $parsed = \Pig\CodingAgent\Packages\PackageSource::parse($source);
        } catch (\Throwable) {
            return $source;
        }

        [$name, $pinned] = match (true) {
            $parsed instanceof \Pig\CodingAgent\Packages\GitSource => [basename($parsed->path), $parsed->ref],
            $parsed instanceof \Pig\CodingAgent\Packages\ComposerSource => [$parsed->name, null],
            default => [basename(rtrim($parsed->path, '/')), null],
        };
        $installed = null;

        if ($root !== null && is_file("{$root}/composer.json")) {
            $json = json_decode((string) file_get_contents("{$root}/composer.json"), true);
            $installed = is_array($json) && is_string($json['version'] ?? null) && $json['version'] !== '' ? $json['version'] : null;
        }

        $version = $pinned ?? $installed;

        return $version === null ? $name : "{$name}@{$version}";
    }

    /**
     * Upstream's `getCompactExtensionLabel()` for a package's extension: the package's label, then
     * `:` and where the entry sits below the root, `extensions/` and a closing `index.php` left
     * out. Null for an entry under no package.
     *
     * @param array<string, string> $packages
     */
    private static function packageEntryLabel(string $path, array $packages): ?string
    {
        $file = realpath($path) ?: $path;

        foreach ($packages as $root => $label) {
            $root = rtrim(realpath($root) ?: $root, '/');

            if (!str_starts_with($file, "{$root}/")) {
                continue;
            }

            $relative = substr($file, strlen($root) + 1);
            $relative = str_starts_with($relative, 'extensions/') ? substr($relative, strlen('extensions/')) : $relative;

            if (basename($relative) === 'index.php') {
                $dir = dirname($relative);

                return $dir === '.' ? $label : "{$label}:{$dir}";
            }

            return "{$label}:{$relative}";
        }

        return null;
    }
}

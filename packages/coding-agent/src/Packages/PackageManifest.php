<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Packages;

/**
 * The `pig` manifest in a package's `composer.json` — upstream's `pi` key in `package.json`,
 * under `extra` because that is where composer keeps what is not its own:
 *
 *     "extra": { "pig": { "extensions": ["./src/Extension.php"], "skills": ["./resources/skills"],
 *                         "prompts": ["./prompts/*.md"], "themes": ["./themes/*.json"],
 *                         "changelogPath": "./docs/CHANGELOG.md",
 *                         "cli": { "vless": "./cli/vless.php" } } }
 *
 * Paths are relative to the package root; an entry may be a glob, or a `!`, `+`, `-` override
 * pattern as the settings use them. A field that is not a list of strings is as good as absent.
 * Null when there is no `composer.json`, it is not JSON, or it has no `extra.pig`.
 *
 * `changelogPath` is upstream's `pi.changelogPath`: the changelog shown after an update, read
 * from `CHANGELOG.md` when absent and from nowhere when `""`. An `extra.pig` holding only that
 * lists no resources, so the conventional directories still count (`hasResourceFields()`).
 *
 * `cli` is pig's own, upstream has none: `pig <name> …` runs that file's command
 * (`Cli\PackageCli`). A map of command name to a file relative to the package root; an entry whose
 * name could not be a command, or whose file is not a string, is left out. Not a resource — nothing
 * is collected, filtered or switched off by `pig config` — so it is no part of `hasResourceFields()`.
 */
final readonly class PackageManifest
{
    /**
     * @param list<string>|null $extensions
     * @param list<string>|null $skills
     * @param list<string>|null $prompts
     * @param list<string>|null $themes
     */
    public function __construct(
        public ?array $extensions = null,
        public ?array $skills = null,
        public ?array $prompts = null,
        public ?array $themes = null,
        public ?string $changelogPath = null,
        /** @var array<string, string> command name → file, relative to the package root */
        public array $cli = [],
    ) {
    }

    public static function read(string $packageRoot): ?self
    {
        $path = $packageRoot . '/composer.json';

        if (!is_file($path)) {
            return null;
        }

        $raw = file_get_contents($path);

        if ($raw === false) {
            return null;
        }

        // A BOM is not JSON, and an editor on Windows writes one without asking.
        $decoded = json_decode(ltrim($raw, "\xEF\xBB\xBF"), true);
        $pig = is_array($decoded) ? ($decoded['extra']['pig'] ?? null) : null;

        if (!is_array($pig)) {
            return null;
        }

        $fields = [];

        foreach (ResolvedPaths::TYPES as $type) {
            $entries = $pig[$type] ?? null;
            // `array_all` is 8.4 and the floor is 8.3.
            $fields[$type] = is_array($entries) && array_is_list($entries) && array_filter($entries, is_string(...)) === $entries ? $entries : null;
        }

        $changelogPath = $pig['changelogPath'] ?? null;
        $cli = [];

        foreach (is_array($pig['cli'] ?? null) ? $pig['cli'] : [] as $name => $file) {
            if (is_string($name) && self::isCommandName($name) && is_string($file) && $file !== '') {
                $cli[$name] = $file;
            }
        }

        return new self($fields['extensions'], $fields['skills'], $fields['prompts'], $fields['themes'], is_string($changelogPath) ? $changelogPath : null, $cli);
    }

    /** A command name as `registerCommand()` takes one: letters, digits, dots, dashes and underscores. */
    public static function isCommandName(string $name): bool
    {
        return preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/', $name) === 1;
    }

    /**
     * Upstream's `hasManifestResourceFields()`: whether this manifest lists resources at all. One
     * that holds only metadata (`changelogPath`) leaves the package to the conventional directories.
     */
    public function hasResourceFields(): bool
    {
        foreach (ResolvedPaths::TYPES as $type) {
            if ($this->of($type) !== null) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string>|null */
    public function of(string $type): ?array
    {
        return match ($type) {
            'extensions' => $this->extensions,
            'skills' => $this->skills,
            'prompts' => $this->prompts,
            'themes' => $this->themes,
            default => null,
        };
    }
}

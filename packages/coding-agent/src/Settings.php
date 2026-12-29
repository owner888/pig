<?php

declare(strict_types=1);

namespace Pig\CodingAgent;

use Pig\Ai\Utils\Retry;

use Pig\Agent\QueueMode;
use Pig\Agent\ThinkingLevel;
use Pig\Ai\Model;
use Pig\CodingAgent\Tools\ToolSet;
use Pig\Tui\Images\ImageProtocol;

/**
 * What someone chose last time, and what this project insists on.
 *
 * Two files, both JSON, both optional: `~/.pig/agent/settings.json` is the person's and is
 * written back to; `<cwd>/.pig/settings.json` is the project's and is only ever read.
 * The project wins, which is the point of it being separate — a repository can say
 * "compaction keeps more here" without touching anyone's own preferences, and a `/theme`
 * typed in that repository still saves to the person's file and still loses to the
 * project's answer while they are in it.
 *
 * Upstream is 374 lines, most of it forty getter/setter pairs. The pairs here are only
 * for the settings something actually reads; the rest of upstream's keys are readable
 * through `get()` and keep their names, so a settings file written by either is read by
 * both, and a key gains a typed accessor when something needs one.
 *
 * Ported from upstream's `core/settings-manager.ts`.
 */
final class Settings
{
    private const string FILE = 'settings.json';

    /** @var array<string, mixed> the person's own, which is what gets written back */
    private array $global;

    /** @var array<string, mixed> the two merged, which is what gets read */
    private array $merged;

    /** @var list<string> files that could not be read, for the caller to complain about */
    private array $problems = [];

    /** @var array<string, mixed> the project's own, written back by the `-l` package commands */
    private array $project;

    /**
     * @param array<string, mixed> $global
     * @param array<string, mixed> $project
     * @param string|null $projectPath the project's file, for the package commands that write it
     */
    private function __construct(
        private readonly ?string $path,
        array $global,
        array $project,
        private readonly ?string $projectPath = null,
        private readonly bool $projectTrusted = true,
    ) {
        $this->global = self::migrateNotices($global);
        $this->project = self::migrateNotices($project);
        $this->merged = self::merge($this->global, $this->project);
    }

    /**
     * Read both files. A missing one is not a problem; an unreadable one is said out loud.
     *
     * An untrusted project's file is not read at all rather than read and ignored — see
     * `ProjectTrust`. `shellPath` alone is reason enough: it names what every command runs in.
     */
    public static function load(string $cwd, ?string $home = null, bool $projectTrusted = true): self
    {
        $home ??= Config::home();
        $path = $home . '/' . self::FILE;

        $projectPath = rtrim($cwd, '/') . '/.pig/' . self::FILE;
        [$global, $globalProblem] = self::read($path);
        [$project, $projectProblem] = $projectTrusted
            ? self::read($projectPath)
            : [[], null];

        $settings = new self($path, $global, $project, $projectPath, $projectTrusted);
        $settings->problems = [
            ...array_values(array_filter([$globalProblem, $projectProblem])),
            ...self::resourceListProblems($path, $global),
            ...self::resourceListProblems($projectPath, $project),
            ...self::toolExposureProblems($path, $global),
            ...self::toolExposureProblems($projectPath, $project),
        ];

        return $settings;
    }

    /**
     * Upstream's `startupSettingsManager.getSessionDir()`: `sessionDir` from the person's file and
     * the project's, the project's winning, **whether or not the project is trusted** — upstream
     * reads it while choosing the session, before trust is decided, and the docs say so.
     */
    public static function startupSessionDir(string $cwd, ?string $home = null): ?string
    {
        $value = null;

        foreach ([($home ?? Config::home()) . '/' . self::FILE, rtrim($cwd, '/') . '/.pig/' . self::FILE] as $path) {
            $dir = self::read($path)[0]['sessionDir'] ?? null;

            if (is_string($dir) && $dir !== '') {
                $value = $dir;
            }
        }

        return $value;
    }

    /**
     * Where sessions are kept — the `storage` setting, read from the person's file alone (a
     * project's file does not move every session it can see), before any session is looked up.
     *
     * `"jsonl"` or nothing is pi's files (null here). A string is a `mysql:` DSN or a `sqlite:`
     * path; an object is `{dsn, user?, password?, prefix?}`. A `user` or `password` written `$NAME`
     * or `${NAME}` is read from the environment, as `models.json` reads an `apiKey`. A relative
     * `sqlite:` path is `~/.pig/agent`'s.
     *
     * @return array{dsn: string, user: ?string, password: ?string, prefix: string}|null
     * @throws \Pig\CodingAgent\CodingAgentError when the setting is there and not one of those
     */
    public static function startupStorage(?string $home = null): ?array
    {
        $home ??= Config::home();
        $value = self::read($home . '/' . self::FILE)[0]['storage'] ?? null;

        if ($value === null || $value === 'jsonl' || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $value = ['dsn' => $value];
        }

        if (!is_array($value) || !is_string($value['dsn'] ?? null) || $value['dsn'] === '') {
            throw new \Pig\CodingAgent\CodingAgentError('The storage setting is "jsonl", a DSN, or {"dsn": …, "user": …, "password": …}');
        }

        $secret = static function (mixed $raw): ?string {
            if (!is_string($raw) || $raw === '') {
                return null;
            }

            if (preg_match('/^\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?$/', $raw, $match) === 1) {
                $env = getenv($match[1]);

                return is_string($env) && $env !== '' ? $env : null;
            }

            return $raw;
        };

        $dsn = $value['dsn'];

        if (str_starts_with($dsn, 'sqlite:') && !in_array(substr($dsn, 7), ['', ':memory:'], true) && !str_starts_with(substr($dsn, 7), '/')) {
            $dsn = 'sqlite:' . $home . '/' . substr($dsn, 7);
        }

        return [
            'dsn' => $dsn,
            'user' => $secret($value['user'] ?? null),
            'password' => $secret($value['password'] ?? null),
            'prefix' => is_string($value['prefix'] ?? null) ? $value['prefix'] : 'pig_',
        ];
    }

    /**
     * The extensions a Docker or SSH account's conversation loads (`sandbox.extensions`, global
     * only): by name, as `disabledExtensions`, from wherever they come. An extension runs in the
     * child, on the server, as its user — its tools, its commands, its MCP servers — so what the
     * container or the other machine keeps such an account out of, an extension could let it back
     * into. By default only the built-ins that work on pig's own things: `pig-schedule` (the
     * account's own tasks) and `pig-tool-search`.
     *
     * @return list<string>
     */
    public static function sandboxExtensions(?string $home = null): array
    {
        $home ??= Config::home();
        $value = self::read($home . '/' . self::FILE)[0]['sandbox'] ?? [];
        $names = is_array($value) ? ($value['extensions'] ?? null) : null;

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : self::SANDBOX_EXTENSIONS;
    }

    /** `sandboxExtensions()` when the settings name none. */
    public const array SANDBOX_EXTENSIONS = ['pig-schedule', 'pig-tool-search'];

    /**
     * Where the Docker accounts of `pig web` work (`Sandbox\DockerSandbox`, docs/dev/design/storage.md
     * phase 4): global only, as `storage` is, since it is the server's. `{"image": …, "workspaces":
     * …, "docker": …}`, each optional: the image every account's container is made from
     * (`pig-sandbox`, built from `docker/sandbox/Dockerfile`), the directory the accounts'
     * directories go in (`workspaces` beside the settings; a relative path is from there), and the
     * `docker` command.
     */
    public static function sandbox(?string $home = null): \Pig\CodingAgent\Sandbox\DockerSandbox
    {
        $home ??= Config::home();
        $value = self::read($home . '/' . self::FILE)[0]['sandbox'] ?? [];
        $value = is_array($value) ? $value : [];
        $text = static fn (string $key, string $default): string => is_string($value[$key] ?? null) && trim($value[$key]) !== '' ? trim($value[$key]) : $default;
        $workspaces = $text('workspaces', 'workspaces');

        return new \Pig\CodingAgent\Sandbox\DockerSandbox(
            $text('image', 'pig-sandbox'),
            str_starts_with($workspaces, '/') ? $workspaces : $home . '/' . $workspaces,
            $text('docker', 'docker'),
            $home,
        );
    }

    /**
     * Where SSH accounts connect from (docs/dev/design/storage.md, phase 4 step 6): pig's home, for
     * its own `known_hosts` and shared connections, and the `ssh` command (`sandbox.ssh`, `ssh` by
     * default). Global, as `sandbox` is.
     */
    public static function sshSandbox(?string $home = null): \Pig\CodingAgent\Sandbox\SshSandbox
    {
        $home ??= Config::home();
        $value = self::read($home . '/' . self::FILE)[0]['sandbox'] ?? [];
        $ssh = is_array($value) && is_string($value['ssh'] ?? null) && trim($value['ssh']) !== '' ? trim($value['ssh']) : 'ssh';

        return new \Pig\CodingAgent\Sandbox\SshSandbox($home, $ssh);
    }

    /**
     * Settings that are never written anywhere, for tests.
     *
     * @param array<string, mixed> $values
     */
    public static function inMemory(array $values = []): self
    {
        return new self(null, $values, []);
    }

    /**
     * Upstream's getSettings() structured clone: a detached snapshot with both scopes for the
     * typed getters, but no persistent paths. JSON round-tripping also detaches nested objects
     * and references in values supplied by in-memory callers, as the on-disk format would.
     */
    public function snapshot(): self
    {
        [$global, $project] = json_decode(
            json_encode([$this->global, $this->project], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            true, flags: JSON_THROW_ON_ERROR,
        );
        return new self(null, $global, $project, projectTrusted: $this->projectTrusted);
    }

    /** Re-read the same scopes before resolving packages, without changing project trust. */
    public function reload(): void
    {
        if ($this->path === null || $this->projectPath === null) {
            return;
        }

        $fresh = self::load(dirname($this->projectPath, 2), dirname($this->path), $this->projectTrusted);
        if ($fresh->problems !== []) {
            throw new \RuntimeException(implode("\n", $fresh->problems));
        }

        $this->global = $fresh->global;
        $this->project = $fresh->project;
        $this->merged = $fresh->merged;
        $this->problems = [];
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }

    /** Whether the project's file was read — `ProjectTrust`'s answer, kept for the package commands. */
    public function isProjectTrusted(): bool
    {
        return $this->projectTrusted;
    }

    // ---- packages ------------------------------------------------------------------------------

    /**
     * Upstream's `packages` array, per scope: each entry a source string, or an object with
     * `source` and the resource filters (`autoload`, `extensions`, `skills`, `prompts`, `themes`).
     * Read per scope rather than merged, because the two lists are reconciled by package identity
     * (`PackageManager::resolve()`), not by position.
     *
     * @param 'user'|'project' $scope
     * @return list<string|array<string, mixed>>
     */
    public function packages(string $scope = 'user'): array
    {
        $value = ($scope === 'project' ? $this->project : $this->global)['packages'] ?? null;

        if (!is_array($value)) {
            return [];
        }

        $packages = [];

        foreach ($value as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $packages[] = $entry;
            } elseif (is_array($entry) && is_string($entry['source'] ?? null)) {
                $packages[] = $entry;
            }
        }

        return $packages;
    }

    /**
     * Upstream's `setPackages()` / `setProjectPackages()`: the list replaced and that scope's file
     * written.
     *
     * @param list<string|array<string, mixed>> $packages
     * @param 'user'|'project' $scope
     */
    public function setPackages(array $packages, string $scope = 'user'): void
    {
        // An empty list takes the key out, so removing the last package leaves the file as it was
        // before the first was installed (the developer's ask: what an install wrote, a removal
        // takes back). Upstream keeps `"packages": []`; nothing reads the difference.
        if ($scope === 'project') {
            $this->project = self::withList($this->project, 'packages', $packages);
            $this->saveProject();

            return;
        }

        $this->global = self::withList($this->global, 'packages', $packages);
        $this->save();
    }

    /**
     * Take names out of the person's `disabledExtensions` — a removed package's extensions, which
     * would otherwise stay listed as switched off long after the package is gone. Done on the
     * decoded array, never on the file's text; the key goes when nothing is left in it.
     *
     * @param list<string> $names
     */
    public function forgetDisabledExtensions(array $names): void
    {
        $current = $this->global['disabledExtensions'] ?? null;

        if (!is_array($current) || $names === []) {
            return;
        }

        $kept = array_values(array_filter($current, static fn (mixed $name): bool => !in_array($name, $names, true)));

        if (count($kept) === count($current)) {
            return;
        }

        $this->global = self::withList($this->global, 'disabledExtensions', $kept);
        $this->save();
    }

    /**
     * @param array<string, mixed> $settings
     * @param list<mixed> $list
     * @return array<string, mixed> `$settings` with `$key` set to the list, or without it when empty
     */
    private static function withList(array $settings, string $key, array $list): array
    {
        if ($list === []) {
            unset($settings[$key]);
        } else {
            $settings[$key] = array_values($list);
        }

        return $settings;
    }

    /**
     * One file's `extensions` entries replaced — `pig config` switching a built-in on or off.
     *
     * @param list<string> $entries
     */
    public function setExtensionEntries(array $entries, string $scope = 'user'): void
    {
        if ($scope === 'project') {
            $this->project['extensions'] = array_values($entries);
            $this->saveProject();

            return;
        }

        $this->global['extensions'] = array_values($entries);
        $this->save();
    }

    // ---- the ones something reads ------------------------------------------------------

    public function tuiMode(): string
    {
        $mode = $this->get('tui.mode') ?? $this->get('tuiMode');

        return $mode === 'regular' ? 'regular' : 'fullscreen';
    }

    public function setTuiMode(string $mode): void
    {
        $this->set('tuiMode', $mode === 'regular' ? 'regular' : 'fullscreen');
    }

    public function tuiWorkspaceOpen(): bool
    {
        $open = $this->get('tui.workspace.open');

        return is_bool($open) ? $open : true;
    }

    public function tuiWorkspaceWidth(): int
    {
        $width = $this->get('tui.workspace.width');

        return is_int($width) ? $width : 36;
    }

    public function setTuiWorkspace(bool $open, int $width): void
    {
        $this->set('tui.workspace', ['open' => $open, 'width' => $width]);
    }

    /** Upstream's `getFullscreenExitOutput()`: print the transcript, or only the resume hint, on leaving fullscreen. */
    public function fullscreenExitOutput(): string
    {
        return $this->get('fullscreenExitOutput') === 'resume-hint' ? 'resume-hint' : 'transcript';
    }

    public function setFullscreenExitOutput(string $output): void
    {
        $this->set('fullscreenExitOutput', $output === 'resume-hint' ? 'resume-hint' : 'transcript');
    }

    /** @return 'auto'|'always'|'hidden' upstream's `getFullscreenScrollbar()` */
    public function fullscreenScrollbar(): string
    {
        $mode = $this->get('fullscreenScrollbar');

        return $mode === 'always' || $mode === 'hidden' ? $mode : 'auto';
    }

    /** @param 'auto'|'always'|'hidden' $mode */
    public function setFullscreenScrollbar(string $mode): void
    {
        $this->set('fullscreenScrollbar', $mode);
    }

    public function fullscreenCopyOnSelect(): bool
    {
        $value = $this->get('fullscreenCopyOnSelect');

        return is_bool($value) ? $value : true;
    }

    public function setFullscreenCopyOnSelect(bool $enabled): void
    {
        $this->set('fullscreenCopyOnSelect', $enabled);
    }

    /** @return int|'auto' upstream's `getFullscreenWheelScrollLines()`: a whole number from 1 to 100, or `'auto'` */
    public function fullscreenWheelScrollLines(): int|string
    {
        $lines = $this->get('fullscreenWheelScrollLines');

        return is_int($lines) || (is_float($lines) && is_finite($lines)) ? max(1, min(100, (int) floor($lines))) : 'auto';
    }

    /** @param int|'auto' $lines */
    public function setFullscreenWheelScrollLines(int|string $lines): void
    {
        $this->set('fullscreenWheelScrollLines', $lines === 'auto' ? 'auto' : max(1, min(100, (int) $lines)));
    }

    public function theme(): ?string
    {
        $theme = $this->get('theme');

        return is_string($theme) && $theme !== '' ? $theme : null;
    }

    /**
     * The shell to run commands with, when this machine wants a particular one.
     *
     * Upstream's key. It earns a typed accessor because of macOS: `/bin/bash` there is **3.2**
     * — no `mapfile`, no `${var^^}` — and a homebrew bash 5 does not get picked up by being
     * installed, since `Shell::bash()` prefers `/bin/bash`. pig stored this key and nothing read
     * it, which is the `terminal.showImages` shape again.
     */
    public function shellPath(): ?string
    {
        $path = $this->get('shellPath');

        // Upstream's `getShellPath()`: `normalizePath(shellPath)`, so `~/bin/bash` and `~` name the
        // home directory and a `file://` URL its path.
        return is_string($path) && $path !== '' ? self::normalizePath($path) : null;
    }

    /**
     * Upstream's `normalizePath()` with its default options: a leading `~` or `~/` becomes the home
     * directory, and a `file://` URL becomes its path. Nothing else changes — no trimming, no
     * resolving against a directory.
     *
     * Public for `Config::packageDir()`, which upstream passes through the same function.
     */
    public static function normalizePath(string $path): string
    {
        $home = \Pig\Tui\Env::home();

        if ($home !== null && ($path === '~' || str_starts_with($path, '~/'))) {
            return $path === '~' ? $home : rtrim($home, '/') . substr($path, 1);
        }

        if (str_starts_with($path, 'file://')) {
            return rawurldecode((string) parse_url($path, PHP_URL_PATH));
        }

        return $path;
    }

    /**
     * External editor command for Ctrl+G external prompt editing.
     * Takes precedence over VISUAL / EDITOR environment variables (aligned with upstream pi).
     */
    public function externalEditor(): ?string
    {
        $editor = $this->get('externalEditor');

        return is_string($editor) && trim($editor) !== '' ? trim($editor) : null;
    }

    public function setExternalEditor(?string $editor): void
    {
        $this->set('externalEditor', $editor !== null && trim($editor) !== '' ? trim($editor) : null);
    }

    public function setTheme(string $theme): void
    {
        $this->set('theme', $theme);
    }

    public function defaultModel(): ?string
    {
        $model = $this->get('defaultModel');

        return is_string($model) && $model !== '' ? $model : null;
    }

    /**
     * Which provider the remembered model belongs to.
     *
     * **Written since the beginning and read by nothing until now**, which is only visible for a
     * resold id: `defaultModel` alone is a *bare* id, and a bare id means the direct provider by
     * `Models::RESOLD`'s rule. So a session last used on `antigravity/gemini-3.8-flash` came back
     * on Google's public `gemini-3.8-flash` — same id, different model, different price — and for
     * `claude-sonnet-4-5` the bare answer happened to be the right one, which is why it went
     * unnoticed. See `CodingAgent`, which reads both together now.
     */
    public function defaultProvider(): ?string
    {
        $provider = $this->get('defaultProvider');

        return is_string($provider) && $provider !== '' ? $provider : null;
    }

    public function setDefaultModel(string $id, string $provider): void
    {
        $this->global['defaultModel'] = $id;
        $this->global['defaultProvider'] = $provider;
        $this->save();
    }

    public function defaultThinkingLevel(): ?ThinkingLevel
    {
        $level = $this->get('defaultThinkingLevel');

        return is_string($level) ? ThinkingLevel::tryFrom($level) : null;
    }

    public function setDefaultThinkingLevel(ThinkingLevel $level): void
    {
        $this->set('defaultThinkingLevel', $level->value);
    }

    /**
     * Upstream's `getModelThinkingLevel()`: the level this model opens with, from
     * `modelThinkingLevels["provider/id"]`, over `defaultThinkingLevel`.
     */
    public function modelThinkingLevel(string $provider, string $id): ?ThinkingLevel
    {
        return $this->allModelThinkingLevels()["{$provider}/{$id}"] ?? null;
    }

    /** @return array<string, ThinkingLevel> keyed `provider/id` */
    public function allModelThinkingLevels(): array
    {
        $levels = $this->get('modelThinkingLevels');
        $known = [];

        foreach (is_array($levels) ? $levels : [] as $key => $level) {
            if (is_string($level) && ($found = ThinkingLevel::tryFrom($level)) !== null) {
                $known[(string) $key] = $found;
            }
        }

        return $known;
    }

    /** Set as a whole map rather than through `set()`, which splits its key on dots — and model ids have them. */
    public function setModelThinkingLevel(string $provider, string $id, ThinkingLevel $level): void
    {
        $levels = is_array($this->global['modelThinkingLevels'] ?? null) ? $this->global['modelThinkingLevels'] : [];
        $levels["{$provider}/{$id}"] = $level->value;
        $this->global['modelThinkingLevels'] = $levels;
        $this->save();
    }

    /** Upstream's `removeModelThinkingLevel()`: the key goes when the last entry does. */
    public function removeModelThinkingLevel(string $provider, string $id): void
    {
        if (!is_array($this->global['modelThinkingLevels'] ?? null)) {
            return;
        }

        unset($this->global['modelThinkingLevels']["{$provider}/{$id}"]);

        if ($this->global['modelThinkingLevels'] === []) {
            unset($this->global['modelThinkingLevels']);
        }

        $this->save();
    }

    /**
     * Upstream's `getThinkingBudgets()`: the token budgets for `minimal`, `low`, `medium` and
     * `high` over the built-in ones, for the models that think on a budget. Only those four keys,
     * and only numbers.
     *
     * @return array<string, int>|null
     */
    public function thinkingBudgets(): ?array
    {
        $budgets = $this->get('thinkingBudgets');

        if (!is_array($budgets)) {
            return null;
        }

        $known = [];

        foreach (['minimal', 'low', 'medium', 'high'] as $level) {
            if (is_int($budgets[$level] ?? null) || is_float($budgets[$level] ?? null)) {
                $known[$level] = (int) $budgets[$level];
            }
        }

        return $known;
    }

    /**
     * Upstream's `getEnabledModels()`: the patterns `--models` would have narrowed the session to,
     * for when it was not typed.
     *
     * @return list<string>|null
     */
    public function enabledModels(): ?array
    {
        $patterns = $this->get('enabledModels');

        return is_array($patterns) ? array_values(array_filter($patterns, is_string(...))) : null;
    }

    /** @param list<string>|null $patterns */
    public function setEnabledModels(?array $patterns): void
    {
        $this->set('enabledModels', $patterns);
    }

    /**
     * pig's own, with no upstream counterpart: models left out of every list — `/model`, ctrl+p,
     * `/scoped-models` and the web page's picker — while every other model stays. `enabledModels`
     * is a list of what to keep, so dropping old GPTs there meant naming every other provider;
     * this names only what goes: `["openai/gpt-[1-5]*", "openai/o*"]`. A hidden model is still
     * there for `--model`, `/model <name>` and a session that was using one.
     *
     * @return list<string>
     */
    public function hiddenModels(): array
    {
        $patterns = $this->get('hiddenModels');

        return is_array($patterns) ? array_values(array_filter($patterns, static fn (mixed $p): bool => is_string($p) && trim($p) !== '')) : [];
    }

    /** Upstream's `getEnableSkillCommands()`: each skill is a `/skill:name` command. On by default. */
    public function enableSkillCommands(): bool
    {
        return $this->get('enableSkillCommands') !== false;
    }

    public function setEnableSkillCommands(bool $enabled): void
    {
        $this->set('enableSkillCommands', $enabled);
    }

    /** Upstream's `getCollapseChangelog()`: after an upgrade, one line in place of the release notes. Off by default. */
    public function collapseChangelog(): bool
    {
        return $this->get('collapseChangelog') === true;
    }

    public function setCollapseChangelog(bool $collapsed): void
    {
        $this->set('collapseChangelog', $collapsed);
    }

    /**
     * Upstream's `getDefaultProjectTrust()`: what an untrusted project gets when nothing else —
     * an extension, a saved decision — has decided, `ask`, `always` or `never`. The person's file
     * alone, as upstream's schema says ("Global setting only"): a project cannot vouch for itself.
     */
    public function defaultProjectTrust(): string
    {
        $value = $this->global['defaultProjectTrust'] ?? null;

        return in_array($value, ['ask', 'always', 'never'], true) ? $value : 'ask';
    }

    public function setDefaultProjectTrust(string $value): void
    {
        $this->set('defaultProjectTrust', $value);
    }

    /**
     * Upstream's `selfUpdateCommand`: what `pig update` runs to update pig itself, as argv. The
     * person's file alone, as upstream reads it from the global settings: a project's
     * `.pig/settings.json` cannot have `pig update` run a command of its choosing. Null when unset,
     * empty, or not a list of strings.
     *
     * @return list<string>|null
     */
    public function selfUpdateCommand(): ?array
    {
        $command = $this->global['selfUpdateCommand'] ?? null;

        if (!is_array($command) || $command === [] || !array_is_list($command) || array_filter($command, is_string(...)) !== $command) {
            return null;
        }

        return $command;
    }

    /** Upstream's `getImageAutoResize()`: images are fitted inside the provider's limits on the way in. On by default. */
    public function imageAutoResize(): bool
    {
        return $this->get('images.autoResize') !== false;
    }

    public function setImageAutoResize(bool $enabled): void
    {
        $this->set('images.autoResize', $enabled);
    }

    /** Upstream's `getBlockImages()`: no image reaches a provider, each one a line saying so. Off by default. */
    public function blockImages(): bool
    {
        return $this->get('images.blockImages') === true;
    }

    public function setBlockImages(bool $blocked): void
    {
        $this->set('images.blockImages', $blocked);
    }

    /** Upstream's `getShellCommandPrefix()`: a line run in front of every command, `bash` and `!` alike. */
    public function shellCommandPrefix(): ?string
    {
        $prefix = $this->get('shellCommandPrefix');

        return is_string($prefix) && $prefix !== '' ? $prefix : null;
    }

    /** Upstream's `getSessionDir()`: one directory for every project's sessions, in place of one per project. */
    public function sessionDir(): ?string
    {
        $dir = $this->get('sessionDir');

        return is_string($dir) && $dir !== '' ? $dir : null;
    }

    /** Upstream's `getWarnings().anthropicExtraUsage`: say so when a Claude subscription is billed per token. On by default. */
    public function warnAnthropicExtraUsage(): bool
    {
        return $this->get('warnings.anthropicExtraUsage') !== false;
    }

    public function setWarnAnthropicExtraUsage(bool $enabled): void
    {
        $this->set('warnings.anthropicExtraUsage', $enabled);
    }

    /**
     * Upstream's `getDefaultTools()`: the tools a session starts with when `--tools` did not say.
     * Plain names replace the built-in four; `+name` adds and `-name` removes, in order. A project's
     * list of only `+`/`-` entries is applied after the person's (`mergeDefaultTools()`), where a
     * list with a plain name replaces it as any other list does. Null when neither file says.
     *
     * @param list<string> $base The defaults for this run, including any storage-specific reader.
     * @return list<string>|null
     */
    public function defaultTools(array $base = ToolSet::CODING): ?array
    {
        $entries = $this->defaultToolEntries();

        if ($entries === null) {
            return null;
        }

        $plain = array_values(array_filter($entries, static fn (string $e): bool => !self::isToolModifier($e)));

        return self::applyToolModifiers($plain !== [] || $entries === [] ? $plain : $base, $entries);
    }

    /**
     * The `defaultTools` entries as the two files merge them, before they are resolved — what a
     * `-name` took out is only visible here.
     *
     * @return list<string>|null
     */
    public function defaultToolEntries(): ?array
    {
        $global = $this->global['defaultTools'] ?? null;
        $project = $this->project['defaultTools'] ?? null;

        $entries = match (true) {
            $project === null => $global,
            !is_array($global) || !is_array($project) || array_filter($project, static fn (mixed $e): bool => !self::isToolModifier($e)) !== [] => $project,
            default => [...$global, ...$project],
        };

        if ($entries === null) {
            return null;
        }

        return is_array($entries) ? array_values(array_filter($entries, is_string(...))) : [];
    }

    /** Upstream's `isToolModifier()`: `+name` or `-name`. */
    public static function isToolModifier(mixed $entry): bool
    {
        return is_string($entry) && (str_starts_with($entry, '+') || str_starts_with($entry, '-'));
    }

    /**
     * Upstream's `applyToolModifiers()`: each `+name` not there yet is added at the end, each
     * `-name` there is taken out; plain names are skipped.
     *
     * @param list<string> $base
     * @param list<string> $entries
     * @return list<string>
     */
    public static function applyToolModifiers(array $base, array $entries): array
    {
        $tools = $base;

        foreach ($entries as $entry) {
            if (!self::isToolModifier($entry)) {
                continue;
            }

            $name = substr($entry, 1);
            $index = array_search($name, $tools, true);

            if ($entry[0] === '+' && $index === false && $name !== '') {
                $tools[] = $name;
            } elseif ($entry[0] === '-' && $index !== false) {
                array_splice($tools, $index, 1);
            }
        }

        return $tools;
    }

    /**
     * Upstream's `getToolListError()`: `--tools` is either names and patterns, or only `+`/`-`
     * entries with exact names. Null when the list is one of the two.
     *
     * @param list<string> $entries
     */
    public static function toolListError(array $entries): ?string
    {
        $modifiers = array_values(array_filter($entries, self::isToolModifier(...)));

        if ($modifiers === []) {
            return null;
        }

        if (count($modifiers) < count($entries)) {
            return 'tool names cannot be mixed with +name or -name entries';
        }

        foreach ($modifiers as $entry) {
            if (str_contains($entry, '*')) {
                return "+name and -name entries take exact tool names, not patterns: {$entry}";
            }
        }

        return null;
    }

    /**
     * The models a turn moves on to when the current one has run out of quota, in order.
     *
     * pig's own key, with no upstream counterpart: `fallbackModels`, a list of patterns in
     * `--models`' spelling (`google/gemini-3.8-flash:medium`). `defaultModel` and `defaultProvider`
     * are untouched by it — this is what comes *after* them, not a replacement. Anything that is
     * not a list of strings reads as none.
     *
     * @return list<string>
     */
    public function fallbackModels(): array
    {
        $patterns = $this->get('fallbackModels');

        if (!is_array($patterns)) {
            return [];
        }

        return array_values(array_filter($patterns, static fn (mixed $pattern): bool => is_string($pattern) && trim($pattern) !== ''));
    }

    /**
     * Upstream's `getEditorPaddingX()`: `editorPaddingX`, whole columns from 0 to 3, 0 unless set.
     * Blank columns either side of what is typed; the rules above and below are not narrowed.
     */
    public function editorPaddingX(): int
    {
        $value = $this->get('editorPaddingX');

        return is_int($value) || is_float($value) ? max(0, min(3, (int) floor($value))) : 0;
    }

    /** Upstream's `setEditorPaddingX()`: `Math.max(0, Math.min(3, Math.floor(padding)))`. */
    public function setEditorPaddingX(int $padding): void
    {
        $this->set('editorPaddingX', max(0, min(3, $padding)));
    }

    /**
     * Upstream's `getOutputPad()`: `outputPad`, the blank column either side of a message, a
     * tool's output and a command's — 1 unless the file says exactly 0.
     *
     * @return 0|1
     */
    public function outputPad(): int
    {
        return $this->get('outputPad') === 0 ? 0 : 1;
    }

    /** @param 0|1 $padding */
    public function setOutputPad(int $padding): void
    {
        $this->set('outputPad', $padding === 0 ? 0 : 1);
    }

    public function hideThinking(): bool
    {
        return $this->get('hideThinkingBlock') === true;
    }

    public function setHideThinking(bool $hide): void
    {
        $this->set('hideThinkingBlock', $hide);
    }

    /**
     * How queued messages are handed over. Upstream's key and upstream's default.
     *
     * `one-at-a-time` unless the file says otherwise, which is the answer somebody typing three
     * separate thoughts usually means — an unknown value falls back to it rather than to `all`,
     * because getting all three at once is the surprising half of the choice.
     */
    /**
     * The version whose changelog this person has already been shown.
     *
     * Null means never — a first run, which upstream shows the whole file to once.
     */
    public function lastChangelogVersion(): ?string
    {
        $version = $this->get('lastChangelogVersion');

        return is_string($version) && $version !== '' ? $version : null;
    }

    public function setLastChangelogVersion(string $version): void
    {
        $this->set('lastChangelogVersion', $version);
    }

    /**
     * Upstream's `getOrCreateDeviceId()`: "Stable ID of this installation, e.g. sent to OpenAI as its
     * agent host ID. Created on first use. Project settings are ignored so a committed project
     * settings file cannot give every clone the same ID." A UUID, kept as `deviceId` in the
     * person's own file.
     */
    public function getOrCreateDeviceId(): string
    {
        $id = $this->global['deviceId'] ?? null;

        if (!is_string($id) || $id === '') {
            $id = \Pig\Ai\Utils\Uuid::v4();
            $this->set('deviceId', $id);
        }

        return $id;
    }

    /** Upstream's `getExtensionChangelogVersion()`: the last version of a package whose changelog was seen. */
    public function extensionChangelogVersion(string $key): ?string
    {
        $versions = $this->get('extensionChangelogVersions');
        $version = is_array($versions) && isset($versions[$key]) ? $versions[$key] : null;

        return is_string($version) && $version !== '' ? $version : null;
    }

    /**
     * Upstream's `setExtensionChangelogVersion()`, in the person's file. The whole map is written
     * at once: a key is `{"source":"./x","scope":"user"}`, and `set()` would read its dots as a path.
     */
    public function setExtensionChangelogVersion(string $key, string $version): void
    {
        $versions = $this->global['extensionChangelogVersions'] ?? [];
        $versions = is_array($versions) ? $versions : [];
        $versions[$key] = $version;
        $this->set('extensionChangelogVersions', $versions);
    }

    /** Upstream's `getSteeringMode()`: how steering messages typed mid-run are handed over. */
    public function steeringMode(): QueueMode
    {
        return $this->queueModeAt('steeringMode');
    }

    public function setSteeringMode(QueueMode $mode): void
    {
        $this->set('steeringMode', $mode->value);
    }

    /** Upstream's `getFollowUpMode()`: how follow-up messages are handed over once the agent stops. */
    public function followUpMode(): QueueMode
    {
        return $this->queueModeAt('followUpMode');
    }

    public function setFollowUpMode(QueueMode $mode): void
    {
        $this->set('followUpMode', $mode->value);
    }

    /**
     * Where `/share` can upload, in the order `/settings` offers them: upstream's `SessionShareDestination`
     * without `radius` (pig uses no pi service).
     */
    public const array SESSION_SHARE_DESTINATIONS = ['auto', 'gist'];

    /**
     * Upstream's `getSessionShareDestination()`, pig's meaning: `auto`, the default, keeps the share
     * on pigagent.dev, encrypted; `gist` makes a secret GitHub gist. Upstream's `radius`, from a file
     * pi wrote, is `auto`.
     */
    public function sessionShareDestination(): string
    {
        return $this->get('sessionShareDestination') === 'gist' ? 'gist' : 'auto';
    }

    public function setSessionShareDestination(string $destination): void
    {
        $this->set('sessionShareDestination', $destination);
    }

    /** Upstream's `Transport` values, in the order `/settings` offers them. */
    public const array TRANSPORTS = ['sse', 'websocket', 'websocket-cached', 'auto'];

    /**
     * Upstream's `getTransport()`: how a provider with more than one way to answer is reached —
     * `sse`, `websocket`, `websocket-cached` or `auto`, the default. Only Codex has a choice.
     */
    public function transport(): string
    {
        $value = $this->get('transport');

        return in_array($value, self::TRANSPORTS, true) ? $value : 'auto';
    }

    public function setTransport(string $transport): void
    {
        $this->set('transport', $transport);
    }

    /** OpenAI / Codex processing tiers, in the order `/settings` and `/service-tier` offer them. */
    public const array SERVICE_TIERS = ['default', 'fast', 'ultrafast', 'priority', 'flex'];

    /**
     * Processing speed tier for OpenAI Responses and Codex Responses (`default`, `fast`,
     * `ultrafast`, `priority`, `flex`). `default` omits `service_tier` on the wire; other providers
     * ignore it.
     */
    public function serviceTier(): string
    {
        $value = $this->get('serviceTier');

        return in_array($value, self::SERVICE_TIERS, true) ? $value : 'default';
    }

    public function setServiceTier(string $tier): void
    {
        $this->set('serviceTier', $tier);
    }

    private function queueModeAt(string $key): QueueMode
    {
        $mode = $this->get($key);

        return is_string($mode) ? QueueMode::tryFrom($mode) ?? QueueMode::OneAtATime : QueueMode::OneAtATime;
    }

    /**
     * The proxy URL to reach providers through, or null for direct.
     *
     * A settings entry as well as an environment variable because the environment belongs to a
     * shell: pig started from a launcher, a desktop entry or another program has none, and the
     * network that needs a proxy needs it every time.
     *
     * Upstream's `httpProxy`, read as upstream reads it — `getGlobalSettings().httpProxy`, the
     * person's file alone: a project does not get to send somebody's traffic through a machine of
     * its choosing.
     */
    public function httpProxy(): ?string
    {
        $url = $this->global['httpProxy'] ?? null;

        return is_string($url) && trim($url) !== '' ? trim($url) : null;
    }

    public function setHttpProxy(?string $url): void
    {
        $this->set('httpProxy', $url === null || trim($url) === '' ? null : trim($url));
    }

    /**
     * Hosts to reach directly anyway, the `no_proxy` list as an array.
     *
     * @return list<string>
     */
    public function proxyBypass(): array
    {
        $value = $this->get('proxy.bypass');

        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $entry): string => is_string($entry) ? trim($entry) : '', $value),
            static fn (string $entry): bool => $entry !== '',
        ));
    }

    public function showImages(): bool
    {
        return $this->get('terminal.showImages') !== false;
    }

    public function setShowImages(bool $show): void
    {
        $this->set('terminal.showImages', $show);
    }

    /** Upstream's `getClearOnShrink()`: the setting, then `PIG_CLEAR_ON_SHRINK=1` (upstream's `PI_CLEAR_ON_SHRINK`), then off. */
    public function clearOnShrink(): bool
    {
        $value = $this->get('terminal.clearOnShrink');
        if (is_bool($value)) {
            return $value;
        }

        return getenv('PIG_CLEAR_ON_SHRINK') === '1';
    }

    /** Upstream's `getShowHardwareCursor()`: the setting, then `PIG_HARDWARE_CURSOR=1` (upstream's `PI_HARDWARE_CURSOR`), then off. */
    public function showHardwareCursor(): bool
    {
        $value = $this->get('showHardwareCursor');
        if (is_bool($value)) {
            return $value;
        }

        return getenv('PIG_HARDWARE_CURSOR') === '1';
    }

    public function compactionEnabled(): bool
    {
        return $this->get('compaction.enabled') !== false;
    }

    public function setCompactionEnabled(bool $enabled): void
    {
        $this->set('compaction.enabled', $enabled);
    }

    /**
     * `compaction.reserveTokens`, under the model's own `compaction.modelOverrides["provider/id"]`
     * entry when there is one — upstream's `getCompactionReserveTokens(model)`: the override, then
     * the ordinary setting, then the default. Every value must be a non-negative safe integer (0 is
     * one); anything else is refused when it is read, with upstream's sentence.
     *
     * @throws \RuntimeException `Invalid compaction.<field> setting: <value>. Expected a non-negative safe integer.`
     */
    public function compactionReserveTokens(int $fallback, ?Model $model = null): int
    {
        return $this->compactionTokens('reserveTokens', $fallback, $model);
    }

    /** @throws \RuntimeException as `compactionReserveTokens()` */
    public function compactionKeepRecentTokens(int $fallback, ?Model $model = null): int
    {
        return $this->compactionTokens('keepRecentTokens', $fallback, $model);
    }

    /** Upstream's `getCompactionTokenSetting()`. */
    private function compactionTokens(string $field, int $fallback, ?Model $model): int
    {
        $compaction = $this->get('compaction');
        $compaction = is_array($compaction) ? $compaction : [];
        $ordinary = $compaction[$field] ?? null;

        if ($ordinary !== null && self::safeNonNegativeInt($ordinary) === null) {
            throw new \RuntimeException("Invalid compaction.{$field} setting: " . \Pig\Ai\Utils\JsJson::toString($ordinary) . '. Expected a non-negative safe integer.');
        }

        $modelKey = $model !== null ? "{$model->provider}/{$model->id}" : null;
        $overrides = $compaction['modelOverrides'] ?? null;
        $entry = $modelKey !== null && is_array($overrides) ? ($overrides[$modelKey] ?? null) : null;

        if ($entry !== null && !(is_array($entry) && ($entry === [] || !array_is_list($entry)))) {
            throw new \RuntimeException("Invalid compaction.modelOverrides[\"{$modelKey}\"] setting: " . \Pig\Ai\Utils\JsJson::toString($entry) . '. Expected an object.');
        }

        $override = is_array($entry) ? ($entry[$field] ?? null) : null;

        if ($override !== null && self::safeNonNegativeInt($override) === null) {
            throw new \RuntimeException("Invalid compaction.modelOverrides[\"{$modelKey}\"].{$field} setting: " . \Pig\Ai\Utils\JsJson::toString($override) . '. Expected a non-negative safe integer.');
        }

        return self::safeNonNegativeInt($override) ?? self::safeNonNegativeInt($ordinary) ?? $fallback;
    }

    /**
     * JavaScript's `Number.isSafeInteger(value) && value >= 0`, for a value JSON decoded: an integer,
     * or a float with no fraction (`5000.0`), no larger than 2^53 - 1.
     */
    private static function safeNonNegativeInt(mixed $value): ?int
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value) {
            $value = abs($value) <= 9_007_199_254_740_991 ? (int) $value : null;
        }

        return is_int($value) && $value >= 0 && $value <= 9_007_199_254_740_991 ? $value : null;
    }

    /** Upstream's `getBranchSummarySettings().reserveTokens`: what `/tree`'s summary leaves of the window, 16,384 by default. */
    public function branchSummaryReserveTokens(int $fallback): int
    {
        $value = $this->get('branchSummary.reserveTokens');

        return is_int($value) && $value > 0 ? $value : $fallback;
    }

    /** Upstream's `getBranchSummarySkipPrompt()`: `/tree` goes without asking, and without a summary. */
    public function branchSummarySkipPrompt(): bool
    {
        return $this->get('branchSummary.skipPrompt') === true;
    }

    /**
     * Whether a 503 is waited out rather than reported.
     *
     * On unless it is turned off, like compaction: the failures this covers are the ones that
     * go away on their own, and someone who did not ask for auto-retry still did not ask to
     * lose a turn because the provider was busy for two seconds.
     */
    public function retryEnabled(): bool
    {
        return $this->get('retry.enabled') !== false;
    }

    /**
     * Whether to ask Packagist at startup whether there is a newer pig.
     *
     * On unless turned off, like compaction and retries — the developer's call, and the switch is
     * what makes it defensible: reaching for the network at every start is a habit this project
     * refuses elsewhere, so the person who does not want it has a way to say so. `--no-update-check`
     * is the same answer for one run.
     */
    public function updateCheckEnabled(): bool
    {
        return $this->get('update.check') !== false;
    }

    public function setRetryEnabled(bool $enabled): void
    {
        $this->set('retry.enabled', $enabled);
    }

    /** Upstream's `CACHE_WARMING_MODES`. */
    public const array CACHE_WARMING_MODES = ['off', 'streaming', 'idle'];

    /**
     * Upstream's `getCacheWarmingMode()`: `off`, `streaming` (keep the provider's prompt cache warm
     * while a run is still going) or `idle` (the default, upstream 7bcc15c9 — between runs too, for
     * up to 30 minutes, while a refresh pays for itself).
     * **Global only**, as upstream's is: read from the person's file and never the project's,
     * because it spends the person's money on a timer.
     */
    public function cacheWarmingMode(): string
    {
        $mode = $this->global['cacheWarming'] ?? null;

        return is_string($mode) && in_array($mode, self::CACHE_WARMING_MODES, true) ? $mode : 'idle';
    }

    public function setCacheWarmingMode(string $mode): void
    {
        $this->set('cacheWarming', $mode);
    }

    /**
     * Upstream's `NoticeSettings`: one setting per transcript notice — a significant cache miss, a
     * warming refresh, what a compaction or branch summary billed, reasoning a provider dropped.
     */
    public const array NOTICES = ['cacheMisses', 'cacheWarming', 'compactionCosts', 'reasoningDrops'];

    /**
     * Upstream's `getNotices()`: which transcript notices to show, each off by default.
     *
     * @return array{cacheMisses: bool, cacheWarming: bool, compactionCosts: bool, reasoningDrops: bool}
     */
    public function notices(): array
    {
        $notices = [];

        foreach (self::NOTICES as $key) {
            $notices[$key] = $this->get("notices.{$key}") === true;
        }

        return $notices;
    }

    /**
     * Upstream's `setNotice()`: show or hide one transcript notice. Writes only that key, so the
     * other notices keep following their defaults.
     */
    public function setNotice(string $key, bool $shown): void
    {
        $this->set("notices.{$key}", $shown);
    }

    /**
     * Upstream's migration of `showCacheMissNotices`, which once switched all four notices: its
     * value becomes each `notices.*` key not already set, and the old key goes. On load, for the
     * person's file and the project's; written back with the next save.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function migrateNotices(array $settings): array
    {
        if (is_bool($settings['showCacheMissNotices'] ?? null)) {
            $notices = is_array($settings['notices'] ?? null) ? $settings['notices'] : [];
            $settings['notices'] = [...array_fill_keys(self::NOTICES, $settings['showCacheMissNotices']), ...$notices];
        }

        unset($settings['showCacheMissNotices']);

        return $settings;
    }

    /**
     * Upstream's `getTerminalCapabilityOverrides()`: `terminal.images` (`kitty`, `iterm2`, or `false`
     * for none), `terminal.trueColor` and `terminal.hyperlinks`; anything else — `auto` included —
     * leaves that capability to detection.
     *
     * @return array{images?: ?ImageProtocol, trueColor?: bool, hyperlinks?: bool}
     */
    public function terminalCapabilityOverrides(): array
    {
        $images = $this->get('terminal.images');
        $trueColor = $this->get('terminal.trueColor');
        $hyperlinks = $this->get('terminal.hyperlinks');
        $overrides = [];

        if ($images === 'kitty' || $images === 'iterm2') {
            $overrides['images'] = ImageProtocol::from($images);
        } elseif ($images === false) {
            $overrides['images'] = null;
        }

        if (is_bool($trueColor)) {
            $overrides['trueColor'] = $trueColor;
        }

        if (is_bool($hyperlinks)) {
            $overrides['hyperlinks'] = $hyperlinks;
        }

        return $overrides;
    }

    /** Upstream's `getImageWidthCells()`: the preferred width of an inline picture, 60 cells by default. */
    public function imageWidthCells(): int
    {
        $width = $this->get('terminal.imageWidthCells');

        return is_int($width) || (is_float($width) && is_finite($width)) ? max(1, (int) floor($width)) : 60;
    }

    public function setImageWidthCells(int $width): void
    {
        $this->set('terminal.imageWidthCells', max(1, $width));
    }

    /**
     * pig's own: the footer's token-speed reading (`Interactive\TokenSpeed`), on unless
     * `tokenSpeed.enabled` is false — the key the developer's extension read, so a settings file
     * written for it keeps meaning the same thing.
     */
    public function tokenSpeedEnabled(): bool
    {
        return $this->get('tokenSpeed.enabled') !== false;
    }

    public function setTokenSpeedEnabled(bool $enabled): void
    {
        $this->set('tokenSpeed.enabled', $enabled);
    }

    /**
     * pig's own: a session names itself after its first prompt (`Session\SessionTitle`), on unless
     * `autoSessionName.enabled` is false — the key the developer's `smart-session` extension read,
     * so a settings file written for it keeps meaning the same thing.
     */
    public function autoSessionNameEnabled(): bool
    {
        return $this->get('autoSessionName.enabled') !== false;
    }

    public function setAutoSessionNameEnabled(bool $enabled): void
    {
        $this->set('autoSessionName.enabled', $enabled);
    }

    /**
     * pig's own: persistent global and project memory (`Memory\MemoryPrompt`), on unless
     * `memory.enabled` is false.
     */
    public function memoryEnabled(): bool
    {
        return $this->get('memory.enabled') !== false;
    }

    public function setMemoryEnabled(bool $enabled): void
    {
        $this->set('memory.enabled', $enabled);
    }

    /**
     * pig's own: query-time relevant memory selection (`Memory\MemoryRecall`), on unless
     * `memory.autoRecall` is false.
     */
    public function memoryAutoRecall(): bool
    {
        return $this->get('memory.autoRecall') !== false;
    }

    public function setMemoryAutoRecall(bool $enabled): void
    {
        $this->set('memory.autoRecall', $enabled);
    }

    /**
     * pig's own: turn-end background memory extraction (`Memory\MemoryExtractor`), on unless
     * `memory.autoExtract` is false.
     */
    public function memoryAutoExtract(): bool
    {
        return $this->get('memory.autoExtract') !== false;
    }

    public function setMemoryAutoExtract(bool $enabled): void
    {
        $this->set('memory.autoExtract', $enabled);
    }

    /**
     * pig's own: background memory consolidation (`Memory\AutoDream`), on unless
     * `autoDream.enabled` is false.
     */
    public function autoDreamEnabled(): bool
    {
        return $this->get('autoDream.enabled') !== false;
    }

    public function setAutoDreamEnabled(bool $enabled): void
    {
        $this->set('autoDream.enabled', $enabled);
    }

    public function autoDreamMinHours(): int
    {
        $raw = $this->get('autoDream.minHours');

        return is_int($raw) && $raw > 0 ? $raw : \Pig\CodingAgent\Memory\AutoDream::DEFAULT_MIN_HOURS;
    }

    public function autoDreamMinSessions(): int
    {
        $raw = $this->get('autoDream.minSessions');

        return is_int($raw) && $raw > 0 ? $raw : \Pig\CodingAgent\Memory\AutoDream::DEFAULT_MIN_SESSIONS;
    }

    /** Upstream's `getShowTerminalProgress()`: OSC 9;4 progress in the terminal's tab while working. */
    public function showTerminalProgress(): bool
    {
        return $this->get('terminal.showTerminalProgress') === true;
    }

    public function setShowTerminalProgress(bool $enabled): void
    {
        $this->set('terminal.showTerminalProgress', $enabled);
    }

    /** Upstream's `MermaidRenderingMode` values, in the order `/settings` offers them. */
    public const array MERMAID_MODES = ['off', 'final', 'streaming'];

    /**
     * Upstream's `getMermaidRenderingMode()`: `markdown.mermaid` — whether a ```mermaid block is
     * drawn as a diagram, only once the message is finished (`final`), or as it streams too
     * (`streaming`, the default).
     */
    public function mermaidRenderingMode(): string
    {
        $mode = $this->get('markdown.mermaid');

        return $mode === 'off' || $mode === 'final' ? $mode : 'streaming';
    }

    public function setMermaidRenderingMode(string $mode): void
    {
        $this->set('markdown.mermaid', $mode);
    }

    /** Upstream's `getCodeBlockIndent()`: what a rendered code block is indented with. */
    public function codeBlockIndent(): string
    {
        $indent = $this->get('markdown.codeBlockIndent');

        return is_string($indent) ? $indent : '  ';
    }

    /**
     * Upstream's `getQuietStartup()`: `true` prints no startup details, `header` keeps only the
     * header, `false` (the default) prints everything.
     */
    public function quietStartup(): bool|string
    {
        $value = $this->get('quietStartup');

        return $value === true || $value === 'header' ? $value : false;
    }

    public function setQuietStartup(bool|string $quiet): void
    {
        $this->set('quietStartup', $quiet);
    }

    /** Upstream's `getAutocompleteMaxVisible()`: rows in the completion list, 5 by default. */
    public function autocompleteMaxVisible(): int
    {
        $value = $this->get('autocompleteMaxVisible');

        return is_int($value) ? $value : 5;
    }

    public function setAutocompleteMaxVisible(int $maxVisible): void
    {
        $this->set('autocompleteMaxVisible', max(3, min(20, $maxVisible)));
    }

    /** Upstream's `getDoubleEscapeAction()`: what Escape twice on an empty prompt opens — `tree`, `fork` or `none`. */
    public function doubleEscapeAction(): string
    {
        $action = $this->get('doubleEscapeAction');

        return is_string($action) ? $action : 'tree';
    }

    public function setDoubleEscapeAction(string $action): void
    {
        $this->set('doubleEscapeAction', $action);
    }

    public const array TREE_FILTER_MODES = ['default', 'no-tools', 'user-only', 'labeled-only', 'all'];

    /** Upstream's `getTreeFilterMode()`: the filter `/tree` opens with. */
    public function treeFilterMode(): string
    {
        $mode = $this->get('treeFilterMode');

        return is_string($mode) && in_array($mode, self::TREE_FILTER_MODES, true) ? $mode : 'default';
    }

    public function setTreeFilterMode(string $mode): void
    {
        $this->set('treeFilterMode', $mode);
    }

    /**
     * Upstream's `getRetrySettings()`: `retry.enabled` (true), `retry.maxRetries` (3),
     * `retry.baseDelayMs` (2,000) and `retry.maxAgentDelayMs` (60,000), each the setting when it is a
     * number and the default otherwise — `settings.retry?.maxRetries ?? 3`, so 0 means no retries.
     *
     * @return array{enabled: bool, maxRetries: int, baseDelayMs: float, maxAgentDelayMs: float}
     */
    public function retrySettings(): array
    {
        $maxRetries = $this->get('retry.maxRetries');
        $baseDelayMs = $this->get('retry.baseDelayMs');
        $maxAgentDelayMs = $this->get('retry.maxAgentDelayMs');

        return [
            'enabled' => $this->retryEnabled(),
            'maxRetries' => is_int($maxRetries) || is_float($maxRetries) ? (int) $maxRetries : 3,
            'baseDelayMs' => is_int($baseDelayMs) || is_float($baseDelayMs) ? (float) $baseDelayMs : 2000.0,
            'maxAgentDelayMs' => is_int($maxAgentDelayMs) || is_float($maxAgentDelayMs) ? (float) $maxAgentDelayMs : (float) Retry::DEFAULT_MAX_AGENT_RETRY_DELAY_MS,
        ];
    }

    /**
     * Upstream's `getProviderRetrySettings()`: `retry.provider.timeoutMs` and `.maxRetries` (unset
     * unless given) and `.maxRetryDelayMs` (60,000) — the retries a provider makes of one request,
     * as opposed to the session's of a whole turn. The legacy `retry.maxDelayMs` counts as
     * `retry.provider.maxRetryDelayMs` when that is unset, which is what upstream's load-time
     * migration of the file makes of it.
     *
     * @return array{timeoutMs: int|null, maxRetries: int|null, maxRetryDelayMs: int}
     */
    public function providerRetrySettings(): array
    {
        $number = static fn (mixed $value): ?int => is_int($value) || is_float($value) ? (int) $value : null;
        $legacy = $number($this->get('retry.maxDelayMs'));

        return [
            'timeoutMs' => $number($this->get('retry.provider.timeoutMs')),
            'maxRetries' => $number($this->get('retry.provider.maxRetries')),
            'maxRetryDelayMs' => $number($this->get('retry.provider.maxRetryDelayMs')) ?? $legacy ?? 60_000,
        ];
    }

    /**
     * Upstream's `getHttpIdleTimeoutMs()`: `httpIdleTimeoutMs`, a non-negative number of
     * milliseconds or `"disabled"` (0), 300,000 when unset (`DEFAULT_HTTP_IDLE_TIMEOUT_MS`); a value
     * that is neither is refused, `Invalid httpIdleTimeoutMs setting: <value>`. It is the default
     * request `timeoutMs` the session hands every provider.
     */
    public function httpIdleTimeoutMs(): int
    {
        $value = $this->get('httpIdleTimeoutMs');
        $parsed = self::parseHttpIdleTimeoutMs($value);

        if ($parsed !== null) {
            return $parsed;
        }

        if ($value !== null) {
            throw new \RuntimeException('Invalid httpIdleTimeoutMs setting: ' . \Pig\Ai\Utils\JsJson::toString($value));
        }

        return 300_000;
    }

    /**
     * Upstream's `getWebSocketConnectTimeoutMs()`: `websocketConnectTimeoutMs`, read as
     * `httpIdleTimeoutMs` is (`"disabled"` is 0) — how long a WebSocket's connection and handshake
     * may take. Null when unset, which is the provider's 15 seconds; a value that is neither a
     * number nor `"disabled"` is refused.
     */
    public function websocketConnectTimeoutMs(): ?int
    {
        $value = $this->get('websocketConnectTimeoutMs');
        $parsed = self::parseHttpIdleTimeoutMs($value);

        if ($parsed === null && $value !== null) {
            throw new \RuntimeException('Invalid websocketConnectTimeoutMs setting: ' . \Pig\Ai\Utils\JsJson::toString($value));
        }

        return $parsed;
    }

    /** Upstream's `parseHttpIdleTimeoutMs()`. */
    private static function parseHttpIdleTimeoutMs(mixed $value): ?int
    {
        if (is_string($value)) {
            $trimmed = \Pig\Ai\Utils\JsJson::trim($value);

            if (strtolower($trimmed) === 'disabled') {
                return 0;
            }

            if ($trimmed === '') {
                return null;
            }

            return is_numeric($trimmed) ? self::parseHttpIdleTimeoutMs((float) $trimmed) : null;
        }

        if (!(is_int($value) || is_float($value)) || !is_finite((float) $value) || $value < 0) {
            return null;
        }

        return (int) floor((float) $value);
    }

    /**
     * Extension files or directories named in the settings.
     *
     * Upstream's key exactly: a top-level `extensions` array of paths. Its `+`, `-` and `!` entries
     * and its `builtin:<name>` ones are switches rather than paths, and are not here — see
     * `extensionEntries()` and `BuiltinExtensions::enabled()`.
     *
     * @return list<string>
     */
    public function extensions(): array
    {
        $value = $this->get('extensions');

        return is_array($value)
            ? array_values(array_filter(
                array_map(strval(...), $value),
                static fn (string $entry): bool => !\Pig\CodingAgent\Extensions\BuiltinExtensions::isOverride($entry)
                    && !str_starts_with($entry, \Pig\CodingAgent\Extensions\BuiltinExtensions::PREFIX),
            ))
            : [];
    }

    /** @return list<\Pig\CodingAgent\Packages\ResolvedResource> The effective configured extension list, with its settings scope. */
    public function extensionResources(string $cwd): array
    {
        // Settings::merge() replaces lists. If a trusted project's extensions key supplied
        // the effective list, do not mislabel it as a user setting just because it loads first.
        $scope = array_key_exists('extensions', $this->project) ? 'project' : 'user';
        $metadata = new \Pig\CodingAgent\Packages\PathMetadata('local', $scope, 'top-level', $cwd);
        return array_map(static fn (string $path): \Pig\CodingAgent\Packages\ResolvedResource => new \Pig\CodingAgent\Packages\ResolvedResource(
            \Pig\CodingAgent\Tools\Paths::resolve($path, $cwd), true, $metadata,
        ), $this->extensions());
    }

    /**
     * One file's `extensions` entries as written, switches and all: `user`, or `project` — empty
     * for a project nobody trusted, whose file is never read.
     *
     * @return list<string>
     */
    public function extensionEntries(string $scope): array
    {
        $value = ($scope === 'project' ? $this->project : $this->global)['extensions'] ?? null;

        return is_array($value) ? array_values(array_map(strval(...), $value)) : [];
    }

    /**
     * Upstream's built-ins this run loads, as entry files — see `BuiltinExtensions::enabled()`.
     *
     * @param list<string> $disabled built-in names left out, `mcp` for `--no-mcp`
     * @return list<string>
     */
    public function builtinExtensions(array $disabled = []): array
    {
        return \Pig\CodingAgent\Extensions\BuiltinExtensions::enabled(
            $this->extensionEntries('user'),
            $this->extensionEntries('project'),
            $disabled,
        );
    }

    /**
     * Bundled or installed extensions disabled by name in the settings.
     *
     * @return list<string>
     */
    public function disabledExtensions(): array
    {
        $value = $this->get('disabledExtensions');

        return is_array($value) ? array_values(array_map(strval(...), $value)) : [];
    }

    /**
     * One scope's `skills`, `prompts` or `themes` entries as written — upstream's `getSkillPaths()`,
     * `getPromptTemplatePaths()` and `getThemePaths()`, per scope as `PackageManager` reads them:
     * paths (a user entry resolves from the agent directory, a project one from `.pig/`), plus the
     * `!pattern` / `+path` / `-path` overrides `extensions` takes. Empty for a project nobody
     * trusted, whose file is never read, and for an entry that is not an array of strings — which
     * `load()` has already named in `problems()`.
     *
     * Upstream's `skills` was once an object (`enableSkillCommands`, `customDirectories`, and pig's
     * own `enabled`, `ignoredSkills`, `includeSkills` and five `enable*` root switches) and its
     * settings manager still migrates that shape. pig does not: the object is reported and ignored,
     * and `enableSkillCommands` is the top-level key.
     *
     * @param 'skills'|'prompts'|'themes' $type
     * @param 'user'|'project' $scope
     * @return list<string>
     */
    public function resourceEntries(string $type, string $scope): array
    {
        $value = ($scope === 'project' ? $this->project : $this->global)[$type] ?? null;

        return self::isStringList($value) ? $value : [];
    }

    /** The settings keys `resourceEntries()` reads. */
    public const array RESOURCE_LISTS = ['skills', 'prompts', 'themes'];

    /**
     * What is wrong with one file's resource lists, for `problems()`.
     *
     * @param array<string, mixed> $values
     * @return list<string>
     */
    private static function resourceListProblems(string $path, array $values): array
    {
        $problems = [];

        foreach (self::RESOURCE_LISTS as $key) {
            if (!array_key_exists($key, $values) || self::isStringList($values[$key])) {
                continue;
            }

            $problems[] = $key === 'skills' && is_array($values[$key]) && !array_is_list($values[$key])
                ? "{$path}: \"skills\" is an array of skill paths; the old object form is not read (use the top-level \"enableSkillCommands\"), so it was ignored"
                : "{$path}: \"{$key}\" must be an array of paths, so it was ignored";
        }

        return $problems;
    }

    /**
     * pig's `toolExposure`, not upstream's: the exposure of tools by name, over the one their
     * definition gives (`ToolDefinition::EXPOSURES`) — so a tool an extension registers `direct` can
     * be `deferred`, declared to the model only once `tool_search` loads it, without changing the
     * extension. Keys are names or `*` patterns, values exposures — as the MCP `toolExposure`, a key
     * naming the tool wins, then the first pattern that matches (`ToolLoadout::exposure()`). The
     * project's keys come first and win a key both files give. An entry that is not a string
     * pattern with an exposure is left out, and `problems()` names it.
     *
     * @return array<string, string>
     */
    public function toolExposure(): array
    {
        $merged = [];

        foreach ([$this->project['toolExposure'] ?? null, $this->global['toolExposure'] ?? null] as $value) {
            if (is_array($value) && !array_is_list($value)) {
                foreach ($value as $pattern => $exposure) {
                    if (is_string($exposure) && in_array($exposure, \Pig\CodingAgent\Extensions\ToolDefinition::EXPOSURES, true)) {
                        $merged[(string) $pattern] ??= $exposure;
                    }
                }
            }
        }

        return $merged;
    }

    /**
     * What is wrong with one file's `toolExposure`, for `problems()`.
     *
     * @param array<string, mixed> $values
     * @return list<string>
     */
    private static function toolExposureProblems(string $path, array $values): array
    {
        if (!array_key_exists('toolExposure', $values)) {
            return [];
        }

        $value = $values['toolExposure'];

        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return ["{$path}: \"toolExposure\" must be an object of tool names or patterns to exposures, so it was ignored"];
        }

        $problems = [];

        foreach ($value as $pattern => $exposure) {
            if (!is_string($exposure) || !in_array($exposure, \Pig\CodingAgent\Extensions\ToolDefinition::EXPOSURES, true)) {
                $problems[] = "{$path}: \"toolExposure\" gives \"{$pattern}\" an exposure that is not one of "
                    . implode(', ', \Pig\CodingAgent\Extensions\ToolDefinition::EXPOSURES) . ', so that entry was ignored';
            }
        }

        return $problems;
    }

    /** @phpstan-assert-if-true list<string> $value */
    private static function isStringList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && array_filter($value, static fn (mixed $entry): bool => !is_string($entry)) === [];
    }

    // ---- everything else -----------------------------------------------------------------

    /**
     * One setting by name, with `.` for nesting: `compaction.enabled`.
     *
     * Returns null for anything not set, which every caller here turns into its own
     * default — a default kept next to the thing that uses it rather than here, where
     * nothing else would explain it.
     */
    public function get(string $key): mixed
    {
        if (is_array($this->merged) && array_key_exists($key, $this->merged)) {
            return $this->merged[$key];
        }

        $value = $this->merged;

        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }

            $value = $value[$part];
        }

        return $value;
    }

    /** Set one, and write the person's file. A project setting still wins afterwards. */
    public function set(string $key, mixed $value): void
    {
        $parts = explode('.', $key);
        $target = &$this->global;

        foreach (array_slice($parts, 0, -1) as $part) {
            if (!isset($target[$part]) || !is_array($target[$part])) {
                $target[$part] = [];
            }

            $target = &$target[$part];
        }

        $target[$parts[count($parts) - 1]] = $value;
        unset($target);

        $this->save();
    }

    // ---- the files --------------------------------------------------------------------------

    /**
     * Write the person's settings, and merge the project's back over them.
     *
     * Re-merged rather than assumed: a project file can change between two saves, and a
     * setting that silently stopped applying would be a very quiet bug.
     */
    private function save(): void
    {
        $this->merged = self::merge($this->global, $this->project);

        if ($this->path === null) {
            return;
        }

        $directory = dirname($this->path);

        if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
            $this->problems[] = "Could not create {$directory}";

            return;
        }

        // `{}` rather than `[]` once the last key is gone: the file is an object.
        $json = json_encode($this->global === [] ? new \stdClass() : $this->global, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false || file_put_contents($this->path, $json . "\n") === false) {
            // Not fatal: someone with an unwritable home directory should still be able
            // to use the thing, just without it remembering.
            $this->problems[] = "Could not write {$this->path}";
        }
    }

    /** The project's file, for `-l`. Written only when there is one: in-memory settings have none. */
    private function saveProject(): void
    {
        $this->merged = self::merge($this->global, $this->project);

        if ($this->projectPath === null) {
            return;
        }

        $directory = dirname($this->projectPath);

        if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
            $this->problems[] = "Could not create {$directory}";

            return;
        }

        $json = json_encode($this->project === [] ? new \stdClass() : $this->project, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false || file_put_contents($this->projectPath, $json . "\n") === false) {
            $this->problems[] = "Could not write {$this->projectPath}";
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: string|null} the settings, then what went wrong
     */
    private static function read(string $path): array
    {
        if (!is_file($path)) {
            return [[], null];
        }

        $raw = is_readable($path) ? file_get_contents($path) : false;

        if ($raw === false) {
            return [[], "Could not read {$path}"];
        }

        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            // Named rather than ignored: a typo in a settings file is otherwise a
            // setting that quietly does nothing for the rest of its life.
            return [[], "{$path} is not valid JSON, so it was ignored"];
        }

        return [$decoded, null];
    }

    /**
     * The project's over the person's, one level deep.
     *
     * One level, not recursive: every nested thing in this format is a flat group of
     * scalars, and a deeper merge would be answering a question the format never asks.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $over): array
    {
        $merged = $base;

        foreach ($over as $key => $value) {
            $merged[$key] = is_array($value) && !array_is_list($value) && isset($base[$key]) && is_array($base[$key])
                ? [...$base[$key], ...$value]
                : $value;
        }

        return $merged;
    }
}

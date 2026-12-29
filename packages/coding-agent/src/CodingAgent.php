<?php

declare(strict_types=1);

namespace Pig\CodingAgent;

use Closure;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Agent\AgentTool;
use Pig\Agent\ThinkingLevel;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Model;
use Pig\Ai\Models;
use Pig\Ai\SystemMessage;
use Pig\Ai\Tool;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\Transcript;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\RegisteredTool;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Extensions\ExtensionError;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\BashExecutionMessage;
use Pig\CodingAgent\Session\BranchSummaryEntry;
use Pig\CodingAgent\Session\CompactionEntry;
use Pig\CodingAgent\Session\CustomMessage;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Prompt\ContextFile;
use Pig\CodingAgent\Prompt\ContextFiles;
use Pig\CodingAgent\Prompt\Skill;
use Pig\CodingAgent\Memory\MemoryPaths;
use Pig\CodingAgent\Memory\MemoryPrompt;
use Pig\CodingAgent\Packages\PackageManager;
use Pig\CodingAgent\Packages\PathMetadata;
use Pig\CodingAgent\Packages\ResolvedPaths;
use Pig\CodingAgent\Packages\ResolvedResource;
use Pig\CodingAgent\Prompt\SystemPromptFiles;
use Pig\CodingAgent\Prompt\Skills;
use Pig\CodingAgent\Theme\Themes;
use Pig\CodingAgent\Prompt\SlashCommands;
use Pig\CodingAgent\Tools\Shell;
use Pig\CodingAgent\Tools\ToolSelection;
use Pig\CodingAgent\Tools\ToolLoadout;
use Pig\CodingAgent\Tools\ToolSet;
use Throwable;

/**
 * Putting the pieces together: a model, a set of tools, and a prompt built for them.
 *
 * The assembly is the only thing here. `Agent` already runs the conversation and
 * `AgentLoop` already runs the turns; what was missing was the part that knows a coding
 * agent needs the working directory in three places at once — in the tools, so they act
 * on the right files; in the prompt, so the model knows where it is; and in the context
 * file lookup, so a project's own instructions are found.
 */
final class CodingAgent
{
    /**
     * What a session opens on when nothing names a model: not `--model`, not the settings.
     * Upstream's Anthropic default, as `ModelResolver::DEFAULT_MODEL_PER_PROVIDER` has it. It was
     * `claude-sonnet-4-5` until models.dev dropped that model from `anthropic`, after which a
     * fresh session resolved to `cloudflare-ai-gateway/claude-sonnet-4-5`. For a while the code
     * said `gemini-3.8-flash` on `antigravity`, a provider that only exists once an extension has
     * loaded and is the extension's default to make, not the core's.
     */
    public const string DEFAULT_MODEL = 'claude-opus-5-5';

    /** Upstream's `DEFAULT_THINKING_LEVEL` (`core/defaults.ts`): what a session opens on when nothing says otherwise. */
    public const ThinkingLevel DEFAULT_THINKING_LEVEL = ThinkingLevel::Medium;

    /**
     * An agent ready to be prompted.
     *
     * @param list<string>           $tools        tool names, as ToolSet knows them
     * @param Closure(string): ?string|null $getApiKey asked per turn, so an expiring token can
     *                                             be renewed between them — `Auth::apiKey()`
     * @param list<ContextFile>|null $contextFiles discovered from $cwd when not given
     * @param list<Skill>            $skills       what the model may reach for
     * @param ExtensionRunner|null        $extensionRunner        wrapped around the tools, and given the
     *                                             context on its way to the model
     * @param CustomToolSet|null     $customTools  tools loaded from disk, offered to the
     *                                             model alongside the built-in ones
     */
    public static function create(
        Model $model,
        string $cwd,
        array $tools = ToolSet::CODING,
        ?string $apiKey = null,
        ?Closure $getApiKey = null,
        ?string $systemPrompt = null,
        ?string $appendSystemPrompt = null,
        ?array $contextFiles = null,
        ThinkingLevel $thinking = ThinkingLevel::Off,
        array $skills = [],
        ?ExtensionRunner $extensionRunner = null,
        ?CustomToolSet $customTools = null,
    ): Agent {
        $agent = new Agent(new AgentOptions(
            // Nothing passed means nothing decided here: a null key reaches `Stream`, which
            // reads the environment itself. There used to be a second reader of the
            // environment in this file, and having two was the whole problem — it named
            // `ANTHROPIC_API_KEY` where `Stream::envApiKey()` prefers `ANTHROPIC_OAUTH_TOKEN`,
            // so which of the two variables won depended on which door you came in by.
            apiKey: $apiKey,
            // Asked again on every turn, because a token expires mid-conversation and the
            // one that answers is not always the one this started with. `Auth::apiKey()` is
            // what `bin/pig` passes; nothing passed means the key is whatever it was.
            getApiKey: $getApiKey,
            convertToLlm: self::toLlm(...),
            // The `context` event. It runs here rather than in `toLlm` because a hook
            // edits the conversation the agent keeps, not the wire format it becomes:
            // a hook that wants to drop a message should not have to know what an
            // Anthropic content block looks like.
            transformContext: $extensionRunner === null
                ? null
                : static fn (array $messages): array => $extensionRunner->emitContext($messages),
        ));

        $agent->setModel($model);

        // Custom tools go in beside the built-in ones and are then wrapped with them, so
        // a `tool_call` hook guards a tool somebody wrote exactly as it guards `bash`.
        // The built-ins come first: they are what the system prompt lists in that order.
        $agent->setThinkingLevel($thinking);
        $loadout = new ToolLoadout(
            $agent,
            $cwd,
            $tools,
            $customTools ?? new CustomToolSet(),
            $extensionRunner ?? new ExtensionRunner(),
            $contextFiles,
            $skills,
            $systemPrompt,
            $appendSystemPrompt,
        );
        $loadout->apply();

        // The prompt and the tools as the transcript's leading system message — upstream's agent
        // seeds one from `initialState.systemPrompt` and `tools` (`createInitialSystemMessage()`),
        // here with the prompt as its sections so that a later change can replace one of them. An
        // agent driven through an `AgentSession` starts from an empty transcript instead (see
        // `session()`): the session writes the prompt in itself, as the first entry of its file.
        $agent->replaceMessages([new SystemMessage(
            '',
            $loadout->systemPromptSections(),
            array_map(static fn (AgentTool $tool): Tool => Transcript::toToolDeclaration($tool->definition()), $agent->tools()) ?: null,
            null,
            0,
        )]);

        return $agent;
    }

    /**
     * A whole session, assembled the way `bin/pig` assembles one.
     *
     * Upstream's `createAgentSession()`, and the reason it is here rather than left in `bin/pig` is
     * the reason `Cli\Arguments`, `Cli\ModelList` and `Cli\SignIn` are classes: **a script that
     * ends in `exit()` cannot be called twice, so none of this had a test.** Two hundred lines of
     * resolution order — which of `--model`, the settings and the built-in default
     * wins, when a thinking level gets clamped, which session file `--continue` picks, what happens
     * to a broken hook — were only ever exercised by running pig and looking.
     *
     * `create()` above builds the `Agent`. This builds everything around it: the model, the store,
     * the hooks, the custom tools, the prompt's inputs, and the `AgentSession` that holds them.
     *
     * What stays with the caller, and why:
     *
     * - **`Auth` and the custom models** arrive built, because `--list-models` prints the registry
     *   and exits, and it has to see a model somebody just declared without a session file being
     *   created on the way past.
     * - **The session picker**, which draws a list on a terminal. `$resume` is the chosen path
     *   or the manager already opened to find its working directory.
     * - **The theme**, which nothing below the UI has an opinion about.
     * - **Printing.** Nothing here writes to a stream; warnings come back in the result and
     *   anything fatal throws, which is what makes the whole thing testable.
     *
     * @param string|null $model    what `--model` said, or null for the settings
     * @param string|null $thinking what `--thinking` said, which beats a `:level` on the model
     * @param SessionManager|string|null $resume   the chosen session or its path
     * @param string|null $apiKey   a key for this run only, never written down
     * @param list<string>|null $tools which tools the model gets — `ToolSet` names, custom tools'
     *        names, or patterns with `*` in them (`ToolSelection`). Null means the default set —
     *        upstream's four built-ins plus every custom tool — and `--read-only` swaps the
     *        built-ins for the read-only four rather than narrowing this one. An MCP tool is kept
     *        unless an entry starts with `mcp__`, as upstream keeps it.
     * @param list<string>|null $excludeTools names or patterns to take away, after `$tools`, MCP
     *        tools included — upstream's `--exclude-tools`
     * @param 'all'|'builtin'|null $noTools upstream's `noTools`, for when `$tools` names no set:
     *        `all` starts with no tool at all (`--no-tools`), MCP's included; `builtin` without the
     *        built-ins but with every custom and extension tool (`--no-builtin-tools`). A `$tools`
     *        of only `+name`/`-name` entries then changes an empty default rather than the four
     * @param bool $withPromptTemplates false is upstream's `--no-prompt-templates`: no prompt
     *        template is looked for, the packages' included; an extension's still arrive
     * @param bool $withContextFiles false is upstream's `--no-context-files`: no `AGENTS.md`,
     *        `CLAUDE.md` or their siblings are read into the prompt
     * @param list<string> $skillPaths upstream's `--skill`: skill files or directories, absolute
     * @param list<string> $promptTemplatePaths upstream's `--prompt-template`, the same for templates
     * @param list<string> $disabledExtensions bundled extensions not to load this run, by their
     *        directory name — `pig-mcp` for `--no-mcp`
     * @param array<string, string> $flags every option the command line carried, for the ones an
     *        extension declared with `registerFlag()` — `bin/pig` hands over the lot and
     *        `ExtensionApi::applyFlags()` keeps what was declared
     * @param array{0: list<LoadedExtension>, 1: list<ExtensionError>}|null $preloadedExtensions
     *        what `ExtensionLoader::load()` already answered, when the caller had to load them
     *        before this — `bin/pig` does, so `--list-models` can show a provider an extension
     *        brings. A factory run twice is an MCP server connected twice, so the one load is
     *        handed in rather than repeated.
     * @param list<string>|null $models what `--models` said, already split on commas: the patterns
     *        this session is narrowed to, whose first entry is what it opens on
     * @param bool $projectTrusted whether `<cwd>/.pig/` may be loaded — `ProjectTrust::resolve()`'s
     *        answer, decided by the caller because deciding it may need a screen. False keeps the
     *        project's hooks, tools, extensions, skills, prompt templates, themes, `.agents/skills`
     *        and `SYSTEM.md` / `APPEND_SYSTEM.md` out and says so in a warning.
     * @param string|null $systemPrompt upstream's `systemPrompt` option (`--system-prompt`): replaces
     *        the default prompt — text, or a file to read when one exists at that path. Null
     *        discovers `.pig/SYSTEM.md` (trusted), then `<agent-dir>/SYSTEM.md`.
     * @param list<string>|null $appendSystemPrompt upstream's `appendSystemPrompt` option
     *        (`--append-system-prompt`, repeatable): each text or a file, joined by blank lines and
     *        added after the prompt. Null discovers `APPEND_SYSTEM.md` the same way.
     * @param ResolvedPaths|null $packageResources what `PackageManager::resolve()` gave, the `-e`
     *        packages' (scope `temporary`) included; the settings' and the directories' own are
     *        resolved here (`resolveLocalResources()`)
     * @param string|null $provider upstream's `--provider`: the provider `$model` is looked up in
     *        (`resolveCliModel()`'s `cliProvider`). Requires `$model`.
     * @param string|null $sessionId upstream's `--session-id` for a new session: its id instead of
     *        a fresh one — the in-memory session's when `$save` is false. Ignored when `$resume`
     *        opens a file, which is the caller's existing match.
     * @param string|null $cwdOverride upstream's `SessionManager.open(…, cwdOverride)`: for a
     *        `$resume` whose stored working directory has gone, the one carried on in instead —
     *        `$cwd`, after somebody said yes to `SessionCwd::prompt()`.
     * @param bool $incognito pig's `--incognito`: a private session (`AgentSession::goIncognito()`),
     *        which is never written down — `$save` is false whatever was passed
     *
     * @throws CodingAgentError with a sentence worth showing as-is
     */
    public static function session(
        string $cwd,
        Settings $settings,
        Auth $auth,
        ?string $model = null,
        ?string $thinking = null,
        ?string $apiKey = null,
        SessionManager|string|null $resume = null,
        bool $continue = false,
        bool $save = true,
        bool $readOnly = false,
        bool $withSkills = true,
        bool $withExtensions = true,
        ?string $skillsDir = null,
        ?array $tools = null,
        ?array $models = null,
        ?array $extensionPaths = null,
        bool $projectTrusted = true,
        ?array $excludeTools = null,
        array $disabledExtensions = [],
        array $flags = [],
        ?array $preloadedExtensions = null,
        ?ResolvedPaths $packageResources = null,
        ?string $noTools = null,
        bool $withPromptTemplates = true,
        bool $withContextFiles = true,
        array $skillPaths = [],
        array $promptTemplatePaths = [],
        ?string $systemPrompt = null,
        ?array $appendSystemPrompt = null,
        ?string $provider = null,
        ?string $sessionId = null,
        ?string $cwdOverride = null,
        bool $incognito = false,
        ?array $reloadBuiltinPaths = null,
        array $reloadExcludedPackages = [],
        ?string $serviceTier = null,
    ): StartedSession {
        $warnings = [];
        $save = $save && !$incognito;

        // Said once, up front, where the loaders below each quietly leave the project's root out.
        // Upstream's sentence: a project whose hooks are not running must say so, or a guard
        // somebody wrote looks broken rather than switched off.
        if (!$projectTrusted && ProjectTrust::hasResources($cwd)) {
            $warnings[] = ProjectTrust::warning();
        }

        // Before the extensions load, so a factory that reads `getSettings()` at load gets them;
        // the flags come after, because which flags exist is only known once they have loaded.
        ExtensionApi::useSettings($settings);

        // Hooks and tool files were merged into extensions, as upstream merged them: a hook file
        // loads unchanged from an extensions folder and a tool file is a few lines from one, so
        // each is said where to go rather than loaded from where it is — a folder read quietly
        // would be one nobody ever moves.
        if (($legacy = ExtensionLoader::legacyFiles($cwd, $settings->get('hooks'), $settings->get('customTools'))) !== []) {
            throw new CodingAgentError(implode("\n", $legacy));
        }

        $cliExtensions = $extensionPaths ?? [];
        [$loadedExtensions, $extensionProblems] = match (true) {
            // A preloaded set first: under `--no-extensions` it is what `-e` named, which still loads.
            $preloadedExtensions !== null => $preloadedExtensions,
            !$withExtensions => [[], []],
            default => ExtensionLoader::load(
                $cwd,
                $settings->extensionResources($cwd),
                $cliExtensions,
                auth: $auth,
                projectTrusted: $projectTrusted,
                disabled: array_values(array_unique([...$disabledExtensions, ...$settings->disabledExtensions()])),
                packageExtensions: static fn (): array => $packageResources?->enabledResources('extensions') ?? [],
                // A Docker or SSH account's: only what the admin let such accounts have.
                only: \Pig\CodingAgent\Tools\ToolSet::operations() !== null ? Settings::sandboxExtensions() : null,
            ),
        };

        ExtensionApi::applyFlags($flags);

        foreach ($extensionProblems as $problem) {
            $warnings[] = "extension {$problem->toText()}";
        }

        // `--models sonnet:high,'anthropic/*'` narrows the session, which is what upstream's
        // `--models` means. Resolved against the models a key reaches, because a scope holding
        // one that cannot be spoken to is a scope ctrl+p walks into and fails on.
        // Upstream's `parsed.models ?? settingsManager.getEnabledModels()`: the setting is the scope
        // for a session nobody typed one for.
        // The built-in providers' saved catalogs before any model is resolved: a newer one from the
        // catalog server over the shipped models, and OpenRouter's list for the key, which "replaces
        // the OpenRouter catalog, including offline". The network half is the background refresh's.
        ModelRefresh::refresh($auth, \Pig\Ai\Models::builtinProviders(), allowNetwork: false);

        $models ??= $settings->enabledModels();
        [$scope, $scopeWarnings] = $models === null || $models === []
            ? [[], []]
            : ModelResolver::scope($models, $auth->availableModels());

        foreach ($scopeWarnings as $problem) {
            $warnings[] = $problem;
        }

        // Upstream's `buildSessionOptions()` diagnostic, word for word.
        if ($provider !== null && $model === null) {
            throw new CodingAgentError("--provider requires --model (for example: --provider {$provider} --model <pattern>)");
        }

        if ($model !== null) {
            // Upstream's `resolveCliModel()`, with `--provider` when one was given. Every model is
            // looked at, credentials only choose between providers offering the match (#10160),
            // and a `provider/id` the provider does not list is a custom model id on it.
            [$choice, $error] = ModelResolver::cli(
                $provider,
                $model,
                $thinking === null ? null : ThinkingLevel::tryFrom($thinking),
                $apiKey !== null && $apiKey !== '',
                Models::all(),
                $auth->hasKeyFor(...),
            );

            if ($choice === null) {
                throw new CodingAgentError($error ?? "Model \"{$model}\" not found. Use --list-models to see available models.");
            }
        } elseif ($scope !== []) {
            // The first of the scope is what the session opens on, which is upstream's rule and
            // sits exactly here in the order: below `--model`, which is somebody naming one
            // model, and above the settings. A resumed conversation still wins over both —
            // `restoreSettings()` below puts the file's model back unless `--model` was typed.
            //
            // Unless the remembered default is in the scope: upstream opens on that one, so
            // `enabledModels` narrows ctrl+p without overruling the model chosen last time.
            $savedId = $settings->defaultModel();
            $savedProvider = $settings->defaultProvider();
            $choice = $scope[0];

            foreach ($scope as $scoped) {
                if ($savedId !== null && $scoped->model->id === $savedId && ($savedProvider === null || $scoped->model->provider === $savedProvider)) {
                    $choice = $scoped;

                    break;
                }
            }
        } else {
            // Upstream's order: what was typed, then what was chosen last time, then the built-in
            // default. No environment variable names a model: upstream's `PI_MODEL` / `PI_PROVIDER`
            // are what its bash tool *tells* a command (`SessionEnvironment`), never read back — a
            // pig started from inside another's command would otherwise open on the outer model.
            $wanted = $settings->defaultModel() ?? self::DEFAULT_MODEL;

            // Provider precedence:
            // 1) Explicit in the model name (e.g. `antigravity/gemini-3.8-flash`)
            // 2) Stored defaultProvider in settings (when using stored defaultModel)
            $provider = $settings->defaultProvider();

            if ($provider !== null && !str_contains($wanted, '/')) {
                $choice = ModelResolver::parse($provider . '/' . $wanted) ?? ModelResolver::parse($wanted);
            } else {
                $choice = ModelResolver::parse($wanted);
            }

            if ($choice === null) {
                throw new CodingAgentError("No model matches '{$wanted}'. Try --list-models for the list.");
            }
        }

        if ($choice->warning !== null) {
            $warnings[] = $choice->warning;
        }

        $chosen = $choice->model;

        // After the model, because the provider a runtime key belongs to is that model's. An empty
        // value is refused rather than stored: it would beat the environment and then fail as a
        // missing key, which is the least informative way this could go wrong.
        if ($apiKey !== null) {
            if ($apiKey === '') {
                throw new CodingAgentError('--api-key needs a key after it.');
            }

            // Upstream's check, and its sentence: a runtime key belongs to the provider of a model
            // somebody chose, not to whichever default this run happened to fall back on.
            if ($model === null && $scope === []) {
                throw new CodingAgentError('--api-key requires a model to be specified via --model, --provider/--model, or --models');
            }

            $auth->setRuntimeApiKey($chosen->provider, $apiKey);
        }

        // `--thinking` alone: upstream's `PI_REASONING_LEVEL` is set for a bash command, not read.
        $thinkingArg = $thinking;

        // Upstream's order: what was typed, the pattern's own `:level`, the model's own
        // `modelThinkingLevels` entry, `defaultThinkingLevel`, then `DEFAULT_THINKING_LEVEL`
        // (medium) — clamped below, so a model that cannot reason still opens on off. (A resumed conversation's
        // recorded level beats all but the first, in `restoreSettings()`.)
        $level = $thinkingArg !== null
            ? ThinkingLevel::tryFrom($thinkingArg) ?? ThinkingLevel::Off
            : ($choice->explicitThinking
                ? $choice->thinking
                : ($settings->modelThinkingLevel($chosen->provider, $chosen->id) ?? $settings->defaultThinkingLevel() ?? self::DEFAULT_THINKING_LEVEL));

        // Clamped rather than refused: a model that cannot reason and a request that asks it to is
        // a request the provider rejects, and nobody typing `--thinking high` meant to be told no.
        $level = ThinkingLevel::clampedFor($chosen, $level);

        // Loaded here rather than left to the prompt builder, so a banner and the system prompt
        // cannot disagree about what was picked up.
        // Before anything can run a command. Static for `Models::register()`'s reason, which
        // `Shell::useShellPath()` states: `bash`, `!command` and a hook all reach one shell.
        Shell::useShellPath($settings->shellPath());

        [$contextFiles, $contextWarnings] = $withContextFiles ? ContextFiles::loadWithWarnings($cwd) : [[], []];

        foreach ($contextWarnings as $problem) {
            $warnings[] = $problem;
        }

        Timings::time('contextFiles');

        // Upstream's `DefaultResourceLoader.reload()`: `SYSTEM.md` and `APPEND_SYSTEM.md`, the
        // project's (trusted) over the agent directory's, unless the run named its own.
        $promptFiles = SystemPromptFiles::load($cwd, Config::home(), $projectTrusted, $systemPrompt, $appendSystemPrompt);

        foreach ($promptFiles->warnings as $problem) {
            $warnings[] = $problem;
        }

        $resources = self::resources($cwd, $settings, $projectTrusted, $packageResources, $withSkills, $withPromptTemplates, [...$skillPaths, ...($skillsDir === null ? [] : [$skillsDir])], $promptTemplatePaths);
        $skills = $resources['skills'];
        $fileCommands = $resources['fileCommands'];

        foreach ($resources['warnings'] as $problem) {
            $warnings[] = $problem;
        }

        Timings::time('packages');

        // Before the agent as well as before any UI, because the hooks are handed the session file
        // and the agent is handed the hooks.
        $store = $save ? self::store($cwd, $resume, $continue, $sessionId, $cwdOverride) : null;
        // A private session can still start from one that was written down: its `/resume` of another
        // project's conversation is rebuilt here for that directory, and reads the file without
        // writing to it. (`--no-session` ignores a resume path instead, as it always has.)
        $readFrom = $incognito && $resume !== null ? self::store($cwd, $resume, false, null, $cwdOverride) : null;
        $resumed = $store !== null ? $resume !== null || $continue : $readFrom !== null;
        Timings::time('session');

        $extensionRunner = new ExtensionRunner($loadedExtensions, $cwd, $store);
        Timings::time('extensions');

        // The built-in names are handed in so a tool that would shadow `bash` is named rather than
        // quietly replacing it.
        //
        // **Four by default, which is upstream's set and not every tool pig has.** `grep`, `find`
        // and `ls` are ported and available by name through `--tools`; they are not on by default
        // because a model with seven tools spends more of every turn deciding between them, and
        // searching through `bash` with `rg` is what the prompt already tells it to do. pig is a
        // minimal agent: see the rule at the top of this file.
        //
        // `defaultTools` changes the four (upstream's `getDefaultTools() ?? DEFAULT_TOOL_NAMES`), and a
        // `--tools` of only `+name`/`-name` entries changes whatever the default was rather than
        // naming the whole set. A custom tool is active on registration unless it was registered
        // with `defaultActive: false` (codemode is); naming one of those — by `--tools`, a plain
        // `defaultTools` entry or a `+name` — activates it, as upstream's `initialActiveToolNames`
        // and `allowedTools` do, and a `-name` takes any custom tool away.
        if ($tools !== null && ($toolListError = Settings::toolListError($tools)) !== null) {
            throw new CodingAgentError("Invalid tools option: {$toolListError}");
        }

        // File transcripts already have grep. Only local SQLite sessions need a
        // reader. ToolLoadout withdraws it as soon as memory is turned off.
        $coding = ToolSet::CODING;
        $known = ToolSet::builtinNames($store !== null && !$incognito);
        if (in_array('session_search', $known, true)) {
            $coding[] = 'session_search';
        }
        $defaultTools = $noTools !== null ? [] : $settings->defaultTools($coding);
        $modifiers = $tools !== null && array_filter($tools, Settings::isToolModifier(...)) !== [] ? $tools : null;
        // Upstream's `usesDefaultTools: (options.tools === undefined || toolModifiers !== undefined) && !options.noTools`.
        $usesDefaultTools = ($tools === null || $modifiers !== null) && $noTools === null;

        if ($modifiers !== null) {
            $defaultTools = Settings::applyToolModifiers($defaultTools ?? $coding, $modifiers);
            $tools = null;

            // Upstream's `allowedToolNames`: under `all`, what the modifiers selected is the whole set.
            if ($noTools === 'all') {
                $tools = $defaultTools;
            }
        } elseif ($tools === null && $noTools === 'all') {
            $tools = [];
        }

        $selection = $tools === null ? null : new ToolSelection($tools);
        $excluded = $excludeTools === null ? null : new ToolSelection($excludeTools);
        $builtIn = $readOnly ? ToolSet::READ_ONLY : $coding;
        // What the run named, for the custom tools registered inactive (`ToolLoadout::useNamed()`).
        $named = null;

        if ($selection !== null) {
            // `--tools` names the whole set: the built-ins it matches, in `ToolSet::ALL`'s order.
            $builtIn = array_values(array_filter($known, $selection->allows(...)));
            // Upstream's `allowedTools(toolName)`: matched by name or pattern, not merely kept —
            // an MCP tool `allows()` keeps without an `mcp__` entry is not named.
            $named = $selection->matches(...);
        } elseif ($defaultTools !== null && (!$readOnly || $noTools !== null)) {
            $builtIn = array_values(array_filter($known, static fn (string $name): bool => in_array($name, $defaultTools, true)));
            // Upstream's `initialActiveToolNames`: the resolved list, `+name` modifiers applied.
            $named = static fn (string $name): bool => in_array($name, $defaultTools, true);
        }

        // The custom tools a `defaultTools` or `--tools` modifier took out by name.
        $removedByDefault = [];

        if ($defaultTools !== null && $selection === null) {
            foreach ([...($settings->defaultToolEntries() ?? []), ...($modifiers ?? [])] as $entry) {
                $name = substr($entry, 1);

                if ($entry[0] === '-' && !in_array($name, $defaultTools, true) && !in_array($name, $known, true)) {
                    $removedByDefault[] = $name;
                }
            }
        }

        if ($excluded !== null) {
            $builtIn = array_values(array_filter($builtIn, static fn (string $name): bool => !$excluded->matches($name)));
        }

        $loadedTools = [];

        foreach ($loadedExtensions as $ext) {
            foreach ($ext->api->tools() as $tool) {
                $loadedTools[] = new RegisteredTool($ext->path, $ext->resolved, $tool, $ext->sourceInfo);
            }
        }

        Timings::time('customTools');
        $customTools = new CustomToolSet($loadedTools);

        foreach ($loadedExtensions as $ext) {
            $customTools->adopt($ext);
        }

        // The same two filters over the custom tools, now and every time an extension changes its
        // list — an MCP server's tools arrive after startup, and `--exclude-tools 'mcp__gh__*'`
        // has to reach them then. The filter is kept on the set so `onChange()` need not know.
        if ($selection !== null || $excluded !== null || $removedByDefault !== []) {
            // A `--tools` entry that names nothing anywhere is a typo, and saying so is what
            // stops `--tools raed` from quietly starting with no tools. Read before the filter is
            // applied, or the list would be what the typo left.
            $available = [...$known, ...$customTools->names()];

            $customTools->keep(static fn (string $name): bool
                => ($selection === null || $selection->allows($name))
                    && ($excluded === null || !$excluded->matches($name))
                    && !in_array($name, $removedByDefault, true));

            foreach ($selection?->unmatched($available) ?? [] as $entry) {
                throw new CodingAgentError(
                    "No tool called '{$entry}'. There is " . implode(', ', $available) . '.',
                );
            }
        }

        $agent = self::create(
            $chosen,
            $cwd,
            $builtIn,
            // Asked per turn rather than resolved once, because an OAuth token expires
            // mid-conversation and `Auth` renews it on the way past.
            getApiKey: $auth->apiKey(...),
            systemPrompt: $promptFiles->custom(),
            appendSystemPrompt: $promptFiles->appended(),
            contextFiles: $contextFiles,
            thinking: $level,
            skills: $skills,
            extensionRunner: $extensionRunner,
            customTools: $customTools,
        );
        Timings::time('agent');

        // A tool that arrives after startup — an MCP server connecting — reaches the model the
        // same way the ones at startup did: beside the built-ins, wrapped with the hooks, and
        // activated on registration as upstream's `_refreshToolRegistry()` does (`refresh()`).
        $loadout = new ToolLoadout($agent, $cwd, $builtIn, $customTools, $extensionRunner, $contextFiles, $skills, $promptFiles->custom(), $promptFiles->appended());
        $loadout->useNamed($named);
        $loadout->useAllowlist($selection === null ? null : $selection->matches(...));
        $loadout->useToolExposure($settings->toolExposure());
        if ($settings->memoryEnabled() && !$incognito && !MemoryPaths::isDisabledByEnv() && ToolSet::operations() === null) {
            $loadout->useMemory(static fn (array $activeTools): ?string => MemoryPrompt::build($cwd, $activeTools));
        }
        $customTools->onChange(static fn () => $loadout->refresh());
        $loadout->apply();

        // Upstream's `createAgentSession()` starts the agent with `systemPrompt: ""` and `tools: []`
        // and lets the session declare both: its first prompt carries the whole prompt as a system
        // message, which the session file records as its first entry. `create()`'s seeded leading
        // message would be in the transcript and never in the file, so it is taken out here.
        $agent->replaceMessages([]);

        try {
            $session = new AgentSession(
                $agent,
                $cwd,
                $store,
                $settings,
                $extensionRunner,
                $fileCommands,
                $scope,
                auth: $auth,
                loadout: $loadout,
                projectTrusted: $projectTrusted,
                // Upstream's `SessionManager.inMemory(cwd, { id: parsed.sessionId })` for `--no-session`.
                sessionId: $store === null ? $sessionId : null,
                usesDefaultTools: $usesDefaultTools,
                defaultToolModifiers: $modifiers ?? [],
                incognito: $incognito,
                serviceTier: $serviceTier,
            );
        } catch (\Pig\Agent\AgentError $error) {
            // A private session whose temporary directory could not be made: said, not crashed on.
            throw new CodingAgentError($error->getMessage());
        }

        // A caller that supplied a preloaded set without a discovery plan may reload that set,
        // not discover extensions it never allowed. The CLI supplies its original builtin plan.
        $explicitPreload = $preloadedExtensions !== null && $reloadBuiltinPaths === null;
        $session->setReloadPlan(new \Pig\CodingAgent\Extensions\ReloadPlan(
            $cwd, $settings, $auth, $projectTrusted,
            discoverExtensions: $withExtensions && !$explicitPreload,
            cliPaths: $explicitPreload
                ? array_map(static function (LoadedExtension $extension): ResolvedResource {
                    $info = $extension->sourceInfo;
                    return new ResolvedResource($extension->path, true, new PathMetadata(
                        $info['source'], $info['scope'], $info['origin'], $info['baseDir'] ?? null,
                        changelogPath: $info['changelogPath'] ?? null,
                    ));
                }, $loadedExtensions)
                : ($withExtensions || $preloadedExtensions !== null ? $cliExtensions : []),
            disabled: array_values(array_unique([...$disabledExtensions, ...$settings->disabledExtensions()])),
            builtins: $reloadBuiltinPaths ?? [],
            only: ToolSet::operations() !== null ? Settings::sandboxExtensions() : null,
            withContextFiles: $withContextFiles,
            withSkills: $withSkills,
            withPromptTemplates: $withPromptTemplates,
            skillPaths: [...$skillPaths, ...($skillsDir === null ? [] : [$skillsDir])],
            promptPaths: $promptTemplatePaths,
            initialPackages: $packageResources,
            resolvePackages: $reloadBuiltinPaths !== null && $packageResources !== null,
            excludedPackages: $reloadExcludedPackages,
            flags: $flags,
        ));

        // What the hooks and the custom tools are told about the session is wired by the mode, not
        // here: the interactive one is what has a screen to draw a dialog on, and upstream says the
        // same — each mode provides its own UI.
        if ($resumed && $store !== null) {
            $session->restore($store->messages());

            // And what it was being talked on. `--model` beats the file: that is somebody saying
            // what they want now, where the file says what was true last time.
            $session->restoreSettings(modelWasAskedFor: $model !== null);
        } elseif ($readFrom !== null) {
            $session->restore($readFrom->messages());
        } elseif ($store !== null) {
            // Upstream's two lines, and they were missing here: *"Save initial model and thinking
            // level for new sessions so they can be restored on resume."*
            //
            // The model survived without them by luck — `SessionManager::settings()` falls back to
            // the provider and model on the last assistant message — but **the thinking level has
            // no such fallback**, so a conversation had on `--thinking high` came back on `off`
            // after `--continue`, quietly, and on a reasoning model that changes the answers. See
            // docs/dev/traps/session.md.
            //
            // It costs no file for a session nobody had: `append()` holds everything before the
            // first assistant message in memory and flushes it in front once the conversation is
            // worth keeping, so pig already had the mechanism that makes recording this up front
            // safe — it just never made the record.
            $store->appendModelChange($chosen->provider, $chosen->id);
            $store->appendThinkingLevelChange($level->value);
        }

        return new StartedSession(
            $session,
            $chosen,
            $level,
            $contextFiles,
            $skills,
            $fileCommands,
            $extensionRunner,
            $customTools,
            $store,
            $warnings,
            $resumed,
            extensions: $loadedExtensions,
        );
    }

    /**
     * The skills, prompt templates and themes a session loads — the resource half of upstream's
     * `DefaultResourceLoader.reload()`, for `session()` and for `/reload`.
     *
     * In upstream's order: an `-e` package's first, then what the settings and the conventional
     * directories give (`PackageManager::resolveLocalResources()`, project before user), then the
     * configured packages', then `--skill` / `--prompt-template` — and the first of a name wins.
     * `$withSkills` / `$withPromptTemplates` false (`--no-skills`, `--no-prompt-templates`) drop
     * all but the first and the last, as upstream's `noSkills` keeps `cliEnabledSkills` and
     * `additionalSkillPaths`. The themes go to `Themes::setResolvedThemeResources()`; `--no-themes` is
     * the theme loader's own switch.
     *
     * @param ResolvedPaths|null $packageResources `PackageManager::resolve()`'s, the `-e` packages'
     *        (scope `temporary`) included
     * @param list<string> $skillPaths upstream's `additionalSkillPaths`
     * @param list<string> $promptTemplatePaths upstream's `additionalPromptTemplatePaths`, absolute
     * @return array{skills: list<Skill>, skillWarnings: list<\Pig\CodingAgent\Prompt\SkillWarning>, fileCommands: list<\Pig\CodingAgent\Prompt\PromptTemplate>, promptWarnings: list<string>, warnings: list<string>}
     *         `warnings` is the skill and prompt-template warnings as `session()` reports them
     */
    public static function resources(
        string $cwd,
        Settings $settings,
        bool $projectTrusted,
        ?ResolvedPaths $packageResources = null,
        bool $withSkills = true,
        bool $withPromptTemplates = true,
        array $skillPaths = [],
        array $promptTemplatePaths = [],
    ): array {
        $warnings = [];
        $local = (new PackageManager($cwd, $settings))->resolveLocalResources($projectTrusted);
        $ordered = static fn (string $type, bool $all): array => ResolvedPaths::forSession($local, $packageResources, $type, $all);

        [$skills, $skillWarnings] = Skills::fromResources($ordered('skills', $withSkills));
        $skillPaths = array_values(array_filter($skillPaths, static fn (string $path): bool => $path !== ''));

        if ($skillPaths !== []) {
            // After everything else; a missing one is `skill path does not exist`, said by `fromPaths()`.
            [$skills, $skillWarnings] = self::firstByName($skills, $skillWarnings, Skills::fromPaths($skillPaths, $cwd));
        }

        Timings::time('skills');

        foreach ($skillWarnings as $warning) {
            $warnings[] = "skill {$warning->path}: {$warning->message}";
        }

        [$fileCommands, $promptWarnings] = SlashCommands::fromResources($ordered('prompts', $withPromptTemplates));

        if ($promptTemplatePaths !== []) {
            foreach ($promptTemplatePaths as $path) {
                if (!file_exists($path)) {
                    $warnings[] = "Prompt template path does not exist: {$path}";
                }
            }

            [$cliPrompts, $cliPromptWarnings] = SlashCommands::fromPaths($promptTemplatePaths);
            $taken = [];

            foreach ($fileCommands as $command) {
                $taken[$command->name] = $command;
            }

            foreach ($cliPrompts as $command) {
                if (isset($taken[$command->name])) {
                    $promptWarnings[] = "{$command->path}: name \"/{$command->name}\" collision: {$taken[$command->name]->path} is loaded and this one is skipped";

                    continue;
                }

                $fileCommands[] = $taken[$command->name] = $command;
            }

            $promptWarnings = [...$promptWarnings, ...$cliPromptWarnings];
        }

        $promptWarnings = array_map(static fn (string $warning): string => "prompt template {$warning}", $promptWarnings);
        $warnings = [...$warnings, ...$promptWarnings];

        Timings::time('slashCommands');

        Themes::setResolvedThemeResources(array_values(array_filter($ordered('themes', true), static fn (ResolvedResource $r): bool => $r->enabled)));

        return ['skills' => $skills, 'skillWarnings' => $skillWarnings, 'fileCommands' => $fileCommands, 'promptWarnings' => $promptWarnings, 'warnings' => $warnings];
    }

    /**
     * $more's skills after $skills, the first of a name kept — upstream's `loadSkills()` over one
     * list, for the `--skill` paths that arrive after the resolved ones.
     *
     * @param list<Skill> $skills
     * @param list<\Pig\CodingAgent\Prompt\SkillWarning> $warnings
     * @param array{0: list<Skill>, 1: list<\Pig\CodingAgent\Prompt\SkillWarning>} $more
     * @return array{0: list<Skill>, 1: list<\Pig\CodingAgent\Prompt\SkillWarning>}
     */
    private static function firstByName(array $skills, array $warnings, array $more): array
    {
        [$extra, $extraWarnings] = $more;
        $byName = [];

        foreach ($skills as $skill) {
            $byName[$skill->name] = $skill;
        }

        foreach ($extra as $skill) {
            if (isset($byName[$skill->name])) {
                if ((realpath($skill->path) ?: $skill->path) !== (realpath($byName[$skill->name]->path) ?: $byName[$skill->name]->path)) {
                    $extraWarnings[] = new \Pig\CodingAgent\Prompt\SkillWarning($skill->path, "name \"{$skill->name}\" collision: {$byName[$skill->name]->path} is loaded and this one is skipped");
                }

                continue;
            }

            $byName[$skill->name] = $skill;
        }

        return [array_values($byName), [...$warnings, ...$extraWarnings]];
    }

    /**
     * The session file this run writes to: one that was asked for, the latest, or a new one.
     *
     * @throws CodingAgentError
     */
    private static function store(string $cwd, SessionManager|string|null $resume, bool $continue, ?string $sessionId = null, ?string $cwdOverride = null): SessionManager
    {
        if ($resume instanceof SessionManager) {
            if ($cwdOverride === null || $cwdOverride === $resume->cwd) {
                return $resume;
            }

            // "Continue here" after the stored directory vanished needs a different readonly cwd.
            $resume = $resume->path;
        }

        if ($resume === null && $continue) {
            $latestPath = SessionManager::latestPathFor($cwd);

            if ($latestPath === null) {
                throw new CodingAgentError("No earlier session in {$cwd}.");
            }

            $resume = $latestPath;
        }

        if ($resume !== null) {
            $found = SessionManager::find($cwd, $resume);

            if ($found !== null) {
                $resume = $found;
            }
        }

        try {
            return $resume === null ? SessionManager::create($cwd, id: $sessionId) : SessionManager::open($resume, $cwdOverride);
        } catch (Throwable $error) {
            // Re-thrown rather than swallowed, and as the sentence it came with: a session file
            // that will not open says why, and the why is the useful half.
            throw new CodingAgentError($error->getMessage(), previous: $error);
        }
    }

    /**
     * The conversation as the model should see it.
     *
     * The agent's own default keeps the three LLM message types and drops everything
     * else, which is right for an app message nobody meant to send. A `!` command is the
     * exception: the whole point of typing one is that its output reaches the model, so
     * it is turned into a user message here. A `!!` command is recorded too, with
     * `excludeFromContext`, and is skipped here — upstream's `convertToLlm()`.
     *
     * A compaction summary is the same shape for a different reason: it stands in for the
     * messages it replaced, so it has to reach the model as something the model reads. A
     * branch summary is the third: it stands in for a branch the model was never shown.
     *
     * Public because it is the whole of what a coding agent adds to the agent's own
     * converter, and the cost of getting it wrong — a summary silently dropped, leaving
     * the model with a conversation that starts nowhere — is not visible from outside.
     *
     * @param list<mixed> $messages
     * @return list<mixed>
     */
    public static function toLlm(array $messages): array
    {
        $converted = [];

        foreach ($messages as $message) {
            // `!!`: in the session, not in the request — upstream's `convertToLlm()` skips it.
            if ($message instanceof BashExecutionMessage && $message->excludeFromContext) {
                continue;
            }

            if ($message instanceof BashExecutionMessage
                || $message instanceof CompactionEntry
                || $message instanceof BranchSummaryEntry
            ) {
                $converted[] = new UserMessage($message->toText(), $message->timestamp);

                continue;
            }

            // A hook's message is the fourth, and the only one whose content may be images
            // as well as text, so it goes through whole rather than through `toText()`. An
            // empty one is dropped: a user message with no content is a request every
            // provider rejects, and a hook that meant to say nothing has said nothing.
            if ($message instanceof CustomMessage) {
                if (!$message->isEmpty()) {
                    $converted[] = new UserMessage($message->content, $message->timestamp);
                }

                continue;
            }

            // System messages pass through: they carry the prompt and the tool declarations
            // (upstream's `convertToLlm()` keeps `system` with the other three LLM roles).
            if ($message instanceof SystemMessage
                || $message instanceof UserMessage
                || $message instanceof AssistantMessage
                || $message instanceof ToolResultMessage
            ) {
                $converted[] = $message;
            }
        }

        return $converted;
    }

    /**
     * A model by id, from the registry.
     *
     * This used to invent the figures around the id — 200k of context, 64k of output,
     * reasoning on — which was fine for one model and wrong for most. `claude-3-haiku`
     * caps output at 4096 and cannot reason at all, so the invented numbers produced a
     * request the provider rejects, from a flag that looked like it had worked.
     *
     * @throws \InvalidArgumentException when there is no such model
     */
    public static function model(string $id): Model
    {
        return Models::get($id) ?? throw new \InvalidArgumentException(
            "No model called '{$id}'. Only Anthropic's models are in the registry so far.",
        );
    }
}

<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Closure;
use Pig\Agent\AgentEndEvent;
use Pig\Agent\AgentError;
use Pig\Agent\AgentEvent;
use Pig\Agent\AgentLoop;
use Pig\Agent\AgentStartEvent;
use Pig\Agent\AgentTool;
use Pig\Agent\AgentToolResult;
use Pig\Agent\MessageEndEvent;
use Pig\Agent\MessageStartEvent;
use Pig\Agent\MessageUpdateEvent;
use Pig\Agent\QueueMode;
use Pig\Agent\ThinkingLevel;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;
use Pig\Agent\TurnStartEvent;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Model;
use Pig\Ai\BuiltinProviders;
use Pig\Ai\Extension\ApiKeyAuth;
use Pig\Ai\Http\HttpClient;
use Pig\Ai\Http\Request;
use Pig\Ai\Models;
use Pig\Ai\Stream;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\UserMessage;
use Pig\Ai\Extension\OauthFlow;
use Pig\Ai\Extension\Provider as ExtensionProvider;
use Pig\Ai\Utils\Oauth\OauthProvider;
use Pig\CodingAgent\Logger;
use Pig\CodingAgent\ModelRefresh;
use Pig\CodingAgent\ModelsRefreshResult;
use Pig\Async\AbortController;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\BugReport;
use Pig\CodingAgent\CrashLog;
use Pig\CodingAgent\CustomModels;
use Pig\CodingAgent\GitUntracked;
use Pig\CodingAgent\Keybindings;
use Pig\CodingAgent\Memory\DreamLock;
use Pig\CodingAgent\Memory\MemoryIndex;
use Pig\CodingAgent\Memory\MemoryPaths;
use Pig\CodingAgent\Memory\MemoryStore;
use Pig\CodingAgent\ProjectTrust;
use Pig\CodingAgent\TrustChoice;
use Pig\CodingAgent\Doctor\Doctor;
use Pig\CodingAgent\Changelog;
use Pig\CodingAgent\Cli\UpdateCheck;
use Pig\CodingAgent\Cli\AuthLogin;
use Pig\CodingAgent\Config;
use Pig\CodingAgent\Cli\SessionList;
use Pig\CodingAgent\ModelChoice;
use Pig\CodingAgent\ModelResolver;
use Pig\CodingAgent\Export\HtmlExport;
use Pig\CodingAgent\Export\JsonlExport;
use Pig\CodingAgent\Export\SecretScan;
use Pig\CodingAgent\Export\SessionShare;
use Pig\CodingAgent\Export\ShareRecords;
use Pig\CodingAgent\Export\MarkdownExport;
use Pig\Tui\Keybindings as TuiKeybindings;
use Pig\Tui\Keys;
use Pig\Tui\Images\TerminalImage;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\EntryRenderOptions;
use Pig\CodingAgent\Extensions\MessageRenderOptions;
use Pig\CodingAgent\Extensions\ExtensionDiscovery;
use Pig\Ai\Extension\ProviderRegistry;
use Pig\CodingAgent\Version;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExternalAgentChoice;
use Pig\CodingAgent\Extensions\ExtensionError;
use Pig\CodingAgent\Extensions\ReloadPlan;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Extensions\Events\SessionShutdownEvent;
use Pig\CodingAgent\Extensions\Events\SessionStartEvent;
use Pig\CodingAgent\Extensions\ExtensionToolContext;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\RegisteredCommand;
use Pig\CodingAgent\Prompt\ContextFile;
use Pig\CodingAgent\Prompt\PromptTemplate;
use Pig\CodingAgent\Prompt\Skill;
use Pig\CodingAgent\Prompt\SkillWarning;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Packages\PackageError;
use Pig\CodingAgent\Packages\PackageManager;
use Pig\CodingAgent\Tools\ToolInstaller;
use Pig\CodingAgent\Tools\ToolSet;
use Pig\Tui\Env;
use Pig\CodingAgent\Session\CacheMiss;
use Pig\CodingAgent\Session\CacheStats;
use Pig\CodingAgent\Session\CacheWarmedEvent;
use Pig\CodingAgent\Session\CacheWarmer;
use Pig\CodingAgent\Session\UsageEntry;
use Pig\CodingAgent\Session\SessionCodec;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\ExtensionResources;
use Pig\CodingAgent\Session\CustomMessage;
use Pig\CodingAgent\Session\CompactionEndEvent;
use Pig\CodingAgent\Session\CompactionStartEvent;
use Pig\CodingAgent\Session\ModelFallbackEvent;
use Pig\CodingAgent\Session\RetryEndEvent;
use Pig\CodingAgent\Session\RetryStartEvent;
use Pig\CodingAgent\Session\SummarizationRetryEvent;
use Pig\CodingAgent\Session\BashExecutionMessage;
use Pig\CodingAgent\Session\BranchSummaryEntry;
use Pig\CodingAgent\Session\CompactionEntry;
use Pig\CodingAgent\Session\MissingSessionCwdError;
use Pig\CodingAgent\Session\SessionCwd;
use Pig\CodingAgent\Session\SessionInfo;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\SessionSwitch;
use Pig\CodingAgent\Session\TreeJump;
use Pig\CodingAgent\Session\ToolExecutionRecord;
use Pig\CodingAgent\Settings;
use Pig\CodingAgent\ToolExecutionRenderer;
use Pig\CodingAgent\Theme\InteractiveThemeController;
use Pig\CodingAgent\Theme\Theme;
use Pig\CodingAgent\Theme\ThemeJson;
use Pig\CodingAgent\Theme\Themes;
use Pig\CodingAgent\Usage\UsageSource;
use Pig\CodingAgent\Usage\UsageView;
use Pig\CodingAgent\Tools\ExternalTool;
use Pig\Tui\Autocomplete\CombinedAutocompleteProvider;
use Pig\Tui\Autocomplete\AutocompleteProvider;
use Pig\Tui\Autocomplete\AutocompleteItem;
use Pig\Tui\Autocomplete\SlashCommand;
use Pig\Tui\Clipboard\Clipboard;
use Pig\Tui\Component;
use Pig\Tui\Clipboard\SystemClipboard;
use Pig\Tui\Components\Editor;
use Pig\Tui\Components\EditorTheme;
use Pig\Tui\Components\Markdown;
use Pig\Tui\Components\Rule;
use Pig\Tui\Components\SelectItem;
use Pig\Tui\Components\SelectList;
use Pig\Tui\Components\SelectListLayout;
use Pig\Tui\Components\SettingItem;
use Pig\Tui\Components\SettingsList;
use Pig\Tui\Components\Spacer;
use Pig\Tui\Components\TruncatedText;
use Pig\Tui\Components\WindowedContainer;
use Pig\Tui\Container;
use Pig\Tui\Process;
use Pig\Tui\ProcessTerminal;
use Pig\Tui\TerminalLostError;
use Pig\Tui\Style;
use Pig\Tui\Terminal;
use Pig\Tui\TUI;
use Pig\Tui\TuiMainScreen;
use Pig\Tui\TuiAltScreen;
use Pig\Tui\TuiStopOptions;
use Pig\Tui\TuiBase;
use Pig\Tui\Width;
use Throwable;

/**
 * The agent with a terminal around it.
 *
 * Everything here is arrangement: the session decides what happens, `pig/tui` decides how
 * a frame is drawn, and this decides which component an event turns into and which key
 * means what. Keeping that split is what makes the whole thing testable — the session has
 * no idea a terminal exists, and the components are handed finished messages.
 *
 * Ported from upstream's `interactive-mode.ts`.
 */
final class InteractiveMode
{
    /** Two presses inside this many seconds mean the second one. */
    private const float DOUBLE_PRESS = 0.5;

    /**
     * Upstream's `ui`: what components hold. It forwards to `$renderer`, so it stays right when
     * `switchTuiMode()` replaces the renderer.
     */
    private readonly TUI $tui;

    /** Upstream's `renderer`: the `TuiMainScreen` or `TuiAltScreen` drawing right now. */
    private TuiBase $renderer;

    /** Upstream's `mainScreenRenderState`: what the regular renderer had on screen when it was left. */
    private ?array $mainScreenRenderState = null;

    /** The one component tree both renderers mount — upstream's containers in `init()`. */
    private ?Container $documentContainer = null;

    /** @var list<Component> */
    private array $mountedComponents = [];

    private readonly Container $chat;

    private readonly Container $pending;

    /**
     * What is *happening*: the working loader, a retry countdown, a summary in progress.
     *
     * Written from agent events, which arrive without anybody pressing a key.
     */
    private readonly Container $status;

    /**
     * What is being *asked*: a picker, a settings screen, a hook's dialog.
     *
     * Separate from `$status` because the two have different writers and the writers do not
     * know about each other. They shared one container once, and the bug that came out of it
     * is worth stating in full, because nothing about it looked wrong: a picker opened while
     * a turn was running, the turn ended, `onEnd()` cleared the container the picker was
     * in — and the picker vanished from the screen **with the focus still on it**. The next
     * keystroke went to an invisible list. Somebody typing what they thought was a message
     * into the editor was changing settings, one row at a time, with nothing on screen to
     * say so.
     *
     * Whatever holds the focus has to be in a container that only the thing that gave it the
     * focus ever clears. That is the whole of it, and it is why this field exists rather
     * than a flag saying a picker is open: a flag makes every *other* writer responsible for
     * checking it, which is the arrangement that failed.
     */
    private readonly Container $overlay;
    private readonly Container $widgetsAbove;
    private readonly Container $widgetsBelow;
    private readonly Container $customHeader;
    private readonly Container $customFooter;
    private ?string $customWorkingMessage = null;

    /** @var array{frames?: list<string>, intervalMs?: int}|null upstream's `workingIndicatorOptions` */
    private ?array $workingIndicatorOptions = null;
    private ?string $hiddenThinkingLabel = null;

    /** The prompt as it stands: the default, or what an extension put in its place. */
    private CustomEditor $editor;

    private readonly CustomEditor $defaultEditor;

    /** Upstream's `editorContainer`: the dock slot the prompt sits in, so it can be swapped. */
    private readonly Container $editorSlot;

    /** @var (Closure(TUI, EditorTheme, Keybindings): CustomEditor)|null upstream's `editorComponentFactory` */
    private ?Closure $editorFactory = null;

    /** @var list<Closure(AutocompleteProvider): AutocompleteProvider> upstream's `autocompleteProviderWrappers` */
    private array $autocompleteWrappers = [];

    private readonly FooterComponent $footer;

    /** The footer's `⚡` reading, behind `tokenSpeed.enabled`. */
    private readonly TokenSpeed $tokenSpeed;

    /**
     * The status above the prompt — upstream's `activeStatusIndicator`: a `StatusIndicator`
     * whose `kind` says what is showing (`working`, `retry`, `compaction`, `branchSummary`, or
     * `other` for a command's own loader). One at a time, and `hideLoader()` is the one place
     * that takes it down.
     */
    private ?StatusIndicator $working = null;

    /** Upstream's `workingVisible`: an extension's `setWorkingVisible(false)` keeps it hidden. */
    private bool $workingVisible = true;

    private ?AssistantMessageComponent $streaming = null;

    /** @var array<string, ToolExecutionComponent> by tool call id */
    private array $tools = [];
    private ?ToolExecutionRenderer $toolExecutionRenderer = null;

    /** ctrl+o: more of everything — tool output, and the full key list. */
    private bool $expanded = false;

    private bool $hideThinking = false;

    /** `terminal.showImages` — off names a picture rather than drawing it. */
    private bool $showImages = true;

    /**
     * Upstream's `outputPad`: the blank column either side of a message, a tool's output and a
     * command's, 1 or 0 — the `outputPad` setting. Read once at start and again from `/settings`.
     */
    private int $outputPad = 1;

    /** @var (Closure(string, array<string, mixed>): string)|null */
    private ?Closure $mermaidTransformer = null;

    /** The easter egg, while it is animating, so its frame timer can be stopped. */
    private ?ArminComponent $armin = null;

    /** The editor's text starts with `!`, so it is a command and not a prompt. */
    private bool $bashMode = false;

    private float $lastCtrlC = 0.0;

    private bool $running = false;

    /**
     * What the program exits with — 1 after `fatal()`, upstream's `handleFatalRuntimeError()`'s
     * `process.exit(1)`; `bin/pig` reads it once the loop has ended.
     */
    private int $exitCode = 0;

    /**
     * Upstream's `TERMINAL_LOST_EXIT_TIMEOUT_MS`: "How long session cleanup may run after the terminal
     * is lost. Nobody is left to press Ctrl+C or close the window, so a hung session_shutdown handler
     * must not keep a headless pi alive (#4144)."
     */
    private const float TERMINAL_LOST_EXIT_TIMEOUT = 5.0;

    /** Upstream's `isShuttingDown`, for the two shutdowns nobody typed: a signal and a lost terminal. */
    private bool $shuttingDown = false;

    /** Upstream's `terminalLost`. */
    private bool $terminalLost = false;

    /** stop() has run to the end: the loop is stopping and there is nothing left to wait for. */
    private bool $stopped = false;

    /** @var array<int, mixed> SIGTERM and SIGHUP's handlers before this mode took them, put back by stop() */
    private array $previousSignalHandlers = [];

    /**
     * Set while `bin/pig`'s runtime factory builds the session for another directory: the old one
     * has been shut down and disposed by then, so a failure there leaves nothing to carry on with.
     */
    private bool $replacingRuntime = false;

    /** Upstream's `themeController`: applies the theme setting and keeps it in sync with the terminal. */
    private readonly InteractiveThemeController $themeController;

    /** @var list<ContextFile> what the system prompt was given, so it can be shown */
    private array $contextFiles = [];

    /** @var list<Skill> likewise — shown, not discovered here */
    private array $skills = [];

    /** @var list<PromptTemplate> prompts kept as files, reachable as `/name` */
    private array $fileCommands = [];

    private ?ExtensionRunner $extensionRunner = null;

    private ?CustomToolSet $customTools = null;

    /** How a hook or a custom tool asks the person something. */
    private readonly TerminalUi $ui;

    /** Reports working, blocked, done, and error states to terminals that support OSC 7501. */
    private readonly ProgramStatusReporter $programStatus;

    /** Reports how to resume the session to terminals that support OSC 7577. Null without a token. */
    private readonly ?ProgramResumeReporter $programResume;

    /** @var array<string, RegisteredCommand> what the extensions added, by name */
    private array $extensionCommands = [];

    /** What was chosen last time, and where the choices made here are remembered. */
    private Settings $settings;

    /** Upstream's `builtInHeader`: logo, version and key hints, with the full key list behind ctrl+o. */
    private ?ExpandableText $builtInHeader = null;

    /** Upstream's `loadedResourcesContainer`: one section per kind of loaded resource, under the header. */
    private readonly Container $loadedResourcesContainer;

    /**
     * What the last `/reload` found wrong with the skills, for upstream's `[Skill warnings]` block.
     * Startup's go to standard error before the screen exists (see `CodingAgent`), so this starts empty.
     *
     * @var list<array{type: 'error'|'warning', message: string, path: string}>
     */
    private array $skillDiagnostics = [];

    /**
     * Likewise for hooks, extensions and custom tools, for upstream's `[Extension issues]` block.
     *
     * @var list<array{type: 'error'|'warning', message: string, path: string}>
     */
    private array $extensionDiagnostics = [];

    /** Set while a sign-in is waiting on a browser, so escape can end it. */
    private ?AbortController $signingIn = null;

    /** Set while the summariser is running, so escape can call it off. */
    private ?AbortController $compaction = null;

    private ?string $commandHudTimer = null;

    /** The footer's usage lines (`registerUsage(status: true)`); null until the screen is up. */
    private ?UsageStatus $usageStatus = null;

    private int $commandPressedMs = 0;

    private bool $commandHudOpen = false;

    /** Injected so a test can see what a copy would have put there. */
    private Clipboard $clipboard;

    /** @var array<string, Closure> what a hook draws its own messages with, by custom type */
    private array $messageRenderers = [];

    /** @var list<LoadedExtension> */
    private array $extensions = [];

    /** @var list<string> */
    private array $builtInTools = [];

    private ?ChatViewport $viewport = null;

    private string $tuiMode = 'fullscreen';

    /**
     * @param list<string>                $initialMessages said before the first keystroke, in order
     * @param list<\Pig\Ai\ImageContent> $initialImages   attachments for the first of them
     */
    public function __construct(
        private AgentSession $session,
        private string $cwd,
        private readonly string $version,
        // A theme setting that overrides the saved one for this run (`--theme`), or null to read
        // the settings. Upstream's controller takes the same thing as `initialThemeSetting`.
        ?string $themeSetting = null,
        ?Terminal $terminal = null,
        array $contextFiles = [],
        array $skills = [],
        ?Clipboard $clipboard = null,
        array $fileCommands = [],
        ?Settings $settings = null,
        ?ExtensionRunner $extensionRunner = null,
        ?CustomToolSet $customTools = null,
        private readonly array $initialMessages = [],
        private readonly array $initialImages = [],
        // Last, because everything before it is passed positionally by a test and by
        // `bin/pig`, and a parameter inserted in the middle of that is fifteen silent
        // off-by-ones.
        private readonly ?Auth $auth = null,
        private readonly ?string $changelog = null,
        array $extensions = [],
        // What `ProjectTrust::resolve()` answered at startup, so the screen can say when the
        // project's `.pig/` was left out and `/trust` can show which way the saved answer goes.
        private bool $projectTrusted = true,
        // Which key means which action — `keybindings.json`'s answer, or the defaults.
        private readonly Keybindings $keybindings = new Keybindings(),
        // Upstream's `InteractiveModeOptions.tuiMode` (`--tui-mode`): beats the setting for this
        // run. Null reads it.
        ?string $tuiMode = null,
        // Upstream's `verbose` (`--verbose`): the startup header and details whatever `quietStartup` says.
        private readonly bool $verbose = false,
        // Upstream's runtime factory (`bin/pig`'s `$createRuntime`): a session built for another
        // working directory, when one from another project is resumed. Null switches in place.
        private readonly ?Closure $createRuntime = null,
        // Upstream's `programResumeToken`: what the terminal set in `OSC7577_TOKEN`, taken out of
        // the environment by `bin/pig` before any child process starts. Null reports nothing.
        ?string $programResumeToken = null,
        // Upstream's `programResumeFlags` (`Arguments::$resumeFlags`), repeated in the resume command.
        array $programResumeFlags = [],
    ) {
        // Upstream's constructor does the same: the TUI reads `tui.*` keys from the registry.
        TuiKeybindings::setKeybindings($this->keybindings->tuiKeybindings());
        $this->contextFiles = $contextFiles;
        $this->skills = $skills;
        $this->fileCommands = $fileCommands;
        $this->extensionRunner = $extensionRunner;
        $this->customTools = $customTools;
        $this->extensions = $extensions;
        $this->builtInTools = ToolSet::CODING;
        $this->settings = $settings ?? Settings::inMemory();
        $this->hideThinking = $this->settings->hideThinking();
        $this->showImages = $this->settings->showImages();
        $this->outputPad = $this->settings->outputPad();
        // The OSC 52 copy goes to the screen's terminal, in order with the frames.
        $this->clipboard = $clipboard ?? new SystemClipboard(toTerminal: fn (string $sequence) => $this->renderer->terminal->write($sequence));
        // An extension's own `new SystemClipboard()` copies through the same terminal.
        SystemClipboard::useScreen(fn (string $sequence) => $this->renderer->terminal->write($sequence));

        // Upstream's `options.tuiMode ?? settingsManager.getTuiMode()`: no environment variable.
        if ($tuiMode !== null) {
            $this->tuiMode = $tuiMode;
        } elseif ($terminal !== null && !$terminal instanceof ProcessTerminal) {
            $this->tuiMode = 'regular';
        } else {
            $this->tuiMode = $this->settings->tuiMode();
        }

        // Injected so a test can drive this without a terminal, the same way the editor
        // takes its clipboard: everything below here is arrangement, and arrangement is
        // exactly what is worth testing.
        Themes::setCodeBlockIndent($this->settings->codeBlockIndent());
        $this->renderer = $this->createRenderer($terminal ?? new ProcessTerminal(), $this->tuiMode, $this->settings->showHardwareCursor());
        $this->renderer->setClearOnShrink($this->settings->clearOnShrink());
        $this->tui = TuiRenderer::createInteractiveTuiReference(fn (): TuiBase => $this->renderer);
        // Upstream installs the theme JSON validator in its interactive mode, so a custom theme that
        // is missing tokens is rejected with the reason instead of drawing in half its colours.
        Themes::setThemeJsonValidator(ThemeJson::validateThemeJson(...));
        $this->themeController = new InteractiveThemeController(
            $this->tui,
            fn (): Settings => $this->settings,
            fn (string $message) => $this->sayError($message),
            fn () => $this->paintBorder(),
            $themeSetting,
        );
        // Windowed, as the document it sits in: at a new width only what is in view is wrapped
        // again at once. The developer's choice; `docs/dev/decisions.md`.
        $this->chat = new WindowedContainer();
        $this->pending = new Container();
        $this->status = new Container();
        $this->overlay = new Container();
        $this->widgetsAbove = new Container();
        $this->widgetsBelow = new Container();
        $this->customHeader = new Container();
        $this->loadedResourcesContainer = new Container();
        $this->customFooter = new Container();
        $this->defaultEditor = new CustomEditor(new Editor(Themes::getEditorTheme()), $this->keybindings);
        $this->defaultEditor->setPaddingX($this->settings->editorPaddingX());
        $this->defaultEditor->setAutocompleteMaxVisible($this->settings->autocompleteMaxVisible());
        $this->editor = $this->defaultEditor;
        $this->editorSlot = new Container();
        $this->editorSlot->addChild($this->editor);
        // `$this->settings` rather than the argument: with none given it is the in-memory one
        // that `/settings` writes to, and the footer has to read what that screen changes.
        $this->footer = new FooterComponent($session, $cwd, $this->settings, $auth);
        $this->tokenSpeed = new TokenSpeed();

        $this->programStatus = new ProgramStatusReporter(
            fn (): Terminal => $this->renderer->terminal,
            fn (): ?string => $this->session->sessionName(),
        );
        // pig never changes its working directory, so this is the one the flags were typed in.
        $startCwd = (string) getcwd();
        $this->programResume = $programResumeToken === null ? null : new ProgramResumeReporter(
            $programResumeToken,
            fn (): Terminal => $this->renderer->terminal,
            fn (): ?array => ProgramResumeReporter::command($this->session->store(), $programResumeFlags, $startCwd),
        );

        $this->ui = new TerminalUi(
            $this->tui,
            $this->chat,
            // The overlay, not the status area: a dialog holds the focus, so it belongs
            // where only the thing that opened it clears.
            $this->overlay,
            fn (): CustomEditor => $this->editor,
            $this->footer,
            // The same `$VISUAL` hand-off Ctrl+G at the prompt uses, so the key means one
            // thing in both places and there is one piece of code to get right.
            // Upstream shows a failure inline in the dialog; here it goes to the transcript.
            fn (string $text): ?string => $this->externalEditor($text, fn (string $message) => $this->say($message)),
            $this->keybindings,
            $this->widgetsAbove,
            $this->widgetsBelow,
            $this->customHeader,
            $this->customFooter,
            // Extension dialogs share one slot: opening one replaces the status of a displaced one.
            onBlocked: fn (?BlockedStatus $blocked) => $this->programStatus->setBlocked('extension-dialog', $blocked),
            addAutocompleteProvider: fn (Closure $factory) => $this->addAutocompleteProvider($factory),
            setEditorComponent: fn (?Closure $factory) => $this->setCustomEditorComponent($factory),
            getEditorComponent: fn (): ?Closure => $this->editorFactory,
            onWorkingMessage: function (?string $message): void {
                $this->customWorkingMessage = $message;
                // `setMessage()`, not `setText()`: the loader redraws its line from its message on
                // every frame, which put `Working` back over what the extension had set.
                if ($this->working !== null) {
                    $this->working->setMessage($message ?? 'Working');
                    $this->tui->requestRender();
                }
            },
            onWorkingIndicator: function (?array $options): void {
                $this->workingIndicatorOptions = $options;
                $this->working?->setIndicator($options);
                $this->tui->requestRender();
            },
            onWorkingVisible: function (bool $visible): void {
                // Upstream's `setWorkingVisible()`: hiding takes down only the working indicator,
                // and showing puts it back only while a run is going.
                $this->workingVisible = $visible;

                if (!$visible) {
                    if ($this->working?->kind === 'working') {
                        $this->hideLoader();
                    }
                } elseif ($this->session->isStreaming() && $this->working?->kind !== 'working') {
                    $this->showWorking();
                }
            },
            onHiddenThinkingLabel: function (?string $label): void {
                $this->hiddenThinkingLabel = $label;
                foreach ($this->chat->children() as $child) {
                    if ($child instanceof AssistantMessageComponent) {
                        $child->setHiddenThinkingLabel($label);
                    }
                }
                $this->tui->requestRender();
            },
            getToolsExpanded: fn (): bool => $this->expanded,
            setToolsExpanded: fn (bool $expanded) => $this->setToolsExpanded($expanded),
            setTheme: function (string|Theme $themeOrName): array {
                if ($themeOrName instanceof Theme) {
                    return $this->themeController->setThemeInstance($themeOrName);
                }
                $result = $this->themeController->setThemeName($themeOrName);
                if ($result['success']) {
                    if ($this->settings->theme() !== $themeOrName) {
                        $this->settings->setTheme($themeOrName);
                    }
                }

                return $result;
            },
        );

        $this->wireSession();
    }

    /**
     * The session's mode and shutdown request, and its hooks and custom tools onto this screen —
     * part of upstream's `rebindSession()`, run by the constructor and again by `rebind()`.
     */
    private function wireSession(): void
    {
        $session = $this->session;
        $extensionRunner = $this->extensionRunner;
        $customTools = $this->customTools;
        $cwd = $this->cwd;

        // What a handler's `$ctx->mode()` answers, and what `$ctx->shutdown()` does here: quit,
        // on the next tick rather than from inside whichever handler asked, because stopping
        // the TUI from inside a callback it is running is the thing `stop()` cannot survive.
        $session->setMode('tui');
        $session->onShutdownRequest(function (): void {
            Loop::get()->defer(fn () => $this->quit());
        });

        $extensionRunner?->wire($session, $this->ui, $this->extensionToolExecutionRenderer(...), $this->commandActions(), fn () => $this->tui->requestRender());

        $customTools?->withContext(fn (string $id, ?AbortSignal $signal) => $extensionRunner?->toolContext($id, $signal) ?? new ExtensionToolContext($id, $signal, ['cwd' => $cwd, 'ui' => $this->ui, 'hasUi' => true]));

        // Last, because reporting a hook's complaints needs the transcript to report
        // them into, and a name taken twice is a complaint made while reading the hooks.
        if ($extensionRunner !== null) {
            $extensionRunner->onError($this->sayExtensionError(...));
            $this->messageRenderers = $extensionRunner->renderers();
            [$this->extensionCommands, $clashes] = $extensionRunner->commands();

            foreach ($clashes as $clash) {
                $extensionRunner->emitError($clash);
            }
        }
    }

    /** @return array<string, Closure> The same session operations used by the terminal commands. */
    private function commandActions(): array
    {
        return [
            'newSession' => $this->startNewSession(...),
            'fork' => $this->forkSessionAt(...),
            'navigateTree' => $this->navigateSessionTree(...),
            'switchSession' => $this->switchSessionPath(...),
            'reload' => fn () => $this->reload(fromCommand: true),
        ];
    }

    /** The session's events onto this screen — the other part of `rebindSession()`. */
    private function listenToSession(): void
    {
        $this->session->onSessionNameChanged(function (): void {
            // The session name is part of working and done reports.
            $this->programStatus->report();
            $this->showTitle();
            $this->tui->requestRender();
        });
        $this->session->onSessionSwitched(function (): void {
            $this->programStatus->reset();
            $this->programResume?->report();
            $this->showTitle();
        });
        $this->session->subscribe($this->onEvent(...));
        $this->session->enableCacheWarming();
        $this->session->enableAutoSessionName();
        $this->session->enableMemoryRecall();
        $this->session->enableMemoryExtraction();
        $this->session->enableAutoDream();
        $this->session->onMemorySaved($this->ui->notify(...));
        $this->showTitle();
    }

    /**
     * The session's name as the terminal's window and tab title, `pig` while it has none — pig's
     * own, so a tab says which conversation is in it. Control characters are left out: a name is
     * text from a model, and an escape in it would end the title and write to the screen.
     */
    private function showTitle(): void
    {
        $name = (string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $this->session->sessionName() ?? '');
        $this->tui->terminal->setTitle(trim($name) !== '' ? trim($name) : 'pig');
    }

    /** Wire everything up and draw the first frame. */
    public function start(): void
    {
        // Suppress raw console log outputs in TUI to prevent screen corruption; logs continue writing to file
        Logger::setConsoleOutput(false);

        // `PIG_STALL_LOG=1`: every moment the loop is held — nothing drawn, no key read — for 0.3s
        // or more goes to the log, with where it was held (docs/dev/decisions.md).
        if (getenv('PIG_STALL_LOG') === '1') {
            Loop::get()->watchStalls(static function (float $seconds, string $callback, ?string $resumedFrom, ?string $suspendedAt, array $runtime): void {
                Logger::warning(sprintf('Event loop held for %dms', (int) round($seconds * 1000)), [
                    'callback' => $callback,
                    'resumedFrom' => $resumedFrom,
                    'suspendedAt' => $suspendedAt,
                    // PHP's cycle collector, which runs wherever it fills up, and the memory held:
                    // what a stall the code between the two points does not explain comes down to.
                    'gc' => sprintf('%d runs, %dms', $runtime['gcRuns'], (int) round($runtime['gcSeconds'] * 1000)),
                    'memory' => sprintf('%dMB', intdiv($runtime['memory'], 1048576)),
                ]);
            });
        }

        $this->layout();
        $this->bindKeys();
        $this->bindEditor();
        $this->paintBorder();
        $this->reportLoopFailures();
        $this->watchTerminalAndSignals();
        $this->watchCommandKey();
        $this->listenToSession();

        $this->replay();
        $this->sayIfStoppedMidRun();

        // After the replay, so an upgrade note sits under the conversation it is about rather
        // than above it. `bin/pig` is what decides there is one: it knows the version, holds the
        // settings the last-seen number is written to, and knows whether this is a resumed
        // session — where a release note nobody asked for is an interruption.
        // The packages' own notes join pig's in the same block, as upstream draws them.
        $this->sayStartupChangelogs($this->changelog, $this->extensionChangelogUpdates());

        // Upstream's `renderProjectTrustWarningIfNeeded()`: hooks that are not running have to
        // say so on the screen, or a guard somebody wrote reads as broken rather than off.
        if (!$this->projectTrusted && ProjectTrust::hasResources($this->cwd)) {
            $this->sayWarning(ProjectTrust::warning());
        }

        $this->sayModelFallback();

        // Upstream's startup notice: the last time pig fell over, said once, with the way to
        // report it. A week old is too old to greet somebody with.
        // Not taken in a private session: taking one marks it told, in `crashes.json`.
        $crash = $this->session->isIncognito() ? null : CrashLog::takeUnnotified();

        if ($crash !== null) {
            $this->sayWarning(CrashLog::notice($crash));
        }

        if ($this->session->isIncognito()) {
            $this->sayIncognito();
        }

        $this->maybeWarnAboutAnthropicSubscriptionAuth();

        $this->running = true;
        $this->extensionRunner?->emit(new SessionStartEvent());
        $this->takeExtensionResources($this->session->discoverResources('startup'));
        $this->usageStatus = new UsageStatus(function (string $key, ?string $text): void {
            $this->footer->setStatus($key, $text === null ? null : Themes::theme()->fg('dim', $text));
            $this->tui->requestRender();
        });
        $this->usageStatus->start();
        $this->listenForSuspendSignal($this->renderer);
        $this->tui->start();
        $this->programStatus->report();
        $this->programResume?->report();

        // Upstream's `applyFromSettings()` once the terminal is up, since the colour query's replies
        // arrive as input. Everything above was drawn in the theme the controller started with (the
        // system theme renders grayscale until the terminal reports its colours); when they arrive,
        // the controller invalidates every component, and the banner and the chat's lines, being
        // `ThemedText`, rebuild in the new colours. `onChanged` repaints the editor's border, as
        // upstream's `updateEditorBorderColor()`.
        $this->themeController->applyFromSettings();

        // Upstream's `run()`: every provider with a fetched catalog asked for it in the background,
        // once the UI is up, unless `PIG_OFFLINE` says no network.
        if ($this->auth !== null && ModelRefresh::networkEnabled()) {
            ModelRefresh::inBackground($this->auth, done: fn () => $this->tui->requestRender());
        }

        // After the screen is up, so the first answer streams into a transcript that is
        // already being drawn rather than appearing all at once when it finishes. In a fiber
        // because each one is a whole turn, and the loop has to keep running underneath
        // them — escape has to reach a prompt that came from the command line too.
        if ($this->initialMessages !== []) {
            Async::spawn(function (): void {
                foreach ($this->initialMessages as $at => $message) {
                    $this->sendAndWait($message, $at === 0 ? $this->initialImages : []);
                }
            });
        }
    }

    /**
     * Draw a conversation that already happened.
     *
     * Built from the messages rather than from anything saved about the screen: a
     * transcript is a view of the conversation, and keeping a second copy of it on disk
     * is how the two end up disagreeing.
     */
    private function replay(): void
    {
        // "Selection coordinates point into the transcript being replaced (#9311)."
        if ($this->renderer instanceof TuiAltScreen) {
            $this->renderer->resetTextSelection();
        }

        $tools = [];
        // Upstream's `renderSessionItems()`: a miss is not written down, unlike a warming refresh,
        // so it is worked out again from the file and drawn after the message that paid for it.
        $misses = $this->settings->notices()['cacheMisses']
            ? CacheStats::collect($this->session->accountingMessages())
            : null;

        foreach ($this->session->messages() as $message) {
            $source = is_object($message) ? $this->session->store()?->entryForMessage($message) : null;
            if ($message instanceof UserMessage) {
                $text = self::textOf($message);
                // Upstream's `populateHistory`: Up brings back what was asked in this session.
                $this->editor->addToHistory($text);
                $skillBlock = \Pig\CodingAgent\Prompt\SkillBlock::parse($text);
                if ($skillBlock !== null) {
                    $expandKey = $this->keybindings->display('app.tools.expand') ?: 'ctrl+o';
                    $this->chat->addChild(new SkillInvocationMessageComponent(
                        $skillBlock,
                        $this->expanded,
                        $expandKey,
                        $this->outputPad,
                        $this->markdownTransformers(),
                        messageId: $source?->id, timestamp: $source?->timestamp,
                    ));
                    if ($skillBlock->userMessage !== null) {
                        $this->chat->addChild(new UserMessageComponent(
                            $skillBlock->userMessage,
                            $this->markdownTransformers(),
                            $this->outputPad,
                            messageId: $source?->id, timestamp: $source?->timestamp,
                        ));
                    }

                    continue;
                }

                $this->chat->addChild(new UserMessageComponent(
                    $text,
                    $this->markdownTransformers(),
                    $this->outputPad,
                    messageId: $source?->id, timestamp: $source?->timestamp,
                ));

                continue;
            }

            if ($message instanceof BashExecutionMessage) {
                $this->replayBash($message);

                continue;
            }

            if ($message instanceof CustomMessage) {
                $this->showHookMessage($message, $source?->id, $source?->timestamp);

                continue;
            }

            if ($message instanceof CompactionEntry) {
                $this->chat->addChild(new CompactionComponent($message, $this->expanded, $this->outputPad, $this->keybindings->keyText('app.tools.expand'), $this->markdownTransformers(), messageId: $source?->id, timestamp: $source?->timestamp));
                $this->addSummaryCostNotice($message);

                continue;
            }

            if ($message instanceof BranchSummaryEntry) {
                $this->chat->addChild(new BranchSummaryComponent($message, $this->expanded, $this->outputPad, $this->keybindings->keyText('app.tools.expand'), $this->markdownTransformers(), messageId: $source?->id, timestamp: $source?->timestamp));
                $this->addSummaryCostNotice($message);

                continue;
            }

            if ($message instanceof AssistantMessage) {
                $this->chat->addChild(new AssistantMessageComponent(
                    $message,
                    $this->hideThinking,
                    $this->markdownTransformers(),
                    $this->hiddenThinkingLabel,
                    $this->outputPad,
                    messageId: $source?->id, timestamp: $source?->timestamp,
                ));

                foreach ($message->content as $block) {
                    if ($block instanceof ToolCall) {
                        $tools[$block->id] = $this->addTool($block->id, $block->name, $block->arguments);
                    }
                }

                if ($misses !== null && isset($misses[$message]) && !in_array($message->stopReason, [StopReason::Aborted, StopReason::Error], true)) {
                    $this->addCacheMissNotice($misses[$message]);
                }

                continue;
            }

            if ($message instanceof ToolResultMessage && isset($tools[$message->toolCallId])) {
                $tools[$message->toolCallId]->markExecutionStarted();
                $tools[$message->toolCallId]->updateResult(
                    new AgentToolResult($message->content, $message->details, isError: $message->isError),
                    $message->isError,
                    durationMs: $message->durationMs,
                );
            }
        }

        // Nothing is left pending: every tool in a saved conversation has already run,
        // and one still showing as running would never stop — except the calls a stopped run
        // left without a result, which `/continue` answers into the rows drawn here.
        $unanswered = AgentLoop::unansweredToolCalls($this->session->messages());
        $this->tools = $unanswered === null
            ? []
            : array_intersect_key($tools, array_flip(array_map(static fn (ToolCall $call): string => $call->id, $unanswered[1])));

        // Upstream's `registerEntryRenderer`: if a hook or extension registered a custom
        // renderer for `CustomEntry` entries stored in the session tree, render them into the chat.
        $entryRenderers = $this->extensionRunner?->entryRenderers() ?? [];
        if ($entryRenderers !== []) {
            foreach ($this->session->store()?->customEntries() ?? [] as $entry) {
                if (isset($entryRenderers[$entry->customType])) {
                    $comp = ($entryRenderers[$entry->customType])(
                        $entry,
                        new EntryRenderOptions($this->expanded),
                        Themes::theme(),
                    );
                    if ($comp instanceof \Pig\Tui\Component) {
                        $this->chat->addChild($comp);
                    }
                }
            }
        }
    }

    private function replayBash(BashExecutionMessage $execution): void
    {
        // Upstream's resume path: the component, the whole output, then `setComplete()`.
        $shown = $this->bashExecutionComponent($execution->command, excludeFromContext: $execution->excludeFromContext);
        $shown->appendOutput($execution->output);
        $shown->setComplete($execution->exitCode, $execution->cancelled, $execution->truncated, $execution->fullOutputPath, $execution->fullOutputError);

        $this->chat->addChild($shown);
    }

    /** Draw, then hand the terminal over until someone quits. */
    public function run(): void
    {
        $this->start();

        try {
            Loop::get()->run();
        } finally {
            // Through stop() rather than straight to the terminal, so a quit from a key
            // handler and a loop that ended on its own both take the same path — and the
            // terminal is not stopped twice, which showed up as two STOPs in a trace.
            $this->stop();
        }
    }

    /** @internal for tests, which drive the terminal rather than the loop */
    public function screen(): TuiBase
    {
        return $this->renderer;
    }

    /** @internal for tests */
    public function viewport(): ?ChatViewport
    {
        return $this->viewport;
    }

    /**
     * The command to resume this session, if it was persisted to disk — upstream's
     * `formatResumeCommand()`, with `--agent-dir` and `--session-dir` when those are not the default.
     */
    public function resumeCommand(): ?string
    {
        return ProgramResumeReporter::formatResumeCommand($this->session->store());
    }

    /**
     * Upstream's `shutdown()`: the person ended pig (Ctrl+D, Ctrl+C twice, `/quit`, a hook's
     * `shutdown()`), so the terminal must not bring it back (OSC 7577). A signal or a crash goes
     * through `stop()` alone and keeps the command, since that is when the terminal needs it.
     */
    private function quit(): void
    {
        $this->programResume?->clear();
        $this->stop();
    }

    /**
     * @param bool $sessionFirst upstream's signal shutdown: the session is let go of (`session_shutdown`,
     *        the aborted turn saved) before the terminal is touched, because a dead or stalled
     *        terminal must not keep extensions from cleaning up
     */
    public function stop(bool $sessionFirst = false): void
    {
        if (!$this->running) {
            return;
        }

        $this->running = false;

        if ($sessionFirst) {
            $this->releaseSession();
        }

        // `PIG_STALL_LOG` is about a screen that does not answer; from here there is no screen,
        // and letting go of the session (its hooks, MCP servers, the transcript written back) is
        // allowed to take its time. Off before console output comes back on, or the quit itself
        // is reported on the terminal.
        Loop::get()->watchStalls(null);
        Logger::setConsoleOutput(true);
        $this->terminalProgress(false);
        // Stopping the web server winds its children down and suspends while it does, and this
        // runs from a key handler — inside the loop's callback — so it goes in a fiber of its own.
        if ($this->webServer !== null) {
            $server = $this->webServer;
            $this->webServer = null;
            Async::spawn(static fn () => $server->stop());
        }
        $this->working?->dispose();
        if ($this->commandHudTimer !== null) {
            Loop::get()->cancel($this->commandHudTimer);
            $this->commandHudTimer = null;
        }
        // Its timers would keep the loop from ever going idle.
        $this->usageStatus?->stop();
        $this->closeCommandHud();
        // A frame timer outliving the screen it drew on keeps the loop from ever going idle.
        $this->armin?->dispose();

        // Before the terminal is handed back: turning colour-scheme reports off is a write to it.
        $this->themeController->dispose();
        Themes::stopThemeWatcher();

        // Upstream's order on a quit (`shutdown()`): the screen stops first, then the session is
        // let go of (`runtimeHost.dispose()`). Letting go suspends — hooks, MCP servers, the
        // transcript written back — and a frame drawn while it did repainted the last screen on
        // the way out. Stopped here and not only in run()'s finally: whoever calls this wants
        // the terminal back — raw mode off, cursor shown — whether or not the loop is what they
        // are waiting on. `bin/pig` prints the resume hint after this.
        $this->stopInteractiveTui($this->settings->fullscreenExitOutput());

        if (!$sessionFirst) {
            $this->releaseSession();
        }

        $this->restoreSignalHandlers();
        $this->stopped = true;
        Loop::get()->stop();
    }

    /** `session_shutdown` and the session disposed — upstream's `runtimeHost.dispose()`. */
    private function releaseSession(): void
    {
        $this->ui->withdrawCustomOverlays();
        // After the screen on a quit, before the session is let go of, so a hook that wants to
        // write something down still has a session to read. Nothing is drawn any more, so a hook
        // that complains here complains to stderr through whatever it uses itself.
        $this->extensionRunner?->emit(new SessionShutdownEvent('quit'));

        $this->session->dispose();
    }

    /**
     * Upstream's `registerSignalHandlers()` and its stream `error` handler, for a real terminal:
     * SIGTERM and SIGHUP shut down the way a quit does but session first, and a terminal that goes
     * away ends pig through `handleTerminalLost()`. pig used to exit at once on either signal
     * (`AgentSession`'s fallback), so `session_shutdown` never ran and extensions' processes were
     * left behind (upstream #5080).
     */
    private function watchTerminalAndSignals(): void
    {
        $terminal = $this->renderer->terminal;

        if (!$terminal instanceof ProcessTerminal) {
            return;
        }

        $terminal->onTerminalLost($this->handleTerminalLost(...));

        if (!function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);

        foreach ([SIGTERM, SIGHUP] as $signal) {
            $this->previousSignalHandlers[$signal] = pcntl_signal_get_handler($signal);
            // On the loop rather than in the handler: an async signal lands between any two
            // opcodes, the middle of a frame included.
            pcntl_signal($signal, fn () => Loop::get()->defer($this->shutdownFromSignal(...)));
        }
    }

    private function restoreSignalHandlers(): void
    {
        foreach ($this->previousSignalHandlers as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }

        $this->previousSignalHandlers = [];
    }

    /**
     * Upstream's `shutdown({fromSignal: true})`: the session first, then the terminal, and the
     * resume command kept (OSC 7577), since a terminal closing is when it is needed. Nothing is
     * printed after: `quietExit()`.
     */
    private function shutdownFromSignal(): void
    {
        if ($this->shuttingDown || !$this->running) {
            return;
        }

        $this->shuttingDown = true;
        $this->stop(sessionFirst: true);
    }

    /**
     * Upstream's `handleTerminalLost()` (#12317): "No output can be shown and no input can arrive
     * anymore, so running on would leave a headless process nobody can reach." Like the signal
     * shutdown it settles the session and emits `session_shutdown`, so the aborted turn is saved and
     * extensions stop their work, but it writes nothing to the terminal — `ProcessTerminal` drops
     * every write by now — and records the loss instead, for the next start to say why pig
     * disappeared. A shutdown already under way (SIGHUP) finishes on its own and records nothing.
     * Either way pig exits with 129 (128 + SIGHUP), after at most five seconds.
     */
    private function handleTerminalLost(TerminalLostError $error): void
    {
        // Told after a shutdown finished — the signal's, whose last writes found the terminal gone —
        // there is nothing left to bound.
        if ($this->terminalLost || $this->stopped) {
            return;
        }

        $this->terminalLost = true;
        $this->exitCode = 129;
        $deadline = Loop::get()->delay(self::TERMINAL_LOST_EXIT_TIMEOUT, static function (): never {
            exit(129);
        });

        if ($this->shuttingDown || !$this->running) {
            return;
        }

        $this->shuttingDown = true;

        if (!$this->session->isIncognito()) {
            CrashLog::record('terminal_lost', $error, $this->session->store()?->path, $this->cwd);
        }

        $this->stop(sessionFirst: true);
        // Settled: `bin/pig` exits with 129 from here, without waiting out the deadline.
        Loop::get()->cancel($deadline);
    }

    /**
     * True when pig was ended by a signal or by its terminal going away: `bin/pig` then prints
     * nothing on the way out, as upstream's signal and terminal-lost shutdowns print nothing.
     */
    public function quietExit(): bool
    {
        return $this->shuttingDown;
    }

    // ---- putting it on the screen ------------------------------------------------------

    /**
     * A throw out of a loop callback becomes a line in the transcript instead of the end.
     *
     * `Loop` rethrows by default, and this is the caller that says otherwise — the one place in
     * pig with somewhere to report to. What it buys is the five entries in the traps that all
     * begin the same way: a render that threw took the **whole session** with it, because
     * `render()` runs inside the loop's own callback and there was nothing above it to catch.
     * Each of those was fixed at its source; this is the net under the next one.
     *
     * **Deduplicated by message, and that is not a nicety.** A `render()` that throws throws
     * again on the next tick, so without this the transcript fills with one line per frame and
     * the thing it is trying to tell you scrolls away — the same reason
     * `ToolExecutionComponent`'s renderer fallback reports once per call rather than per draw.
     *
     * The session stays up, which is the whole point and also the risk: a component that cannot
     * draw will keep not drawing, and the person sees a red line rather than a crash. That is
     * the trade the developer chose, and it is the one workerman makes.
     */
    private function reportLoopFailures(): void
    {
        $said = [];

        Loop::get()->setErrorHandler(function (Throwable $error) use (&$said): void {
            $message = $error->getMessage();

            if (isset($said[$message])) {
                return;
            }

            $said[$message] = true;
            $this->sayError($message);
            Logger::error("Loop error: {$message}", ['trace' => $error->getTraceAsString()]);

            // Survived, drawn, and written down: a throw the loop had to catch is a pig bug by
            // definition, and `/bug` attaches these. Once per message, like the line above.
            if (!$this->session->isIncognito()) {
                CrashLog::record('loop_error', $error, $this->session->store()?->path, $this->cwd);
            }
        });
    }

    public function setToolsExpanded(bool $expanded): void
    {
        $this->expanded = $expanded;
        $this->builtInHeader?->setExpanded($this->expanded);
        foreach ($this->loadedResourcesContainer->children() as $child) {
            if ($child instanceof ExpandableText) {
                $child->setExpanded($this->expanded);
            }
        }

        foreach ($this->chat->children() as $child) {
            if ($child instanceof ToolExecutionComponent
                || $child instanceof BashExecutionComponent
                || $child instanceof CompactionComponent
                || $child instanceof BranchSummaryComponent
                || $child instanceof CustomMessageComponent
                || $child instanceof SkillInvocationMessageComponent
            ) {
                $child->setExpanded($this->expanded);
            }
        }

        $this->tui->requestRender();
    }

    private function layout(): void
    {
        // Upstream's `BuiltInHeader`: built on demand, so it follows theme changes. It reads the
        // key bindings, which change only on `/reload`, and that invalidates it.
        $headerContainer = new Container();

        // `quietStartup: true` silences the header too; upstream mounts an empty text in its place.
        if ($this->shouldShowStartupHeader()) {
            $this->builtInHeader = new ExpandableText(
                fn (): string => $this->builtInHeaderText(expanded: false),
                fn (): string => $this->builtInHeaderText(expanded: true),
                $this->expanded,
                1,
                0,
            );
            $headerContainer->addChild(new Spacer(1));
            $headerContainer->addChild($this->builtInHeader);
            $headerContainer->addChild(new Spacer(1));
        }

        // Upstream's `Model scope: …` startup notice (#11512 moved it into the fullscreen header so
        // it does not stay in the shell). pig draws both modes from this one tree, so it is here in
        // both. A `ThemedText`, so it follows theme changes.
        if ($this->modelScopeNotice() !== null) {
            $headerContainer->addChild(new ThemedText(fn (): string => $this->modelScopeNotice() ?? '', 1, 0));
            $headerContainer->addChild(new Spacer(1));
        }

        // One component tree for both renderers, as upstream keeps it: regular mode mounts these
        // in order, fullscreen mounts the same ones and draws the `ChatViewport` laid over them.
        // Upstream's `headerContainer`, `loadedResourcesContainer` and `chatContainer`, with pig's
        // extension header (upstream swaps it in for the built-in one) above them.
        $document = new WindowedContainer();
        $document->addChild($this->customHeader);
        $document->addChild($headerContainer);
        $document->addChild($this->loadedResourcesContainer);
        $document->addChild($this->chat);
        $this->documentContainer = $document;
        $this->showLoadedResources(force: false, showDiagnosticsWhenQuiet: true);

        // Upstream's dock slots: status, widgets above (with the spacer over the editor), editor,
        // widgets below, footer. pig's in-dock dialogs ride with the status — below what is
        // happening and directly above the editor, because it is the thing being answered — and
        // its extension footer with the footer.
        $statusSlot = new Container();
        $statusSlot->addChild($this->status);
        $statusSlot->addChild($this->overlay);
        $widgetsAboveSlot = new Container();
        $widgetsAboveSlot->addChild($this->widgetsAbove);
        $widgetsAboveSlot->addChild(new Spacer(1));
        $footerSlot = new class ($this->footer, $this->customFooter) implements Component {
            public function __construct(
                private readonly FooterComponent $footer,
                private readonly Container $customFooter,
            ) {
            }

            #[\Override]
            public function invalidate(): void
            {
                $this->footer->invalidate();
                $this->customFooter->invalidate();
            }

            #[\Override]
            public function render(int $width): array
            {
                return $this->customFooter->children() !== []
                    ? $this->customFooter->render($width)
                    : $this->footer->render($width);
            }
        };

        $workspace = $this->ui->workspaceView(
            open: $this->settings->tuiWorkspaceOpen(),
            width: $this->settings->tuiWorkspaceWidth(),
            remember: fn (bool $open, int $width) => $this->settings->setTuiWorkspace($open, $width),
            toggleHint: fn (): string => $this->keybindings->keysFor('app.workspace.toggle') === [] ? '' : $this->keybindings->display('app.workspace.toggle'),
        );
        $divider = new WorkspaceDivider($workspace, fn (): int => $this->tui->terminal->columns(), fn (): int => $this->tui->terminal->rows());
        $this->viewport = ChatViewport::create(
            document: $document,
            pendingMessages: $this->pending,
            status: $statusSlot,
            editor: $this->editorSlot,
            footer: $footerSlot,
            widgetsAbove: $widgetsAboveSlot,
            widgetsBelow: $this->widgetsBelow,
            scrollbar: $this->settings->fullscreenScrollbar(),
            scrollbarTrackStyle: fn (string $text): string => Themes::theme()->fg('scrollbarTrack', $text),
            scrollbarThumbStyle: fn (string $text): string => Themes::theme()->fg('scrollbarThumb', $text),
            workspace: $workspace,
            workspaceDivider: $divider,
        );

        $this->mountedComponents = [$document, $this->pending, $statusSlot, $widgetsAboveSlot, $workspace, $this->editorSlot, $this->widgetsBelow, $footerSlot];
        $this->mountInteractiveTui($this->renderer, $this->mountedComponents);
        $this->tui->setFocus($this->editor);
    }

    /** Upstream's `mountInteractiveTui()`. */
    private function mountInteractiveTui(TuiBase $tui, array $components): void
    {
        foreach ($components as $component) {
            $tui->addChild($component);
        }
        if ($tui instanceof TuiAltScreen) {
            $tui->setLayoutRoot($this->viewport?->root ?? throw new \LogicException('Fullscreen layout is not initialized'));
        }
    }

    /** Upstream's `createInteractiveTui()` call, with this session's settings. */
    private function createRenderer(Terminal $terminal, string $mode, bool $showHardwareCursor): TuiBase
    {
        return TuiRenderer::createInteractiveTui(
            $terminal,
            $mode,
            $showHardwareCursor,
            $this->clipboard,
            $this->scrollToEndIndicator(...),
            self::openInBrowser(...),
            $this->settings->fullscreenCopyOnSelect(),
            $this->settings->fullscreenWheelScrollLines(),
        );
    }

    /**
     * Upstream's `switchTuiMode()`: move the same component tree onto a new renderer on the same
     * terminal. Refused while an overlay is shown, which upstream says in the status line.
     *
     * @param 'regular'|'fullscreen' $mode
     */
    private function switchTuiMode(string $mode): bool
    {
        $previousUi = $this->renderer;
        if ($mode === $previousUi->mode) {
            return true;
        }
        if ($previousUi->hasOverlayEntries()) {
            return false;
        }

        $components = $previousUi->children();
        $focus = $previousUi->getFocusedComponent();
        $terminal = $previousUi->terminal;
        $showHardwareCursor = $previousUi->getShowHardwareCursor();
        $clearOnShrink = $previousUi->getClearOnShrink();
        $onDebug = $previousUi->onDebug;
        if ($previousUi instanceof TuiMainScreen) {
            $this->mainScreenRenderState = $previousUi->captureRenderState();
        }

        $previousUi->stop(new TuiStopOptions(preserveScreen: true));
        $previousUi->setFocus(null);
        $previousUi->clear();
        if ($previousUi instanceof TuiAltScreen) {
            $previousUi->setLayoutRoot(null);
        }

        $nextUi = $this->createRenderer($terminal, $mode, $showHardwareCursor);
        $nextUi->setClearOnShrink($clearOnShrink);
        $nextUi->onDebug = $onDebug;
        $this->listenForSuspendSignal($nextUi);
        if ($nextUi instanceof TuiMainScreen && $this->mainScreenRenderState !== null) {
            $nextUi->restoreRenderState($this->mainScreenRenderState);
        }
        $this->renderer = $nextUi;
        $this->tuiMode = $mode;
        $this->mountInteractiveTui($nextUi, $components);
        $nextUi->invalidate();
        $nextUi->setFocus($focus);
        $nextUi->start();
        $this->ui->rebindTerminalInputListeners();
        $this->themeController->rebindTui();
        // Stopping the old renderer stopped the terminal, which cleared the tab's progress.
        if ($this->session->isStreaming() || $this->session->isCompacting()) {
            $this->terminalProgress(true);
        }

        return true;
    }

    /**
     * Upstream's `stopInteractiveTui()`, except for how the transcript reaches the normal screen.
     *
     * Upstream moves the tree to a regular renderer (`switchTuiMode()`), which leaves the
     * alternate screen in a write of its own, invalidates every component and only then renders
     * the conversation again: for as long as that takes, the terminal shows the normal screen as
     * it was before pig started, and on a long conversation that is a visible jump on `/quit`.
     * `TuiAltScreen::afterTerminalStop()` renders the document first, from the frames it already
     * has, and leaves the alternate screen and prints it in one synchronized write. The
     * developer's choice; see docs/dev/decisions.md.
     */
    private function stopInteractiveTui(string $fullscreenExitOutput): void
    {
        $fullscreen = $this->renderer instanceof TuiAltScreen;
        if ($fullscreen) {
            while ($this->renderer->hasOverlayEntries()) {
                $this->renderer->hideOverlay();
            }
        }
        $this->tui->stop(new TuiStopOptions(preserveScreen: $fullscreen && $fullscreenExitOutput === 'resume-hint'));
    }

    private function scrollToEndIndicator(): string
    {
        $shortcut = $this->keybindings->display('tui.altScreen.bottom') ?: 'Ctrl+End';
        $label = " ↓ Jump to latest message" . ($shortcut !== '' ? " · {$shortcut}" : '') . ' ';

        return Themes::theme()->bg('selectedBg', Themes::theme()->fg('text', $label));
    }

    /**
     * The lines at the top, and the full list behind ctrl+o. Upstream's `BuiltInHeader` text as
     * its terminals without the logo get it: "Pig vX", then the key hints, each key dim and what it
     * does muted (upstream's `keyHint()`). What was loaded is drawn under it by
     * `showLoadedResources()`, one section each.
     *
     * One line of keys rather than a column of thirteen, which is what upstream settled
     * on: the list was taller than most of the conversations it sat above. The rest is
     * still there, one key away, for the session where someone needs it.
     */
    private function builtInHeaderText(bool $expanded): string
    {
        $theme = Themes::theme();
        $summaryStr = implode($theme->fg('muted', ' · '), array_map(
            static fn (array $hint): string => $theme->fg('dim', $hint[0]) . $theme->fg('muted', " {$hint[1]}"),
            self::SUMMARY,
        ));

        $lines = [
            // The `v` only before a release number: a checkout's `dev-main` or
            // `1.0.0+no-version-set` is not a version, and `vdev-main` read as one.
            PigLogo::wordmark() . ' ' . $theme->fg('dim', Version::isRelease($this->version) ? "v{$this->version}" : $this->version),
            $summaryStr,
        ];

        $onboarding = Themes::theme()->fg('dim', 'Pig can explain its own features and look up its docs. Ask it how to use or extend Pig.');

        if (!$expanded) {
            return implode("\n", [
                ...$lines,
                Themes::theme()->fg('dim', 'Press ctrl+o to show full startup help' . ($this->shouldShowStartupDetails() ? ' and loaded resources' : '') . '.'),
                '',
                $onboarding,
            ]);
        }

        return implode("\n", [
            ...$lines,
            '',
            ($this->keysAndCommands())(),
            '',
            $onboarding,
        ]);
    }

    /**
     * Upstream's `showLoadedResources()`: what was loaded into this session, one `ExpandableText`
     * per section under the header, then a warning block per kind of resource that had problems.
     * Idempotent — it clears the container first — so `/reload` calls it again to rebuild.
     *
     * Collapsed, the sections are compact lists; ctrl+o expands them with the header.
     */
    private function showLoadedResources(bool $force = false, bool $showDiagnosticsWhenQuiet = false): void
    {
        // Resource rendering is idempotent; chat clears no longer clear this separate container.
        $this->loadedResourcesContainer->clear();

        $showListing = $force || $this->shouldShowStartupDetails();
        $showDiagnostics = $showListing || $showDiagnosticsWhenQuiet;

        $sectionHeader = static fn (string $name): string => Themes::theme()->fg('mdHeading', "[{$name}]");
        // Bodies are built on demand so the listing follows theme changes.
        $addLoadedSection = function (string $name, Closure $collapsedBody, ?Closure $expandedBody = null) use ($sectionHeader): void {
            $expandedBody ??= $collapsedBody;
            $section = new ExpandableText(
                static fn (): string => $sectionHeader($name) . "\n" . $collapsedBody(),
                static fn (): string => $sectionHeader($name) . "\n" . $expandedBody(),
                $this->expanded,
                0,
                0,
            );
            $this->loadedResourcesContainer->addChild($section);
            $this->loadedResourcesContainer->addChild(new Spacer(1));
        };

        if ($showListing) {
            $contextFiles = $this->contextFiles;
            if ($contextFiles !== []) {
                $this->loadedResourcesContainer->addChild(new Spacer(1));
                $contextList = fn (bool $compact): string => Themes::theme()->fg('muted', '  ' . implode(', ', array_unique(array_map(
                    fn (ContextFile $file): string => $compact ? basename($file->path) : $this->formatDisplayPath($file->path),
                    $contextFiles,
                ))));
                $addLoadedSection('Context', static fn (): string => $contextList(true), static fn (): string => $contextList(false));
            }

            $skillNames = array_map(static fn (Skill $skill): string => $skill->name, $this->skills);
            if ($skillNames !== []) {
                $addLoadedSection('Skills', static fn (): string => Themes::theme()->fg('muted', '  ' . implode(', ', $skillNames)));
            }

            $templateNames = array_map(static fn (PromptTemplate $command): string => "/{$command->name}", $this->fileCommands);
            if ($templateNames !== []) {
                sort($templateNames);
                $addLoadedSection('Prompts', static fn (): string => Themes::theme()->fg('dim', '  ' . implode(', ', $templateNames)));
            }

            $extensions = $this->discoveredExtensions();
            if ($extensions !== []) {
                $addLoadedSection('Extensions', static fn (): string => Themes::theme()->fg('muted', '  ' . implode(', ', $extensions)));
            }

        }

        if ($showDiagnostics) {
            $skillDiagnostics = $this->skillDiagnostics;
            if ($skillDiagnostics !== []) {
                $warningLines = fn (): string => $this->formatDiagnostics($skillDiagnostics);
                $this->loadedResourcesContainer->addChild(
                    new ThemedText(static fn (): string => Themes::theme()->fg('warning', '[Skill warnings]') . "\n" . $warningLines(), 0, 0),
                );
                $this->loadedResourcesContainer->addChild(new Spacer(1));
            }

            $extensionDiagnostics = $this->extensionDiagnostics;
            if ($extensionDiagnostics !== []) {
                $warningLines = fn (): string => $this->formatDiagnostics($extensionDiagnostics);
                $this->loadedResourcesContainer->addChild(
                    new ThemedText(static fn (): string => Themes::theme()->fg('warning', '[Extension issues]') . "\n" . $warningLines(), 0, 0),
                );
                $this->loadedResourcesContainer->addChild(new Spacer(1));
            }
        }
    }

    /**
     * Upstream's `shouldShowStartupHeader()`: hidden only by `quietStartup: true`, unless `--verbose`.
     */
    private function shouldShowStartupHeader(): bool
    {
        return $this->verbose || $this->settings->quietStartup() !== true;
    }

    /**
     * Upstream's `getModelScopeNotice()`: `Model scope: sonnet:high, haiku (Ctrl+P to cycle)`, each
     * model with the level its pattern named. Null without a scope, or when the startup details
     * are hidden.
     */
    private function modelScopeNotice(): ?string
    {
        $scope = $this->session->modelScope();

        if ($scope === [] || !$this->shouldShowStartupDetails()) {
            return null;
        }

        $theme = Themes::theme();
        $models = implode(', ', array_map(
            static fn (ModelChoice $choice): string => $choice->model->id . ($choice->explicitThinking ? ":{$choice->thinking->value}" : ''),
            $scope,
        ));
        // Upstream's `formatKeyText(keys.join("/"), { capitalize: true })`.
        $keys = (string) preg_replace_callback(
            '#(^|[+/])([a-z])#',
            static fn (array $m): string => $m[1] . strtoupper($m[2]),
            $this->keybindings->keyText('app.model.cycleForward'),
        );
        $hint = $keys === '' ? '' : $theme->fg('muted', " ({$keys} to cycle)");

        return $theme->fg('dim', "Model scope: {$models}{$hint}");
    }

    /** Upstream's `shouldShowStartupDetails()`: the loaded resources, hidden by `quietStartup: true` or `header`. */
    private function shouldShowStartupDetails(): bool
    {
        return $this->verbose || $this->settings->quietStartup() === false;
    }

    /**
     * Upstream's `formatDiagnostics()`, for the diagnostics pig has: each with its path. pig's
     * loaders report no name collisions, so upstream's grouped `"name" collision:` form has nothing
     * to draw.
     *
     * @param list<array{type: 'error'|'warning', message: string, path: string}> $diagnostics
     */
    private function formatDiagnostics(array $diagnostics): string
    {
        $lines = [];
        foreach ($diagnostics as $d) {
            $color = $d['type'] === 'error' ? 'error' : 'warning';
            $lines[] = Themes::theme()->fg($color, '  ' . $this->formatDisplayPath($d['path']));
            $lines[] = Themes::theme()->fg($color, "    {$d['message']}");
        }

        return implode("\n", $lines);
    }

    /**
     * Labels of loaded hooks and extensions from standard locations — not the built-ins, which
     * upstream marks `hidden` and leaves out of [Extensions] (`BuiltinExtensions`).
     *
     * @return list<string>
     */
    private function discoveredExtensions(): array
    {
        $extraPaths = [];
        if ($this->extensionRunner !== null && !$this->extensionRunner->isEmpty()) {
            $extraPaths = $this->extensionRunner->paths();
        }

        foreach ($this->extensions as $ext) {
            $extraPaths[] = is_string($ext) ? $ext : $ext->path;
        }

        return ExtensionDiscovery::discover($extraPaths, ExtensionDiscovery::packageLabels($this->cwd, $this->settings));
    }

    /**
     * Format an absolute path with leading ~ for the user's home directory.
     */
    private function formatDisplayPath(string $path): string
    {
        $home = Env::home();
        if ($home !== null && $home !== '' && str_starts_with($path, $home)) {
            return '~' . substr($path, strlen($home));
        }

        return $path;
    }

    /** The keys worth knowing before the first prompt, on one line: key, then what it does. */
    private const array SUMMARY = [
        ['escape', 'interrupt'],
        ['ctrl+c/ctrl+d', 'clear/exit'],
        ['/', 'commands'],
        ['!', 'bash'],
        ['ctrl+o', 'more'],
    ];

    /** @var array<string, string> */
    /**
     * The keys the application binds, by action where `keybindings.json` can move them and by
     * key where it cannot (shift+ctrl+d belongs to the terminal layer, `/` `@` `!` to
     * the prompt). `keys()` turns this into the table the banner and `/help` print, with the
     * key each action is *actually* on — a help screen that names ctrl+o for a key somebody
     * moved to ctrl+e is a help screen that lies.
     */
    private const array KEYS = [
        'app.interrupt' => 'interrupt the agent',
        'app.clear' => 'clear the prompt, twice to exit',
        'app.exit' => 'exit from an empty prompt',
        'app.suspend' => 'suspend',
        'app.clipboard.pasteImage' => 'paste, including an image from the clipboard',
        'app.editor.external' => 'edit the prompt in $VISUAL or $EDITOR',
        'app.message.copy' => 'copy the selection in fullscreen, otherwise the last answer',
        'app.message.followUp' => 'while the agent works: queue for after the turn (enter steers)',
        'app.message.dequeue' => 'take the queued messages back into the prompt',
        'app.thinking.cycle' => 'cycle the thinking level',
        'shift+ctrl+d' => 'write a debug log: this frame, its line widths, the conversation',
        'app.model.cycleForward' => 'next model',
        'app.model.cycleBackward' => 'previous model',
        'app.model.select' => 'choose a model from the list',
        'app.tools.expand' => 'show more: tool output, and this list',
        'app.workspace.toggle' => 'show or hide Workspace',
        'app.workspace.widen' => 'widen Workspace in fullscreen',
        'app.workspace.narrow' => 'narrow Workspace in fullscreen',
        'app.thinking.toggle' => 'show or hide thinking',
        '/' => 'commands',
        '@' => 'files',
        '!' => 'run a command, and let the model see the output',
        '!!' => 'run a command and keep it out of the conversation',
    ];

    /** @return array<string, string> key label => what it does, with the bindings applied */
    private function keys(): array
    {
        $rows = [];

        foreach (self::KEYS as $what => $does) {
            $label = str_starts_with($what, 'app.') ? $this->keybindings->label($what) : $what;
            $rows[$label] = $does;
        }

        return $rows;
    }

    /**
     * What the prompt itself answers to, which is upstream's `/hotkeys` table.
     *
     * **Every one of these worked before it was written down, and that is why it is here.**
     * `Editor` has answered to all of them since it was ported; `KEYS` above holds the keys the
     * *application* binds, so the editing ones were listed in neither place — a person had ctrl+w,
     * ctrl+u, ctrl+k, word movement and the prompt history and no way to find out. `/help` says it
     * shows "the keys and commands", and a claim a screen does not keep is the thing this
     * repository treats as a defect rather than as a missing nicety.
     *
     * One table rather than upstream's second command, because pig already prints the keys in two
     * places — `/help` and ctrl+o — and a third list of keys is a third thing to keep in step.
     * Kept by hand, as upstream's is: when `Editor::editingKey()` grows an arm, this is where it
     * gets its name, and `testEveryKeyTheEditorAnswersToIsNamedSomewhere` is what notices.
     */
    private const array EDITING_KEYS = [
        'tui.input.submit' => 'send',
        'tui.input.newLine' => 'a new line',
        'tui.editor.cursorUp' => 'the previous thing you said, from an empty prompt',
        'tui.input.tab' => 'complete a path, or take what is offered',
        'tui.editor.cursorLineStart' => 'start of the line',
        'tui.editor.cursorLineEnd' => 'end of the line',
        'tui.editor.cursorWordLeft' => 'back a word',
        'tui.editor.cursorWordRight' => 'on a word',
        'tui.editor.deleteWordBackward' => 'delete the word behind',
        'tui.editor.deleteWordForward' => 'delete the word ahead',
        'tui.editor.deleteToLineStart' => 'delete back to the start of the line',
        'tui.editor.deleteToLineEnd' => 'delete on to the end of the line',
        'tui.editor.yank' => 'put back what was last deleted',
        'tui.editor.yankPop' => 'straight after that, the deletion before it instead',
        'tui.editor.undo' => 'undo',
        'tui.editor.jumpForward' => 'jump to the next occurrence of the character typed next',
        'tui.editor.jumpBackward' => 'jump back to the character typed next',
        'tui.editor.historyPrevious' => 'the previous prompt, wherever the cursor is',
        'tui.editor.historyNext' => 'the next prompt, wherever the cursor is',
    ];

    /**
     * `EDITING_KEYS` with the keys each action is on — every key, joined by `/`, because the
     * second is often the one somebody's terminal can send. An action with no key is left out:
     * the dedicated history keys are unbound until a `keybindings.json` gives them one.
     *
     * @return array<string, string> key label => what it does
     */
    private function editingKeys(): array
    {
        $rows = [];

        foreach (self::EDITING_KEYS as $action => $does) {
            $keys = $this->keybindings->keysFor($action);

            if ($keys !== []) {
                $rows[implode('/', $keys)] = $does;
            }
        }

        return $rows;
    }

    // ---- keys ---------------------------------------------------------------------------

    private function bindKeys(): void
    {
        // The renderer has intercepted shift+ctrl+d since it was ported — the predicate, the field and the
        // setter were all there — and nothing ever called the setter, so the one key that works
        // whatever holds the focus did nothing. The same shape as ctrl+p: machinery wired at one
        // end. Not on the editor, because the point of it is that the editor may not be listening.
        $this->renderer->onDebug = $this->writeDebugLog(...);

        // Bound by *action*, upstream's names: which key each one is on is `Keybindings`'
        // business, and the editor claims whatever keys the bindings say — so a `keybindings.json`
        // that moves ctrl+o to ctrl+e frees ctrl+o for the text field in the same move.
        $this->editor->on('app.interrupt', $this->interrupt(...));
        $this->editor->on('app.clear', $this->onCtrlC(...));
        $this->editor->on('app.exit', $this->quit(...));
        $this->editor->on('app.suspend', $this->suspend(...));
        $this->editor->on('app.thinking.cycle', $this->cycleThinking(...));

        // `CustomEditor` has always claimed these two — taken them off the text field — and
        // nothing was listening: upstream binds them to cycling the model, and pig had the keys
        // reserved for a method it never ported. A key that is taken away and then does nothing
        // is worse than either.
        $this->editor->on('app.model.cycleForward', fn () => $this->cycleModel());
        $this->editor->on('app.model.cycleBackward', fn () => $this->cycleModel(backward: true));

        // And ctrl+l, which was the third of them: claimed since it was ported, bound to nothing,
        // and the one key in the set a terminal already has a meaning for — so pressing it out of
        // habit to clear the screen did not even do that. Upstream's `onCtrlL` opens its model
        // selector, which is `/model` with nothing after it here.
        $this->editor->on('app.model.select', fn () => $this->showModels(''));
        $this->editor->on('app.message.copy', fn () => $this->copyLastAnswer(flashConfirmation: true, preferSelection: true));
        $this->editor->on('app.message.followUp', $this->followUp(...));
        $this->editor->on('app.message.dequeue', $this->dequeue(...));
        $this->editor->on('app.editor.external', function (): void {
            // In a fiber of its own, the same reason `send()` is: this runs inside the
            // input callback, and it suspends — which would suspend the loop that called it.
            Async::spawn($this->editPromptExternally(...));
        });

        $this->editor->on('app.tools.expand', function (): void {
            $this->setToolsExpanded(!$this->expanded);
        });

        $this->editor->on('app.workspace.toggle', function (): void {
            $workspace = $this->viewport?->workspace;
            if ($workspace?->hasSections()) {
                $workspace->toggle();
                $this->tui->requestRender();
            }
        });
        $this->editor->on('app.workspace.widen', fn () => $this->resizeWorkspace(4));
        $this->editor->on('app.workspace.narrow', fn () => $this->resizeWorkspace(-4));

        $this->editor->on('app.thinking.toggle', function (): void {
            $this->useHideThinking(!$this->hideThinking);
            $this->say($this->hideThinking ? 'Thinking hidden' : 'Thinking shown');
        });

        // Upstream's four session actions, unbound by default: `/new`, `/tree`, `/fork` and
        // `/resume` on a key for whoever gives them one in `keybindings.json`.
        // Each in a fiber of its own, as the slash commands run: starting a session emits hook
        // events that may suspend, and this is the input callback.
        $this->editor->on('app.session.new', fn () => Async::spawn($this->newSession(...)));
        $this->editor->on('app.session.tree', fn () => Async::spawn(fn () => $this->showTree()));
        $this->editor->on('app.session.fork', fn () => Async::spawn($this->showForkPoints(...)));
        $this->editor->on('app.session.resume', fn () => Async::spawn($this->showSessions(...)));

        // `tui.editor.pageUp`/`pageDown` move by 30% of the terminal, as upstream's do.
        $this->editor->setTerminalRows(fn (): int => $this->tui->terminal->rows());

        foreach ($this->extensionRunner?->shortcuts() ?? [] as $spec) {
            $this->editor->registerShortcut(
                $spec['key'],
                function () use ($spec): void {
                    Async::spawn(function () use ($spec): void {
                        try {
                            ($spec['handler'])($this->extensionRunner->context());
                        } catch (\Throwable $e) {
                            $this->sayError("Shortcut error ({$spec['key']}): {$e->getMessage()}");
                        }
                    });
                },
                $spec['description'],
            );
        }
    }

    private function resizeWorkspace(int $delta): void
    {
        $workspace = $this->viewport?->workspace;
        $columns = $this->tui->terminal->columns();
        if (!$this->renderer instanceof TuiAltScreen || $columns < WorkspaceView::WIDE_THRESHOLD
            || !$workspace?->hasSections() || !$workspace->isOpen()) {
            return;
        }
        $width = $workspace->effectiveWidth($columns);
        $target = WorkspaceView::clampWidth(min($columns - WorkspaceView::MIN_CHAT_WIDTH - WorkspaceView::DIVIDER_WIDTH, $width + $delta));
        if ($target !== $width) {
            $workspace->resize($target);
            $this->tui->requestRender();
        }
    }

    /**
     * Show or hide thinking, everywhere it is already drawn as well as from here on.
     *
     * Split out of the ctrl+t handler so `/settings` sets the same thing the same way —
     * two places writing the setting and only one of them telling the components on
     * screen is how a toggle comes to half work.
     */
    /**
     * Upstream's `getMarkdownTransformers()`: the Mermaid diagrams first, then whatever the
     * extensions registered.
     *
     * @return list<Closure(string, array<string, mixed>): string>
     */
    private function markdownTransformers(): array
    {
        // Diagrams in user and assistant text and in summaries the model wrote; not in thinking or
        // the other surfaces (upstream's).
        $this->mermaidTransformer ??= MarkdownTransform::only(MermaidTransformer::create(
            fn (): string => $this->settings->mermaidRenderingMode(),
        ), ['user', 'assistant', 'summary']);

        return [$this->mermaidTransformer, ...($this->extensionRunner?->markdownTransformers() ?? [])];
    }

    /** Upstream's `onMermaidRenderingModeChange`: saved, and every message drawn again with it. */
    private function useMermaidRenderingMode(string $mode): void
    {
        $this->settings->setMermaidRenderingMode(in_array($mode, Settings::MERMAID_MODES, true) ? $mode : 'streaming');
        $this->chat->invalidate();
        $this->tui->requestRender();
    }

    private function useHideThinking(bool $hide): void
    {
        $this->hideThinking = $hide;
        $this->settings->setHideThinking($hide);

        foreach ($this->chat->children() as $child) {
            if ($child instanceof AssistantMessageComponent) {
                $child->setHideThinking($hide);
            }
        }
    }

    /**
     * Draw pictures, or name them — here and in everything already on screen.
     *
     * Same shape and same reason as `useHideThinking()`: the setting is one a transcript
     * already drawn has an opinion about, so every `ToolExecutionComponent` in it is told.
     */
    /** Upstream's `onAutocompleteMaxVisibleChange`: saved, and on the editor that is up. */
    private function useAutocompleteMaxVisible(int $maxVisible): void
    {
        $this->settings->setAutocompleteMaxVisible($maxVisible);
        $this->defaultEditor->setAutocompleteMaxVisible($maxVisible);

        if ($this->editor !== $this->defaultEditor) {
            $this->editor->setAutocompleteMaxVisible($maxVisible);
        }
    }

    /** Upstream's `onImageWidthCellsChange`: saved, and on every picture already drawn. */
    private function useImageWidthCells(int $width): void
    {
        $this->settings->setImageWidthCells($width);

        foreach ($this->chat->children() as $child) {
            if ($child instanceof ToolExecutionComponent) {
                $child->setImageWidthCells($width);
            }
        }
    }

    private function useShowImages(bool $show): void
    {
        $this->showImages = $show;
        $this->settings->setShowImages($show);

        foreach ($this->chat->children() as $child) {
            if ($child instanceof ToolExecutionComponent) {
                $child->setShowImages($show);
            }
        }
    }

    /**
     * Stop the agent, and give back whatever was queued.
     *
     * Into the editor, in front of the text already there: someone who interrupts has
     * changed their mind about what they asked for, and the words they typed while
     * waiting are the start of what they want instead.
     */
    /** When the last Escape on an empty prompt was pressed, for `doubleEscape()`. */
    private float $lastEscapeAt = 0.0;

    /**
     * Upstream's double-escape: Escape twice within half a second on an empty prompt opens `/tree`,
     * or `/fork`'s list, as `doubleEscapeAction` says — or nothing at all with `none`.
     */
    private function doubleEscape(): void
    {
        $action = $this->settings->doubleEscapeAction();

        if (trim($this->editor->text()) !== '' || $action === 'none') {
            return;
        }

        $now = microtime(true);

        if ($now - $this->lastEscapeAt >= 0.5) {
            $this->lastEscapeAt = $now;

            return;
        }

        $this->lastEscapeAt = 0.0;
        $action === 'tree' ? $this->showTree() : $this->showForkPoints();
    }

    private function interrupt(): void
    {
        // First, because it is the most recent thing the person started and the only one that
        // can be waiting on somebody else's server for a quarter of an hour.
        if ($this->signingIn !== null) {
            $this->signingIn->abort('Cancelled');

            return;
        }

        if ($this->compaction !== null) {
            $this->compaction->abort('Cancelled');

            return;
        }

        if ($this->session->isBashRunning()) {
            $this->session->abortBash();

            return;
        }

        if ($this->working === null) {
            $this->doubleEscape();

            return;
        }

        $queued = $this->session->clearQueue();
        $text = implode("\n\n", array_filter([...$queued, $this->editor->expandedText()], static fn (string $t): bool => trim($t) !== ''));

        $this->editor->setText($text);
        $this->showQueue();

        // The session's and not the agent's, which is what this was and what made two labels on
        // this screen promise something the key did not do: a retry counting down says "esc to
        // stop" and a summariser says "esc to cancel", and both of them happen *between* runs,
        // where `$this->agent` has no controller to raise. `AgentSession::abort()` reaches all
        // three. The future is not awaited on purpose — this runs inside the loop's own input
        // callback, and waiting here would suspend the loop that has to deliver the next key.
        $this->session->abort();
    }

    private function onCtrlC(): void
    {
        $now = microtime(true);

        if ($now - $this->lastCtrlC < self::DOUBLE_PRESS) {
            $this->quit();

            return;
        }

        $this->lastCtrlC = $now;
        $this->editor->setText('');
        $this->tui->requestRender();
    }

    /**
     * Hand the terminal back to the shell until someone types `fg`.
     *
     * The TUI has to be stopped first — raw mode and a hidden cursor belong to a program
     * that is running, and a suspended one leaves the shell with neither.
     */
    private function suspend(): void
    {
        if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
            $this->say('Suspending needs ext-posix and ext-pcntl');

            return;
        }

        $this->tui->stop();

        pcntl_signal(SIGCONT, function (): void {
            $this->tui->start();
            $this->programResume?->reportAgain();
            $this->tui->requestRender(true);
        });

        // stop() above removed the renderer's SIGTSTP handler, so this one gets the default action
        // and stops the process instead of coming back here.
        posix_kill(posix_getpid(), SIGTSTP);
    }

    /**
     * An external SIGTSTP (`kill -TSTP`) restores the terminal like Ctrl+Z (upstream #12272). The
     * renderer listens only while it owns the terminal. Without ext-pcntl there is no signal to
     * listen to, and Ctrl+Z says why it cannot suspend.
     */
    private function listenForSuspendSignal(TuiBase $renderer): void
    {
        if (function_exists('pcntl_signal')) {
            $renderer->setSuspendSignalHandler($this->suspend(...));
        }
    }

    /**
     * Ctrl+G: edit what is in the prompt in a real editor.
     *
     * Upstream's `openExternalEditor()`. `CustomEditor` has reported this key since it was
     * ported and nothing was listening, so pressing it did nothing at all.
     *
     * Allowed while the agent is working, which is the case it is most wanted for: the
     * model is busy and the next message is going to be three paragraphs. That only works
     * because the loop keeps turning while the editor has the terminal — see
     * `externalEditor()`.
     */
    private function editPromptExternally(): void
    {
        // Upstream's `showStatus(result.message)`: a failure used to be redrawn over at once.
        $edited = $this->externalEditor($this->editor->expandedText(), fn (string $message) => $this->say($message));

        if ($edited === null) {
            return;
        }

        $this->editor->setText($edited);
        $this->tui->requestRender(true);
    }

    /**
     * Write $text to a temp file, open it in the person's editor, read it back.
     *
     * Null when there is no editor configured, when it could not be started, or when it
     * exited non-zero — all three mean "keep what was there", which is what someone who
     * quit vim with `:cq` meant. The last two are told to $onFailed in upstream's words, which
     * the caller shows: the redraw on the way back would otherwise cover whatever the editor said.
     *
     * The `.md` suffix is upstream's, and it is what makes an editor turn on the syntax
     * highlighting and the soft wrap that a prompt wants.
     *
     * **The loop keeps turning while the editor is open.** Upstream blocks on `spawnSync`,
     * which stops libuv for as long as the person takes — and a model streaming into a
     * socket nobody reads eventually has its connection reset. pig polls the child and
     * yields instead, so the turn in flight is read and appended exactly as it would have
     * been; the TUI is stopped, so none of it is drawn until the forced redraw on the way
     * back. Nothing pig can do about a *drawn* frame while vim owns the screen, but there
     * is nothing to lose by not reading.
     *
     * Must be called from a fiber. Both callers spawn one.
     *
     * @param Closure(string): void $onFailed
     */
    private function externalEditor(string $text, Closure $onFailed, ?string $memoryFile = null): ?string
    {
        $command = $this->resolveExternalEditorCommand();

        if ($command === null || trim($command) === '') {
            $this->sayWarning('No editor configured. Set $VISUAL or $EDITOR, or "externalEditor" in settings.json.');

            return null;
        }

        $file = $memoryFile ?? sys_get_temp_dir() . '/pig-editor-' . bin2hex(random_bytes(4)) . '.md';

        if ($memoryFile === null && file_put_contents($file, $text) === false) {
            $this->sayError("Could not write {$file}");

            return null;
        }

        // Split on spaces so `code --wait` works, which is how a GUI editor has to be
        // given: without `--wait` it returns immediately and the file is read back unchanged.
        $argv = [...preg_split('/\s+/', trim($command)), $file];

        $this->tui->stop();
        // Upstream's notice, for an editor that takes a moment or opens in another window.
        $this->tui->terminal->write("Launching external editor: {$command}\nPig will resume when the editor exits.\n");

        try {
            $exit = Process::interactive($argv, static function (): void {
                Async::delay(Process::ttyPollSeconds());
            });

            // `Process::interactive()` answers STOPPED for a program it could not start —
            // upstream's spawn `error`. (A signal also ends there, which PHP does not tell apart.)
            if ($exit === Process::STOPPED) {
                $onFailed("Failed to launch external editor: {$command}");

                return null;
            }

            if ($exit !== 0) {
                $onFailed("External editor exited with code {$exit}; prompt unchanged");

                return null;
            }

            if ($memoryFile !== null) {
                return null; // The editor saved the real file in place.
            }

            $edited = file_get_contents($file);

            if ($edited === false) {
                $onFailed("Could not read {$file}; prompt unchanged");

                return null;
            }

            // Upstream's `stripBom()`: an editor on Windows writes one.
            if (str_starts_with($edited, "\u{FEFF}")) {
                $edited = substr($edited, 3);
            }

            // One trailing newline removed, because every editor adds one and a prompt
            // that grew a blank line each time it was edited would be a nuisance.
            return preg_replace('/\n$/', '', $edited);
        } finally {
            // Only the prompt draft is temporary; never unlink a memory file.
            if ($memoryFile === null && is_file($file)) {
                unlink($file);
            }

            $this->tui->start();
            $this->tui->requestRender(true);
        }
    }

    /**
     * Resolves the external editor command (aligned with upstream pi getExternalEditorCommand):
     * 1. `settings.externalEditor` from settings.json
     * 2. $VISUAL or $EDITOR environment variables
     * 3. Fallback: 'notepad' on Windows; 'nano' (or 'vim' / 'vi' if nano not found) on POSIX
     */
    private function resolveExternalEditorCommand(): ?string
    {
        $configured = $this->settings?->externalEditor();
        if ($configured !== null && trim($configured) !== '') {
            return trim($configured);
        }

        $env = getenv('VISUAL') ?: getenv('EDITOR');
        if (is_string($env) && trim($env) !== '') {
            return trim($env);
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return 'notepad';
        }

        foreach (['nano', 'vim', 'vi'] as $candidate) {
            if ($this->isExecutableOnPath($candidate)) {
                return $candidate;
            }
        }

        return 'nano';
    }

    private function isExecutableOnPath(string $binary): bool
    {
        $path = getenv('PATH');
        if ($path === false || $path === '') {
            return false;
        }

        foreach (explode(PATH_SEPARATOR, $path) as $dir) {
            $candidate = rtrim($dir, '/') . '/' . $binary;
            if (is_file($candidate) && is_executable($candidate)) {
                return true;
            }
        }

        return false;
    }

    /** ctrl+p, and shift+ctrl+p the other way: the next model along, without opening the list. */
    private const string ANTHROPIC_SUBSCRIPTION_AUTH_WARNING = 'Anthropic subscription auth is active. Third-party harness usage draws from extra usage and is billed per token, not your Claude plan limits. Manage extra usage at https://claude.ai/settings/usage. Disable this warning in /settings.';

    private bool $anthropicSubscriptionWarningShown = false;

    /**
     * The last cache-warming line, extended in place while it is still the last thing in the chat
     * — upstream's `cacheWarmingNotice`.
     *
     * @var array{component: ThemedText, total: \stdClass, note: ?string}|null
     */
    private ?array $cacheWarmingNotice = null;

    /**
     * Upstream's `maybeWarnAboutAnthropicSubscriptionAuth()`: once a session, when the model is
     * Anthropic's and the way in is a Claude subscription — a sign-in, or an `sk-ant-oat` token —
     * say that the turns are billed as extra usage. Behind `warnings.anthropicExtraUsage`. A key
     * that cannot be looked up says nothing; this is a warning, not a check.
     */
    private function maybeWarnAboutAnthropicSubscriptionAuth(?Model $model = null): void
    {
        $model ??= $this->session->model();

        if (!$this->settings->warnAnthropicExtraUsage() || $this->anthropicSubscriptionWarningShown || $model?->provider !== 'anthropic') {
            return;
        }

        try {
            $subscription = $this->auth?->kind('anthropic') === 'oauth'
                || str_starts_with($this->session->keyFor($model) ?? '', 'sk-ant-oat');
        } catch (Throwable) {
            return;
        }

        if ($subscription) {
            $this->anthropicSubscriptionWarningShown = true;
            $this->sayWarning(self::ANTHROPIC_SUBSCRIPTION_AUTH_WARNING);
        }
    }

    private function cycleModel(bool $backward = false): void
    {
        if ($this->extensionRunner?->activeExternalAgent() !== null) {
            $this->showModels();
            return;
        }
        try {
            $choice = $this->session->cycleModel($this->modelsWithAKey(), $backward);
        } catch (Throwable $error) {
            $this->sayError($error->getMessage());

            return;
        }

        if ($choice === null) {
            // Which is a real state on a machine with one key, and a different one under
            // `--models`: a keystroke that does nothing needs to say why, or it reads as pig
            // having missed it.
            $this->say($this->session->modelScope() === []
                ? 'Only one model has a key here.'
                : 'Only one model in the scope --models set.');

            return;
        }

        $this->footer->invalidate();
        $this->paintBorder();

        $this->maybeWarnAboutAnthropicSubscriptionAuth($choice->model);

        // The level is said too, because switching models can change it under you — a scope
        // entry may name its own — and finding that out from a bill is worse than reading it here.
        $this->say($choice->thinking === ThinkingLevel::Off
            ? "Model: {$choice->model->id}"
            : "Model: {$choice->model->id} · thinking {$choice->thinking->value}");
    }

    /**
     * The models this session offers, which `--models` may have narrowed.
     *
     * This half is the terminal's: which models a key reaches, from `Auth`. The narrowing is the
     * session's, so a scope cannot be applied here and forgotten there.
     *
     * @return list<Model>
     */
    private function modelsWithAKey(): array
    {
        return $this->session->modelsOnOffer($this->auth?->availableModels() ?? Models::all());
    }

    /**
     * What `/model`, its completions and ctrl+p list: the models on offer less `hiddenModels`.
     * `/model <name>` still reaches a hidden one, as `--model` does.
     *
     * @return list<Model>
     */
    private function modelsListed(): array
    {
        return $this->session->modelsListed($this->auth?->availableModels() ?? Models::all());
    }

    private function cycleThinking(): void
    {
        $active = $this->extensionRunner?->activeExternalAgent();
        if ($active !== null) {
            $levels = $active['choice']->setThinking === null ? [] : ($active['state']['thinkingLevels'] ?? []);
            if ($levels === []) {
                $this->say('This external Agent does not offer thinking selection');
                return;
            }
            $index = array_search($active['state']['thinkingLevel'] ?? null, $levels, true);
            $this->selectExternalThinking($levels[$index === false ? 0 : ($index + 1) % count($levels)]);
            return;
        }
        $level = $this->session->cycleThinkingLevel();

        if ($level === null) {
            $this->say('This model does not support thinking');

            return;
        }

        $this->paintBorder();
        $this->footer->invalidate();
        $this->say('Thinking: ' . $level->value);
    }

    /** Upstream's `createBaseAutocompleteProvider()`: the commands, the files, the git changes. */
    private function baseAutocompleteProvider(): AutocompleteProvider
    {
        return new CombinedAutocompleteProvider(
            [
                ...array_map(
                    fn (array $command): SlashCommand => new SlashCommand(
                        $command[0],
                        $command[1],
                        // The built-ins whose argument is a known list rather than free text.
                        match ($command[0]) {
                            'model' => $this->modelCompletions(...),
                            'thinking' => $this->thinkingCompletions(...),
                            'service-tier' => $this->serviceTierCompletions(...),
                            'theme' => $this->themeCompletions(...),
                            default => null,
                        },
                    ),
                    self::COMMANDS,
                ),
                ...array_map(
                    static fn (PromptTemplate $command): SlashCommand => new SlashCommand(
                        $command->name,
                        $command->description,
                        argumentHint: $command->argumentHint,
                    ),
                    $this->fileCommands,
                ),
                ...array_map(
                    fn (RegisteredCommand $command): SlashCommand => new SlashCommand(
                        $command->name,
                        $command->description,
                        $command->getArgumentCompletions === null ? null : fn (string $prefix): array => $this->extensionArgumentCompletions($command, $prefix),
                    ),
                    array_values($this->extensionCommands),
                ),
                // Upstream's skill commands, behind `enableSkillCommands`: the list only, since a
                // `/skill:name` typed by hand is expanded either way.
                ...($this->settings->enableSkillCommands() ? array_map(
                    static fn (Skill $skill): SlashCommand => new SlashCommand("skill:{$skill->name}", $skill->description),
                    $this->skills,
                ) : []),
            ],
            $this->cwd,
            // Only if it is already here. Reaching for the network to draw a completion
            // list is not something a keystroke should do.
            ExternalTool::has('fd') ? ExternalTool::fd() : null,
            $this->modifiedGitFiles(...),
        );
    }

    /**
     * Upstream's `setupAutocompleteProvider()`: the built-in provider, wrapped by every factory an
     * extension added, in the order they were added, and put on the prompt — whichever prompt.
     */
    private function setupAutocompleteProvider(): void
    {
        $provider = $this->baseAutocompleteProvider();

        foreach ($this->autocompleteWrappers as $wrap) {
            $provider = $wrap($provider);
        }

        $this->editor->setAutocompleteProvider($provider);
    }

    /** Upstream's `addAutocompleteProvider()` on the UI context. */
    private function addAutocompleteProvider(Closure $factory): void
    {
        $this->autocompleteWrappers[] = $factory;
        $this->setupAutocompleteProvider();
    }

    /**
     * Upstream's `setCustomEditorComponent()`: swap the prompt for one of the extension's own, or
     * back to the default with null. The text carries over; everything else bound to the prompt —
     * the keys, the handlers, the clipboard, the completions, the loader in its border — is bound
     * again, which is the same two methods startup runs and the one way the new prompt cannot be
     * missing a key the old one had.
     *
     * @param (Closure(TUI, EditorTheme, Keybindings): CustomEditor)|null $factory
     */
    private function setCustomEditorComponent(?Closure $factory): void
    {
        $this->editorFactory = $factory;
        $text = $this->editor->expandedText();
        $editor = $factory === null ? $this->defaultEditor : $factory($this->tui, Themes::getEditorTheme(), $this->keybindings);

        if (!$editor instanceof CustomEditor) {
            throw new \InvalidArgumentException('An editor factory must return a CustomEditor, got ' . get_debug_type($editor));
        }

        $this->editor = $editor;
        // Upstream copies the appearance settings onto an extension's editor.
        $this->editor->setPaddingX($this->settings->editorPaddingX());
        $this->editor->setAutocompleteMaxVisible($this->settings->autocompleteMaxVisible());
        $this->editor->setText($text);
        $this->editorSlot->clear();
        $this->editorSlot->addChild($this->editor);
        $this->bindEditor();
        $this->bindKeys();
        $this->paintBorder();

        if ($this->working !== null) {
            $this->editor->setWorkingStatus($this->working, fn (string $t): string => $this->borderColour()($t));
        }

        // An open extension dialog keeps the keys; the dialog gives them to the new prompt when
        // the last one closes. Taking them here left the dialog on screen and unanswerable.
        if (!$this->ui->hasOpenDialogs()) {
            $this->tui->setFocus($this->editor);
        }

        $this->tui->requestRender();
    }

    // ---- what the person typed -------------------------------------------------------------

    private function bindEditor(): void
    {
        // Ctrl+V: an image on the clipboard is written to a temp file and its path
        // pasted, which is how a screenshot gets to the model.
        $this->editor->setClipboard($this->clipboard);

        $this->setupAutocompleteProvider();

        // The border turns green the moment the line becomes a command, so there is no
        // way to press Enter thinking it was a prompt.
        $this->editor->setChangeHandler(function (string $text): void {
            $isBash = str_starts_with(ltrim($text), '!');

            if ($isBash === $this->bashMode) {
                return;
            }

            $this->bashMode = $isBash;
            $this->paintBorder();
        });

        $this->editor->setSubmitHandler(function (string $text): void {
            $this->closeCommandHud();
            $this->commandPressedMs = 0;
            $text = trim($text);

            if ($text === '') {
                return;
            }

            $this->editor->addToHistory($text);

            if (str_starts_with($text, '!')) {
                $this->editor->setText('');
                $this->bashMode = false;
                $this->paintBorder();
                $this->runCommand($text);

                return;
            }

            // A name this session knows, or nothing. Never "starts with a slash", which is
            // what this used to be and what read a pasted picture's path as a command.
            $command = $this->commandName($text);

            if ($command !== null) {
                $this->editor->setText('');
                $this->command($text, $command);

                return;
            }

            // Typed while the agent is working: Enter **steers** — delivered after the tool that
            // is running now, which is upstream's `streamingBehavior: "steer"` and what somebody
            // means by typing "no, the other file" mid-run. Cmd/Ctrl+Enter is the follow-up, below.
            if ($this->session->isStreaming()) {
                $this->session->steer($text);
                $this->editor->setText('');
                $this->showQueue();
                $this->tui->requestRender();

                return;
            }

            $this->editor->setText('');
            $this->send($text);
        });
    }

    /**
     * Cmd/Ctrl+Enter (upstream's Alt+Enter): queue what was typed for **after** the turn —
     * upstream's `handleFollowUp()`.
     *
     * The other half of typing while the agent works. Enter steers, which cuts in after the
     * current tool; this waits until the whole turn is over, for the thing that is not a
     * correction but the next request. From an idle prompt it is Enter, as upstream has it,
     * because there is nothing to wait behind.
     */
    private function followUp(): void
    {
        $this->closeCommandHud();
        $this->commandPressedMs = 0;
        $text = trim($this->editor->expandedText());

        if ($text === '') {
            return;
        }

        // Idle, or a `!` command or a built-in, which run now whichever key was pressed: the key
        // is Enter. Handed to the editor as the Enter byte rather than through a second door,
        // so the paste markers and the submit guard are the same ones Enter goes through.
        if (!$this->session->isStreaming() || str_starts_with($text, '!') || $this->commandName($text) !== null) {
            $this->editor->handleInput("\r");

            return;
        }

        $this->editor->addToHistory($text);
        $this->session->followUp($text);
        $this->editor->setText('');
        $this->showQueue();
        $this->tui->requestRender();
    }

    /**
     * Alt+Up: take everything queued back into the editor — upstream's `handleDequeue()`.
     *
     * Escape does the same on its way to stopping the turn; this is for changing your mind
     * about what was queued without stopping anything. The turn carries on and the editor
     * holds the queued text in front of whatever was already being typed.
     */
    private function dequeue(): void
    {
        $queued = $this->session->clearQueue();
        $this->showQueue();

        if ($queued === []) {
            $this->say('No queued messages to restore');

            return;
        }

        $text = implode("\n\n", array_filter([...$queued, $this->editor->expandedText()], static fn (string $t): bool => trim($t) !== ''));
        $this->editor->setText($text);

        $count = count($queued);
        $this->say("Restored {$count} queued message" . ($count > 1 ? 's' : '') . ' to editor');
    }

    /**
     * Run a `!` command and show it happening.
     *
     * `!` puts the result in the conversation, `!!` does not. Both are drawn by
     * `BashExecutionComponent`, as upstream draws them; `!!` in `dim`, which is how the screen
     * says the model will not see it.
     */
    private function runCommand(string $typed): void
    {
        $remember = !str_starts_with($typed, '!!');
        $command = trim(substr($typed, $remember ? 1 : 2));

        if ($command === '') {
            return;
        }

        $this->viewport?->transcript->scrollToEnd();

        if ($this->session->isBashRunning()) {
            $this->sayWarning('A command is already running. Press ' . $this->keybindings->keyText('app.interrupt') . ' to stop it.');

            return;
        }

        $shown = $this->bashExecutionComponent($command, excludeFromContext: !$remember);
        $this->chat->addChild($shown);
        $this->tui->requestRender();

        Async::spawn(function () use ($command, $remember, $shown): void {
            try {
                // `executeBash()` hands over the output so far, whole; the component takes the
                // piece that is new, as upstream's `appendOutput()` takes a chunk off the pipe.
                $seen = 0;
                $execution = $this->session->executeBash(
                    $command,
                    !$remember,
                    function (string $output) use ($shown, &$seen): void {
                        $shown->appendOutput(substr($output, $seen));
                        $seen = strlen($output);
                        $this->tui->requestRender();
                    },
                );

                // Nothing said for `!!`: the block is drawn in `dim`, which is how upstream says
                // the output stayed out of the conversation.
                $shown->setComplete($execution->exitCode, $execution->cancelled, $execution->truncated, $execution->fullOutputPath, $execution->fullOutputError);
            } catch (Throwable $error) {
                $shown->appendOutput($error->getMessage());
                $shown->setComplete(1, false);
            }

            $this->footer->invalidate();
            $this->tui->requestRender();
        });
    }

    /**
     * Upstream's `new BashExecutionComponent(command, ui, excludeFromContext, outputPad)`, with the
     * two key names it reads from the global keybindings handed in, and the current expansion.
     */
    private function bashExecutionComponent(string $command, bool $excludeFromContext): BashExecutionComponent
    {
        $shown = new BashExecutionComponent(
            $command,
            $this->tui,
            $excludeFromContext,
            $this->outputPad,
            cancelKey: $this->keybindings->keyText('app.interrupt'),
            expandKey: $this->keybindings->keyText('app.tools.expand'),
        );
        $shown->setExpanded($this->expanded);

        return $shown;
    }

    /** Green while the line is a command, otherwise the thinking level's colour. */
    private function borderColour(): Closure
    {
        return match (true) {
            $this->bashMode => Themes::theme()->getBashModeBorderColor(),
            // Over the thinking level's colour, which the footer still names: a private session is
            // the thing that has to be seen before typing.
            $this->session->isIncognito() => Themes::theme()->getIncognitoBorderColor(),
            default => Themes::theme()->getThinkingBorderColor($this->session->thinkingLevel()),
        };
    }

    private function paintBorder(): void
    {
        $this->editor->setTheme(new EditorTheme($this->borderColour(), Themes::getSelectListTheme()));
        $this->tui->requestRender();
    }

    /**
     * Send, in a fiber of its own.
     *
     * The submit handler is called from the input callback, which the loop is in the
     * middle of; a prompt that ran there would block every keystroke — including the
     * Escape meant to stop it.
     */
    private function send(string $text, array $images = []): void
    {
        $this->viewport?->transcript->scrollToEnd();

        Async::spawn(function () use ($text, $images): void {
            $this->sendAndWait($text, $images);
        });
    }

    /**
     * The same turn, in the caller's fiber.
     *
     * `send()` spawns because it is called from a key handler, and a key handler that
     * suspends suspends the loop that called it. The queue of command-line messages is
     * already in a fiber of its own and has to send them *in order*, which means waiting.
     *
     * @param list<\Pig\Ai\ImageContent> $images
     */
    private function sendAndWait(string $text, array $images = []): void
    {
        try {
            // The threshold check before the turn is the session's (`AgentSession::prompt()`), as
            // upstream's is; its `compaction_start` / `compaction_end` draw the loader and the
            // summary here (`onAutoCompaction()`).
            $this->session->prompt($text, $images);
        } catch (Throwable $error) {
            $this->sayError($error->getMessage());
        }
    }

    /**
     * A conversation opened mid-run says so, and how to carry it on — nothing runs on its own
     * (`AgentSession::isStoppedMidRun()`). pig's own.
     */
    private function sayIfStoppedMidRun(): void
    {
        if ($this->session->isStoppedMidRun()) {
            $this->sayWarning('This conversation stopped in the middle of a run. /continue carries it on.');
        }
    }

    /** `/continue`: `AgentSession::continueRun()`, in a fiber of its own as `send()` is. pig's own. */
    private function continueStoppedRun(): void
    {
        if ($this->session->isStreaming()) {
            $this->sayWarning('Still working. Press ' . $this->keybindings->keyText('app.interrupt') . ' first.');

            return;
        }

        $this->viewport?->transcript->scrollToEnd();

        Async::spawn(function (): void {
            try {
                if ($this->session->continueRun() === 'finished') {
                    $this->say('The last run had finished; there is nothing to carry on.');
                }
            } catch (Throwable $error) {
                $this->sayError($error->getMessage());
            }
        });
    }

    /**
     * Summarise the older half of the conversation, with something on screen while it runs.
     *
     * Called straight from `/compact` and from `send()` when the window is nearly full.
     * Runs in whatever fiber it was called from — both of those are already off the input
     * callback — so escape still reaches the loop and can call it off.
     *
     * @param string|null $instructions from `/compact focus on the parser`
     */
    private function compact(?string $instructions = null): void
    {
        if ($this->compaction !== null) {
            return;
        }

        $this->showIndicator(new CompactionStatusIndicator($this->tui, $this->keybindings, 'manual'), timer: true);
        $this->terminalProgress(true);

        $this->compaction = new AbortController();
        $signal = $this->compaction->signal;

        $failure = null;

        try {
            $summary = $this->session->compact($instructions, $signal);
        } catch (Throwable $error) {
            $summary = null;
            $failure = $error->getMessage();
        } finally {
            $this->compaction = null;
            $this->hideLoader();
            $this->terminalProgress(false);
        }

        if ($failure !== null) {
            $this->sayError("Compaction failed: {$failure}");

            return;
        }

        // Upstream's `compaction_end` with `aborted` for the one somebody asked for: an error.
        if ($summary === null) {
            $this->sayError('Compaction cancelled');

            return;
        }

        // The transcript above is left where it is: it is what was said, and the summary
        // is a note about it, not a replacement for anyone's memory of reading it.
        $this->chat->addChild(new CompactionComponent($summary, $this->expanded, $this->outputPad, $this->keybindings->keyText('app.tools.expand'), $this->markdownTransformers()));
        $this->addSummaryCostNotice($summary);
        $this->footer->invalidate();
        $this->tui->requestRender();
    }

    /** @var list<array{0: string, 1: string}> */
    private const array COMMANDS = [
        ['help', 'Show the keys and commands'],
        ['hotkeys', 'Show all keyboard shortcuts'],
        ['new', 'Forget the conversation and start over'],
        ['session', 'What this session has cost'],
        ['usage', 'What is left of your plans\' limits, as the extensions report them (/usage [id])'],
        ['model', 'Switch models, or say which one'],
        ['thinking', 'Set thinking level, or choose from a list'],
        ['service-tier', 'Set OpenAI / Codex speed tier (default, fast, ultrafast, priority, flex)'],
        ['scoped-models', 'Enable/disable models for Ctrl+P cycling'],
        ['skills', 'What the model can reach for, and where it came from'],
        ['copy', 'Put the last answer on the clipboard'],
        ['copycode', 'Pick a code block from the last answer and copy it (/cc for short)'],
        ['export', 'Export session (HTML default, or specify path: .html/.jsonl; /export md|pr for Markdown or a PR description)'],
        ['import', 'Import and resume a session from a JSONL file'],
        ['share', 'Share session: encrypted on pigagent.dev, or as a secret GitHub gist'],
        ['unshare', 'Delete a session shared on pigagent.dev before it expires'],
        ['compact', 'Summarise the conversation so far and carry on from the summary'],
        ['resume', 'Pick up an earlier conversation'],
        ['continue', 'Carry on a run that stopped when pig did'],
        ['tree', 'Go back to an earlier point and take it somewhere else'],
        ['fork', 'Fork the conversation into a new session file from one of your messages'],
        ['clone', 'Copy this conversation into a new session file and carry on there'],
        ['label', 'Name this point, so /tree can find it again — /label with nothing clears it'],
        ['name', 'Show or set the session name'],
        ['diff', 'Show git working tree changes (/diff [--staged])'],
        ['commit', 'Review changes and commit with Conventional Commits message'],
        ['web', 'Browser UI server & daemon (/web [start|stop|status|restart] [port])'],
        ['login', 'Configure provider authentication'],
        ['accounts', 'Manage OAuth accounts (/accounts add <provider>)'],
        ['logout', 'Remove provider authentication'],
        ['theme', 'Switch themes: a picker that previews, or /theme <name>'],
        ['settings', 'Change what is switchable, and see what it is set to'],
        ['changelog', 'What changed, release by release'],
        ['reload', 'Reload extensions, skills, commands, tools, and context files'],
        ['tools', 'What the model can call, built-in and loaded'],
        ['system-prompt', 'The system prompt, tools and skills the model is given, in full'],
        ['memory', 'Manage memory files and background work'],
        ['dream', 'Consolidate and prune persistent memories'],
        ['doctor', 'Inspect system health, PHP runtime, binaries, and auth tokens'],
        ['bug', 'Report a bug to the pig developers (/bug [what went wrong])'],
        ['trust', 'Decide whether this project\'s .pig/ extensions may load'],
        ['incognito', 'Make this session private: its file goes to the trash and nothing more is saved'],
        ['discard', 'Throw this session away and quit: its file goes to the trash'],
        ['quit', 'Quit pig'],
    ];

    /**
     * The command this line names, or null — in which case it is a message.
     *
     * **Exact, against the names that exist.** Not "the line starts with a slash", and not
     * "the first word looks like a name": pasting a picture writes it to a temp file and puts
     * the *path* in the editor, so a line beginning with `/` is as likely to be
     * `/var/folders/…/pig-clipboard-x.png` as it is to be `/compact`. Both looser rules read
     * that path as a command, reported it as unknown, and swallowed the question typed after
     * it. Upstream's rule is this one, spelled out eighteen times (`text === "/settings"`); it
     * is spelled once here because the hooks' and the file commands' names are only known at
     * runtime.
     *
     * What follows from being exact: `/setings` is **not** a command, so it goes to the model
     * as the text it is. There is no "did you mean" and no error, because deciding that a typo
     * is a typo means guessing, and guessing is what this method exists to stop doing.
     */
    private function commandName(string $text): ?string
    {
        if (!str_starts_with($text, '/')) {
            return null;
        }

        $name = strtok(substr($text, 1), " \t") ?: '';

        return $this->knowsCommand($name) ? $name : null;
    }

    /** Whether anything answers to this name: a built-in, a hook's, or one kept as a file. */
    private function knowsCommand(string $name): bool
    {
        // Two that are known and not listed, because `COMMANDS` is also what `/help` prints and
        // what the autocomplete offers: `exit` is an alias for `quit`, the name pig listed before
        // it took upstream's, and
        // `arminsayshi` is an easter egg — upstream leaves it out of its own command list too,
        // and something you have to already know about is the whole idea.
        // `debug` is a third: it is for reporting a fault rather than for using pig, and
        // shift+ctrl+d is the route worth advertising — it works whatever holds the focus, which
        // is the whole point of a key that captures the screen.
        // `cc` is `copycode` for short, which its description names instead of listing it twice.
        if ($name === 'exit' || $name === 'hotkeys' || $name === 'arminsayshi' || $name === 'debug' || $name === 'cc') {
            return true;
        }

        foreach (self::COMMANDS as [$builtIn]) {
            if ($builtIn === $name) {
                return true;
            }
        }

        if (isset($this->extensionCommands[$name])) {
            return true;
        }

        foreach ($this->fileCommands as $command) {
            if ($command->name === $name) {
                return true;
            }
        }

        return false;
    }

    /** @param string $name already resolved by `commandName()`, so this does not parse it again */
    private function command(string $text, string $name): void
    {
        match ($name) {
            'help', 'hotkeys' => $this->sayHotkeys(),
            'new' => $this->newSession(),
            'session' => $this->say($this->sessionSummary()),
            'usage' => $this->showUsage(trim(substr($text, strlen($name) + 1))),
            'compact' => $this->startCompaction(trim(substr($text, strlen($name) + 1))),
            'model' => $this->showModels(trim(substr($text, strlen($name) + 1))),
            'thinking' => $this->handleThinkingCommand(trim(substr($text, strlen($name) + 1))),
            'service-tier' => $this->handleServiceTierCommand(trim(substr($text, strlen($name) + 1))),
            'skills' => $this->say($this->skillList()),
            'copy' => $this->copyLastAnswer(),
            'copycode', 'cc' => $this->copyCodeBlock(),
            'scoped-models' => $this->showScopedModels(),
            'export' => $this->exportSession(trim(substr($text, strlen($name) + 1))),
            'import' => $this->importSession(trim(substr($text, strlen($name) + 1))),
            'share' => $this->shareSession(),
            'unshare' => $this->unshare(),
            'resume' => $this->showSessions(),
            'continue' => $this->continueStoppedRun(),
            'tree' => $this->showTree(),
            'fork' => $this->showForkPoints(),
            'clone' => $this->cloneSession(),
            'label' => $this->label(trim(substr($text, strlen($name) + 1))),
            'name' => $this->handleNameCommand(trim(substr($text, strlen($name) + 1))),
            'diff' => $this->handleDiffCommand(trim(substr($text, strlen($name) + 1))),
            'commit' => $this->handleCommitCommand(trim(substr($text, strlen($name) + 1))),
            'web' => $this->handleWebCommand(trim(substr($text, strlen($name) + 1))),
            'login' => $this->handleLoginCommand(trim(substr($text, strlen($name) + 1))),
            'accounts' => $this->showProviderAccounts(trim(substr($text, strlen($name) + 1))),
            'logout' => $this->showLogoutSelector(),
            'theme' => $this->handleThemeCommand(trim(substr($text, strlen($name) + 1))),
            'settings' => $this->showSettings(),
            'changelog' => $this->showChangelog(),
            'reload' => $this->reload(),
            'arminsayshi' => $this->sayHi(),
            'debug' => $this->writeDebugLog(),
            'tools' => $this->say($this->toolList()),
            'system-prompt' => $this->sayThemed($this->systemPromptReport()),
            'memory' => $this->showMemory(),
            'dream' => $this->handleDreamCommand(),
            'doctor' => $this->say($this->doctorReport()),
            'bug' => $this->reportBug(trim(substr($text, strlen($name) + 1))),
            'trust' => $this->showTrust(),
            'exit', 'quit' => $this->quit(),
            'discard' => $this->discardSession(),
            'incognito' => $this->goIncognito(),
            // A hook's or a file's, which is all that is left: `commandName()` only hands
            // over names something answers to, and the built-ins are above, so a built-in
            // can never be shadowed by something someone forgot they wrote.
            default => $this->runAddedCommand($text, $name),
        };
    }

    /**
     * `/discard`, pig's own: quit and leave nothing behind — for the question asked in passing that
     * is not worth a place in `/resume`. Upstream has `--no-session` for deciding that before the
     * first message; this is for deciding it after the answer.
     *
     * Asked first, because a session that is thrown away is the one thing here a slip of the key
     * cannot undo from inside pig; then the screen stops as `/quit` stops it — hooks told, the
     * session let go of, its last lines written — and only then is the file moved to the trash
     * (`SessionList::deleteSessionFile()`, as the session list's delete key does, a tool's kept
     * output with it), so nothing writes it back afterwards. With no file to throw away — nothing
     * sent yet, or `--no-session` — it is `/quit`.
     */
    private function discardSession(): void
    {
        $store = $this->session->store();

        if ($store === null || !$store->isPersisted()) {
            $this->quit();

            return;
        }

        Async::spawn(function () use ($store): void {
            $path = $store->path;

            if (!$this->ui->confirm('Discard this session?', 'Moves ' . basename($path) . ' to the trash and quits pig.')) {
                $this->say('Discard cancelled');

                return;
            }

            $this->quit();
            $problem = SessionList::deleteSessionFile($path);

            if ($problem !== null) {
                // Nothing is drawn any more: the shell is where this can still be read.
                fwrite(STDERR, "Could not discard the session ({$path}): {$problem}\n");
            }
        });
    }

    /**
     * `/incognito`, pig's own: the rest of this conversation is private (`AgentSession::goIncognito()`)
     * — Chrome's incognito window, opened part way through. The file written so far goes to the
     * trash, as `/discard` sends it, after asking; from then on nothing is saved, the logs stop,
     * and the footer and the editor's border say so. With nothing written yet there is nothing to
     * ask about.
     */
    private function goIncognito(): void
    {
        if ($this->session->isIncognito()) {
            $this->say('This session is already private');

            return;
        }

        if ($this->extensionRunner?->activeExternalAgent() !== null) {
            $this->sayWarning('An external Agent owns the conversation. Start a new private session instead.');
            return;
        }
        $store = $this->session->store();
        $path = $store !== null && $store->isPersisted() ? $store->path : null;

        Async::spawn(function () use ($path): void {
            if ($path !== null && !$this->ui->confirm('Make this session private?', 'Moves ' . basename($path) . ' to the trash. The conversation carries on, and nothing more about it is saved.')) {
                $this->say('Incognito cancelled');

                return;
            }

            if ($this->extensionRunner?->activeExternalAgent() !== null) {
                $this->sayWarning('An external Agent owns the conversation. Start a new private session instead.');
                return;
            }
            try {
                $this->session->goIncognito();
            } catch (Throwable $error) {
                $this->sayError($error->getMessage());

                return;
            }

            Logger::setFileLog(false);

            // After the session has let go of it, so nothing writes it back.
            $problem = $path === null ? null : SessionList::deleteSessionFile($path);

            if ($problem !== null) {
                $this->sayError("Could not move the session file to the trash ({$path}): {$problem}");
            }

            $this->footer->invalidate();
            $this->paintBorder();
            $this->sayIncognito();
        });
    }

    /** What a private session is, said when one starts: what stays off this machine, and what does not. */
    private function sayIncognito(): void
    {
        $this->sayThemed(fn (): string => Themes::theme()->fg('warning', 'Incognito')
            . Themes::theme()->fg('dim', ' — nothing about this session is saved on this machine: no session file, no logs or crash records, and long tool output is removed when it ends. What you send still goes to '
                . (($provider = $this->session->model()?->provider) !== null ? "the model provider ({$provider})" : 'the model provider')
                . ', under its own terms.'));
    }

    /**
     * A command a hook registered, or a prompt kept as a file.
     *
     * Both are the session's to carry out — `AgentSession::prompt()` runs the one and expands
     * the other — because a command that only worked in front of a screen is a command
     * `pig -p` and RPC could not reach. What is left here is which door the text goes in by,
     * and that is a question about this screen:
     *
     * - **A hook's command is code and runs now**, whatever the agent is doing. Spawned,
     *   because a handler may open a dialog and the submit handler is inside the loop's own
     *   input callback.
     * - **A file command is a stored prompt** and takes the ordinary path: steered while the
     *   agent is working, as Enter steers any other text, sent otherwise.
     */
    private function runAddedCommand(string $text, string $name): void
    {
        if (isset($this->extensionCommands[$name])) {
            Async::spawn(function () use ($text): void {
                $this->session->prompt($text);
                $this->tui->requestRender();
            });

            return;
        }

        if ($this->session->isStreaming()) {
            $this->session->steer($text);
            $this->showQueue();
            $this->tui->requestRender();

            return;
        }

        // Not drawn here: `onMessageStart` draws every user message, and drawing it twice is
        // what happens to anything that helpfully draws its own.
        $this->send($text);
    }

    /**
     * Every tool the model can call this session, and where each came from.
     *
     * Read off the agent rather than off the two loaders, so what is listed is what the
     * model was actually given — a tool that failed to load is missing here, which is the
     * answer someone typing this is after.
     */
    private function toolList(): Closure
    {
        $custom = [];

        foreach ($this->customTools?->loaded() ?? [] as $one) {
            $custom[$one->tool->name] = $one->path;
        }

        /** @var array<string, string> $tools name => what is shown after it */
        $tools = [];

        foreach ($this->session->state()->tools as $tool) {
            $name = $tool->definition()->name;
            $tools[$name] = $tool->label() . ' · ' . ($custom[$name] ?? 'built-in');
        }

        return static function () use ($tools): string {
            $lines = [];

            foreach ($tools as $name => $detail) {
                $lines[] = Themes::theme()->fg('dim', Width::pad($name, 14))
                    . Themes::theme()->fg('muted', $detail);
            }

            return $lines === [] ? 'This session has no tools at all.' : implode("\n", $lines);
        };
    }

    /**
     * `/system-prompt`, pig's: what the model is given, in full — the system prompt as the next
     * request sends it (`AgentSession::systemPrompt()`, which includes every skill's description and
     * every context file), then each tool it is offered with its parameters, then the skills and
     * whether each is in the prompt. `/tools` and `/skills` say what is there; this says what is
     * sent. The web page's is a dialog over the same data (`RpcMode`'s `get_system_prompt`).
     *
     * @return Closure(): string the report taken now, drawn in whichever theme is on
     */
    private function systemPromptReport(): Closure
    {
        $prompt = $this->session->systemPrompt();
        $tools = $this->session->allTools();
        $skills = $this->session->skills();

        return static function () use ($prompt, $tools, $skills): string {
            $theme = Themes::theme();
            $offered = array_values(array_filter($tools, static fn (array $tool): bool => $tool['active']));
            $held = array_values(array_filter($tools, static fn (array $tool): bool => !$tool['active']));
            $lines = [
                Style::bold('System prompt') . $theme->fg('dim', ' · ' . number_format(mb_strlen($prompt)) . ' characters'),
                $prompt === '' ? $theme->fg('dim', '(empty)') : $prompt,
                '',
                Style::bold('Tools offered') . $theme->fg('dim', ' · ' . count($offered)),
            ];

            foreach ($offered as $tool) {
                $lines[] = $theme->fg('accent', $tool['name']) . $theme->fg('muted', ' — ' . $tool['description']);
                $properties = is_array($tool['parameters']['properties'] ?? null) ? $tool['parameters']['properties'] : [];
                $required = is_array($tool['parameters']['required'] ?? null) ? $tool['parameters']['required'] : [];

                foreach ($properties as $name => $property) {
                    $type = is_array($property) ? ($property['type'] ?? 'any') : 'any';
                    $description = is_array($property) && is_string($property['description'] ?? null) ? ' — ' . $property['description'] : '';
                    $lines[] = $theme->fg('dim', '  ' . $name . ': ' . (is_array($type) ? implode('|', $type) : (string) $type)
                        . (in_array((string) $name, $required, true) ? ', required' : ', optional') . $description);
                }
            }

            if ($held !== []) {
                $lines[] = $theme->fg('dim', 'Registered, not offered: ' . implode(', ', array_column($held, 'name')));
            }

            $lines[] = '';
            $lines[] = Style::bold('Skills') . $theme->fg('dim', ' · ' . count($skills));

            foreach ($skills as $skill) {
                $lines[] = $theme->fg('accent', $skill->name)
                    . $theme->fg('dim', $skill->disableModelInvocation ? ' (not in the prompt: disable-model-invocation)' : '')
                    . $theme->fg('muted', ' — ' . $skill->description);
                $lines[] = $theme->fg('dim', '  ' . $skill->path);
            }

            if ($skills === []) {
                $lines[] = $theme->fg('dim', 'No skills loaded.');
            }

            return implode("\n", $lines);
        };
    }

    /** @return Closure(): string the report taken now, drawn in whichever theme is on */
    private function doctorReport(): Closure
    {
        $report = Doctor::inspect($this->session, $this->auth);

        return static fn (): string => Doctor::renderTui($report);
    }

    /**
     * `/trust`: upstream's `showTrustSelector()`. Saves a decision for next time; the one in
     * force now stays, because what was already `require`d cannot be un-required and what was
     * left out cannot be loaded half way through a session — so the answer says to restart.
     */
    private function showTrust(): void
    {
        $saved = ProjectTrust::entry($this->cwd);
        $choices = array_values(array_filter(
            ProjectTrust::choices($this->cwd),
            // "This session only" has nothing to say mid-session: this session is already decided.
            static fn (TrustChoice $choice): bool => $choice->updates !== [],
        ));

        $items = [];

        foreach ($choices as $index => $choice) {
            $items[] = new SelectItem((string) $index, $choice->label);
        }

        $picker = new SelectList($items, count($items), Themes::getSelectListTheme());
        $picker->setSelectHandler(function (SelectItem $item) use ($choices): void {
            $this->closePicker();
            $choice = $choices[(int) $item->value];

            try {
                ProjectTrust::remember($choice->updates);
            } catch (Throwable $error) {
                $this->sayError('Could not save the trust decision: ' . $error->getMessage());

                return;
            }

            $this->say('Saved trust decision: ' . ($choice->trusted ? 'trusted' : 'untrusted') . '. Restart pig for this to take effect.');
        });
        $picker->setCancelHandler($this->closePicker(...));

        $now = $this->projectTrusted ? 'trusted' : 'not trusted';
        $was = $saved === null
            ? 'no saved decision'
            : 'saved: ' . ($saved['decision'] ? 'trusted' : 'untrusted') . " at {$saved['path']}";

        $this->overlay->clear();
        $this->overlay->addChild(new Spacer(1));
        $cwd = $this->cwd;
        $this->overlay->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('muted', "Trust {$cwd}? — this session: {$now}, {$was}"), 1, 0));
        $this->overlay->addChild($picker);
        $this->overlay->addChild(new Spacer(1));

        $this->tui->setFocus($picker);
        $this->tui->requestRender();
    }

    /** Shown once per session, after an error that is neither retryable nor an abort. */
    private bool $bugHintShown = false;

    private function suggestBugReport(): void
    {
        if ($this->bugHintShown) {
            return;
        }

        $this->bugHintShown = true;
        // Upstream's wording.
        $this->say('If this looks like a pig bug, use /bug to send a report to the developers.');
    }

    /**
     * `/bug [hint]` — upstream's `reportBug()` (`modes/interactive/bug-report.ts`).
     *
     * What went wrong (the hint, editable), whether to include the transcript, a summary by the
     * current model instead when it is not, then Upload Report / Export as Zip / Cancel. Upload
     * goes to the developer's server (`BugReport::upload()`); when it fails, the zip is offered in
     * its place. Either way the session records that a report was made (`pig.bug-report`) and the
     * crash log is cleared, as upstream's `recordInSession()` does.
     *
     * Spawned because the dialogs park the fiber they are asked on, and this runs inside the loop's
     * own input callback. Escape on any question cancels the whole report.
     */
    private function reportBug(string $hint): void
    {
        Async::spawn(function () use ($hint): void {
            $model = $this->session->model();
            $modelName = $model?->name ?? 'the current model';

            $hint = $this->ui->editor("Report a bug\n\n" . BugReport::DISCLAIMER . "\n\nWhat went wrong? (optional)", $hint);

            if ($hint === null) {
                $this->say('Bug report cancelled');

                return;
            }

            $transcript = $this->ui->select("Include the session transcript?\n\n" . BugReport::TRANSCRIPT_NOTE, ['Yes, include the transcript', 'No']);

            if ($transcript === null) {
                $this->say('Bug report cancelled');

                return;
            }

            $includeSession = $transcript !== 'No';
            $includeSummary = false;

            if (!$includeSession) {
                $provider = $model?->provider ?? 'your provider';
                $choice = $this->ui->select(
                    "Attach a summary written by {$modelName} instead?\n\n"
                    . "The transcript is sent to {$provider} with your credentials and tokens. Only the generated summary is attached; the transcript stays on your machine.",
                    ['Yes, generate a summary', 'No'],
                );

                if ($choice === null) {
                    $this->say('Bug report cancelled');

                    return;
                }

                $includeSummary = $choice !== 'No';
            }

            $description = trim($hint);
            $host = (string) parse_url(BugReport::SERVER_ENDPOINT, PHP_URL_HOST);
            $delivery = $this->ui->select(
                "Bug report\n\nDescription: " . ($description !== '' ? $description : 'none')
                . "\nTranscript: " . ($includeSession ? 'included' : 'not included')
                . "\nSummary: " . ($includeSummary ? "written by {$modelName}" : 'none')
                . "\n\nUpload sends the report to {$host}. Export writes a zip archive to the current directory instead.",
                ['Upload Report', 'Export as Zip', 'Cancel'],
            );

            if ($delivery === null || $delivery === 'Cancel') {
                $this->say('Bug report cancelled');

                return;
            }

            if ($delivery === 'Upload Report' && !\Pig\CodingAgent\ModelRefresh::networkEnabled()) {
                $this->sayError('Uploading bug reports requires online mode. Use Export as Zip instead.');

                return;
            }

            $summary = null;

            if ($includeSummary) {
                $controller = new AbortController();
                $this->compaction = $controller;
                $this->showLoader("Writing summary with {$modelName}...");

                try {
                    $summary = $this->session->summarizeForBugReport($description === '' ? null : $description, $controller->signal);
                } catch (Throwable $error) {
                    if ($controller->signal->aborted()) {
                        $this->say('Bug report cancelled');
                    } else {
                        $this->sayError('Failed to write bug report summary: ' . $error->getMessage());
                    }

                    return;
                } finally {
                    $this->compaction = null;
                    $this->hideLoader();
                }

                if ($controller->signal->aborted()) {
                    $this->say('Bug report cancelled');

                    return;
                }
            }

            try {
                $report = BugReport::build($this->session, $this->auth, $description, $includeSession, $summary);
                $sessionJsonl = $includeSession
                    ? $this->session->store()?->serializeBranch(fn (?string $parent, string $timestamp): array => SessionShare::trailingEntries($this->session, $parent, $timestamp))
                    : null;
            } catch (Throwable $error) {
                $this->sayError('Failed to build bug report: ' . $error->getMessage());

                return;
            }

            $id = \Pig\Ai\Utils\Uuid::v7();

            if ($delivery === 'Upload Report') {
                $controller = new AbortController();
                $this->compaction = $controller;
                $this->showLoader('Uploading bug report...');

                try {
                    $url = BugReport::upload($description, $report, signal: $controller->signal);
                    $failure = null;
                } catch (Throwable $error) {
                    $url = null;
                    $failure = $error->getMessage();
                } finally {
                    $this->compaction = null;
                    $this->hideLoader();
                }

                if ($controller->signal->aborted()) {
                    $this->say('Bug report cancelled');

                    return;
                }

                if ($url !== null) {
                    $this->recordBugReport($id, $description, $includeSession, $summary !== null, 'upload', null);
                    $this->say("Bug report uploaded: {$url}");

                    return;
                }

                $fallback = $this->ui->select("Upload failed\n\n{$failure}\n\nExport the report as a zip archive instead?", ['Export as Zip', 'Cancel']);

                if ($fallback !== 'Export as Zip') {
                    $this->say('Bug report cancelled');

                    return;
                }
            }

            $archive = rtrim($this->cwd, '/') . '/' . BugReport::archiveFileName($id);

            try {
                BugReport::writeArchive($archive, BugReport::archiveFiles($report, $sessionJsonl, $summary));
            } catch (Throwable $error) {
                $this->sayError('Failed to write bug report: ' . $error->getMessage());

                return;
            }

            $this->recordBugReport($id, $description, $includeSession, $summary !== null, 'zip', $archive);
            $this->say("Bug report exported to: {$archive}\nReport ID: {$id}");
        });
    }

    /** Upstream's `recordInSession()`: a `pig.bug-report` entry, and the crash log handed over. */
    private function recordBugReport(string $id, string $hint, bool $sessionIncluded, bool $summaryIncluded, string $delivery, ?string $path): void
    {
        $this->session->store()?->appendCustomEntry(BugReport::CUSTOM_ENTRY_TYPE, [
            'id' => $id,
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'hint' => $hint === '' ? null : $hint,
            'sessionIncluded' => $sessionIncluded,
            'summaryIncluded' => $summaryIncluded,
            'delivery' => $delivery,
            ...($path === null ? [] : ['path' => $path]),
        ]);

        \Pig\CodingAgent\CrashLog::clear();
    }

    /**
     * `/compact`, in a fiber of its own.
     *
     * Same reason as `send()`: a command runs inside the input callback, and summarising
     * there would block the escape meant to stop it.
     */
    private function startCompaction(string $instructions): void
    {
        if ($this->session->isStreaming()) {
            $this->sayWarning('Still working. Press ' . $this->keybindings->keyText('app.interrupt') . ' first.');

            return;
        }

        Async::spawn(fn () => $this->compact($instructions === '' ? null : $instructions));
    }

    /**
     * Write the conversation out as HTML, Markdown, or GitHub PR description.
     *
     * @param string $path from `/export [md|pr] [somewhere]`; beside the session when empty
     */
    private function exportSession(string $path): void
    {
        $path = trim($path);

        // 1. Export as GitHub PR description (/export pr [targetPath])
        if ($path === 'pr' || str_starts_with($path, 'pr ')) {
            $targetPath = trim(substr($path, 2));
            Async::spawn(function () use ($targetPath): void {
                $this->exportPrDescription($targetPath);
            });

            return;
        }

        $store = $this->session->store();

        if ($store === null) {
            $this->sayError('This session is not being saved, so there is nothing to export.');

            return;
        }

        // 2. Export as Markdown (/export md [targetPath])
        if ($path === 'md' || $path === 'markdown' || str_starts_with($path, 'md ') || str_starts_with($path, 'markdown ')) {
            $cleanArg = trim((string) preg_replace('/^(md|markdown)\s*/i', '', $path));
            $target = $cleanArg !== '' ? $cleanArg : MarkdownExport::defaultPath($store, $this->cwd);
            try {
                $written = MarkdownExport::write($store, $target);
                $this->say('Exported Markdown to ' . $written);
            } catch (Throwable $error) {
                $this->sayError($error->getMessage());
            }

            return;
        }

        // 3. Upstream's `handleExportCommand()`: a path ending in `.jsonl` is the branch as a
        // session file (`exportToJsonl()`), anything else — or nothing — single-file HTML.
        $target = self::pathArgument($path);

        try {
            $written = $target !== null && str_ends_with($target, '.jsonl')
                ? JsonlExport::write($store, $target, $this->cwd)
                : HtmlExport::write($store, $target ?? HtmlExport::defaultPath($store, $this->cwd), systemPrompt: $this->session->systemPrompt());
        } catch (Throwable $error) {
            $this->sayError('Failed to export session: ' . $error->getMessage());

            return;
        }

        $this->say('Session exported to: ' . $written);
    }

    /**
     * Upstream's `getPathCommandArgument()`: the first word after the command, or the text inside
     * a leading pair of quotes so a path can hold a space. Null when there is none, or when the
     * quote is never closed.
     */
    private static function pathArgument(string $args): ?string
    {
        $args = ltrim($args);

        if ($args === '') {
            return null;
        }

        if ($args[0] === '"' || $args[0] === "'") {
            $closing = strpos($args, $args[0], 1);

            return $closing === false ? null : substr($args, 1, $closing - 1);
        }

        return preg_split('/\s/', $args, 2)[0];
    }

    /**
     * `/import <path.jsonl>` — upstream's `handleImportCommand()` and `importFromJsonl()`.
     *
     * Asked first, because the conversation on screen is replaced. The file is copied into this
     * project's session directory — under its own name, or `name-1.jsonl`, `name-2.jsonl`… when
     * that is taken, and not copied at all when it already lives there — and the copy is resumed,
     * so the original is never written to. The hooks hear it as a `resume`, as upstream's do.
     *
     * The copy carries on in the working directory its header names, as upstream's
     * `importFromJsonl()` does (`resume()`, `AgentSession::switchTo()`), and when that directory
     * has gone the same "continue in current cwd" question is asked, a no being `Import cancelled`.
     */
    private function importSession(string $args): void
    {
        $input = self::pathArgument($args);

        if ($input === null || $input === '') {
            $this->sayError('Usage: /import <path.jsonl>');

            return;
        }

        if ($this->session->isStreaming()) {
            $this->sayWarning('Still working. Press ' . $this->keybindings->keyText('app.interrupt') . ' first.');

            return;
        }

        Async::spawn(function () use ($input): void {
            if (!$this->ui->confirm('Import session', "Replace current session with {$input}?")) {
                $this->say('Import cancelled');

                return;
            }

            $source = JsonlExport::resolve($input, $this->cwd);

            if (!is_file($source)) {
                $this->sayError("Failed to import session: File not found: {$source}");

                return;
            }

            // Into the session store, whatever keeps it: pi's files get a copy in this project's
            // directory as before, a database gets the lines (`SessionStore::create()`).
            $store = SessionManager::sessionStore();
            $name = pathinfo($source, PATHINFO_FILENAME);
            $destination = $store->locationFor($this->cwd, $name);
            $alreadyStored = $store->canonical($source) !== null && $store->canonical($source) === $store->canonical($destination);

            if (!$alreadyStored) {
                for ($suffix = 1; $store->exists($destination); $suffix++) {
                    $destination = $store->locationFor($this->cwd, "{$name}-{$suffix}");
                }

                $contents = file_get_contents($source);

                if ($contents === false) {
                    $this->sayError("Failed to import session: could not read {$source}");

                    return;
                }

                try {
                    $store->create($destination, str_ends_with($contents, "\n") ? $contents : $contents . "\n");
                } catch (AgentError $error) {
                    $this->sayError("Failed to import session: {$error->getMessage()}");

                    return;
                }
            }

            $info = SessionManager::info($destination);

            if ($info === null) {
                $this->sayError("Failed to import session: {$source} is not a session file");

                return;
            }

            // A copy that was not imported — the question answered no, a hook against it, or a
            // fork made of the original instead — is not left behind (upstream #11975).
            $forked = false;
            $imported = $this->resume($info, 'Import cancelled', $source, $forked);

            if ((!$imported || $forked) && !$alreadyStored) {
                $store->remove($destination);
            }

            if ($imported && !$forked) {
                $this->say("Session imported from: {$input}");
            }
        });
    }

    /**
     * `/share` — upstream's `shareSession()`, with pig's own road first. The HTML export is made
     * here and searched for credentials (`SecretScan`); what turns up is listed, to black out, send
     * as it is, or stop. Then, as `sessionShareDestination` says:
     *
     * - `auto` (the default): kept on pigagent.dev for 1, 7 or 30 days, encrypted here first, the key
     *   only in the link (`SessionShare`). The share is written down in `shares.json`, so `/unshare`
     *   can take it down sooner.
     * - `gist`: upstream's gist road — `gh` installed and signed in, the page uploaded as a secret
     *   gist, answered with the viewer URL (`PIG_SHARE_VIEWER_URL`, `#<gist id>`) and the gist's own.
     *   GitHub holds that page as it is.
     *
     * Upstream's Radius road is not here: pig uses no pi service. Escape stops either upload, under
     * the spinner `/compact` uses.
     */
    private function shareSession(): void
    {
        $store = $this->session->store();

        if ($store === null) {
            $this->sayError('This session is not being saved, so there is nothing to share.');

            return;
        }

        Async::spawn(function () use ($store): void {
            // Upstream's order: `gh` is asked about before anything is exported.
            $gist = $this->settings->sessionShareDestination() === 'gist';
            $gh = $gist ? $this->signedInGh() : null;

            if ($gist && $gh === null) {
                return;
            }

            $messages = $store->messages();

            if ($messages === []) {
                $this->sayError('Nothing to share yet — say something first.');

                return;
            }

            try {
                $html = HtmlExport::render($messages, $store->cwd, systemPrompt: $this->session->systemPrompt());
            } catch (Throwable $error) {
                $this->sayError('Failed to export session: ' . $error->getMessage());

                return;
            }

            $html = $this->screenForSecrets($html, $gist ? 'a secret GitHub gist, which GitHub can read' : 'pigagent.dev, encrypted');

            if ($html === null) {
                $this->say('Share cancelled');

                return;
            }

            if ($gh !== null) {
                $this->shareViaGist($gh, $html);
            } else {
                $this->shareOnPigagent($html, HtmlExport::opening($messages));
            }
        });
    }

    /**
     * The page as it will be shared, once the person has seen what in it looks like a credential:
     * blacked out, sent as it is, or null for not shared at all. A page with nothing found is sent
     * without asking.
     */
    private function screenForSecrets(string $html, string $where): ?string
    {
        $hits = SecretScan::find($html, SecretScan::knownSecrets($this->auth?->storedSecrets() ?? []));

        if ($hits === []) {
            return $html;
        }

        $listed = implode("\n", array_map(static fn (array $hit): string => '  ' . SecretScan::describe($hit), array_slice($hits, 0, 8)))
            . (count($hits) > 8 ? "\n  … and " . (count($hits) - 8) . ' more' : '');
        $choice = $this->ui->select(
            "This session contains what looks like credentials:\n{$listed}\n\nIt is about to go to {$where}.",
            ['Redact and share', 'Share as it is', 'Cancel'],
        );

        return match ($choice) {
            'Redact and share' => SecretScan::redact($html, $hits),
            'Share as it is' => $html,
            default => null,
        };
    }

    /** pig's road: the page sealed here, kept on pigagent.dev for as long as the person picks. */
    private function shareOnPigagent(string $html, string $title): void
    {
        if (!\Pig\CodingAgent\ModelRefresh::networkEnabled()) {
            $this->sayError('Sharing needs the network, and PIG_OFFLINE is set.');

            return;
        }

        $labels = array_map(static fn (int $days): string => $days === 1 ? 'Keep for 1 day' : "Keep for {$days} days", SessionShare::EXPIRY_DAYS);
        $picked = $this->ui->select('How long should pigagent.dev keep it? Whoever has the link can read it until then.', [...$labels, 'Cancel']);
        $index = array_search($picked, $labels, true);

        if ($index === false) {
            $this->say('Share cancelled');

            return;
        }

        $sealed = SessionShare::seal($html);
        $controller = new AbortController();
        $this->compaction = $controller;
        $this->showLoader('Uploading to pigagent.dev...');

        try {
            $share = SessionShare::upload($sealed['body'], SessionShare::EXPIRY_DAYS[$index], signal: $controller->signal);
            $failure = null;
        } catch (Throwable $error) {
            $share = null;
            $failure = $error->getMessage();
        } finally {
            $this->compaction = null;
            $this->hideLoader();
        }

        if ($controller->signal->aborted()) {
            $this->say('Share cancelled');
        } elseif ($share === null) {
            $this->sayError((string) $failure);
        } else {
            $url = SessionShare::url($share['id'], $sealed['key']);

            try {
                $this->shareRecords()->add([...$share, 'url' => $url, 'title' => $title]);
                $note = '/unshare takes it down sooner.';
            } catch (Throwable $error) {
                $note = "It could not be written down ({$error->getMessage()}), so /unshare will not find it.";
            }

            $this->say("Share URL: {$url}\nAnyone with the link can read it until " . date('Y-m-d H:i', $share['expiresAt']) . ". {$note}");
        }

        $this->tui->requestRender();
    }

    /**
     * `/unshare` — pig's own: one of this machine's shares on pigagent.dev deleted before it expires.
     * Only shares made from here are listed; the delete token never left this machine.
     */
    private function unshare(): void
    {
        Async::spawn(function (): void {
            try {
                $records = $this->shareRecords();
                $shares = $records->active();
            } catch (Throwable $error) {
                $this->sayError($error->getMessage());

                return;
            }

            if ($shares === []) {
                $this->say('No shares from this machine are on pigagent.dev.');

                return;
            }

            $labels = array_map(
                static fn (array $share): string => ($share['title'] !== '' ? $share['title'] : $share['id']) . ' (until ' . date('Y-m-d', $share['expiresAt']) . ')',
                $shares,
            );
            $index = array_search($this->ui->select('Delete which share?', $labels), $labels, true);

            if ($index === false) {
                return;
            }

            $share = $shares[$index];

            try {
                SessionShare::delete($share['id'], $share['deleteToken']);
                $records->remove($share['id']);
                $this->say("Deleted {$share['url']}");
            } catch (Throwable $error) {
                $this->sayError($error->getMessage());
            }

            $this->tui->requestRender();
        });
    }

    private function shareRecords(): ShareRecords
    {
        return new ShareRecords(Config::home() . '/shares.json');
    }

    /** Upstream's gist road's first checks: the path to `gh`, installed and signed in, or null once it has said why not. */
    private function signedInGh(): ?string
    {
        $gh = SessionList::onPath('gh');

        if ($gh === null) {
            $this->sayError('GitHub CLI (gh) is not installed. Install it from https://cli.github.com/');

            return null;
        }

        [$authCode] = Process::runAsync([$gh, 'auth', 'status'], 30.0);

        if ($authCode !== 0) {
            $this->sayError("GitHub CLI is not logged in. Run 'gh auth login' first.");

            return null;
        }

        return $gh;
    }

    /** Upstream's gist road: the HTML export as a secret gist. */
    private function shareViaGist(string $gh, string $page): void
    {
        $directory = sys_get_temp_dir() . '/pig-share-' . bin2hex(random_bytes(6));

        if (!mkdir($directory, 0o700)) {
            $this->sayError("Failed to export session: could not create {$directory}");

            return;
        }

        $html = "{$directory}/session.html";

        try {
            if (file_put_contents($html, $page) === false) {
                $this->sayError("Failed to export session: could not write {$html}");

                return;
            }

            $controller = new AbortController();
            $this->compaction = $controller;
            $this->showLoader('Creating gist...');

            try {
                [$code, $stdout, $stderr] = Process::runAsync(
                    [$gh, 'gist', 'create', '--public=false', $html],
                    300.0,
                    signal: $controller->signal,
                );
            } finally {
                $this->compaction = null;
                $this->hideLoader();
            }

            if ($controller->signal->aborted()) {
                $this->say('Share cancelled');

                return;
            }

            if ($code !== 0) {
                $this->sayError('Failed to create gist: ' . (trim($stderr) !== '' ? trim($stderr) : 'Unknown error'));

                return;
            }

            $gistUrl = trim($stdout);
            $parts = explode('/', $gistUrl);
            $gistId = end($parts);

            if ($gistId === false || $gistId === '') {
                $this->sayError('Failed to parse gist ID from gh output');

                return;
            }

            $viewer = SessionShare::viewerUrl($gistId);
            $this->say("Share URL: {$viewer}\nGist: {$gistUrl}");
        } finally {
            // Upstream's `rmSync(tempDir, { force: true })`: the file may never have been written.
            if (is_file($html)) {
                unlink($html);
            }

            rmdir($directory);
            $this->tui->requestRender();
        }
    }

    private function exportPrDescription(string $customPath): void
    {
        $this->say('Generating GitHub Pull Request description from session…');

        try {
            $prMarkdown = MarkdownExport::generatePrDescription($this->session);

            // Copy to clipboard automatically for convenient pasting into GitHub PR
            $this->clipboard->write($prMarkdown);

            $savePath = $customPath !== ''
                ? $customPath
                : $this->cwd . '/.pig/PULL_REQUEST.md';

            $dir = dirname($savePath);
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            file_put_contents($savePath, $prMarkdown);

            $this->sayThemed(static fn (): string => Themes::theme()->fg('accent', '✓ PR Description generated and copied to clipboard!'));
            $this->sayThemed(static fn (): string => Themes::theme()->fg('dim', "Saved to: {$savePath}\n\n") . $prMarkdown);
            $this->tui->requestRender();
        } catch (Throwable $e) {
            $this->sayError('Failed to generate PR description: ' . $e->getMessage());
        }
    }

    /**
     * Write down what is on the screen and what was said, for somebody to look at later.
     *
     * Upstream's `/debug`, on upstream's key, and the reason to port it rather than leave it is
     * that **pig already has every other end of it**: `TuiBase::frame()` is the dump `checkWidth()`
     * writes when a line is too wide, and every width bug in docs/dev/traps/tui.md was found by reading
     * exactly that — from outside the repository, with a probe written for the occasion, because
     * from inside a real session there was no way to ask.
     *
     * `0600`, and the reason is not the file's own: a conversation holds whatever the model read,
     * which on a bad day is somebody's `.env`. The session file it duplicates lives in a `0700`
     * directory; this one sits at a predictable name in the home directory, so it says so itself.
     */
    private function writeDebugLog(): void
    {
        $path = Config::home() . '/pig-debug.log';

        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0o700, true) && !is_dir(dirname($path))) {
            $this->sayError("Could not make {$path}'s directory.");

            return;
        }

        $lines = [
            "pig {$this->version} — " . date('c'),
            '',
            '=== the frame ===',
            $this->renderer->frame(),
            '=== the conversation ===',
        ];

        foreach ($this->session->messages() as $message) {
            $encoded = SessionCodec::encode($message);
            $lines[] = $encoded === null
                ? '(a message this session has no encoding for: ' . get_debug_type($message) . ')'
                : (string) json_encode($encoded, JSON_INVALID_UTF8_SUBSTITUTE);
        }

        // The mode is set before there is anything to read, as `Auth::save()` does it, rather than
        // written and then chmodded — which leaves the file world-readable for as long as those
        // two calls take.
        touch($path);
        chmod($path, 0o600);

        if (file_put_contents($path, implode("\n", $lines) . "\n") === false) {
            $this->sayError("Could not write {$path}.");

            return;
        }

        $this->say('Debug log written to ' . $path);
    }

    /**
     * Upstream's `handleCopyCommand()`. `/copy` calls it bare; ctrl+x calls it as upstream's
     * `app.message.copy` does — `preferSelection`, so in fullscreen with `fullscreenCopyOnSelect`
     * off the key copies what the mouse selected (a selection that copied itself on release has
     * nothing left to copy), and `flashConfirmation`, so the fullscreen flash says so rather than
     * a line in the transcript.
     */
    private function copyLastAnswer(bool $flashConfirmation = false, bool $preferSelection = false): void
    {
        if (
            $preferSelection
            && $this->renderer instanceof TuiAltScreen
            && !$this->renderer->getCopyOnSelect()
            && $this->renderer->hasActiveSelection()
        ) {
            $this->renderer->copyActiveSelectionToClipboard();

            return;
        }

        $text = $this->session->lastAssistantText();

        if ($text === null) {
            $this->sayError('No agent messages to copy yet.');

            return;
        }

        if (!$this->clipboard->write($text)) {
            // A machine with no clipboard tool is not a broken machine, but it is worth
            // naming the thing to install rather than saying it did not work.
            $this->sayError(SystemClipboard::unavailableReason());

            return;
        }

        if ($flashConfirmation && $this->renderer instanceof TuiAltScreen) {
            $this->renderer->flash('Copied!');

            return;
        }

        $this->say('Copied the last answer — ' . number_format(mb_strlen($text)) . ' characters');
    }

    /**
     * `/copycode`, `/cc`: one code block of the last answer, picked from a list, or the whole answer
     * from the bottom of the same list. Not upstream's — an extension the developer wrote for pi and
     * then for pig, made built-in so it is there on every machine pig is, not only the one that kept
     * the file. An answer with no code block is copied whole, which is what asking for its code
     * almost always means.
     */
    private function copyCodeBlock(): void
    {
        $text = $this->session->lastAssistantText();

        if ($text === null) {
            $this->sayError('No agent messages to copy yet.');

            return;
        }

        $blocks = CodeBlocks::extract($text);
        $lineCount = count(explode("\n", $text));

        if ($blocks === []) {
            $this->copyText($text, "No code blocks in the last answer — copied all of it ({$lineCount} lines)");

            return;
        }

        $labels = [];
        foreach ($blocks as $i => $block) {
            $labels[] = '[' . ($i + 1) . "] {$block['language']} ({$block['lines']} " . ($block['lines'] === 1 ? 'line' : 'lines') . ")  {$block['preview']}";
        }
        $whole = "The whole answer ({$lineCount} lines)";
        $labels[] = $whole;

        Async::spawn(function () use ($blocks, $labels, $whole, $text, $lineCount): void {
            $picked = $this->ui->select(count($blocks) === 1 ? 'Copy the code block, or the whole answer?' : 'Copy which code block?', $labels);

            if ($picked === null) {
                return;
            }

            if ($picked === $whole) {
                $this->copyText($text, "Copied the whole answer ({$lineCount} lines)");

                return;
            }

            $index = array_search($picked, $labels, true);
            $block = $blocks[$index];
            $this->copyText($block['code'], 'Copied code block ' . ($index + 1) . " ({$block['language']}, {$block['lines']} " . ($block['lines'] === 1 ? 'line' : 'lines') . ')');
        });
    }

    /** Onto the clipboard and say so, or say what to install. */
    private function copyText(string $text, string $done): void
    {
        if (!$this->clipboard->write($text)) {
            $this->sayError(SystemClipboard::unavailableReason());

            return;
        }

        $this->say($done);
    }

    /**
     * The skills loaded, and which root each came from.
     *
     * The source is shown because the same name can live in several places and the one that
     * won is not obvious — a user skill shadowed by a project one looks like the user one
     * simply not working.
     */
    private function skillList(): Closure
    {
        if ($this->skills === []) {
            return static fn (): string => 'No skills found. A skill is a folder with a SKILL.md in '
                . '~/.pig/agent/skills, .pig/skills, ~/.agents/skills or .agents/skills, or one the '
                . '`skills` setting names.';
        }

        // `/reload` replaces the list rather than changing these, so holding the array is the snapshot.
        $skills = $this->skills;

        return static function () use ($skills): string {
            $lines = [];

            foreach ($skills as $skill) {
                $lines[] = Themes::theme()->fg('dim', Width::pad($skill->name, 24))
                    . Themes::theme()->fg('muted', $skill->description);
                $lines[] = Themes::theme()->fg('dim', str_repeat(' ', 24) . \Pig\CodingAgent\Packages\PathMetadata::displayLabel($skill->sourceInfo) . ' · ' . $skill->path);
            }

            return implode("\n", $lines);
        };
    }

    /**
     * The three tables and what is loaded, as one block.
     *
     * One implementation because there are two readers — `/help` and the banner under ctrl+o —
     * and they were the same ten lines twice. They could not have disagreed about the tables;
     * they could and would have disagreed about the column, which is the thing that moved when
     * the editing keys arrived with labels wider than the old hardcoded twelve.
     */
    private function keysAndCommands(): Closure
    {
        $keys = $this->keys();
        $shortcuts = [];
        foreach ($this->editor->shortcuts() as $s) {
            $shortcuts[$s['name']] = $s['description'] !== '' ? $s['description'] : 'extension shortcut';
        }

        $editing = $this->editingKeys();
        $labels = [
            ...array_keys($keys),
            ...array_keys($editing),
            ...array_keys($shortcuts),
            ...array_map(static fn (array $row): string => '/' . $row[0], self::COMMANDS),
        ];

        // Measured from the labels, not a constant: `shift+enter` is eleven columns and the old
        // `12` left it one space from its description while `esc` had nine. The same rule as
        // `--list-models`' columns, and measured with `Width` for the same reason.
        $column = max(array_map(Width::visible(...), $labels)) + 2;

        $tables = [$keys, $editing];
        if ($shortcuts !== []) {
            $tables[] = $shortcuts;
        }

        // Everything above is a snapshot of the bindings; the colours are applied when it is drawn.
        return static function () use ($tables, $column): string {
            $rows = [];

            foreach ($tables as $table) {
                foreach ($table as $key => $does) {
                    $rows[] = Themes::theme()->fg('dim', Width::pad($key, $column)) . Themes::theme()->fg('muted', $does);
                }

                $rows[] = '';
            }

            foreach (self::COMMANDS as [$name, $does]) {
                $rows[] = Themes::theme()->fg('dim', Width::pad('/' . $name, $column)) . Themes::theme()->fg('muted', $does);
            }

            return implode("\n", $rows);
        };
    }

    /**
     * `/hotkeys` (and `/help`, which is the same block here) in upstream's frame: a blank row, a
     * rule, the bold accent title, a blank row, the list padded one row above and below, a rule.
     *
     * The rows are pig's column-aligned text rather than upstream's markdown tables, because
     * `Pig\Tui\Components\Markdown` draws no tables; the frame around them is upstream's to the
     * line, so the block reads as the same thing in both.
     */
    private function sayHotkeys(): void
    {
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new Rule(static fn (string $text): string => Themes::theme()->fg('border', $text)));
        $this->chat->addChild(new ThemedText(static fn (): string => Style::bold(Themes::theme()->fg('accent', 'Keyboard Shortcuts')), 1, 0));
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new ThemedText($this->keysAndCommands(), 1, 1));
        $this->chat->addChild(new Rule(static fn (string $text): string => Themes::theme()->fg('border', $text)));
        $this->tui->requestRender();
    }

    private function newSession(): void
    {
        if ($this->session->isStreaming()) {
            $this->sayWarning('Still working. Press ' . $this->keybindings->keyText('app.interrupt') . ' first.');

            return;
        }

        // The hook, the new file and the emptied queue are `startNew()`'s: /new here and
        // `new_session` over RPC had different ideas about all three, and one method is how
        // they stop having them.
        try {
            $switch = $this->startNewSession();
        } catch (Throwable $error) {
            $this->sayError('Could not start a new session file: ' . $error->getMessage());

            return;
        }

        if (!$switch->switched) {
            $this->say('A hook stopped that.');
        }
    }

    private function startNewSession(?string $parentSession = null, ?Closure $setup = null): SessionSwitch
    {
        $switch = $this->session->startNew($parentSession, $setup);
        if (!$switch->switched) {
            return $switch;
        }

        $this->chat->clear();
        $this->pending->clear();
        $this->status->clear();
        $this->footer->invalidate();
        // Upstream's line, accent and with a blank row under it (`ThemedText(..., 1, 1)`) — the
        // one note in the transcript that pads below, because it is the first thing on an
        // otherwise empty screen.
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('accent', '✓ New session started'), 1, 1));
        if ($setup !== null) {
            $this->replay();
        }
        $this->tui->requestRender();

        return $switch;
    }

    /** @return Closure(): string the stats taken now, as upstream's `/session` snapshots them */
    private function sessionSummary(): Closure
    {
        $stats = $this->session->stats();
        $summary = sprintf(
            '%d messages · %d tool calls · %s tokens · $%s',
            $stats->totalMessages,
            $stats->toolCalls,
            number_format($stats->totalTokens()),
            number_format($stats->cost, 4),
        );

        // Upstream's "Cache Warming" block, as one more line: the mode, then what the warmer is
        // doing and why, then what a miss and a refresh cost when it has the numbers.
        $status = $this->session->cacheWarmingStatus();
        $warming = 'Cache warming: ' . $this->settings->cacheWarmingMode() . ' · '
            . ($status !== null ? CacheWarmer::formatStatus($status) : 'Inactive (cache warming unavailable)');

        if ($status?->decision?->economicsAvailable === true) {
            $warming .= sprintf(' · miss penalty $%.3f · refresh $%.3f', $status->decision->missCost, $status->decision->warmCost);
        }

        $lines = [$summary, $warming];

        // Upstream's per-model cost lines under the total: what each physical model the session
        // reached cost — a virtual model's requests under the models it routed them to. "A single
        // entry repeats the total, unless it names a model other than the selected one."
        $entries = $this->session->accountingMessages();
        $breakdown = \Pig\CodingAgent\UsageCostBreakdown::of($entries);
        $selected = $this->session->model();
        $selectedKey = $selected === null ? null : "{$selected->provider}/{$selected->id}";

        if ($stats->cost > 0 && (count($breakdown) > 1 || ($breakdown[0]['key'] ?? null) !== $selectedKey)) {
            foreach ($breakdown as $entry) {
                $lines[] = sprintf('  %s: $%.3f (%s tokens)', $entry['key'], $entry['cost'], FooterComponent::tokens($entry['tokens']));
            }
        }

        // These side requests are already in the session and model totals. This is a
        // breakdown by purpose, not an extra charge. Manual /dream is a main turn.
        $kinds = ['memory_recall' => 'recall', 'extract_memories' => 'extraction', 'auto_dream' => 'consolidation'];
        $memory = [];
        foreach ($entries as $entry) {
            if ($entry instanceof UsageEntry && isset($kinds[$entry->kind])) {
                $usage = $entry->usage;
                $memory[$entry->kind] = isset($memory[$entry->kind]) ? $memory[$entry->kind]->plus($usage) : $usage;
            }
        }
        foreach ($kinds as $kind => $label) {
            if (!isset($memory[$kind])) {
                continue;
            }
            $usage = $memory[$kind];
            $tokens = $usage->input + $usage->output + $usage->cacheRead + $usage->cacheWrite;
            $lines[] = sprintf('Memory %s: %s tokens · $%.4f', $label, number_format($tokens ?: $usage->totalTokens), $usage->cost->total);
        }

        // Upstream's "Cache Re-billed" line, under the cost: what was in the previous request's
        // prompt and billed again rather than read from the cache.
        $waste = CacheStats::waste($entries);

        if ($waste['missedTokens'] > 0) {
            $detail = number_format($waste['missedTokens']) . ' tokens, ' . ($waste['missCount'] === 1 ? '1 miss' : "{$waste['missCount']} misses");
            $lines[] = $waste['missedCost'] >= 0.0001
                ? sprintf('Cache re-billed: $%.3f (%s)', $waste['missedCost'], $detail)
                : "Cache re-billed: {$detail}";
        }

        return static fn (): string => implode("\n", array_map(static fn (string $line): string => Themes::theme()->fg('muted', $line), $lines));
    }

    /**
     * Offer the earlier conversations — this directory's first, Tab for every project's.
     *
     * Opened even when this directory has none, as upstream's `showSessionSelector()` is: the list
     * then says "No sessions in current folder. Press Tab to view all." and Tab is how a session
     * from another project is resumed, which an early "nothing here" left no way to reach.
     */
    private function showSessions(): void
    {
        if ($this->session->isStreaming()) {
            $this->sayWarning('Still working. Press ' . $this->keybindings->keyText('app.interrupt') . ' first.');

            return;
        }

        $sessions = SessionManager::listFor($this->cwd);

        // The same component `--resume` draws before the screen exists, search box and all —
        // upstream's `showSessionSelector()`: Tab for every project's sessions, sorting, the named
        // filter, paths, delete, and rename (which the `--resume` one does not offer).
        $picker = new SessionList($sessions, 8, static fn (): array => SessionManager::listAll(PHP_INT_MAX)[0]);

        $picker->setSelectHandler(function (string $path): void {
            $info = SessionManager::info($path);

            if ($info === null) {
                $this->closePicker();
                $this->sayError("Could not read the session at {$path}");

                return;
            }

            $this->closePicker();
            // In a fiber of its own: a session from another project may ask about its directory
            // or its trust, and a dialog cannot be waited for from inside the key handler.
            Async::spawn(fn () => $this->resume($info));
        });

        // Escape and ctrl+c both close it. They mean different things where the list is the
        // whole screen — `SessionList` keeps them apart for `bin/pig`, which quits on one of
        // them — but inside a running session there is nothing to quit to: the conversation is
        // still behind the overlay either way.
        $picker->setCancelHandler($this->closePicker(...));
        $picker->setQuitHandler($this->closePicker(...));
        // Upstream's `app.session.delete`: confirmed in the list, refused for the session being
        // talked in, and the file goes to the trash when there is one.
        $picker->setDeleteHandler(SessionList::deleteSessionFile(...), $this->session->store()?->path);
        // Upstream's `renameSession`: `SessionManager.open(path).appendSessionInfo(name)`. The
        // session being talked in is named through the session instead, so the footer and the
        // next `/name` see it too and the file is not written by two managers at once.
        $picker->setRenameHandler(function (string $path, string $name): void {
            $current = $this->session->store()?->path;

            if ($current !== null && (realpath($current) ?: $current) === (realpath($path) ?: $path)) {
                $this->session->setSessionName($name);
                $this->footer->invalidate();

                return;
            }

            SessionManager::open($path)->setSessionName($name);
        });

        $this->overlay->clear();
        $this->overlay->addChild(new Spacer(1));
        $this->overlay->addChild($picker);
        $this->overlay->addChild(new Spacer(1));

        // Focus moves to the list, so arrow keys reach it rather than the editor.
        $this->tui->setFocus($picker);
        $this->tui->requestRender();
    }

    /** @return list<AutocompleteItem> local results from an extension's command completer */
    private function extensionArgumentCompletions(RegisteredCommand $command, string $prefix): array
    {
        try {
            $items = ($command->getArgumentCompletions)($prefix);
            if ($items === null) {
                return [];
            }
            if (!is_array($items) || !array_is_list($items) || array_filter($items, static fn (mixed $item): bool => !$item instanceof AutocompleteItem) !== []) {
                throw new \InvalidArgumentException('Command completions must return a list of AutocompleteItem or null.');
            }
            return $items;
        } catch (Throwable $error) {
            $this->extensionRunner?->emitError(new ExtensionError($command->sourceInfo['path'], 'argument_completions', $error->getMessage()));
            return [];
        }
    }

    /**
     * The models `/model <something>` could mean, for the completion list. Match as a substring
     * over provider/id rather than fuzzily, as the same picker does.
     * @return list<AutocompleteItem>
     */
    private function modelCompletions(string $typed): array
    {
        $wanted = mb_strtolower(trim($typed));
        $items = [];
        $active = $this->extensionRunner?->activeExternalAgent();
        $agents = $active === null ? ($this->extensionRunner?->externalAgents() ?? []) : [$active['choice']->id => $active['choice']];
        foreach ($agents as $choice) {
            $offered = $this->extensionRunner?->modelsOf($choice) ?? [];

            if ($offered === []) {
                if ($wanted === '' || str_contains(mb_strtolower($choice->id . ' ' . $choice->label), $wanted)) {
                    $items[] = new AutocompleteItem($choice->id, $choice->label, 'Agent');
                }

                continue;
            }

            foreach ($offered as $model) {
                $name = $choice->id . '/' . $model->id;

                if ($wanted === '' || str_contains(mb_strtolower($name . ' ' . $model->label), $wanted)) {
                    $items[] = new AutocompleteItem($name, $model->label, 'Agent');
                }
            }
        }
        if ($active !== null) {
            return $items;
        }

        foreach ($this->modelsListed() as $model) {
            if ($wanted !== '' && !str_contains(mb_strtolower("{$model->provider}/{$model->id}"), $wanted)) {
                continue;
            }

            $items[] = new AutocompleteItem($model->id, $model->id, $model->provider);
        }

        return $items;
    }

    /**
     * Argument completions for `/thinking`: supported thinking levels for the active model.
     *
     * @return list<AutocompleteItem>
     */
    private function thinkingCompletions(string $typed): array
    {
        $active = $this->extensionRunner?->activeExternalAgent();
        if ($active !== null) {
            $levels = $active['choice']->setThinking === null ? [] : ($active['state']['thinkingLevels'] ?? []);
            $wanted = mb_strtolower(trim($typed));
            return array_values(array_map(static fn (string $level): AutocompleteItem => new AutocompleteItem($level, $level, 'Agent'),
                array_filter($levels, static fn (string $level): bool => str_starts_with(mb_strtolower($level), $wanted))));
        }
        $levels = $this->session->availableThinkingLevels();

        if ($levels === []) {
            return [];
        }

        $wanted = mb_strtolower(trim($typed));
        $items = [];

        $descriptions = [
            'off' => 'No reasoning',
            'minimal' => 'Very brief reasoning (~1k tokens)',
            'low' => 'Light reasoning (~2k tokens)',
            'medium' => 'Moderate reasoning (~8k tokens)',
            'high' => 'Deep reasoning (~16k tokens)',
            'xhigh' => 'Extra-high reasoning (~32k tokens)',
            'max' => 'Maximum reasoning',
        ];

        foreach ($levels as $level) {
            $name = $level->value;

            if ($wanted !== '' && !str_starts_with($name, $wanted)) {
                continue;
            }

            $items[] = new AutocompleteItem($name, $name, $descriptions[$name] ?? null);
        }

        return $items;
    }

    /** Descriptions for OpenAI / Codex processing tiers in `/service-tier` completions and picker. */
    private const array SERVICE_TIER_DESCRIPTIONS = [
        'default' => 'Standard speed',
        'fast' => 'Fast mode (~1.5-2.5x speed, 2x cost)',
        'ultrafast' => 'Fastest available responses (6x cost)',
        'priority' => 'Priority processing (legacy alias for fast, 2x cost)',
        'flex' => 'Flex processing (lower latency priority, 0.5x cost)',
    ];

    /**
     * Argument completions for `/service-tier`.
     *
     * @return list<AutocompleteItem>
     */
    private function serviceTierCompletions(string $typed): array
    {
        $wanted = mb_strtolower(trim($typed));
        $items = [];

        foreach (Settings::SERVICE_TIERS as $tier) {
            if ($wanted !== '' && !str_starts_with($tier, $wanted)) {
                continue;
            }

            $items[] = new AutocompleteItem($tier, $tier, self::SERVICE_TIER_DESCRIPTIONS[$tier] ?? null);
        }

        return $items;
    }

    /**
     * Argument completions for `/theme`: every theme `Themes::getAvailableThemes()` lists.
     *
     * @return list<AutocompleteItem>
     */
    private function themeCompletions(string $typed): array
    {
        $wanted = mb_strtolower(trim($typed));
        $items = [];

        foreach (Themes::getAvailableThemes() as $name) {
            if ($wanted !== '' && !str_starts_with(mb_strtolower($name), $wanted)) {
                continue;
            }

            $items[] = new AutocompleteItem($name, $name, ThemeSubmenu::description($name));
        }

        return $items;
    }

    /**
     * Uncommitted or modified files in current git repository to prioritize in `@` autocomplete.
     *
     * @return list<string> project-relative modified file paths
     */
    private function modifiedGitFiles(): array
    {
        [$exit, $out] = Process::run(['git', 'status', '--porcelain', '-u'], timeout: 0.5, cwd: $this->cwd);

        if ($exit !== 0 || trim($out) === '') {
            return [];
        }

        $files = [];

        foreach (explode("\n", trim($out)) as $line) {
            if (strlen($line) > 3) {
                $statusPath = trim(substr($line, 3));
                // Handle renamed files: `R  old -> new`
                if (str_contains($statusPath, ' -> ')) {
                    [, $statusPath] = explode(' -> ', $statusPath, 2);
                }
                $cleanPath = trim($statusPath, '"');
                if ($cleanPath !== '') {
                    $files[] = $cleanPath;
                }
            }
        }

        return $files;
    }

    private function handleThinkingCommand(string $arg): void
    {
        $active = $this->extensionRunner?->activeExternalAgent();
        if ($active !== null) {
            $levels = $active['choice']->setThinking === null ? [] : ($active['state']['thinkingLevels'] ?? []);
            if ($levels === []) {
                $this->say('This external Agent does not offer thinking selection');
            } elseif ($arg === '') {
                $this->showListPicker('Agent thinking level', $levels, $this->selectExternalThinking(...));
            } else {
                $this->selectExternalThinking($arg);
            }
            return;
        }
        $available = $this->session->availableThinkingLevels();

        if ($available === []) {
            $this->say('This model does not support thinking');

            return;
        }

        if ($arg === '') {
            $this->showThinkingSelector();

            return;
        }

        $level = ThinkingLevel::tryFrom(strtolower($arg));
        $supported = array_map(static fn (ThinkingLevel $l): string => $l->value, $available);

        if ($level === null || !in_array($level->value, $supported, true)) {
            $this->sayError("Unknown thinking level \"{$arg}\". Available levels: " . implode(', ', $supported) . '.');

            return;
        }

        $this->useThinkingLevel($level->value);
        $this->paintBorder();
        $this->say("Thinking level: {$level->value}");
    }

    private function handleServiceTierCommand(string $arg): void
    {
        if ($arg === '') {
            $this->showServiceTierSelector();

            return;
        }

        $tier = strtolower($arg);

        if (!in_array($tier, Settings::SERVICE_TIERS, true)) {
            $this->sayError("Unknown service tier \"{$arg}\". Valid values: " . implode(', ', Settings::SERVICE_TIERS) . '.');

            return;
        }

        $this->useServiceTier($tier);
        $this->say("Service tier: {$tier}");
    }

    private function showServiceTierSelector(): void
    {
        $current = $this->session->serviceTier();
        $items = array_map(
            static fn (string $tier): SelectItem => new SelectItem(
                $tier,
                $tier === $current ? "{$tier} (current)" : $tier,
                self::SERVICE_TIER_DESCRIPTIONS[$tier] ?? null,
            ),
            Settings::SERVICE_TIERS,
        );

        $picker = new SelectList($items, 8, Themes::getSelectListTheme());
        $selectedIndex = array_search($current, Settings::SERVICE_TIERS, true);
        if (is_int($selectedIndex)) {
            $picker->setSelectedIndex($selectedIndex);
        }
        $picker->setSelectHandler(function (SelectItem $item): void {
            $this->closePicker();
            $this->useServiceTier($item->value);
            $this->say("Service tier: {$item->value}");
        });
        $picker->setCancelHandler($this->closePicker(...));

        $this->overlay->clear();
        $this->overlay->addChild(new Spacer(1));
        $this->overlay->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('accent', Style::bold('Service tier')), 1, 0));
        $this->overlay->addChild($picker);
        $this->overlay->addChild(new Spacer(1));

        $this->tui->setFocus($picker);
        $this->tui->requestRender();
    }

    private function useServiceTier(string $tier, bool $persist = false): void
    {
        $this->session->setServiceTier($tier, persist: $persist);
        $this->footer->invalidate();
        $this->tui->requestRender();
    }

    private function selectExternalThinking(string $level): void
    {
        Async::spawn(function () use ($level): void {
            try {
                if ($this->extensionRunner?->setExternalAgentThinking($level) !== true) {
                    throw new \RuntimeException('No active external Agent.');
                }
                $this->footer->invalidate();
                $this->say("Agent thinking level: {$level}");
            } catch (Throwable $error) {
                $this->sayError($error->getMessage());
            }
        });
    }

    private function showThinkingSelector(): void
    {
        $available = $this->session->availableThinkingLevels();

        if ($available === []) {
            $this->say('This model does not support thinking');

            return;
        }

        $current = $this->session->thinkingLevel()->value;

        $submenu = $this->thinkingSubmenu($available, $current, function (?string $value): void {
            $this->overlay->clear();
            $this->tui->setFocus($this->editor);

            if ($value !== null) {
                $this->useThinkingLevel($value);
                $this->paintBorder();
                $this->say("Thinking level: {$value}");
            }

            $this->tui->requestRender();
        }, function (string $value): void {
            // Upstream's `selectThinkingLevel(level, true)`.
            $this->overlay->clear();
            $this->tui->setFocus($this->editor);
            $this->useThinkingLevel($value, persistAsDefault: true);
            $this->say("Default thinking level: {$value}");
            $this->tui->requestRender();
        });

        $this->overlay->clear();
        $this->overlay->addChild($submenu);
        $this->tui->setFocus($submenu);
        $this->tui->requestRender();
    }

    /**
     * What `resources_discover` added, merged into the lists this screen keeps of its own: the
     * `/skills` listing and the names the autocomplete offers. The session already holds them.
     */
    private function takeExtensionResources(?ExtensionResources $resources): void
    {
        if ($resources === null) {
            return;
        }

        $byName = [];

        foreach ([...$this->skills, ...$resources->skills] as $skill) {
            $byName[$skill->name] = $skill;
        }

        $this->skills = array_values($byName);
        $this->fileCommands = [
            ...array_values(array_filter($this->fileCommands, static fn (PromptTemplate $c): bool => !str_starts_with($c->sourceInfo['source'], 'extension:'))),
            ...$resources->commands,
        ];
    }

    /**
     * Hot-reload keybindings, extensions, skills, commands, tools, themes, and context files.
     *
     * Ported from upstream's `/reload` command in `interactive-mode.ts`.
     */
    private function reload(bool $fromCommand = false): void
    {
        if ($this->session->isStreaming() || $this->session->isCompacting()) {
            $message = $this->session->isStreaming()
                ? 'Wait for the current response to finish before reloading.'
                : 'Wait for compaction to finish before reloading.';
            if ($fromCommand) {
                throw new \LogicException($message);
            }
            $this->sayWarning($message);
            return;
        }

        // A directly constructed library/test session has no CLI policy; real sessions carry
        // the exact resource plan established at startup.
        $plan = $this->session->reloadPlan() ?? new ReloadPlan(
            $this->cwd, $this->settings, $this->auth, $this->projectTrusted,
            only: ToolSet::operations() !== null ? Settings::sandboxExtensions() : null,
        );


        // Upstream's `reload()`: what the extensions being replaced put on the prompt goes with them —
        // the wrappers around the completions and the editor itself — and they add it again on
        // `session_start` if they still want it.
        $this->ui->withdrawCustomOverlays();
        $this->autocompleteWrappers = [];
        $this->setCustomEditorComponent(null);
        $this->ui->setFooter(null);
        $this->ui->setHeader(null);
        $this->ui->clearWidgets();
        $this->footer->clearStatuses();
        $this->footer->invalidate();

        $this->usageStatus?->stop();
        $reloaded = $plan->prepare($this->session, $this->customTools);
        $this->contextFiles = $reloaded['contextFiles'];
        $this->skills = $reloaded['skills'];
        $this->fileCommands = $reloaded['fileCommands'];
        $this->extensions = $reloaded['extensions'];
        $this->customTools = $reloaded['tools'];
        $extensionRunner = $this->extensionRunner = $reloaded['runner'];
        $contextWarnings = $reloaded['contextWarnings'];
        $skillWarnings = $reloaded['skillWarnings'];
        $extensionProblems = $reloaded['extensionProblems'];

        if ($reloaded['packageWarning'] !== null) {
            $this->sayWarning($reloaded['packageWarning']);
        }
        foreach ($reloaded['promptWarnings'] as $problem) {
            $this->sayWarning($problem);
        }


        $session = $this->session;
        $extensionRunner->wire($session, $this->ui, $this->extensionToolExecutionRenderer(...), $this->commandActions(), fn () => $this->tui->requestRender());

        $extensionRunner->onError($this->sayExtensionError(...));
        $this->messageRenderers = $extensionRunner->renderers();
        [$this->extensionCommands, $clashes] = $extensionRunner->commands();

        foreach ($clashes as $clash) {
            $extensionRunner->emitError($clash);
        }

        ReloadPlan::applyTools($this->session, $reloaded, $this->builtInTools);
        $extensionRunner->emit(new SessionStartEvent('reload'));
        $this->takeExtensionResources($this->session->discoverResources('reload'));
        $this->usageStatus?->start();

        // Upstream's `this.keybindings.reload()`: the same manager reads `keybindings.json` again,
        // so the editor and the TUI's global registry — which both hold it — answer to the new keys
        // at once. What the file has that cannot be read is said, as it is at startup.
        foreach ($this->keybindings->reload() as $problem) {
            $this->sayWarning($problem);
        }

        // Upstream's `themeController.applyFromSettings()` after a reload: the theme is loaded again
        // from its file, so an edited custom theme shows without a restart.
        $this->themeController->applyFromSettings();

        // 8. Rebind autocomplete on editor, and redraw the header and what was loaded — upstream's
        // `showLoadedResources()` after a reload, which draws the problems as its warning blocks.
        $this->bindEditor();
        $this->builtInHeader?->setExpanded($this->expanded);
        $this->skillDiagnostics = array_map(
            static fn (SkillWarning $w): array => ['type' => 'warning', 'message' => $w->message, 'path' => $w->path],
            $skillWarnings,
        );
        $this->extensionDiagnostics = [
            ...array_map(static fn (ExtensionError $p): array => ['type' => 'error', 'message' => "{$p->stage}: {$p->message}", 'path' => $p->path], $extensionProblems),
        ];
        $this->showLoadedResources(force: false, showDiagnosticsWhenQuiet: true);

        // 9. Context files have no block upstream; their problems are said as warnings.
        foreach ($contextWarnings as $w) {
            $this->sayWarning($w);
        }

        $this->sayThemed(static fn (): string => Themes::theme()->fg('accent', 'Reloaded keybindings, extensions, skills, commands, tools, themes, and context files.'));
        $this->tui->requestRender();
    }
    private static function modelSearchText(Model $model): string
    {
        return ScopedModelsSelector::searchText($model);
    }

    private function showModels(string $pattern = ''): void
    {
        if ($this->session->isStreaming()) {
            $this->sayWarning('Still working. Press ' . $this->keybindings->keyText('app.interrupt') . ' first.');

            return;
        }

        $external = $this->extensionRunner?->activeExternalAgent();
        if ($external !== null) {
            // On an Agent that publishes its own models, `/model` stays the one list it was:
            // switching mid-conversation should not send the person through a second dialog.
            if ($pattern === '' && $this->extensionRunner?->modelsOf($external['choice']) !== []) {
                $this->showAgentModels($external['choice']);

                return;
            }
            $this->chooseExternalAgent($external['choice'], $pattern);
            return;
        }
        $agents = $this->extensionRunner?->externalAgents() ?? [];
        if ($pattern !== '') {
            foreach ($agents as $choice) {
                if (strcasecmp($pattern, $choice->id) === 0 || str_starts_with(strtolower($pattern), $choice->id . '/')) {
                    $this->chooseExternalAgent($choice, $pattern);
                    return;
                }
            }
        }
        // Upstream's `modelRuntime.refresh()` on opening `/model`: `models.json` read again, so an
        // endpoint added to it is there without a restart.
        $custom = \Pig\CodingAgent\CustomModels::discover();
        $custom->install($this->auth);

        foreach ($custom->problems as $problem) {
            $this->sayWarning("models.json: {$problem}");
        }

        if ($pattern !== '') {
            $this->pickModel($pattern);

            return;
        }

        // The models there is a key for, which is upstream's `getAvailable()` and what the word
        // "available" means everywhere else in pig now — narrowed by `--models` when that was
        // given. A picker that offers a model whose every turn will fail is a picker that teaches
        // people not to read it, and one that offers models ctrl+p cannot reach is the same thing
        // one step milder.
        $models = $this->modelsListed();

        if ($models === [] && $agents === []) {
            $this->sayError('No model has a key here. /login, or set a provider key in the environment.');

            return;
        }

        // Upstream's model selector refreshes every catalog while it is open
        // (`ModelSelectorComponent.refreshModels()`), saying so on a line under the list: the
        // cached models first, the refreshed ones when the refresh comes back.
        $status = ['message' => 'Refreshing model catalogs…', 'kind' => 'muted'];
        $picker = $this->modelPicker($models, agents: $agents);
        // The list sits in a slot of its own, so the refreshed one can take its place.
        $slot = new Container();
        $slot->addChild($picker);
        $statusLine = new ThemedText(static function () use (&$status): string {
            return Themes::theme()->fg($status['kind'], '  ' . $status['message']);
        }, 1, 0);

        $this->overlay->clear();
        $this->overlay->addChild(new Spacer(1));
        $this->overlay->addChild(new ThemedText(fn (): string => Themes::theme()->fg('muted', 'Pick a model — enter to switch, ' . $this->keybindings->label('app.models.save') . ' to set as default, esc to cancel'), 1, 0));
        $this->overlay->addChild($slot);

        if ($this->auth !== null) {
            $this->overlay->addChild($statusLine);
        }

        $this->overlay->addChild(new Spacer(1));

        $this->tui->setFocus($picker);
        $this->tui->requestRender();

        $this->refreshModelCatalogs(
            fn (): bool => in_array($slot, $this->overlay->children(), true),
            function (?ModelsRefreshResult $result, bool $timedOut, ?Throwable $error) use (&$status, &$picker, $slot, $statusLine, $agents): void {
                if ($error !== null || $result === null) {
                    $status = ['message' => $timedOut ? 'Model refresh timed out; showing cached models.' : 'Could not refresh model catalogs: ' . $error?->getMessage(), 'kind' => 'error'];
                } elseif ($result->aborted && $timedOut) {
                    $status = ['message' => 'Model refresh timed out; showing cached models.', 'kind' => 'error'];
                } elseif (count($result->errors) === 1) {
                    $status = ['message' => 'Could not refresh ' . array_key_first($result->errors) . '; showing cached models.', 'kind' => 'error'];
                } elseif (count($result->errors) > 1) {
                    $status = ['message' => 'Could not refresh ' . count($result->errors) . ' model catalogs (' . implode(', ', array_keys($result->errors)) . '); showing cached models.', 'kind' => 'error'];
                } else {
                    $status = ['message' => 'Model catalogs refreshed.', 'kind' => 'success'];
                }

                // Upstream's `loadModelsFromSnapshot()`: the list again, over what the refresh left,
                // with what was typed and the model under the cursor kept.
                $models = $this->modelsListed();

                if ($models !== [] || $agents !== []) {
                    $picker = $this->modelPicker($models, $picker, $agents);
                    $slot->clear();
                    $slot->addChild($picker);
                    $this->tui->setFocus($picker);
                }

                $statusLine->invalidate();
                $this->tui->requestRender();
            },
        );
    }

    /** The picker for an active Agent's own models, and nothing else: this session is its. */
    private function showAgentModels(ExternalAgentChoice $choice): void
    {
        $picker = $this->modelPicker([], null, [$choice->id => $choice]);
        $this->overlay->clear();
        $this->overlay->addChild(new Spacer(1));
        $this->overlay->addChild(new ThemedText(fn (): string => Themes::theme()->fg('muted', 'Pick a model — enter to switch, esc to cancel'), 1, 0));
        $this->overlay->addChild($picker);
        $this->overlay->addChild(new Spacer(1));
        $this->tui->setFocus($picker);
        $this->tui->requestRender();
    }

    private function chooseExternalAgent(ExternalAgentChoice $choice, string $pattern = ''): void
    {
        $ctx = $this->extensionRunner?->context();
        if ($ctx === null) {
            return;
        }
        $value = $pattern === '' || strcasecmp($pattern, $choice->id) === 0 ? null : $pattern;
        if ($value !== null && str_starts_with(strtolower($value), $choice->id . '/')) {
            $value = substr($value, strlen($choice->id) + 1);
        }
        Async::spawn(function () use ($choice, $ctx, $value): void {
            try {
                ($choice->select)($ctx, $value);
            } catch (Throwable $error) {
                $this->sayError($error->getMessage());
            }
            $this->footer->invalidate();
            $this->tui->requestRender();
        });
    }

    /**
     * Upstream's `ModelSelectorComponent.sortModels()`: the model in use first, the default
     * (`defaultProvider`/`defaultModel`) second, then by provider — so `/model` opens on what was
     * just switched to. A scope keeps its own order, as upstream's scoped view does.
     *
     * @param list<Model> $models
     * @return list<Model>
     */
    private function sortForPicker(array $models, ?Model $current): array
    {
        if ($this->session->modelScope() !== []) {
            return $models;
        }

        $defaultProvider = $this->settings->defaultProvider();
        $defaultModel = $this->settings->defaultModel();
        $rank = static fn (Model $model): int => match (true) {
            $current !== null && $model->is($current) => 0,
            $model->provider === $defaultProvider && $model->id === $defaultModel => 1,
            default => 2,
        };

        // `usort()` is stable, as `Array.prototype.sort` is: within a provider, the list keeps its order.
        usort($models, static fn (Model $a, Model $b): int => [$rank($a), $a->provider] <=> [$rank($b), $b->provider]);

        return $models;
    }

    /**
     * The `/model` list over `$models`; with `$previous`, the filter typed into it and the model
     * under its cursor carried over.
     *
     * @param list<Model> $models
     */
    private function modelPicker(array $models, ?SelectList $previous = null, array $agents = []): SelectList
    {
        $current = $this->session->model();
        $models = $this->sortForPicker($models, $current);
        $items = [];
        foreach ($agents as $choice) {
            $offered = $this->extensionRunner?->modelsOf($choice) ?? [];

            if ($offered === []) {
                $items[] = new SelectItem('agent:' . $choice->id, $choice->label, $choice->description, $choice->id . ' ' . $choice->label);

                continue;
            }

            // An Agent that publishes its own catalogue is listed like any other model: one
            // row each, chosen directly, rather than one row that opens a second dialog.
            foreach ($offered as $model) {
                $items[] = new SelectItem(
                    'agent:' . $choice->id . '/' . $model->id,
                    $model->id,
                    $choice->label . ' · ' . $model->label . ($model->description === '' ? '' : ' · ' . $model->description),
                    $choice->id . '/' . $model->id . ' ' . $model->label . ' ' . $choice->label,
                );
            }
        }

        foreach ($models as $index => $model) {
            $items[] = new SelectItem(
                (string) $index,
                $model->id . ($current !== null && $model->is($current) ? ' ·' : ''),
                sprintf(
                    '%s · %s · %s in / %s out per Mtok%s',
                    $model->provider,
                    $model->name,
                    self::dollars($model->pricing->input),
                    self::dollars($model->pricing->output),
                    $model->reasoning ? ' · thinks' : '',
                ),
                self::modelSearchText($model),
            );
        }

        $picker = new SelectList($items, 8, Themes::getSelectListTheme());
        $picker->setSelectHandler(function (SelectItem $item) use ($models, $agents): void {
            $this->closePicker();
            if ($this->pickAgentItem($item->value, $agents)) {
                return;
            }
            $this->useModel($models[(int) $item->value], persistAsDefault: false);
        });
        $picker->setSaveDefaultHandler(function (SelectItem $item) use ($models, $agents): void {
            $this->closePicker();
            if ($this->pickAgentItem($item->value, $agents)) {
                return;
            }
            $this->useModel($models[(int) $item->value], persistAsDefault: true);
        });
        $picker->setCancelHandler($this->closePicker(...));

        if ($previous !== null) {
            $selected = $previous->selectedItem();
            $picker->setFilter($previous->filter());

            if ($selected !== null) {
                // The same item by what it names, not by where it was: the list may have grown.
                $label = $selected->label;

                foreach ($items as $position => $item) {
                    if ($item->label === $label) {
                        $picker->setSelectedIndex($position);

                        break;
                    }
                }
            }
        }

        return $picker;
    }

    /** `agent:<id>` or `agent:<id>/<model>`: chooses it and answers whether it was one. */
    private function pickAgentItem(string $value, array $agents): bool
    {
        if (!str_starts_with($value, 'agent:')) {
            return false;
        }

        [$id, $model] = array_pad(explode('/', substr($value, 6), 2), 2, null);

        if (!isset($agents[$id])) {
            return true;
        }

        $this->chooseExternalAgent($agents[$id], $model === null ? '' : $agents[$id]->id . '/' . $model);

        return true;
    }

    /**
     * Upstream's `refreshModelCatalogs()` as its selectors run it: every catalog refreshed in a
     * fiber of its own, with the 15-second budget (`ModelRefresh::TIMEOUT_MS`), and `$done` told
     * the result, whether the budget ran out, or what was thrown — unless `$stillOpen` says the
     * selector it was for has closed by then, in which case the refresh is called off and nobody
     * is told (upstream's `dispose()` aborting it). Offline (`PIG_OFFLINE`) it reads the stored
     * catalogs only.
     *
     * @param Closure(): bool $stillOpen
     * @param Closure(?ModelsRefreshResult, bool, ?Throwable): void $done
     */
    private function refreshModelCatalogs(Closure $stillOpen, Closure $done): void
    {
        $auth = $this->auth;

        // No credentials, no catalogs to ask for: only a test builds the mode without them.
        if ($auth === null) {
            return;
        }

        Async::spawn(static function () use ($auth, $stillOpen, $done): void {
            $controller = new AbortController();
            $timedOut = false;
            $timer = Loop::get()->delay(ModelRefresh::TIMEOUT_MS / 1000, static function () use ($controller, &$timedOut): void {
                $timedOut = true;
                $controller->abort('The operation was aborted due to timeout');
            });
            // Looked at while the refresh runs, so a selector closed part-way calls it off.
            $watch = null;
            $check = static function () use (&$check, &$watch, $controller, $stillOpen): void {
                if (!$stillOpen()) {
                    $controller->abort('Cancelled');

                    return;
                }

                $watch = Loop::get()->delay(0.25, $check);
            };
            $watch = Loop::get()->delay(0.25, $check);
            $result = null;
            $error = null;

            try {
                $result = ModelRefresh::refresh($auth, signal: $controller->signal, allowNetwork: ModelRefresh::networkEnabled());
            } catch (Throwable $thrown) {
                $error = $thrown;
            } finally {
                Loop::get()->cancel($timer);

                if ($watch !== null) {
                    Loop::get()->cancel($watch);
                }
            }

            if ($stillOpen()) {
                $done($result, $timedOut, $error);
            }
        });
    }

    /**
     * `/scoped-models`: which models Ctrl+P cycles through — upstream's `showModelsSelector()`.
     *
     * Over every model there is a key for, not the scope (which is what is being edited). What is
     * enabled to begin with is the session's scope when it has one — `--models`, or an earlier
     * visit here — and otherwise the `enabledModels` setting resolved against those models, with
     * any pattern that matched nothing kept as an id so saving does not drop it.
     *
     * Every change narrows the session at once (`AgentSession::setModelScope()`); an empty scope,
     * or one that enables every model, is no scope. `app.models.save` writes `enabledModels`, and
     * clears it when everything is enabled — upstream's `onPersist`.
     *
     * While the selector is open every provider's catalog is refreshed, as upstream's
     * `refreshModelCatalogs()` does: "Refreshing model catalogs…" above the footer, then the
     * refreshed models (re-resolving `enabledModels` against them unless something was already
     * changed) and the outcome in upstream's words. `models.json` is read again on opening, as
     * `/model` does.
     */
    private function showScopedModels(): void
    {
        $custom = \Pig\CodingAgent\CustomModels::discover();
        $custom->install($this->auth);

        foreach ($custom->problems as $problem) {
            $this->sayWarning("models.json: {$problem}");
        }

        $available = ModelResolver::visible($this->auth?->availableModels() ?? Models::all(), $this->settings->hiddenModels());

        if ($available === []) {
            $this->sayError('No model has a key here. /login, or set a provider key in the environment.');

            return;
        }

        $availableIds = array_map(ScopedModelsSelector::id(...), $available);
        $sessionScope = $this->session->modelScope();
        $patterns = $this->settings->enabledModels() ?? [];

        // Upstream's `configuredEnabledIds()`: the setting resolved against the models there are,
        // with a pattern that matched nothing kept as an id so saving does not drop it.
        $configured = static function (array $available) use ($patterns): ?array {
            if ($patterns === []) {
                return null;
            }

            $enabled = array_map(static fn (ModelChoice $choice): string => ScopedModelsSelector::id($choice->model), ModelResolver::scope($patterns, $available)[0]);

            foreach ($patterns as $pattern) {
                if (ModelResolver::scope([$pattern], $available)[0] === [] && !in_array($pattern, $enabled, true)) {
                    $enabled[] = $pattern;
                }
            }

            return $enabled;
        };

        $enabled = $sessionScope !== []
            ? array_map(static fn (ModelChoice $choice): string => ScopedModelsSelector::id($choice->model), $sessionScope)
            : $configured($available);
        $selectionChanged = false;

        $apply = function (?array $ids) use (&$available, &$availableIds): void {
            $anyAvailable = $ids !== null && array_intersect($ids, $availableIds) !== [];
            $allEnabled = $ids !== null && array_diff($availableIds, $ids) === [];

            $this->session->setModelScope($ids !== null && $anyAvailable && !$allEnabled
                ? ModelResolver::scope($ids, $available)[0]
                : []);
            $this->footer->invalidate();
            $this->tui->requestRender();
        };

        $selector = new ScopedModelsSelector(
            $available,
            $enabled,
            function (?array $ids) use ($apply, &$enabled, &$selectionChanged): void {
                $selectionChanged = true;
                $enabled = $ids;
                $apply($ids);
            },
            function (?array $ids) use (&$availableIds): void {
                $allEnabled = $ids !== null && count($ids) === count($availableIds) && array_diff($ids, $availableIds) === [];
                $this->settings->setEnabledModels($ids === null || $allEnabled ? null : $ids);
                $this->say('Model selection saved to settings');
            },
            $this->closePicker(...),
            refreshStatus: $this->auth === null ? null : 'Refreshing model catalogs…',
        );

        $this->overlay->clear();
        $this->overlay->addChild(new Spacer(1));
        $this->overlay->addChild($selector);
        $this->overlay->addChild(new Spacer(1));

        $this->tui->setFocus($selector);
        $this->tui->requestRender();

        $this->refreshModelCatalogs(
            fn (): bool => in_array($selector, $this->overlay->children(), true),
            function (?ModelsRefreshResult $result, bool $timedOut, ?Throwable $error) use ($selector, $configured, $apply, $sessionScope, &$available, &$availableIds, &$enabled, &$selectionChanged): void {
                $available = ModelResolver::visible($this->auth?->availableModels() ?? Models::all(), $this->settings->hiddenModels());
                $availableIds = array_map(ScopedModelsSelector::id(...), $available);

                if (!$selectionChanged && $sessionScope === []) {
                    $enabled = $configured($available);
                    $selector->updateModels($available, replaceEnabled: true, enabledIds: $enabled);
                } else {
                    $selector->updateModels($available);
                }

                if ($enabled !== null) {
                    $apply($enabled);
                }

                if ($error !== null || $result === null) {
                    $selector->setRefreshStatus($timedOut ? 'Model refresh timed out; showing cached models.' : 'Could not refresh model catalogs: ' . $error?->getMessage(), 'warning');
                } elseif ($result->aborted && $timedOut) {
                    $selector->setRefreshStatus('Model refresh timed out; showing cached models.', 'warning');
                } elseif ($result->errors !== []) {
                    $selector->setRefreshStatus('Could not refresh ' . implode(', ', array_keys($result->errors)) . '; showing cached models.', 'warning');
                } else {
                    $selector->setRefreshStatus('Model catalogs refreshed.', 'success');
                }

                $this->tui->requestRender();
            },
        );
    }

    /**
     * `/model sonnet:high` — resolve it and switch, or say why not.
     *
     * Upstream's `findExactModelMatch()`: the cached models first; only when nothing there matches
     * and no scope narrows the list are the catalogs refreshed — "Refreshing model catalogs…",
     * a warning when that fails ("…; searching cached models."), and the pattern resolved again
     * over what the refresh left.
     */
    private function pickModel(string $pattern): void
    {
        // Over the models there is a key for, as upstream's model selector resolves: `/model
        // gemini` with no Google key should say there is no such model here rather than switch to
        // one and fail on the next turn. And over the scope when `--models` set one.
        $choice = ModelResolver::parse($pattern, $this->modelsWithAKey());

        if ($choice !== null || $this->session->modelScope() !== [] || $this->auth === null) {
            $this->chooseModel($pattern, $choice);

            return;
        }

        $this->say('Refreshing model catalogs…');
        $this->refreshModelCatalogs(static fn (): bool => true, function (?ModelsRefreshResult $result, bool $timedOut, ?Throwable $error) use ($pattern): void {
            if ($error !== null || $result === null) {
                $this->sayWarning($timedOut ? 'Model refresh timed out; searching cached models.' : 'Could not refresh model catalogs: ' . $error?->getMessage());
            } elseif ($result->aborted && $timedOut) {
                $this->sayWarning('Model refresh timed out; searching cached models.');
            } elseif ($result->errors !== []) {
                $this->sayWarning('Could not refresh ' . implode(', ', array_keys($result->errors)) . '; searching cached models.');
            }

            $this->chooseModel($pattern, ModelResolver::parse($pattern, $this->modelsWithAKey()));
            $this->tui->requestRender();
        });
    }

    /** What `pickModel()` found, switched to — or why not. */
    private function chooseModel(string $pattern, ?ModelChoice $choice): void
    {
        if ($choice === null) {
            $this->sayError("No model matches \"{$pattern}\". Try /model on its own for the list.");

            return;
        }

        if ($choice->warning !== null) {
            $this->sayWarning($choice->warning);
        }

        // A level only when the pattern named one: `/model sonnet` leaves it to the model's own
        // `modelThinkingLevels` entry and the default, as upstream's `setModel()` does.
        $this->useModel($choice->model, $choice->explicitThinking ? $choice->thinking : null);
    }

    private function useModel(Model $model, ?ThinkingLevel $thinking = null, bool $persistAsDefault = false): void
    {
        // `setModel()` refuses a model there is no key for. The lists above are filtered, so this
        // is the case they cannot cover: a `models.json` provider whose key variable is empty, or
        // a sign-out in another window between drawing the picker and choosing from it.
        try {
            $this->session->setModel($model, $thinking, persistAsDefault: $persistAsDefault);
        } catch (Throwable $error) {
            $this->sayError($error->getMessage());

            return;
        }

        $this->footer->invalidate();
        $this->paintBorder();

        $this->maybeWarnAboutAnthropicSubscriptionAuth($model);

        $level = $this->session->thinkingLevel();

        // The level is said too, because switching models can change it under you — and
        // finding that out from a bill is worse than reading it here.
        $this->say($persistAsDefault
            ? ($level === ThinkingLevel::Off
                ? "Default model: {$model->provider}/{$model->id}"
                : "Default model: {$model->provider}/{$model->id} · thinking {$level->value}")
            : ($level === ThinkingLevel::Off
                ? "Model: {$model->id}"
                : "Model: {$model->id} · thinking {$level->value}"));
    }

    /** Prices are per million tokens, and the cheap ones are cents. */
    private static function dollars(float $amount): string
    {
        return '$' . ($amount < 1.0 ? rtrim(rtrim(number_format($amount, 2), '0'), '.') : number_format($amount, 2));
    }

    /**
     * Offer the points in this conversation that can be gone back to.
     *
     * Newest first, because going back is nearly always going back a little. What is
     * gone back *to* stays; what came after it is left in the file, so a road not taken
     * is a road that can be taken again.
     */
    /** @param string|null $initialSelectedId where the cursor starts; the current leaf when null */
    private function showTree(?string $initialSelectedId = null): void
    {
        if ($this->session->isStreaming()) {
            $this->sayWarning('Still working. Press ' . $this->keybindings->keyText('app.interrupt') . ' first.');

            return;
        }

        $store = $this->session->store();

        if ($store === null) {
            $this->sayError('This session is not being saved, so there is nowhere to go back to.');

            return;
        }

        $tree = $store->tree();

        if (count($store->branch()) < 2) {
            $this->say('Nothing to go back to yet.');

            return;
        }

        // `tree()`, not `branch()`. The branch is the path being talked on; a conversation that went
        // back has another one beside it, still in the file with its parents intact, and listing
        // only the current path made it unreachable — `goTo()` needs an id and nothing showed one.
        $picker = new TreeList($tree, $store->leaf(), 12, $initialSelectedId, $this->settings->treeFilterMode());
        $picker->setSelectHandler(function (string $id): void {
            $this->closePicker();

            // In a fiber: going back may ask the model to summarise what is being left,
            // and that suspends. Same reason `send()` spawns.
            Async::spawn(fn () => $this->goBackTo($id));
        });
        $picker->setCancelHandler($this->closePicker(...));
        // Upstream's `selector.onCopy`: `app.message.copy` copies the selected entry, not the last answer.
        $picker->setCopyHandler(function (?string $text): void {
            if ($text === null) {
                $this->sayError('Selected entry has no text to copy');

                return;
            }

            if (!$this->clipboard->write($text)) {
                $this->sayError(SystemClipboard::unavailableReason());

                return;
            }

            $this->say('Copied selected message to clipboard');
        });
        $picker->setLabelHandler(function (string $id, ?string $current): void {
            // Named from inside the tree, which is where anybody realises a point is worth a name.
            // The overlay closes first: the name is asked for with the editor, and two things
            // holding the focus is the bug `$overlay` exists to prevent.
            $this->closePicker();
            Async::spawn(function () use ($id, $current): void {
                // The current name goes in as the placeholder rather than as a prefill: upstream
                // seeds its own input with it, and `ExtensionUi::input()` — which three classes
                // implement — takes a placeholder and no prefill. Adding one for this would change
                // an interface for a convenience, so the name is shown and retyped instead.
                $name = trim((string) $this->ui->input(
                    $current === null ? 'Name this point' : "Name this point (now: {$current})",
                    $current ?? 'before the refactor',
                ));

                $this->session->store()?->appendLabel($id, $name === '' ? null : $name);
                $this->say($name === '' ? 'Name cleared.' : 'Named "' . $name . '".');
            });
        });

        $this->overlay->clear();
        $this->overlay->addChild(new Spacer(1));
        $this->overlay->addChild(new ThemedText(
            fn (): string => Themes::theme()->fg('muted', sprintf(
                'Go back to — enter to pick, %s to filter, %s to name, %s to fold, type to search, esc to cancel',
                $this->keybindings->label('app.tree.filter.cycleForward'),
                $this->keybindings->label('app.tree.editLabel'),
                $this->keybindings->label('app.tree.foldOrUp'),
            )),
            1,
            0,
        ));
        $this->overlay->addChild($picker);
        $this->overlay->addChild(new Spacer(1));

        $this->tui->setFocus($picker);
        $this->tui->requestRender();
    }

    private ?\Pig\CodingAgent\Web\HttpServer $webServer = null;

    /** Show or set the friendly name of the session. */
    private function handleNameCommand(string $name): void
    {
        if ($name === '') {
            $current = $this->session->getSessionName();
            if ($current !== null && $current !== '') {
                $this->say("Session name: {$current}");
            } else {
                $this->sayWarning('Usage: /name <name>');
            }

            return;
        }

        $this->session->setSessionName($name);
        $this->say("Session name set: {$name}");
        $this->tui->requestRender();
    }

    private function handleWebCommand(string $args): void
    {
        $rawArgs = trim($args);
        $parts = $rawArgs === '' ? [] : (preg_split('/\s+/', $rawArgs) ?: []);
        $action = strtolower($parts[0] ?? '');

        // 1. /web stop: stop foreground server & background daemon
        if ($action === 'stop') {
            $stoppedForeground = false;
            if ($this->webServer !== null && $this->webServer->isRunning()) {
                $server = $this->webServer;
                $this->webServer = null;
                Async::spawn(static fn () => $server->stop());
                $stoppedForeground = true;
            }

            [$daemonCode, $daemonOut] = Process::run([...$this->resolvePigBinary(), 'web', 'stop']);
            $stoppedDaemon = $daemonCode === 0 && str_contains($daemonOut, 'stopped');

            if ($stoppedForeground || $stoppedDaemon) {
                $this->say('Web UI server stopped.');
            } else {
                $this->say('Web UI is not running.');
            }

            return;
        }

        // 2. /web status: report foreground and background daemon status
        if ($action === 'status') {
            if ($this->webServer !== null && $this->webServer->isRunning()) {
                $url = "http://{$this->webServer->host}:{$this->webServer->port}";
                $this->sayThemed(static fn (): string => Themes::theme()->fg('dim', 'Web UI foreground server: ') . Themes::theme()->fg('accent', 'running') . Themes::theme()->fg('dim', " at {$url}"));
            }

            [, $daemonOut] = Process::run([...$this->resolvePigBinary(), 'web', 'status']);
            $statusLine = trim($daemonOut);
            if ($statusLine !== '') {
                $this->say($statusLine);
            }

            return;
        }

        // 3. /web restart [port]: restart daemon (and stop foreground if running)
        if ($action === 'restart') {
            if ($this->webServer !== null && $this->webServer->isRunning()) {
                $server = $this->webServer;
                $this->webServer = null;
                Async::spawn(static fn () => $server->stop());
            }

            $rest = array_slice($parts, 1);
            $daemonArgs = ['web', 'restart'];
            if (isset($rest[0])) {
                if (ctype_digit($rest[0])) {
                    $daemonArgs[] = '--port=' . $rest[0];
                } else {
                    $daemonArgs = array_merge($daemonArgs, $rest);
                }
            }

            [$exitCode, $stdout, $stderr] = Process::run([...$this->resolvePigBinary(), ...$daemonArgs]);
            if ($exitCode === 0) {
                foreach (explode("\n", trim($stdout)) as $line) {
                    if (trim($line) !== '') {
                        $this->say($line);
                    }
                }
            } else {
                $this->sayError('Failed to restart Web UI: ' . trim($stderr ?: $stdout));
            }

            return;
        }

        // 4. Default: /web or /web [port]
        if ($this->webServer !== null && $this->webServer->isRunning()) {
            $url = "http://{$this->webServer->host}:{$this->webServer->port}";
            $this->say("Web UI is already running at {$url}");
            self::openInBrowser($url);

            return;
        }

        // If user explicitly asks for `-d` or `--daemon`, start in background
        if ($action === 'start' || in_array('-d', $parts, true) || in_array('--daemon', $parts, true)) {
            $rest = $action === 'start' ? array_slice($parts, 1) : $parts;
            $daemonArgs = ['web', 'start', '-d'];
            if (isset($rest[0])) {
                if (ctype_digit($rest[0])) {
                    $daemonArgs[] = '--port=' . $rest[0];
                } else {
                    $daemonArgs = array_merge($daemonArgs, $rest);
                }
            }
            [$startCode, $startOut, $startErr] = Process::run([...$this->resolvePigBinary(), ...$daemonArgs]);
            if ($startCode === 0) {
                foreach (explode("\n", trim($startOut)) as $line) {
                    if (trim($line) !== '') {
                        $this->say($line);
                    }
                }
            } else {
                $this->sayError('Failed to start Web UI daemon: ' . trim($startErr ?: $startOut));
            }

            return;
        }

        // Otherwise start in-process attached to this session (matching original /web [port])
        $port = is_numeric($rawArgs) ? (int) $rawArgs : 8088;
        $bound = false;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidatePort = $port + $attempt;
            try {
                $this->webServer = new \Pig\CodingAgent\Web\HttpServer(
                    $this->session->cwd(),
                    $candidatePort,
                    auth: $this->auth,
                );
                $this->webServer->start();
                $bound = true;
                $port = $candidatePort;
                break;
            } catch (Throwable) {
                continue;
            }
        }

        if (!$bound || $this->webServer === null) {
            $this->sayError('Failed to bind Web UI server (ports in use).');

            return;
        }

        $url = "http://127.0.0.1:{$port}";
        $this->sayThemed(static fn (): string => Themes::theme()->fg('dim', 'Web UI started at ') . Themes::theme()->fg('accent', $url));
        if (!$this->webServer->login()->hasPassword()) {
            $this->sayThemed(static fn (): string => Themes::theme()->fg('warning', 'First visit: make the admin account in the page'));
        }
        $this->sayThemed(static fn (): string => Themes::theme()->fg('dim', 'Runs while this session is open. To keep it running in background: pig web start -d'));
        self::openInBrowser($url);
    }

    /** @return list<string> */
    private function resolvePigBinary(): array
    {
        $localBin = __DIR__ . '/../../../../bin/pig';
        if (is_file($localBin)) {
            return [PHP_BINARY, (string) realpath($localBin)];
        }

        $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
        if ($script !== '' && is_file($script) && basename($script) === 'pig') {
            return [PHP_BINARY, (string) realpath($script)];
        }

        return ['pig'];
    }

    private function handleDiffCommand(string $args): void
    {
        $cwd = $this->session->cwd();
        $cmd = ['git', 'diff'];
        if ($args !== '') {
            $tokens = preg_split('/\s+/', $args, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $cmd = array_merge($cmd, $tokens);
        }

        $res = Process::run($cmd, cwd: $cwd);
        [$code, $stdout, $stderr] = $res;
        if ($code !== 0) {
            $this->sayError('git diff failed: ' . ($stderr ?: 'Not a git repository or git error.'));

            return;
        }

        $diff = trim($stdout);
        $note = GitUntracked::note($cwd);

        if ($diff === '') {
            $this->say($note === '' ? 'No git changes in working tree.' : "No git changes in working tree. {$note}");

            return;
        }

        $this->chat->addChild(new ThemedText(static fn (): string => DiffView::render($diff), 1, 0));

        if ($note !== '') {
            $this->say($note);
        }

        $this->tui->requestRender();
    }

    private function handleCommitCommand(string $args): void
    {
        $cwd = $this->session->cwd();
        [$statusCode, $statusOut] = Process::run(['git', 'status', '--porcelain'], cwd: $cwd);
        if ($statusCode !== 0) {
            $this->sayError('Not a git repository.');

            return;
        }

        if (trim($statusOut) === '') {
            $this->say('Nothing to commit (working tree clean).');

            return;
        }

        $msg = trim($args);

        if ($msg !== '') {
            $this->executeGitCommit($cwd, $msg);

            return;
        }

        Async::spawn(function () use ($cwd): void {
            $this->generateAndCommit($cwd);
        });
    }

    private function generateAndCommit(string $cwd): void
    {
        [, $diff] = Process::run(['git', 'diff', 'HEAD'], cwd: $cwd);
        if (trim($diff) === '') {
            [, $diff] = Process::run(['git', 'diff'], cwd: $cwd);
        }
        if (trim($diff) === '') {
            [, $diff] = Process::run(['git', 'status', '-s'], cwd: $cwd);
        }

        if (strlen($diff) > 20000) {
            $diff = substr($diff, 0, 20000) . "\n... [diff truncated]";
        }

        $prompt = "Based on the following git changes, write a concise, precise git commit message following Conventional Commits format (e.g. 'feat(core): add feature' or 'fix(auth): fix token bug').\n"
            . "Output ONLY the commit message itself on 1-2 lines, with no quotes, no markdown fences, no extra explanations:\n\n"
            . $diff;

        $this->say('Reviewing changes to generate commit message…');

        try {
            $model = $this->session->model();
            if ($model === null) {
                $this->sayError('No model selected to generate commit message.');

                return;
            }

            $stream = \Pig\Ai\Stream::simple(
                $model,
                new \Pig\Ai\Context([new \Pig\Ai\UserMessage($prompt)], systemPrompt: 'You are an expert software developer writing clean Conventional Commits git messages.'),
                new \Pig\Ai\SimpleStreamOptions(temperature: 0.2, apiKey: $this->session->keyFor($model)),
            );

            $assistantMsg = $stream->result()->await();
            $generated = '';
            foreach ($assistantMsg->content as $c) {
                if ($c instanceof \Pig\Ai\TextContent) {
                    $generated .= $c->text;
                }
            }
            $generated = trim((string) preg_replace('/^```[a-z]*\n|```$/i', '', trim($generated)));

            if ($generated === '') {
                $this->sayError('Failed to generate commit message.');

                return;
            }

            $confirmed = $this->ui->confirm('Commit with message?', $generated);
            if ($confirmed) {
                $this->executeGitCommit($cwd, $generated);
            } else {
                $this->say('Commit cancelled.');
            }
        } catch (Throwable $e) {
            $this->sayError('Commit generation failed: ' . $e->getMessage());
        }
    }

    private function executeGitCommit(string $cwd, string $message): void
    {
        [$addCode, , $addErr] = Process::run(['git', 'add', '-A'], cwd: $cwd);
        if ($addCode !== 0) {
            $this->sayError('git add failed: ' . ($addErr ?: 'Unknown error'));

            return;
        }

        [$commitCode, $commitOut, $commitErr] = Process::run(['git', 'commit', '-m', $message], cwd: $cwd);
        if ($commitCode !== 0) {
            $this->sayError('git commit failed: ' . ($commitErr ?: $commitOut));

            return;
        }

        $committed = trim($commitOut);
        $this->sayThemed(static fn (): string => Themes::theme()->fg('accent', '✓ Committed: ') . Themes::theme()->fg('dim', $committed));
        $this->footer->invalidate();
        $this->tui->requestRender();
    }

    /**
     * Name the point the conversation is at, for `/tree` to find later.
     *
     * The last thing that was said — so `/label before the refactor` typed now names the
     * place you are about to leave, which is when anybody thinks to name one.
     */
    private function label(string $name): void
    {
        $store = $this->session->store();

        if ($store === null) {
            $this->sayError('This session is not being saved, so a name would not survive it.');

            return;
        }

        // The last thing that was *said*, not the last entry. Writing a label advances the
        // leaf — the label entry becomes it — so `/label a name` followed by `/label` to
        // clear it would otherwise name the first label rather than clearing the message's.
        $points = $store->branch();
        $point = $points === [] ? null : $points[count($points) - 1]['id'];

        if ($point === null) {
            $this->say('Nothing has happened yet to name.');

            return;
        }

        $name = trim($name);

        try {
            $store->appendLabel($point, $name);
        } catch (Throwable $error) {
            $this->sayError($error->getMessage());

            return;
        }

        $this->sayThemed(static fn (): string => $name === ''
            ? Themes::theme()->fg('dim', 'Name cleared.')
            : Themes::theme()->fg('dim', 'Named this point ') . Themes::theme()->fg('accent', $name) . Themes::theme()->fg('dim', '.'));
    }

    /**
     * Go back, having first asked whether to write down what is being left.
     *
     * The question is only asked when there is something to answer it about: jumping to the
     * point you are already on, or to somewhere with nothing between, leaves nothing behind.
     */
    private function goBackTo(string $entryId): void
    {
        $leaving = $this->session->store()?->abandoning($entryId) ?? [];

        // `branchSummary.skipPrompt`: no question, and no summary — upstream's default answer.
        $wants = $leaving !== []
            && $this->session->model() !== null
            && !$this->settings->branchSummarySkipPrompt()
            && $this->ui->confirm('Summarise the branch you are leaving?', self::summarise($leaving));

        try {
            $this->navigateSessionTree($entryId, ['summarize' => $wants], reopenOnAbort: true);
        } catch (Throwable $error) {
            $this->sayError($error->getMessage());
        }
    }

    private function navigateSessionTree(string $entryId, array $options = [], bool $reopenOnAbort = false): TreeJump
    {
        $jump = ($options['summarize'] ?? false)
            ? $this->summarisedJump($entryId, $options)
            : $this->session->goTo($entryId, label: $options['label'] ?? null);

        // Upstream's `if (result.cancelled) showStatus("Navigation cancelled")`, for a
        // `session_before_tree` hook that said no — after the aborted summary, which is cancelled too.
        if ($jump->cancelled && !$jump->aborted) {
            $this->say('Navigation cancelled');

            return $jump;
        }

        if (!$jump->moved && !$jump->aborted) {
            // Already there. Not a cancellation and not a failure, so it says so and stops: the
            // fourth answer `TreeJump` had to be able to give.
            $this->say('Already at that point.');

            return $jump;
        }

        if (!$jump->moved) {
            // Called off part-way: nothing moved, so the list comes back rather than the
            // person being left wondering which branch they are on.
            // Upstream: `showStatus("Branch summarization cancelled")` and the tree again, on the
            // entry that was picked.
            $this->say('Branch summarization cancelled');
            if ($reopenOnAbort) {
                $this->showTree($entryId);
            }

            return $jump;
        }

        $this->chat->clear();
        $this->pending->clear();
        $this->replay();
        $this->footer->invalidate();
        $this->say('Went back — anything you say now starts a new branch');

        if ($jump->summary !== null) {
            $this->chat->addChild(new BranchSummaryComponent($jump->summary, $this->expanded, $this->outputPad, $this->keybindings->keyText('app.tools.expand'), $this->markdownTransformers()));
            $this->addSummaryCostNotice($jump->summary);
        }

        // Back in the prompt, to be asked differently — which is what going back to something you
        // said is for. Whatever was half-typed is replaced, because this is a deliberate choice
        // from a list and the text that was there is the text of the message being taken back.
        if ($jump->editorText !== null) {
            $this->editor->setText($jump->editorText);
        }

        return $jump;
    }

    /**
     * `/fork` — pick one of your own messages, and the conversation up to before it becomes a
     * session file of its own, with that message back in the prompt to be asked differently.
     *
     * Upstream's `showUserMessageSelector()`, as a `SelectList` over every message somebody typed,
     * on any branch, newest last and the cursor on the newest — which is the one a fork is
     * nearly always made from.
     */
    private function showForkPoints(): void
    {
        if ($this->session->isStreaming()) {
            $this->sayWarning('Still working. Press ' . $this->keybindings->keyText('app.interrupt') . ' first.');

            return;
        }

        $messages = $this->session->userMessagesForForking();

        if ($messages === []) {
            $this->say('No messages to fork from');

            return;
        }

        $items = [];

        foreach ($messages as $index => $message) {
            // `TreeList`'s one-line rule, because this is the same text in a list of the same kind:
            // sanitised, or one byte that is not UTF-8 ends the session, and a newline would be two rows.
            $items[] = new SelectItem((string) $index, TreeList::oneLine($message['text']));
        }

        $picker = new SelectList($items, 8, Themes::getSelectListTheme());
        $picker->setSelectedIndex(count($items) - 1);
        $picker->setSelectHandler(function (SelectItem $item) use ($messages): void {
            $this->closePicker();
            Async::spawn(fn () => $this->forkAt($messages[(int) $item->value]['entryId'], 'before'));
        });
        $picker->setCancelHandler($this->closePicker(...));

        $this->overlay->clear();
        $this->overlay->addChild(new Spacer(1));
        $this->overlay->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('muted', 'Fork from — enter to choose, esc to cancel'), 1, 0));
        $this->overlay->addChild($picker);
        $this->overlay->addChild(new Spacer(1));

        $this->tui->setFocus($picker);
        $this->tui->requestRender();
    }

    /** `/clone` — this conversation as it stands, in a session file of its own. */
    private function cloneSession(): void
    {
        if ($this->session->isStreaming()) {
            $this->sayWarning('Still working. Press ' . $this->keybindings->keyText('app.interrupt') . ' first.');

            return;
        }

        $leaf = $this->session->store()?->leaf();

        if ($leaf === null) {
            $this->say('Nothing to clone yet');

            return;
        }

        // In a fiber: `fork()` awaits the abort, which suspends. Same reason `send()` spawns.
        Async::spawn(fn () => $this->forkAt($leaf, 'at'));
    }

    /**
     * The fork itself, for both doors: the hook, the new file and the restored conversation are
     * `AgentSession::fork()`'s, and what is left here is the screen.
     *
     * @param 'before'|'at' $position
     */
    private function forkAt(string $entryId, string $position): void
    {
        try {
            $fork = $this->forkSessionAt($entryId, $position);
        } catch (Throwable $error) {
            $this->sayError($error->getMessage());

            return;
        }

        if (!$fork->switched) {
            $this->say('A hook stopped that.');
        }
    }

    private function forkSessionAt(string $entryId, string $position): SessionSwitch
    {
        $fork = $this->session->fork($entryId, $position);
        if (!$fork->switched) {
            return $fork;
        }

        $this->chat->clear();
        $this->pending->clear();
        $this->replay();
        $this->footer->invalidate();
        $this->sayModelFallback();
        $this->say($position === 'at' ? 'Cloned to new session' : 'Forked to new session');

        // The message that was forked before, back in the prompt — upstream's
        // `editor.setText(result.selectedText ?? "")`, which also clears it for a clone.
        $this->editor->setText($fork->editorText ?? '');

        return $fork;
    }

    /**
     * The jump with a summary, under a spinner escape can stop.
     *
     * The same arrangement `/compact` uses, and for the same reason: a model call with
     * nothing on screen looks like a session that has frozen.
     */
    private function summarisedJump(string $entryId, array $options = []): TreeJump
    {
        $controller = new AbortController();
        $this->compaction = $controller;

        $this->showIndicator(new BranchSummaryStatusIndicator($this->tui, $this->keybindings), timer: true);

        try {
            return $this->session->goTo($entryId, summarise: true, instructions: $options['customInstructions'] ?? null, signal: $controller->signal, replaceInstructions: $options['replaceInstructions'] ?? null, label: $options['label'] ?? null);
        } finally {
            $this->compaction = null;
            $this->hideLoader();
            $this->tui->requestRender();
        }
    }

    /**
     * What the confirm dialog says is at stake.
     *
     * @param list<mixed> $leaving
     */
    private static function summarise(array $leaving): string
    {
        return count($leaving) === 1 ? '1 message' : count($leaving) . ' messages';
    }

    /**
     * Upstream's `getLoginProviderOptions(authType)`: a row per way into each provider — its account
     * sign-in (the built-in `OauthProvider` cases and the extensions' `OauthFlow`s) and its API key (the
     * built-in providers' and the extensions'), each with how it is configured now — sorted by name.
     *
     * @param 'oauth'|'api_key'|null $authType
     * @return list<AuthSelectorProvider>
     */
    private function loginProviderOptions(?string $authType = null): array
    {
        $options = [];

        foreach (AuthLogin::providers() as $provider) {
            $id = $provider['id'];
            $oauth = $provider['oauth'];
            $apiKey = $provider['apiKey'];
            if ($authType !== 'api_key' && $oauth !== null) {
                $name = $oauth instanceof OauthProvider ? $provider['name'] : $oauth->label();
                $options[] = new AuthSelectorProvider($id, $name, 'oauth', $this->authStatus($id), $oauth->isSubscription(), $oauth, $oauth->label());
            }
            if ($authType !== 'oauth' && ($apiKey !== null || $oauth === null)) {
                // A null API-key adapter with no OAuth sign-in is an ambient-auth row.
                $registered = ProviderRegistry::get($id);
                $options[] = new AuthSelectorProvider($id, $provider['name'], 'api_key', $this->authStatus($id),
                    $oauth?->isSubscription() ?? false, $registered?->apiKeyAuth !== null ? $registered : $id, $apiKey?->name() ?? '');
            }
        }
        if ($authType !== 'oauth') {
            $options[] = new AuthSelectorProvider(
                '+custom',
                '+ Add custom provider (OpenAI compatible)...',
                'api_key',
                null,
                false,
                '+custom',
                'custom provider setup',
            );
        }

        usort($options, static function (AuthSelectorProvider $a, AuthSelectorProvider $b): int {
            if ($a->id === '+custom') {
                return -1;
            }
            if ($b->id === '+custom') {
                return 1;
            }

            // Upstream's `compareProviders()`: the preferred partners first. Stable, so a provider's
            // account row stays above its API key row.
            return \Pig\CodingAgent\PreferredProviders::compare($a, $b);
        });

        return $options;
    }

    /**
     * Upstream's `getProviderAuthStatus()`: how a provider is configured now — a stored OAuth or API
     * key credential, or a key from where its api-key sign-in looks (the environment) — `'unresolved'`
     * for a stored key that does not resolve, or null.
     *
     * @return array{type: 'oauth'|'api_key', source: string|null}|'unresolved'|null
     */
    private function authStatus(string $id): array|string|null
    {
        $status = (new \Pig\CodingAgent\ModelRegistry($this->auth))->getProviderAuthStatus($id);
        $source = $status['source'] ?? null;
        if (!$status['configured']) {
            return $source === 'stored' ? 'unresolved' : null;
        }
        if ($source === 'stored' && $this->auth?->kind($id) === 'oauth') {
            return ['type' => 'oauth', 'source' => 'OAuth'];
        }
        return ['type' => 'api_key', 'source' => match ($source) {
            'runtime' => 'runtime',
            'stored' => 'stored credential',
            'environment', 'fallback' => $status['label'] ?? null,
            default => null,
        }];
    }

    /** Upstream's `findLoginProviderOptions(providerRef)`: the rows whose id or name is it, ignoring case. */
    private function findLoginProviderOptions(string $providerRef): array
    {
        $wanted = strtolower(trim($providerRef));

        if ($wanted === '') {
            return [];
        }

        return array_values(array_filter(
            $this->loginProviderOptions(),
            static fn (AuthSelectorProvider $p): bool => strtolower($p->id) === $wanted || strtolower($p->name) === $wanted,
        ));
    }

    /**
     * Upstream's `handleLoginCommand()`: `/login` asks how; `/login <provider>` starts that provider's
     * sign-in when one row matches, asks how when its rows are one provider's two, and opens the
     * provider list searched for it otherwise.
     */
    private function handleLoginCommand(string $providerRef = ''): void
    {
        if ($this->auth === null) {
            $this->sayWarning('This session has nowhere to keep a sign-in.');

            return;
        }

        if ($providerRef === '') {
            $this->showLoginAuthTypeSelector();

            return;
        }

        $matches = $this->findLoginProviderOptions($providerRef);

        if (count($matches) === 1) {
            $this->startProviderLogin($matches[0]);

            return;
        }

        if (count($matches) > 1 && count(array_unique(array_map(static fn (AuthSelectorProvider $p): string => $p->id, $matches))) === 1) {
            $this->showLoginAuthTypeSelector($matches);

            return;
        }

        if ($matches === []) {
            $this->setupCustomProvider($providerRef);

            return;
        }

        $this->showLoginProviderSelector(null, $providerRef);
    }

    /**
     * Upstream's `startProviderLogin()`: an account's sign-in, an API key's, or — for a provider whose
     * key pig reads from the environment only — what to set. `$onBack` reopens where it was started
     * from when the sign-in is cancelled.
     */
    private function startProviderLogin(AuthSelectorProvider $option, ?Closure $onBack = null): void
    {
        if ($option->id === '+custom') {
            $this->setupCustomProvider();

            return;
        }

        if ($option->authType === 'oauth') {
            \assert($option->sign instanceof OauthProvider || $option->sign instanceof OauthFlow);
            $this->signIn($option->sign, $onBack);

            return;
        }

        $apiKeyAuth = ProviderRegistry::effective($option->id)?->apiKeyAuth;

        if ($apiKeyAuth !== null) {
            // If it is a custom provider that has NO models defined yet, launch the setup wizard to discover them
            $hasModels = !empty(array_filter(Models::all(), static fn (Model $m): bool => $m->provider === $option->id));

            if (!BuiltinProviders::has($option->id) && !($option->sign instanceof ExtensionProvider) && !$hasModels) {
                $this->setupCustomProvider($option->id);

                return;
            }

            $this->signInWithApiKey($option->id, $option->name, $apiKeyAuth, $onBack);

            return;
        }

        // Upstream's `showAmbientAuthDialog()`.
        $env = Stream::envApiKeyNames($option->id);
        $this->say("{$option->name} is configured outside pig." . ($env === [] ? '' : ' Set ' . implode(' or ', $env) . '.'));
        $onBack?->__invoke();
    }

    /**
     * Interactive wizard for setting up custom OpenAI-compatible providers: prompts for base URL and
     * API key, automatically fetches models from $baseUrl/models, and saves to models.json & auth.json.
     */
    private function setupCustomProvider(string $providerRef = ''): void
    {
        $id = strtolower(trim($providerRef));

        Async::spawn(function () use ($id): void {
            $controller = new AbortController();
            $this->signingIn = $controller;

            try {
                $targetId = $id;

                if ($targetId === '' || $targetId === '+custom') {
                    $enteredId = $this->ui->input(
                        'Enter provider ID (e.g. my-gateway)',
                        'my-gateway',
                        ['signal' => $controller->signal],
                    );

                    if ($enteredId === null || trim($enteredId) === '') {
                        $this->say('Setup cancelled.');

                        return;
                    }

                    $targetId = strtolower(trim($enteredId));
                }

                $displayName = ucwords(str_replace(['-', '_'], ' ', $targetId));

                $existingBaseUrl = $this->findExistingCustomBaseUrl($targetId);
                $urlPrompt = $existingBaseUrl !== null
                    ? "Enter {$displayName} base URL"
                    : "Enter {$displayName} base URL (e.g. https://api.example.com/v1)";
                $urlPlaceholder = $existingBaseUrl ?? 'https://api.example.com/v1';

                // Step 1: Base URL
                $baseUrl = $this->ui->input($urlPrompt, $urlPlaceholder, ['signal' => $controller->signal]);

                if ($baseUrl === null) {
                    $this->say('Setup cancelled.');

                    return;
                }

                $baseUrl = trim($baseUrl);
                if ($baseUrl === '' && $existingBaseUrl !== null) {
                    $baseUrl = $existingBaseUrl;
                }

                if ($baseUrl === '') {
                    $this->sayError('Base URL cannot be empty.');

                    return;
                }

                $baseUrl = rtrim($baseUrl, '/');

                // Step 2: API key
                $existingKey = $this->auth?->apiKey($targetId);
                $keyPrompt = $existingKey !== null && $existingKey !== ''
                    ? "Enter {$displayName} API key (leave blank to keep current key)"
                    : "Enter {$displayName} API key (leave blank if none)";
                $keyPlaceholder = $existingKey !== null && $existingKey !== ''
                    ? 'current key stored'
                    : 'sk-...';

                $apiKey = $this->ui->input(
                    $keyPrompt,
                    $keyPlaceholder,
                    ['signal' => $controller->signal],
                );

                if ($apiKey === null) {
                    $this->say('Setup cancelled.');

                    return;
                }

                $apiKey = trim($apiKey);
                if ($apiKey === '' && $existingKey !== null && $existingKey !== '') {
                    $apiKey = $existingKey;
                }

                // Step 3: Fetch models from $baseUrl/models
                $this->say("Discovering models from {$baseUrl}/models...");
                $modelList = $this->fetchOpenAiModels($baseUrl, $apiKey);

                if ($modelList === []) {
                    $fallbackId = $targetId . '-model';
                    $this->sayWarning("Could not discover models from /models. Created default model: {$fallbackId}");
                    $modelList = [[
                        'id' => $fallbackId,
                        'name' => $displayName,
                        'reasoning' => true,
                        'input' => ['text', 'image'],
                        'contextWindow' => 128_000,
                        'maxTokens' => 8192,
                    ]];
                } else {
                    $this->say('Found ' . count($modelList) . " models from endpoint.");
                }

                // Step 4: Save to ~/.pig/agent/models.json
                $this->saveCustomProviderToModelsJson($targetId, $displayName, $baseUrl, $modelList);

                // Step 5: Save API key to auth.json if provided
                if ($apiKey !== '') {
                    $this->auth?->setApiKey($targetId, $apiKey);
                }

                // Step 6: Reload custom models
                $custom = CustomModels::discover();
                $custom->install($this->auth);

                $count = count($modelList);
                $firstModel = $modelList[0]['id'];
                $this->say("✓ Added {$displayName} with {$count} model" . ($count === 1 ? '' : 's') . " to models.json.");

                // If the session has a narrowed modelScope, ensure the new model is included
                $scope = $this->session->modelScope();
                if ($scope !== []) {
                    $foundNewModel = Models::find($targetId, $firstModel);
                    if ($foundNewModel !== null) {
                        $scope[] = new ModelChoice($foundNewModel);
                        $this->session->setModelScope($scope);
                    }
                }

                // Automatically switch to the first model
                $this->pickModel("{$targetId}/{$firstModel}");
            } catch (Throwable $e) {
                $this->sayError("Failed to configure {$displayName}: {$e->getMessage()}");
            } finally {
                $this->signingIn = null;
            }
        });
    }

    private function findExistingCustomBaseUrl(string $id): ?string
    {
        $file = Config::home() . '/models.json';
        if (!is_file($file)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($file), true);
        if (!is_array($decoded) || !isset($decoded['providers'][$id]['baseUrl'])) {
            return null;
        }

        $url = $decoded['providers'][$id]['baseUrl'];

        return is_string($url) ? $url : null;
    }

    /** @return list<array{id: string, name: string, reasoning: bool, input: list<'text'|'image'>, contextWindow: int, maxTokens: int}> */
    private function fetchOpenAiModels(string $baseUrl, string $apiKey): array
    {
        $url = rtrim($baseUrl, '/') . '/models';
        $headers = ['Accept' => 'application/json', 'User-Agent' => 'pig'];
        if ($apiKey !== '') {
            $headers['Authorization'] = "Bearer {$apiKey}";
        }

        $body = '';

        try {
            $client = new HttpClient(10.0);
            $response = $client->follow(new Request('GET', $url, $headers));
            $body = $response->body->all();
        } catch (Throwable) {
            return [];
        }

        if ($body === '') {
            return [];
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return [];
        }

        $items = is_array($decoded['data'] ?? null)
            ? $decoded['data']
            : (is_array($decoded['models'] ?? null) ? $decoded['models'] : (is_array($decoded) ? $decoded : []));

        $models = [];
        foreach ($items as $item) {
            $mid = null;
            if (is_string($item)) {
                $mid = trim($item);
            } elseif (is_array($item)) {
                $mid = trim((string) ($item['id'] ?? $item['name'] ?? ''));
            }
            if ($mid !== null && $mid !== '') {
                $models[$mid] = [
                    'id' => $mid,
                    'name' => $mid,
                    'reasoning' => true,
                    'input' => ['text', 'image'],
                    'contextWindow' => 128_000,
                    'maxTokens' => 8192,
                ];
            }
        }

        return array_values($models);
    }

    /** @param list<array<string, mixed>> $models */
    private function saveCustomProviderToModelsJson(string $id, string $name, string $baseUrl, array $models): void
    {
        $dir = Config::home();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $file = $dir . '/models.json';
        $existing = [];
        if (is_file($file)) {
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded)) {
                $existing = $decoded;
            }
        }

        if (!isset($existing['providers']) || !is_array($existing['providers'])) {
            $existing['providers'] = [];
        }

        $existing['providers'][$id] = [
            'name' => $name,
            'api' => 'openai-completions',
            'baseUrl' => $baseUrl,
            'models' => $models,
        ];

        file_put_contents($file, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    /**
     * Upstream's `showLoginAuthTypeSelector()`: "Sign in with an account" and "Sign in with an API
     * key" — without upstream's "Sign in with Radius", as pig uses no pi service. For one provider's
     * rows it is that provider's ways in, and with only one of them it starts that one.
     *
     * @param list<AuthSelectorProvider>|null $providerOptions
     */
    private function showLoginAuthTypeSelector(?array $providerOptions = null): void
    {
        $accountLabel = 'Sign in with an account';
        $apiKeyLabel = 'Sign in with an API key';
        $types = $providerOptions === null
            ? ['oauth' => true, 'api_key' => true]
            : array_fill_keys(array_map(static fn (AuthSelectorProvider $p): string => $p->authType, $providerOptions), true);
        $labels = [];

        if (isset($types['oauth'])) {
            $labels[] = $accountLabel;
        }

        if (isset($types['api_key'])) {
            $labels[] = $apiKeyLabel;
        }

        if ($labels === []) {
            $this->say('No login methods available.');

            return;
        }

        if ($providerOptions !== null && count($labels) === 1) {
            $this->startProviderLogin($providerOptions[0]);

            return;
        }

        $title = $providerOptions !== null
            ? "Select authentication method for {$providerOptions[0]->name}:"
            : 'Select authentication method:';
        $back = fn () => $this->showLoginAuthTypeSelector($providerOptions);

        $this->showListPicker($title, $labels, function (string $picked) use ($accountLabel, $providerOptions, $back): void {
            $authType = $picked === $accountLabel ? 'oauth' : 'api_key';

            if ($providerOptions !== null) {
                foreach ($providerOptions as $option) {
                    if ($option->authType === $authType) {
                        $this->startProviderLogin($option, $back);

                        return;
                    }
                }

                return;
            }

            $this->showLoginProviderSelector($authType);
        });
    }

    /**
     * Upstream's `showLoginProviderSelector()`: the providers for one kind of sign-in (or both), in the
     * searchable list; Escape goes back to the kinds when it came from them.
     *
     * @param 'oauth'|'api_key'|null $authType
     */
    private function showLoginProviderSelector(?string $authType = null, string $initialSearchInput = ''): void
    {
        $options = $this->loginProviderOptions($authType);

        if ($options === []) {
            $this->say(match ($authType) {
                'oauth' => 'No account providers available.',
                'api_key' => 'No API key providers available.',
                default => 'No login providers available.',
            });

            return;
        }

        $selector = null;
        $selector = new OAuthSelectorComponent(
            'login',
            $options,
            function (AuthSelectorProvider $option) use ($authType, $initialSearchInput, &$selector): void {
                $selector?->dispose();
                $this->closePicker();
                $this->startProviderLogin($option, fn () => $this->showLoginProviderSelector($authType, $initialSearchInput));
            },
            function () use ($authType, &$selector): void {
                $selector?->dispose();
                $this->closePicker();

                if ($authType !== null) {
                    $this->showLoginAuthTypeSelector();
                }
            },
            $initialSearchInput,
            $this->tui,
        );

        $this->showOverlay($selector);
    }

    /** Core account picker. The selected row's provider and opaque id are captured, not its index. */
    private function showProviderAccounts(string $args): void
    {
        if ($this->auth === null) {
            $this->sayWarning('This session has nowhere to keep a sign-in.');

            return;
        }
        if (!$this->session->isIdle() || $this->signingIn !== null) {
            $this->sayWarning('Wait for the current turn or sign-in to finish before changing accounts.');

            return;
        }
        if (str_starts_with($args, 'add ')) {
            $id = trim(substr($args, 4));
            $flow = Auth::signIn($id);
            if ($flow === null) {
                $this->sayWarning('Use /accounts add <OAuth provider id>.');

                return;
            }
            $this->signIn($flow, keepPreviousAccount: true);

            return;
        }
        if ($args !== '') {
            $this->sayWarning('Use /accounts or /accounts add <provider>.');

            return;
        }

        Async::spawn(function (): void {
            try {
                $choices = [];
                $now = \Pig\Ai\Timestamp::nowMs();
                foreach ($this->auth->accountGroups() as $provider => $rows) {
                    $name = \Pig\CodingAgent\ProviderAccountView::name($provider);
                    foreach ($rows as $row) {
                        $label = (count($choices) + 1) . '. ' . TreeList::oneLine($name . ' · ' . $row['label'])
                            . ($row['active'] ? ' (active)' : '') . ' · ' . \Pig\CodingAgent\ProviderAccountView::expiry($row['expires'], $now);
                        $choices[$label] = ['provider' => $provider, ...$row];
                    }
                }
                if (!$this->session->isIdle() || $this->signingIn !== null) {
                    $this->sayWarning('Wait for the current turn or sign-in to finish.');

                    return;
                }
                if ($choices === []) {
                    $this->say('No managed OAuth accounts. Use /accounts add <provider>; older credentials may require migration.');

                    return;
                }
                $this->showListPicker('Provider accounts', array_keys($choices), function (string $label) use ($choices): void {
                    $row = $choices[$label];
                    $actions = $row['active'] ? ['Remove account'] : ['Use account', 'Remove account'];
                    $this->showListPicker(TreeList::oneLine(\Pig\CodingAgent\ProviderAccountView::name($row['provider']) . ' · ' . $row['label']), $actions, function (string $action) use ($row): void {
                        Async::spawn(function () use ($row, $action): void {
                            if (!$this->session->isIdle() || $this->signingIn !== null) {
                                $this->sayWarning('Wait for the current turn or sign-in to finish.');

                                return;
                            }
                            try {
                                if ($action === 'Remove account') {
                                    if (!$this->ui->confirm('Remove account', 'Remove this account from pig? Legacy backups are not changed.')) {
                                        return;
                                    }
                                    if (!$this->session->isIdle() || $this->signingIn !== null) {
                                        $this->sayWarning('Wait for the current turn or sign-in to finish.');

                                        return;
                                    }
                                    $this->auth->removeAccount($row['provider'], $row['id']);
                                    $this->say('Account removed.');
                                } else {
                                    $this->auth->selectAccount($row['provider'], $row['id']);
                                    $this->say('Account selected.');
                                }
                                $this->footer->invalidate();
                            } catch (Throwable $problem) {
                                $this->sayError($problem->getMessage());
                            }
                        });
                    });
                });
            } catch (Throwable $problem) {
                $this->sayError($problem->getMessage());
            }
        });
    }

    /**
     * Upstream's `showOAuthSelector("logout")`: the credentials `/login` stored, and only those —
     * environment variables and `models.json` are not something it can take away.
     */
    private function showLogoutSelector(): void
    {
        if ($this->auth === null) {
            $this->sayWarning('This session has nowhere to keep a sign-in.');

            return;
        }
        if (!$this->session->isIdle() || $this->signingIn !== null) {
            $this->sayWarning('Wait for the current turn or sign-in to finish before logging out.');

            return;
        }

        $options = [];

        try {
            $managed = $this->auth->accountGroups();
        } catch (Throwable $problem) {
            $this->sayError($problem->getMessage());

            return;
        }
        foreach (array_unique([...$this->auth->providers(), ...array_keys($managed)]) as $id) {
            $kind = $this->auth->kind($id) ?? (isset($managed[$id]) ? 'oauth' : null);

            if ($kind !== 'oauth' && $kind !== 'api_key') {
                continue;
            }

            $flow = Auth::signIn($id);
            $name = ProviderRegistry::effective($id)?->name ?? ($flow instanceof OauthFlow ? $flow->label() : $id);
            $options[] = new AuthSelectorProvider($id, $name, $kind, ['type' => $kind, 'source' => 'stored credential'], $flow?->isSubscription() ?? false);
        }

        usort($options, \Pig\CodingAgent\PreferredProviders::compare(...));

        if ($options === []) {
            $this->say('No stored credentials to remove. /logout only removes credentials saved by /login; environment variables and models.json config are unchanged.');

            return;
        }

        $selector = null;
        $selector = new OAuthSelectorComponent(
            'logout',
            $options,
            function (AuthSelectorProvider $option) use (&$selector): void {
                $selector?->dispose();
                $this->closePicker();

                try {
                    $this->auth?->remove($option->id);
                    $this->footer->invalidate();
                    $this->say($option->authType === 'oauth'
                        ? "Logged out of {$option->name}"
                        : "Removed stored API key for {$option->name}. Environment variables and models.json config are unchanged.");
                } catch (Throwable $problem) {
                    $this->sayError("Logout failed: {$problem->getMessage()}");
                }
            },
            function () use (&$selector): void {
                $selector?->dispose();
                $this->closePicker();
            },
            tui: $this->tui,
        );

        $this->showOverlay($selector);
    }

    /**
     * A plain list in the overlay with a title over it — upstream's `ExtensionSelectorComponent` as
     * `/login` uses it.
     *
     * @param list<string> $labels
     * @param Closure(string): void $onPick
     */
    private function showListPicker(string $title, array $labels, Closure $onPick): void
    {
        $picker = new SelectList(array_map(static fn (string $label): SelectItem => new SelectItem($label), $labels), 8, Themes::getSelectListTheme());
        $picker->setSelectHandler(function (SelectItem $item) use ($onPick): void {
            $this->closePicker();
            $onPick($item->value);
        });
        $picker->setCancelHandler($this->closePicker(...));

        $this->overlay->clear();
        $this->overlay->addChild(new Spacer(1));
        $this->overlay->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('accent', Style::bold($title)), 1, 0));
        $this->overlay->addChild($picker);
        $this->overlay->addChild(new Spacer(1));

        $this->tui->setFocus($picker);
        $this->tui->requestRender();
    }

    private function showOverlay(Component $component): void
    {
        $this->overlay->clear();
        $this->overlay->addChild($component);
        $this->tui->setFocus($component);
        $this->tui->requestRender();
    }

    /**
     * Show the URL, wait for what comes back, and keep the tokens.
     *
     * Spawned, because the paste box parks the fiber it is asked on and this is running
     * inside the loop's own input callback — suspending there suspends the loop that has to
     * deliver the keystrokes. Same reason `send()` and `startCompaction()` spawn.
     */
    private function signIn(OauthProvider|OauthFlow $provider, ?Closure $onBack = null, bool $keepPreviousAccount = false): void
    {
        if ($provider instanceof OauthProvider && !$provider->available()) {
            $this->sayWarning("{$provider->label()} is not ported yet — pig cannot finish that sign-in.");

            return;
        }

        Async::spawn(function () use ($provider, $onBack, $keepPreviousAccount): void {
            // Escape has to be able to end this: Copilot's flow polls GitHub for up to fifteen
            // minutes, and a fiber waiting that long with nothing able to stop it is a session
            // that has to be killed. `interrupt()` reaches this controller.
            $controller = new AbortController();
            $this->signingIn = $controller;
            $this->programStatus->setBlocked('login', new BlockedStatus('auth', "Log in to {$provider->label()}"));

            try {
                $credentials = $this->auth?->login(
                    $provider,
                    function (string $url, ?string $instructions): void {
                        $this->say(trim(
                            "Open this and approve it:\n\n" . self::link($url)
                            . "\n\n" . ($instructions ?? ''),
                        ));

                        // Said before it is opened, so the URL is on screen whatever the
                        // browser does — including not existing. Only a web URL is opened: the
                        // launcher would run a `file:` URL or a custom protocol's program as
                        // readily, and an extension's flow can hand over anything.
                        $target = \Pig\Ai\Utils\Oauth\TrustedUrl::trustedHttpUrl($url);
                        if ($target !== null) {
                            self::openInBrowser($target);
                        }
                    },
                    // `$allowEmpty` is part of upstream's contract and is enforced by the flow
                    // that asked, not here: an empty answer is `github.com` for Copilot's
                    // domain prompt and a cancellation for Anthropic's paste box. The signal is
                    // the flow's own, for a box that races a browser callback and has to close
                    // when the callback wins.
                    fn (string $message, string $placeholder, bool $allowEmpty, ?AbortSignal $closing = null): ?string
                        => $this->ui->input($message, $placeholder, ['signal' => $closing]),
                    function (string $note): void {
                        $this->say($note);
                    },
                    $controller->signal,
                    // A choice between named ways in — Anthropic's browser-or-copy-code. The
                    // labels are what the list shows; the id is what comes back.
                    function (string $title, array $options): ?string {
                        $labels = array_map(static fn (array $option): string => $option[1], $options);
                        $picked = $this->ui->select($title, $labels);

                        foreach ($options as [$id, $label]) {
                            if ($label === $picked) {
                                return $id;
                            }
                        }

                        return null;
                    },
                    keepPreviousAccount: $keepPreviousAccount,
                );

                if ($credentials === null) {
                    $onBack === null ? $this->say('Signing in was cancelled.') : $onBack();
                } else {
                    $id = $provider instanceof OauthProvider ? $provider->value : $provider->id();
                    $name = ProviderRegistry::effective($id)?->name ?? $provider->label();
                    $this->completeProviderAuthentication($id, "Logged in to {$name}");
                }
            } catch (Throwable $problem) {
                $this->sayError($problem->getMessage());
            } finally {
                $this->signingIn = null;
                $this->programStatus->setBlocked('login', null);
            }

            $this->tui->requestRender();
        });
    }

    /**
     * An extension provider's api-key sign-in — upstream's `showApiKeyLoginDialog()`: the flow's
     * prompts in the same box OAuth's paste uses, the credential kept, and upstream's wording for
     * what happened — `Saved API key for <name>`, or `Failed to save API key for <name>: <error>`.
     * llama.cpp's guidance is upstream's `llamaCppPostLoginGuidance()`, said when no model is
     * selected yet.
     */
    private function signInWithApiKey(string $id, string $name, ApiKeyAuth $apiKeyAuth, ?Closure $onBack = null): void
    {
        Async::spawn(function () use ($id, $name, $apiKeyAuth, $onBack): void {
            $controller = new AbortController();
            $this->signingIn = $controller;
            $this->programStatus->setBlocked('login', new BlockedStatus('auth', "Log in to {$name}"));

            try {
                $credential = $this->auth?->loginApiKey(
                    $id,
                    $apiKeyAuth,
                    fn (string $message, string $placeholder, bool $allowEmpty, ?AbortSignal $closing = null): ?string
                        => $this->ui->input($message, $placeholder, ['signal' => $closing]),
                    $controller->signal,
                );

                if ($credential === null) {
                    $onBack === null ? $this->say('Signing in was cancelled.') : $onBack();
                } else {
                    $this->completeProviderAuthentication($id, "Saved API key for {$name}");
                }
            } catch (Throwable $problem) {
                $this->sayError("Failed to save API key for {$name}: {$problem->getMessage()}");
            } finally {
                $this->signingIn = null;
                $this->programStatus->setBlocked('login', null);
            }

            $this->tui->requestRender();
        });
    }

    /**
     * Upstream's `completeProviderAuthentication()`: with no model chosen yet, the provider's default
     * one (`ModelResolver::DEFAULT_MODEL_PER_PROVIDER`) or
     * why not; where the credential went; llama.cpp's guidance (upstream's
     * `llamaCppPostLoginGuidance()`); and the provider's catalog refreshed.
     *
     * Upstream's `deferSelection`: "Dynamic catalogs may be empty until the first authenticated
     * network refresh", so for llama.cpp, and for a provider whose default model is not in the
     * catalog yet, the model is chosen once the refresh is done — unless a model or a session was
     * chosen meanwhile. pig chose at once, and told somebody who had just signed in to llama.cpp
     * that there were no models, before it had asked the server.
     */
    private function completeProviderAuthentication(string $providerId, string $actionLabel): void
    {
        $this->footer->invalidate();
        $session = $this->session;
        $defaultId = ModelResolver::DEFAULT_MODEL_PER_PROVIDER[$providerId] ?? null;
        $deferSelection = $session->model() === null && (
            // Matches LLAMA_PROVIDER_ID in extensions/pig-llama; kept inline, as upstream keeps it.
            $providerId === 'llama.cpp'
            || ($defaultId !== null && array_filter(
                $this->auth?->availableModels() ?? [],
                static fn (Model $model): bool => $model->provider === $providerId && $model->id === $defaultId,
            ) === [])
        );

        if ($deferSelection) {
            $this->say("{$actionLabel}. Credentials saved to {$this->auth?->path()}. Refreshing model catalog…");
        } else {
            $this->finishProviderAuthentication($providerId, $actionLabel);
        }

        $this->refreshAfterSignIn($providerId, $actionLabel, $deferSelection ? function () use ($session, $providerId, $actionLabel): void {
            // "Do not replace a model or session selected while the refresh was running."
            if ($this->session === $session && $session->model() === null) {
                $this->finishProviderAuthentication($providerId, $actionLabel);
            }
        } : null);
    }

    /** Upstream's `finishAuthentication()`: the model chosen, or why not, and what was saved where. */
    private function finishProviderAuthentication(string $providerId, string $actionLabel): void
    {
        $selected = null;
        $selectionStatus = null;
        $selectionError = null;

        if ($this->session->model() === null) {
            $providerModels = array_values(array_filter(
                $this->auth?->availableModels() ?? [],
                static fn (Model $model): bool => $model->provider === $providerId,
            ));
            $defaultId = ModelResolver::DEFAULT_MODEL_PER_PROVIDER[$providerId] ?? null;

            if ($providerId === 'llama.cpp') {
                // Upstream's `llamaCppPostLoginGuidance()` (#12730): an error only when there is nothing
                // to choose — unloaded models count when llama.cpp loads them on first use.
                if ($providerModels === []) {
                    $selectionError = "{$actionLabel}. No llama.cpp models are available. Use /llama to download or load a model, then /model to select it.";
                } else {
                    $selectionStatus = "{$actionLabel}. Use /model to select a llama.cpp model.";
                }
            } elseif ($defaultId === null) {
                $selectionError = "{$actionLabel}, but no default model is configured for provider \"{$providerId}\". Use /model to select a model.";
            } elseif ($providerModels === []) {
                $selectionError = "{$actionLabel}, but no models are available for that provider. Use /model to select a model.";
            } else {
                foreach ($providerModels as $model) {
                    if ($model->id === $defaultId) {
                        $selected = $model;
                    }
                }

                if ($selected === null) {
                    $selectionError = "{$actionLabel}, but its default model \"{$defaultId}\" is not available. Use /model to select a model.";
                } else {
                    try {
                        // Chosen for the person, not by them, so a private session does not write it down.
                        $this->session->setModel($selected, persistAsDefault: !$this->session->isIncognito());
                        $this->paintBorder();
                    } catch (Throwable $error) {
                        $selected = null;
                        $selectionError = "{$actionLabel}, but selecting its default model failed: {$error->getMessage()}. Use /model to select a model.";
                    }
                }
            }
        }

        if ($selected !== null) {
            $this->say("{$actionLabel}. Selected {$selected->id}. Credentials saved to {$this->auth?->path()}");
            $this->maybeWarnAboutAnthropicSubscriptionAuth($selected);
        } elseif ($selectionStatus !== null) {
            $this->say("{$selectionStatus} Credentials saved to {$this->auth?->path()}");
            $this->maybeWarnAboutAnthropicSubscriptionAuth();
        } else {
            $this->say("{$actionLabel}. Credentials saved to {$this->auth?->path()}");

            if ($selectionError !== null) {
                $this->sayError($selectionError);
            } else {
                $this->maybeWarnAboutAnthropicSubscriptionAuth();
            }
        }
    }

    /**
     * Upstream's catalog refresh after a sign-in: this provider's alone, in the background, with
     * the 15-second budget, and a warning when it timed out or failed — the cached models stay.
     * Nothing for a provider whose catalog is not fetched. `$then` runs once it is done, refreshed or
     * not — at once when there is nothing to refresh.
     *
     * @param (Closure(): void)|null $then
     */
    private function refreshAfterSignIn(string $providerId, string $actionLabel, ?Closure $then = null): void
    {
        $provider = ProviderRegistry::get($providerId);

        if ($this->auth === null || $provider?->refreshModels === null) {
            if ($then !== null) {
                $then();
            }

            return;
        }

        ModelRefresh::inBackground($this->auth, [$providerId], done: function (ModelsRefreshResult $result) use ($actionLabel, $providerId, $then): void {
            if ($result->aborted) {
                $this->sayWarning("{$actionLabel}, but its model catalog refresh timed out; using cached models.");
            } elseif (isset($result->errors[$providerId])) {
                $this->sayWarning("{$actionLabel}, but its model catalog could not be refreshed; using cached models.");
            }

            if ($then !== null) {
                $then();
            }

            $this->tui->requestRender();
        });
    }

    /**
     * A URL the terminal can be clicked on, where the terminal allows it.
     *
     * OSC 8, which upstream uses for the same thing. The link text is the URL itself rather
     * than upstream's "Click here to login": a terminal that does not understand the sequence
     * ignores it and shows the label, and a label is not something anybody can copy.
     * `Ansi::strip()` already knew about OSC 8, so the width of this line measures correctly.
     *
     * Upstream's `displayUrl()` and `webLink()` in `login-dialog.ts`: a web URL is linked in its
     * normalized form, whose control characters are percent-encoded; anything else is plain text
     * with each run of C0 and C1 control characters replaced by one space (upstream's
     * `replaceControlCharacters()`). The URL comes from a server, and a BEL in it would end the
     * hyperlink early and hand what follows to the terminal as its own escape sequence.
     */
    private static function link(string $url): string
    {
        $target = \Pig\Ai\Utils\Oauth\TrustedUrl::trustedHttpUrl($url);

        if ($target === null) {
            return preg_replace('/(?:[\x00-\x1f\x7f]|\xc2[\x80-\x9f])+/', ' ', $url)
                ?? throw new \RuntimeException('Could not replace control characters: ' . preg_last_error_msg());
        }

        return "\e]8;;{$target}\x07" . $target . "\e]8;;\x07";
    }

    /**
     * Open it, if this machine has anything to open it with.
     *
     * Best effort on purpose: the URL is on screen, so a headless box or one without
     * `xdg-open` is not a broken sign-in — it is one extra copy-and-paste. Nothing is thrown
     * and nothing is swallowed either, because `Process::run()` reports an exit code rather
     * than raising; ignoring that code is the judgement, and this is where it is written down.
     *
     * Two seconds is a ceiling rather than a wait: all three of these commands hand off and
     * return at once, and anything that does not is not going to.
     *
     * **`PIG_OFFLINE=1` means no browser**, the same switch that stops `ToolInstaller` fetching.
     * It is not only for a machine with no network: the test suite drives `/login` through a
     * `FakeTerminal`, and until this every run of it opened the developer's real browser on
     * Anthropic's authorize page — a sign-in nobody asked for, against an account that can be
     * suspended for exactly that. `InteractiveModeTest::setUp()` sets it; the URL is still said
     * on screen, which is what the tests read.
     *
     * **It opens whatever it is given**, as upstream's `openBrowser()` does: a fullscreen click on a
     * `file://` hyperlink comes through here and should open the file. A caller holding a URL a
     * server supplied passes it through `TrustedUrl::trustedHttpUrl()` first, as sign-in does.
     */
    private static function openInBrowser(string $url): void
    {
        if (!ToolInstaller::enabled()) {
            return;
        }

        $command = match (PHP_OS_FAMILY) {
            'Darwin' => ['open', $url],
            // The empty argument is the window title `start` otherwise takes the URL for.
            'Windows' => ['cmd', '/c', 'start', '', $url],
            default => ['xdg-open', $url],
        };

        Process::run($command, 2.0);
    }

    /**
     * Put the overlay away and give the editor the keys back.
     *
     * The two halves of closing a picker are that the overlay stops holding it and the focus
     * moves, and **they have to happen together** — the bug `$overlay` exists for was one
     * half happening on its own, from somewhere that had no idea a picker was open. Clearing
     * the overlay here is the only place either half happens without the other being right
     * beside it.
     */
    private function closePicker(): void
    {
        $this->overlay->clear();
        $this->tui->setFocus($this->editor);
        $this->tui->requestRender();
    }

    /**
     * Periodically check whether the Command key is held down on local macOS to display the shortcut HUD,
     * matching the interaction in Blink Shell / iPadOS.
     */
    private function watchCommandKey(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin' || !class_exists('FFI')) {
            return;
        }

        // Only watch for physical terminals, never for unit tests running on FakeTerminal
        if (!$this->renderer->terminal instanceof \Pig\Tui\ProcessTerminal) {
            return;
        }

        if (getenv('SSH_CONNECTION') !== false || getenv('SSH_CLIENT') !== false || getenv('SSH_TTY') !== false) {
            return;
        }

        static $ffi = null;
        static $available = true;

        if ($available && $ffi === null) {
            try {
                $ffi = \FFI::cdef("
                    typedef uint32_t CGEventSourceStateID;
                    typedef uint64_t CGEventFlags;
                    CGEventFlags CGEventSourceFlagsState(CGEventSourceStateID stateID);
                ", "/System/Library/Frameworks/CoreGraphics.framework/CoreGraphics");
            } catch (\Throwable) {
                $available = false;
            }
        }

        if ($ffi === null) {
            return;
        }

        $tick = function () use (&$tick, $ffi): void {
            if ($this->commandHudTimer === null) {
                return;
            }

            try {
                $flags = (int) $ffi->CGEventSourceFlagsState(1); // kCGEventSourceStateCombinedSessionState

                if (self::isSoloCommand($flags)) {
                    $this->commandPressedMs += 80;
                    // 850ms threshold matching iPadOS/Blink standards to eliminate hesitation false-positives
                    if ($this->commandPressedMs >= 850 && !$this->commandHudOpen && $this->overlay->children() === []) {
                        $this->showCommandHud();
                    }
                } else {
                    $this->commandPressedMs = 0;
                    if ($this->commandHudOpen) {
                        $this->closeCommandHud();
                    }
                }
            } catch (\Throwable) {
            }

            $this->commandHudTimer = Loop::get()->delay(0.08, $tick);
        };

        $this->commandHudTimer = Loop::get()->delay(0.08, $tick);
    }

    /**
     * Determine whether macOS CGEventFlags indicates a pure, isolated Command key press
     * with no other active modifiers (Shift, Control, Option/Alt).
     */
    public static function isSoloCommand(int $flags): bool
    {
        // macOS CoreGraphics modifier bitmasks:
        // kCGEventFlagMaskCommand   = 0x00100000 (1 << 20)
        // kCGEventFlagMaskShift     = 0x00020000 (1 << 17)
        // kCGEventFlagMaskControl   = 0x00040000 (1 << 18)
        // kCGEventFlagMaskAlternate = 0x00080000 (1 << 19, Option/Alt)
        $hasCommand = ($flags & 0x00100000) !== 0;
        $hasOtherModifiers = ($flags & (0x00020000 | 0x00040000 | 0x00080000)) !== 0;

        return $hasCommand && !$hasOtherModifiers;
    }

    private function showCommandHud(): void
    {
        if ($this->commandHudOpen || $this->overlay->children() !== []) {
            return;
        }

        $this->commandHudOpen = true;
        $this->overlay->addChild(new CommandHudComponent());
        $this->tui->requestRender();
    }

    private function closeCommandHud(): void
    {
        if (!$this->commandHudOpen) {
            return;
        }

        $this->commandHudOpen = false;
        $this->overlay->clear();
        $this->tui->setFocus($this->editor);
        $this->tui->requestRender();
    }

    /**
     * Replace this conversation with a saved one, and redraw it.
     *
     * @param string $cancelled what is said when the missing-directory question is answered no —
     *        upstream's `Resume cancelled`, or `/import`'s `Import cancelled`
     * @param string|null $forkFrom what a fork copies, when not `$info`'s file — `/import`'s
     *        original, so the fork points back at it and not at the copy made to look at it
     * @param bool $forked set when the session's directory had gone and it was forked here
     * @return bool whether it switched; false when it failed or a hook stopped it, both already said
     */
    private function resume(SessionInfo $info, string $cancelled = 'Resume cancelled', ?string $forkFrom = null, bool &$forked = false): bool
    {
        try {
            return $this->switchSessionPath($info->path, $cancelled, $forkFrom, $forked, $info->when())->switched;
        } catch (Throwable $error) {
            $this->sayError($error->getMessage());
            return false;
        }
    }

    private function switchSessionPath(string $path, string $cancelled = 'Resume cancelled', ?string $forkFrom = null, bool &$forked = false, ?string $when = null): SessionSwitch
    {
        $was = $this->session->model()?->id;
        $inCurrentCwd = false;
        $fork = null;

        // Asking the hooks, opening the file and restoring the model are `switchTo()`'s, so
        // that a host switching session over RPC gets the same three and not two of them. A
        // session from another project carries on in its own directory, in a runtime built for
        // it (`relocate`); one whose directory has gone is asked about first — upstream's
        // `handleResumeSession()` and `promptForMissingSessionCwd()`.
        try {
            try {
                $switch = $this->session->switchTo($path, relocate: $this->relocator());
            } catch (MissingSessionCwdError $missing) {
                // Continue here once, or fork into here — a new session beside the current one, as
                // `/new` would be, whose header names this directory (upstream #11975).
                $choices = SessionCwd::options($missing->issue);
                $picked = $this->ui->select(SessionCwd::prompt($missing->issue), array_keys($choices));
                $choice = $picked === null ? null : $choices[$picked] ?? null;

                if ($choice === null) {
                    $this->say($cancelled);

                    return new SessionSwitch(switched: false, previous: $this->session->store()?->path);
                }

                if ($choice === SessionCwd::CONTINUE) {
                    $switch = $this->session->switchTo($path, $missing->issue->fallbackCwd, $this->relocator());
                    $inCurrentCwd = true;
                } else {
                    $fork = SessionManager::forkFrom($forkFrom ?? $path, $missing->issue->fallbackCwd);
                    $switch = $this->session->switchTo($fork->path, relocate: $this->relocator());

                    // A hook that stopped the switch leaves no copy behind.
                    if (!$switch->switched) {
                        SessionManager::sessionStore()->remove($fork->path);
                    }
                }
            }
        } catch (Throwable $error) {
            // The old session is gone once the factory has been called: upstream's
            // `handleFatalRuntimeError("Failed to resume session", …)`.
            if ($this->replacingRuntime) {
                $this->replacingRuntime = false;
                $this->fatal('Failed to resume session', $error);

                return new SessionSwitch(switched: false, previous: $this->session->store()?->path);
            }

            throw $error;
        }

        if (!$switch->switched) {
            $this->say('A hook stopped that.');

            return $switch;
        }

        $previous = $switch->previous;

        if ($switch->replacement !== null) {
            $this->rebind($switch->replacement);
        }

        $this->chat->clear();
        $this->pending->clear();
        $this->replay();
        $this->footer->invalidate();

        $this->sayModelFallback();

        // Said after the transcript, so it is the last thing on screen rather than the
        // first thing buried above a conversation.
        $forked = $fork !== null;
        $this->say($fork !== null
            ? "Forked into new session {$fork->id} in {$fork->cwd}"
            : 'Resumed ' . $switch->messages . ' messages' . ($when === null ? '' : ' from ' . $when) . ($inCurrentCwd ? ' in ' . $this->session->cwd() : ''));

        $now = $this->session->model()?->id;

        if ($now !== null && $now !== $was) {
            // Worth a line: the model changing under someone without being told is how a
            // surprising answer becomes a puzzle.
            $this->sayThemed(static fn (): string => Themes::theme()->fg('muted', "This conversation was on {$now} — switched back to it."));
        }

        $this->sayIfStoppedMidRun();

        if ($switch->replacement !== null) {
            $this->startRebound($switch->replacement, $previous);
        }

        return $switch;
    }

    /**
     * `switchTo()`'s `$relocate` for this screen: `bin/pig`'s runtime factory, asking about the new
     * directory's trust here rather than on a terminal of its own — upstream's
     * `createProjectTrustContext(cwd)` for the interactive runtime. Null when there is no factory.
     *
     * @return (Closure(string, SessionManager): \Pig\CodingAgent\StartedSession)|null
     */
    private function relocator(): ?Closure
    {
        $createRuntime = $this->createRuntime;

        if ($createRuntime === null) {
            return null;
        }

        return function (string $cwd, SessionManager $opened) use ($createRuntime): \Pig\CodingAgent\StartedSession {
            $askTrust = function (array $choices) use ($cwd): ?\Pig\CodingAgent\TrustChoice {
                $labels = array_map(static fn (\Pig\CodingAgent\TrustChoice $choice): string => $choice->label, $choices);
                // Upstream's `{ blockedKind: "permission" }` (642a705e): trusting a folder lets it run code.
                $answer = $this->ui->select(ProjectTrust::prompt($cwd), $labels, ['blockedKind' => 'permission']);

                foreach ($choices as $choice) {
                    if ($choice->label === $answer) {
                        return $choice;
                    }
                }

                return null;
            };

            $this->replacingRuntime = true;
            $started = $createRuntime($cwd, $opened, $askTrust);
            $this->replacingRuntime = false;

            return $started;
        };
    }

    /**
     * Upstream's `handleFatalRuntimeError()`: the error on screen, and the program ends with exit
     * code 1 — for a runtime that could not be built after the old one was already let go of. The
     * old session's hooks heard `session_shutdown` from `switchTo()` already, so `stop()` does not
     * tell them again.
     */
    private function fatal(string $prefix, Throwable $error): void
    {
        $this->sayError("{$prefix}: {$error->getMessage()}");
        $this->tui->requestRender();
        $this->exitCode = 1;
        $this->extensionRunner = null;
        Loop::get()->defer(fn () => $this->stop());
    }

    /** What the program exits with once the loop has ended: 0, or 1 after a fatal error. */
    public function exitCode(): int
    {
        return $this->exitCode;
    }

    /**
     * Carry on with the session a runtime factory built for another working directory — upstream's
     * `rebindSession()` after `runtimeHost.switchSession()`. The old session is shut down and
     * disposed already; what this screen kept of it (its directory, settings, trust, hooks, tools,
     * context files, skills, prompt templates and what the old extensions put on the prompt) is
     * replaced, the new one wired to the screen, and its hooks told `session_start` (`resume`, with
     * the file left) as upstream's `bindExtensions()` tells them — in `startRebound()`, after the
     * caller has drawn the conversation.
     */
    private function rebind(\Pig\CodingAgent\StartedSession $started): void
    {
        $this->ui->withdrawCustomOverlays();
        $this->ui->clearWidgets();
        $this->session = $started->session;
        $this->cwd = $started->session->cwd();
        $this->settings = $started->session->settings() ?? $this->settings;
        $this->projectTrusted = $started->session->isProjectTrusted();
        $this->extensionRunner = $started->extensionRunner;
        $this->customTools = $started->customTools;
        $this->extensions = $started->extensions;
        $this->contextFiles = $started->contextFiles;
        $this->skills = $started->skills;
        $this->fileCommands = $started->fileCommands;
        $this->footer->rebind($this->session, $this->cwd, $this->settings);

        // As `/reload` does: what the extensions being replaced put on the prompt goes with them.
        $this->autocompleteWrappers = [];
        $this->setCustomEditorComponent(null);

        $this->wireSession();
        $this->listenToSession();
        $this->bindEditor();
        $this->programResume?->report();
    }

    /**
     * The second half of `rebind()`, once the conversation is on screen: what the new runtime had
     * to say, and its hooks' `session_start`.
     */
    private function startRebound(\Pig\CodingAgent\StartedSession $started, ?string $previous): void
    {
        foreach ($started->warnings as $warning) {
            $this->sayWarning($warning);
        }

        if (!$this->projectTrusted && ProjectTrust::hasResources($this->cwd)) {
            $this->sayWarning(ProjectTrust::warning());
        }

        $this->extensionRunner->emit(new SessionStartEvent('resume', $previous));
        $this->takeExtensionResources($this->session->discoverResources('startup'));
        $this->paintBorder();
    }

    /**
     * `/arminsayshi` — the easter egg, animated into the transcript.
     *
     * Held onto so it can be stopped: every effect ends on its own now, but a session that is
     * quit or cleared mid-animation would otherwise leave a frame timer behind, and pi's own
     * never calls `dispose()` at all.
     */
    private function sayHi(): void
    {
        $this->armin?->dispose();
        $this->armin = new ArminComponent($this->tui);

        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild($this->armin);
        $this->tui->requestRender();
    }

    /**
     * `/changelog` — the whole file, newest last, between two rules.
     *
     * Reversed, as upstream reverses it: the file is written newest first and `parse()` hands it
     * back in that order, but this is appended to the bottom of a transcript somebody then reads
     * downwards. Rules around it because it is a block of somebody else's prose dropped into a
     * conversation, and markdown rather than text because that is what it is written in.
     */
    private function showChangelog(): void
    {
        $entries = Changelog::parse();

        $this->sayChangelog(
            $entries === [] ? 'No changelog entries found.' : Changelog::join(array_reverse($entries)),
        );
    }

    /**
     * Upstream's `showStartupNoticesIfNeeded()`: pig's notes and the packages' updates, in one pair of
     * rules. `collapseChangelog` makes each one line — the newest version pig's notes name and where
     * the rest is, and `Updated <package> to v<version>.` per package.
     *
     * @param list<array{name: string, version: string, markdown: string}> $updates
     */
    private function sayStartupChangelogs(?string $markdown, array $updates): void
    {
        $markdown = $markdown === '' ? null : $markdown;

        if ($markdown === null && $updates === []) {
            return;
        }

        $collapsed = $this->settings->collapseChangelog();
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new Rule(static fn (string $text): string => Themes::theme()->fg('border', $text)));

        if ($markdown !== null && $collapsed) {
            $latest = preg_match('/##\s+\[?(\d+\.\d+\.\d+)\]?/', $markdown, $match) === 1 ? $match[1] : $this->version;
            $this->chat->addChild(new ThemedText(static fn (): string => "Updated to v{$latest}. Use " . Style::bold('/changelog') . ' to view full changelog.', 1, 0));
        } elseif ($markdown !== null) {
            $this->addChangelogSection('What\'s New', $markdown);
        }

        if ($updates !== []) {
            if ($markdown !== null) {
                $this->chat->addChild(new Spacer(1));
            }

            if ($collapsed) {
                $lines = implode("\n", array_map(static fn (array $update): string => "Updated {$update['name']} to v{$update['version']}.", $updates));
                $this->chat->addChild(new ThemedText(static fn (): string => $lines, 1, 0));
            } else {
                $this->addChangelogSection('Extension Updates', implode("\n\n", array_column($updates, 'markdown')));
            }
        }

        $this->chat->addChild(new Rule(static fn (string $text): string => Themes::theme()->fg('border', $text)));
        $this->tui->requestRender();
    }

    /**
     * Upstream's `getExtensionChangelogUpdates()`: for each configured package that loads an
     * extension and has a changelog (`PackageManager::changelogPath()`), the entries newer than the
     * version last seen, with the package's name before each heading. A package seen for the first
     * time has its version recorded and nothing shown, as pig's own notes on a fresh install.
     *
     * Not for a resumed session, as upstream, nor a private one, which writes nothing to the settings
     * it did not ask to (pig's own notes wait the same way). The version is `composer.json`'s
     * `version`, upstream's `package.json` one, so a package without one shows no changelog.
     *
     * @return list<array{name: string, version: string, markdown: string}>
     */
    private function extensionChangelogUpdates(): array
    {
        if ($this->session->messages() !== [] || $this->session->isIncognito() || $this->extensions === []) {
            return [];
        }

        try {
            // Nothing is installed here: what is not on disk was not loaded either.
            $resolved = (new PackageManager($this->cwd, $this->settings))->resolve(static fn (): string => 'skip');
        } catch (PackageError $error) {
            $this->sayWarning("Extension changelogs: {$error->getMessage()}");

            return [];
        }

        $seen = [];
        $updates = [];

        foreach ($resolved->extensions as $resource) {
            $metadata = $resource->metadata;

            if ($metadata->origin !== 'package' || $metadata->baseDir === null || $metadata->changelogPath === null || !$this->loadsFrom($metadata->baseDir)) {
                continue;
            }

            $key = $metadata->packageKey();

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            ['name' => $name, 'version' => $version] = self::composerIdentity($metadata->baseDir);

            if ($version === null) {
                continue;
            }

            $lastVersion = $this->settings->extensionChangelogVersion($key);

            if ($lastVersion === null) {
                $this->settings->setExtensionChangelogVersion($key, $version);

                continue;
            }

            $entries = Changelog::newerThan(Changelog::parse($metadata->changelogPath), $lastVersion);

            if ($entries === []) {
                continue;
            }

            $this->settings->setExtensionChangelogVersion($key, $version);
            $name ??= $metadata->source;
            // Each `## [x.y.z]` heading with the package's name before it, so the entries read as pig's own do.
            $markdown = trim(implode("\n\n", array_map(
                static fn (Changelog $entry): string => (string) preg_replace_callback('/^##\s+/', static fn (): string => "## {$name} ", $entry->content, 1),
                $entries,
            )));
            $updates[] = ['name' => $name, 'version' => $version, 'markdown' => $markdown];
        }

        return $updates;
    }

    /** Whether an extension that is loaded comes from under $root. */
    private function loadsFrom(string $root): bool
    {
        foreach ($this->extensions as $extension) {
            if (str_starts_with($extension->path, rtrim($root, '/') . '/') || str_starts_with($extension->resolved, rtrim($root, '/') . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Upstream's `readPackageJson()`: a package's `name` and `version`, from its `composer.json`;
     * null for what is missing, not a string, or in a file that cannot be read as JSON.
     *
     * @return array{name: ?string, version: ?string}
     */
    private static function composerIdentity(string $root): array
    {
        $raw = is_file("{$root}/composer.json") ? file_get_contents("{$root}/composer.json") : false;
        $json = $raw === false ? null : json_decode(ltrim($raw, "\xEF\xBB\xBF"), true);
        $name = is_array($json) && isset($json['name']) && is_string($json['name']) && $json['name'] !== '' ? $json['name'] : null;
        $version = is_array($json) && isset($json['version']) && is_string($json['version']) && $json['version'] !== '' ? $json['version'] : null;

        return ['name' => $name, 'version' => $version];
    }

    /** A titled block of markdown inside the startup changelog's rules. */
    private function addChangelogSection(string $title, string $markdown): void
    {
        $this->chat->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('accent', Style::bold($title)), 1, 0));
        // Upstream's spacer between the title and the notes, on top of the markdown's own top
        // padding: two blank rows, as `/changelog` draws it.
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new Markdown($markdown, 1, 1, Themes::getMarkdownTheme(), transform: MarkdownTransform::create($this->markdownTransformers(), 'changelog')));
    }

    /**
     * A block of release notes in the transcript, titled and ruled off.
     *
     * Rules around it because it is a block of somebody else's prose dropped into a
     * conversation, and markdown rather than text because that is what it is written in. `/changelog`'s;
     * the notes `bin/pig` shows once after an upgrade are drawn the same way by `sayStartupChangelogs()`.
     */
    private function sayChangelog(string $markdown): void
    {
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new Rule(static fn (string $text): string => Themes::theme()->fg('border', $text)));
        $this->chat->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('accent', Style::bold('What\'s New')), 1, 0));
        // Upstream's spacer between the title and the notes, on top of the markdown's own top
        // padding: two blank rows, as `/changelog` and the post-upgrade block both draw it.
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new Markdown($markdown, 1, 1, Themes::getMarkdownTheme(), transform: MarkdownTransform::create($this->markdownTransformers(), 'changelog')));
        $this->chat->addChild(new Rule(static fn (string $text): string => Themes::theme()->fg('border', $text)));
        $this->tui->requestRender();
    }

    /**
     * There is a newer pig, drawn where the changelog is drawn.
     *
     * Upstream's `showNewVersionNotification()`: a bordered block naming the version and the
     * command, and nothing more — pi does not update itself and neither does pig, which is the
     * developer's call and `Cli\UpdateCheck`'s docblock has the reasoning.
     *
     * **Public, because the caller arrives late.** The check is spawned so it cannot slow the
     * start, so the answer lands while the person is already typing and has to be able to draw
     * itself then. Everything else the chat says goes through `say()`, `sayError()` or
     * `sayWarning()`; this is a block rather than a line, like the changelog it sits next to.
     *
     * **"you have" is `$this->version`, which is the same string the banner drew.** It was
     * `Version::current()` for a batch, which reads the manifest a second time — so on any screen
     * where the two could differ they *did*: the banner said one number and the notice said
     * another, three lines apart, which is a screen contradicting itself about the one fact this
     * block exists to compare.
     */
    public function sayNewVersion(string $version): void
    {
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new Rule(static fn (string $text): string => Themes::theme()->fg('warning', $text)));
        $this->chat->addChild(new ThemedText(
            static fn (): string => Themes::theme()->fg('warning', Style::bold('Update Available')) . "\n\n"
                . Themes::theme()->fg('muted', "New version {$version} is available. Run ")
                . Themes::theme()->fg('accent', UpdateCheck::COMMAND) . "\n"
                . Themes::theme()->fg('muted', 'Changelog: https://pigagent.dev/changelog'),
            1,
            0,
        ));
        $this->chat->addChild(new Rule(static fn (string $text): string => Themes::theme()->fg('warning', $text)));
        $this->tui->requestRender();
    }

    /**
     * Upstream's `showPackageUpdateNotification()`: a bordered block naming packages with available updates.
     *
     * @param list<string> $packages
     */
    public function sayPackageUpdates(array $packages): void
    {
        if ($packages === []) {
            return;
        }

        $packageLines = implode("\n", array_map(static fn (string $pkg): string => "- {$pkg}", $packages));

        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new Rule(static fn (string $text): string => Themes::theme()->fg('warning', $text)));
        $this->chat->addChild(new ThemedText(
            static fn (): string => Themes::theme()->fg('warning', Style::bold('Package Updates Available')) . "\n\n"
                . Themes::theme()->fg('muted', 'Package updates are available. Run ')
                . Themes::theme()->fg('accent', 'pig update --extensions') . "\n\n"
                . Themes::theme()->fg('muted', "Packages:\n")
                . $packageLines,
            1,
            0,
        ));
        $this->chat->addChild(new Rule(static fn (string $text): string => Themes::theme()->fg('warning', $text)));
        $this->tui->requestRender();
    }

    /**
     * `/theme <name>` switches to a theme and saves it; `/theme` alone opens the picker.
     */
    private function handleThemeCommand(string $arg = ''): void
    {
        if ($arg === '') {
            $this->showThemeSelector();

            return;
        }

        $names = $this->availableThemes();
        if (!in_array($arg, $names, true)) {
            $this->sayError("No theme called '{$arg}'. Available themes: " . implode(', ', $names) . '.');

            return;
        }

        $this->useTheme($arg);
    }

    /**
     * Upstream's theme selector: moving through the list previews each theme (`preview()`), enter
     * keeps the one under the cursor, and escape puts back the theme that was on.
     */
    private function showThemeSelector(): void
    {
        $names = $this->availableThemes();
        $current = $this->themeController->getThemeSelection();
        $items = [];
        $selectedIndex = 0;

        foreach ($names as $index => $name) {
            $isCurrent = $name === $current;
            if ($isCurrent) {
                $selectedIndex = $index;
            }
            $items[] = new SelectItem($name, $name . ($isCurrent ? ' ·' : ''), ThemeSubmenu::description($name));
        }

        $picker = new SelectList($items, 8, Themes::getSelectListTheme(), SelectListLayout::compact());
        $picker->setSelectedIndex($selectedIndex);
        $picker->setSelectionChangeHandler(function (SelectItem $item): void {
            $this->themeController->preview($item->value);
        });
        $picker->setSelectHandler(function (SelectItem $item): void {
            $this->closePicker();
            $this->useTheme($item->value);
        });
        $picker->setCancelHandler(function () use ($current): void {
            $this->closePicker();
            $this->themeController->preview($current ?? Themes::SYSTEM_THEME_NAME);
        });

        $this->overlay->clear();
        $this->overlay->addChild(new Spacer(1));
        $this->overlay->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('muted', 'Pick a theme — enter to switch, esc to cancel'), 1, 0));
        $this->overlay->addChild($picker);
        $this->overlay->addChild(new Spacer(1));
        $this->tui->setFocus($picker);
        $this->tui->requestRender();
    }

    /**
     * `Themes::getAvailableThemes()`, with the custom theme files it had to skip said in the transcript:
     * upstream's resource loader reports those, and pig has no loader for themes.
     *
     * @return list<string>
     */
    private function availableThemes(): array
    {
        $names = Themes::getAvailableThemes();
        foreach (Themes::getCustomThemeErrors() as $problem) {
            $this->sayWarning("Skipped theme {$problem}");
        }

        return $names;
    }

    /**
     * `/settings` — everything that can be changed from inside a session, in one screen.
     *
     * **Only things that take effect.** Every row here is read again after it is changed, so
     * pressing Enter on it does something. `terminal.showImages` was nearly left off for
     * failing that — pig stored it and nothing read it — and the answer was to give it its
     * reader rather than a row that saves a value nobody looks at. The two queue modes needed
     * the same kind of work and got it: `Agent` had no setters, because the anchor commit's queue
     * split removed upstream's.
     *
     * Escape closes it. There is no cancel, because each change has already happened by
     * then — the same as upstream, and the same as every other toggle here.
     */
    private function showSettings(): void
    {
        $levels = $this->session->availableThinkingLevels();
        $rows = [
            new SettingItem(
                'theme',
                'Theme',
                $this->themeController->getThemeSelection() ?? Themes::SYSTEM_THEME_NAME,
                'The colours pig is drawn in. system follows the terminal; automatic is one theme for a light terminal and one for a dark one.',
                // Upstream's `ThemeSubmenu`: a list to pick one, or the automatic screen with its light/dark pair.
                submenu: fn (string $current, Closure $done): Component => new ThemeSubmenu(
                    $current,
                    $this->availableThemes(),
                    $this->themeController->preview(...),
                    $done,
                ),
            ),
        ];

        // Only when the model can think at all: on a model that cannot, the level is
        // forced off and a row offering six of them would be six ways to change nothing.
        if ($levels !== []) {
            $rows[] = new SettingItem(
                'thinking',
                'Thinking',
                $this->session->thinkingLevel()->value,
                'How hard the model works before it answers. Costs tokens.',
                submenu: fn (string $current, Closure $done): Component
                    => $this->thinkingSubmenu($levels, $current, $done),
            );
        }

        $rows[] = new SettingItem(
            'hideThinking',
            'Thinking blocks',
            $this->hideThinking ? 'hidden' : 'shown',
            'Whether reasoning is drawn in the transcript. ctrl+t does this too.',
            values: ['shown', 'hidden'],
        );
        $rows[] = new SettingItem(
            'showImages',
            'Pictures',
            $this->showImages ? 'drawn' : 'named',
            'Whether a picture in a tool result is drawn, on terminals that can.',
            values: ['drawn', 'named'],
        );

        // Upstream offers the width only on a terminal that draws pictures.
        if (TerminalImage::getCapabilities()->images !== null) {
            $rows[] = new SettingItem(
                'imageWidthCells',
                'Image width',
                (string) $this->settings->imageWidthCells(),
                'Preferred inline image width in terminal cells',
                values: ['60', '80', '120'],
            );
        }
        $rows[] = new SettingItem(
            'steeringMode',
            'Steering mode',
            $this->session->steeringMode()->value,
            "Enter while streaming queues steering messages. 'one-at-a-time': deliver one, wait for response. 'all': deliver all at once.",
            values: ['one-at-a-time', 'all'],
        );
        $rows[] = new SettingItem(
            'followUpMode',
            'Follow-up mode',
            $this->session->followUpMode()->value,
            $this->keybindings->display('app.message.followUp') . " queues follow-up messages until agent stops. 'one-at-a-time': deliver one, wait for response. 'all': deliver all at once.",
            values: ['one-at-a-time', 'all'],
        );
        // Upstream's row. Read by the session on every request, so the next one goes this way.
        $rows[] = new SettingItem(
            'transport',
            'Transport',
            $this->settings->transport(),
            'Preferred transport for providers that support multiple transports',
            values: Settings::TRANSPORTS,
        );
        $rows[] = new SettingItem(
            'shareDestination',
            'Session share destination',
            $this->settings->sessionShareDestination(),
            'Where /share uploads (auto: pigagent.dev, encrypted with the key only in the link; gist: a secret GitHub gist)',
            values: Settings::SESSION_SHARE_DESTINATIONS,
        );
        $rows[] = new SettingItem(
            'httpIdleTimeout',
            'HTTP idle timeout',
            self::formatHttpIdleTimeoutMs($this->settings->httpIdleTimeoutMs()),
            'Maximum idle gap while waiting for HTTP headers or body chunks. Disable for local models that pause longer than five minutes.',
            values: array_keys(self::HTTP_IDLE_TIMEOUT_CHOICES),
        );
        $rows[] = new SettingItem(
            'serviceTier',
            'Service tier',
            $this->session->serviceTier(),
            'OpenAI / Codex processing speed tier (default, fast, ultrafast, priority, flex)',
            values: Settings::SERVICE_TIERS,
        );
        $rows[] = new SettingItem(
            'autoCompact',
            'Auto-compact',
            $this->settings->compactionEnabled() ? 'on' : 'off',
            'Summarise the conversation when the context window is nearly full.',
            values: ['on', 'off'],
        );
        $rows[] = new SettingItem(
            'autoRetry',
            'Auto-retry',
            $this->settings->retryEnabled() ? 'on' : 'off',
            'Wait out a provider that is briefly busy instead of losing the turn.',
            values: ['on', 'off'],
        );
        // Upstream's row, label and description. Global only, as upstream's setting is.
        $rows[] = new SettingItem(
            'cacheWarming',
            'Cache warming',
            $this->settings->cacheWarmingMode(),
            'off; streaming while the agent runs; idle also between runs while continuation stays profitable',
            values: Settings::CACHE_WARMING_MODES,
        );
        // Upstream's rows, with its labels and descriptions.
        // Upstream's row, label and description.
        $rows[] = new SettingItem(
            'mermaid',
            'Mermaid diagrams',
            $this->settings->mermaidRenderingMode(),
            'Render Mermaid code blocks as Unicode diagrams',
            values: Settings::MERMAID_MODES,
        );
        $quiet = $this->settings->quietStartup();
        $rows[] = new SettingItem(
            'quietStartup',
            'Quiet startup',
            $quiet === true ? 'true' : ($quiet === 'header' ? 'header' : 'false'),
            'Disable verbose printing at startup (header: keep only the startup header)',
            values: ['true', 'header', 'false'],
        );
        $rows[] = new SettingItem(
            'doubleEscapeAction',
            'Double-escape action',
            $this->settings->doubleEscapeAction(),
            'Action when pressing Escape twice with empty editor',
            values: ['tree', 'fork', 'none'],
        );
        $rows[] = new SettingItem(
            'treeFilterMode',
            'Tree filter mode',
            $this->settings->treeFilterMode(),
            'Default filter when opening /tree',
            values: Settings::TREE_FILTER_MODES,
        );
        $rows[] = new SettingItem(
            'warnings',
            'Warnings',
            'configure',
            'Enable or disable individual warnings',
            submenu: fn (string $current, Closure $done): Component => $this->warningsSubmenu($done),
        );
        $rows[] = new SettingItem(
            'notices',
            'Notices',
            'configure',
            'Notices about cache misses, cache warming, compaction costs and dropped reasoning',
            submenu: fn (string $current, Closure $done): Component => $this->noticesSubmenu($done),
        );
        $rows[] = new SettingItem(
            'modelThinking',
            'Default thinking level per model',
            ModelThinkingSubmenu::summary($this->settings->allModelThinkingLevels()),
            'Override the default thinking level for specific models. ' . $this->keybindings->keyText('app.thinking.cycle') . ' cycles in-session.',
            submenu: fn (string $current, Closure $done): Component => new ModelThinkingSubmenu(
                $this->modelsForThinkingOverrides(),
                $this->settings->allModelThinkingLevels(),
                ($model = $this->session->model()) !== null ? "{$model->provider}/{$model->id}" : null,
                ($id = $this->settings->defaultModel()) !== null ? ($this->settings->defaultProvider() ?? '') . "/{$id}" : null,
                $this->settings->defaultThinkingLevel() ?? CodingAgent::DEFAULT_THINKING_LEVEL,
                self::THINKING_DESCRIPTIONS,
                function (Model $model, ?ThinkingLevel $level): void {
                    $level === null
                        ? $this->settings->removeModelThinkingLevel($model->provider, $model->id)
                        : $this->settings->setModelThinkingLevel($model->provider, $model->id, $level);
                    $this->tui->requestRender();
                },
                $done,
            ),
        );

        // Upstream's two padding rows, with its labels and values.
        $rows[] = new SettingItem(
            'editorPaddingX',
            'Editor padding',
            (string) $this->settings->editorPaddingX(),
            'Horizontal padding for input editor (0-3)',
            values: ['0', '1', '2', '3'],
        );
        $rows[] = new SettingItem(
            'outputPad',
            'Output padding',
            (string) $this->outputPad,
            'Horizontal padding for messages, tool output, and command output',
            values: ['0', '1'],
        );
        $rows[] = new SettingItem(
            'autocompleteMaxVisible',
            'Autocomplete max items',
            (string) $this->settings->autocompleteMaxVisible(),
            'Max visible items in autocomplete dropdown (3-20)',
            values: ['3', '5', '7', '10', '15', '20'],
        );
        $rows[] = new SettingItem(
            'tokenSpeed',
            'Token speed',
            $this->settings->tokenSpeedEnabled() ? 'true' : 'false',
            'Show how fast the model writes in the footer (tok/s, average, time to first token)',
            values: ['true', 'false'],
        );
        $rows[] = new SettingItem(
            'autoSessionName',
            'Name sessions',
            $this->settings->autoSessionNameEnabled() ? 'true' : 'false',
            'Name a session after its first prompt with a short title from the model (one small request); a name given with /name is kept',
            values: ['true', 'false'],
        );
        $rows[] = new SettingItem(
            'memory',
            'Memory',
            $this->settings->memoryEnabled() ? 'true' : 'false',
            'Load and save persistent global and project memories across conversations',
            values: ['true', 'false'],
        );
        $rows[] = new SettingItem(
            'autoDream',
            'Auto-dream',
            $this->settings->autoDreamEnabled() ? 'true' : 'false',
            'Consolidate and prune persistent memories in the background after enough time and sessions',
            values: ['true', 'false'],
        );
        $rows[] = new SettingItem(
            'showTerminalProgress',
            'Terminal progress',
            $this->settings->showTerminalProgress() ? 'true' : 'false',
            'Show OSC 9;4 progress indicators in the terminal tab bar',
            values: ['true', 'false'],
        );
        $rows[] = new SettingItem(
            'collapseChangelog',
            'Collapse changelog',
            $this->settings->collapseChangelog() ? 'true' : 'false',
            'Show condensed changelog after updates',
            values: ['true', 'false'],
        );
        $rows[] = new SettingItem(
            'defaultProjectTrust',
            'Default project trust',
            self::PROJECT_TRUST_LABELS[$this->settings->defaultProjectTrust()],
            'Fallback behavior when no extension or saved trust decision decides project trust',
            values: array_values(self::PROJECT_TRUST_LABELS),
        );
        $rows[] = new SettingItem(
            'autoResizeImages',
            'Auto-resize images',
            $this->settings->imageAutoResize() ? 'true' : 'false',
            'Resize large images to 2000x2000 max for better model compatibility',
            values: ['true', 'false'],
        );
        $rows[] = new SettingItem(
            'blockImages',
            'Block images',
            $this->settings->blockImages() ? 'true' : 'false',
            'Prevent images from being sent to LLM providers',
            values: ['true', 'false'],
        );
        $rows[] = new SettingItem(
            'enableSkillCommands',
            'Skill commands',
            $this->settings->enableSkillCommands() ? 'true' : 'false',
            'Register skills as /skill:name commands',
            values: ['true', 'false'],
        );

        // Upstream's TUI rows. The mode switches renderers in place (`switchTuiMode()`).
        $rows[] = new SettingItem(
            'tuiMode',
            'TUI mode',
            $this->tuiMode,
            "Interface layout; regular mode uses the terminal's normal scrollback",
            values: ['regular', 'fullscreen'],
        );
        $rows[] = new SettingItem(
            'fullscreenExitOutput',
            'Fullscreen exit output',
            $this->settings->fullscreenExitOutput(),
            'Print the transcript or only a session resume hint when exiting fullscreen mode',
            values: ['transcript', 'resume-hint'],
        );
        $rows[] = new SettingItem(
            'fullscreenScrollbar',
            'Fullscreen scrollbar',
            $this->settings->fullscreenScrollbar(),
            'Scrollbar behavior in fullscreen mode; has no effect in regular mode',
            values: ['auto', 'always', 'hidden'],
        );
        $rows[] = new SettingItem(
            'fullscreenCopyOnSelect',
            'Fullscreen copy on select',
            $this->settings->fullscreenCopyOnSelect() ? 'true' : 'false',
            'Automatically copy selected text in fullscreen mode; disable to copy selections with ' . $this->keybindings->display('app.message.copy'),
            values: ['true', 'false'],
        );
        $wheelLines = $this->settings->fullscreenWheelScrollLines();
        $wheelValues = array_values(array_unique(array_filter([1, 2, 3, 5, 10, $wheelLines], 'is_int')));
        sort($wheelValues);
        $rows[] = new SettingItem(
            'fullscreenWheelScrollLines',
            'Fullscreen wheel scrolling',
            (string) $wheelLines,
            "Lines per mouse-wheel event in fullscreen mode; 'auto' speeds up fast wheel spins where the terminal does not",
            values: ['auto', ...array_map('strval', $wheelValues)],
        );

        // Upstream's `enableSearch: true` on the main list only; the submenus keep no search line.
        $list = new SettingsList($rows, 8, Themes::getSettingsListTheme(), enableSearch: true);
        $list->setChangeHandler(function (string $id, string $value) use ($list): void {
            if ($id === 'tuiMode') {
                $this->useTuiMode($value, $list);

                return;
            }
            $this->applySetting($id, $value);
            $list->setValue($id, $value);
        });
        $list->setCloseHandler($this->closePicker(...));

        $this->overlay->clear();
        $this->overlay->addChild(new Spacer(1));
        $this->overlay->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('muted', 'Settings — enter to change, esc when done'), 1, 0));
        $this->overlay->addChild($list);
        $this->overlay->addChild(new Spacer(1));

        $this->tui->setFocus($list);
        $this->tui->requestRender();
    }

    /**
     * The thinking row's submenu: the levels this model offers, with what each one costs.
     *
     * A `SelectList`, which is what a submenu being "any component" is for — six options
     * with an explanation each is a list, not something to press Enter through.
     *
     * @param list<ThinkingLevel>     $levels
     * @param Closure(?string): void  $done   the chosen level, or null for escape
     */
    private function thinkingSubmenu(array $levels, string $current, Closure $done, ?Closure $saveDefault = null): Component
    {
        $descriptions = [
            'off' => 'No reasoning',
            'minimal' => 'Very brief reasoning (~1k tokens)',
            'low' => 'Light reasoning (~2k tokens)',
            'medium' => 'Moderate reasoning (~8k tokens)',
            'high' => 'Deep reasoning (~16k tokens)',
            'xhigh' => 'Extra-high reasoning (~32k tokens)',
            'max' => 'Maximum reasoning',
        ];

        $items = [];
        $at = 0;

        foreach ($levels as $index => $level) {
            $items[] = new SelectItem($level->value, $level->value, $descriptions[$level->value] ?? null);

            if ($level->value === $current) {
                $at = $index;
            }
        }

        $list = new SelectList($items, count($items), Themes::getSelectListTheme(), SelectListLayout::compact());
        $list->setSelectedIndex($at);
        $list->setSelectHandler(static function (SelectItem $item) use ($done): void {
            $done($item->value);
        });
        $list->setCancelHandler(static function () use ($done): void {
            $done(null);
        });

        // Upstream's thinking selector: `app.thinking.save` (ctrl+s) sets the level as the default.
        if ($saveDefault !== null) {
            $list->setSaveDefaultHandler(static function (SelectItem $item) use ($saveDefault): void {
                $saveDefault($item->value);
            }, 'app.thinking.save');
        }

        return new SelectSubmenu(
            $list,
            Themes::theme()->fg('accent', 'Thinking'),
            Themes::theme()->fg('muted', $saveDefault === null
                ? '  ' . $this->keybindings->keyText('tui.select.confirm') . ' to select · ' . $this->keybindings->keyText('tui.select.cancel') . ' to go back'
                : '  ' . $this->keybindings->keyText('tui.select.confirm') . ' to select · ' . $this->keybindings->display('app.thinking.save') . ' to set as default · ' . $this->keybindings->keyText('tui.select.cancel') . ' to go back'),
        );
    }

    /** Upstream's `THINKING_DESCRIPTIONS`, for the per-model submenu. */
    private const array THINKING_DESCRIPTIONS = [
        'off' => 'No reasoning',
        'minimal' => 'Very brief reasoning (~1k tokens)',
        'low' => 'Light reasoning (~2k tokens)',
        'medium' => 'Moderate reasoning (~8k tokens)',
        'high' => 'Deep reasoning (~16k tokens)',
        'xhigh' => 'Extra-high reasoning (~32k tokens)',
        'max' => 'Maximum reasoning',
    ];

    /**
     * Upstream's `availableDefaultModels`: what a key reaches, with the model in use first even
     * when the registry has no row for it (one an extension or a test built), since it is the one
     * somebody opening this row most likely means.
     *
     * @return list<Model>
     */
    private function modelsForThinkingOverrides(): array
    {
        $models = $this->auth?->availableModels() ?? Models::all();
        $current = $this->session->model();

        foreach ($models as $model) {
            if ($current === null || ($model->provider === $current->provider && $model->id === $current->id)) {
                return $models;
            }
        }

        return [$current, ...$models];
    }

    /** Upstream's `WarningSettingsSubmenu`: one row per warning, applied as it changes. @param Closure(?string): void $done */
    private function warningsSubmenu(Closure $done): Component
    {
        $list = new SettingsList([
            new SettingItem(
                'anthropicExtraUsage',
                'Anthropic extra usage',
                $this->settings->warnAnthropicExtraUsage() ? 'true' : 'false',
                'Warn when Anthropic subscription auth may use paid extra usage',
                values: ['true', 'false'],
            ),
        ], 10, Themes::getSettingsListTheme());
        $list->setChangeHandler(function (string $id, string $value) use ($list): void {
            $this->settings->setWarnAnthropicExtraUsage($value === 'true');
            $list->setValue($id, $value);
        });
        $list->setCloseHandler(static function () use ($done): void {
            $done(null);
        });

        return $list;
    }

    /** Upstream's `NOTICE_TOGGLES`: each notice's row in the Notices submenu, by `notices.*` key. */
    private const array NOTICE_ROWS = [
        'cacheMisses' => ['Cache misses', 'Show a notice when a response re-bills a significant part of the prompt cache'],
        'cacheWarming' => ['Cache warming', 'Show the cost of cache warming requests'],
        'compactionCosts' => ['Compaction costs', 'Show the cost of compactions and branch summaries'],
        'reasoningDrops' => ['Reasoning drops', 'Show a notice when a provider drops reasoning items from a request'],
    ];

    /**
     * Upstream's Notices submenu (a `ToggleSettingsSubmenu` of `NOTICE_TOGGLES`): one row per
     * transcript notice, each written on its own. @param Closure(?string): void $done
     */
    private function noticesSubmenu(Closure $done): Component
    {
        $rows = [];

        foreach ($this->settings->notices() as $key => $shown) {
            $rows[] = new SettingItem($key, self::NOTICE_ROWS[$key][0], $shown ? 'true' : 'false', self::NOTICE_ROWS[$key][1], values: ['true', 'false']);
        }

        $list = new SettingsList($rows, 10, Themes::getSettingsListTheme());
        $list->setChangeHandler(function (string $id, string $value) use ($list): void {
            $this->settings->setNotice($id, $value === 'true');
            $list->setValue($id, $value);
            // Cache miss and compaction notices are derived when the transcript is drawn.
            $this->chat->clear();
            $this->replay();
            $this->tui->requestRender();
        });
        $list->setCloseHandler(static function () use ($done): void {
            $done(null);
        });

        return $list;
    }

    /** Upstream's `DEFAULT_PROJECT_TRUST_LABELS`: the words `/settings` shows for each `defaultProjectTrust`. */
    private const array PROJECT_TRUST_LABELS = ['ask' => 'Ask', 'always' => 'Always trust', 'never' => 'Never trust'];

    /** One row of `/settings`, applied. Unknown ids are impossible: this list built them. */
    private function applySetting(string $id, string $value): void
    {
        match ($id) {
            'theme' => $this->useTheme($value),
            'thinking' => $this->useThinkingLevel($value, persistAsDefault: true),
            'hideThinking' => $this->useHideThinking($value === 'hidden'),
            'showImages' => $this->useShowImages($value === 'drawn'),
            // Takes effect on the next queued message, which is the only time it is read —
            // nothing about the ones already waiting changes, and nothing should.
            'steeringMode' => $this->session->setSteeringMode(QueueMode::tryFrom($value) ?? QueueMode::OneAtATime),
            'followUpMode' => $this->session->setFollowUpMode(QueueMode::tryFrom($value) ?? QueueMode::OneAtATime),
            'mermaid' => $this->useMermaidRenderingMode($value),
            'transport' => $this->settings->setTransport(in_array($value, Settings::TRANSPORTS, true) ? $value : 'auto'),
            'serviceTier' => $this->useServiceTier(in_array($value, Settings::SERVICE_TIERS, true) ? $value : 'default', persist: true),
            'shareDestination' => $this->settings->setSessionShareDestination(in_array($value, Settings::SESSION_SHARE_DESTINATIONS, true) ? $value : 'auto'),
            'httpIdleTimeout' => $this->useHttpIdleTimeoutMs(self::HTTP_IDLE_TIMEOUT_CHOICES[$value] ?? 300_000),
            'editorPaddingX' => $this->useEditorPaddingX((int) $value),
            'outputPad' => $this->useOutputPad($value === '0' ? 0 : 1),
            'autoCompact' => $this->settings->setCompactionEnabled($value === 'on'),
            'autoRetry' => $this->settings->setRetryEnabled($value === 'on'),
            'cacheWarming' => $this->session->setCacheWarmingMode($value),
            'quietStartup' => $this->settings->setQuietStartup($value === 'header' ? 'header' : $value === 'true'),
            'doubleEscapeAction' => $this->settings->setDoubleEscapeAction($value),
            'treeFilterMode' => $this->settings->setTreeFilterMode($value),
            'collapseChangelog' => $this->settings->setCollapseChangelog($value === 'true'),
            'defaultProjectTrust' => $this->settings->setDefaultProjectTrust(array_search($value, self::PROJECT_TRUST_LABELS, true) ?: 'ask'),
            'autoResizeImages' => $this->settings->setImageAutoResize($value === 'true'),
            'blockImages' => $this->settings->setBlockImages($value === 'true'),
            'enableSkillCommands' => $this->useSkillCommands($value === 'true'),
            'imageWidthCells' => $this->useImageWidthCells((int) $value),
            'autocompleteMaxVisible' => $this->useAutocompleteMaxVisible((int) $value),
            'showTerminalProgress' => $this->settings->setShowTerminalProgress($value === 'true'),
            'tokenSpeed' => $this->useTokenSpeed($value === 'true'),
            'autoSessionName' => $this->settings->setAutoSessionNameEnabled($value === 'true'),
            'memory', 'autoRecall', 'autoExtract', 'autoDream' => $this->applyMemorySetting($id, $value === 'true'),
            'fullscreenExitOutput' => $this->settings->setFullscreenExitOutput($value),
            'fullscreenScrollbar' => $this->useFullscreenScrollbar($value),
            'fullscreenCopyOnSelect' => $this->useFullscreenCopyOnSelect($value === 'true'),
            'fullscreenWheelScrollLines' => $this->useFullscreenWheelScrollLines($value === 'auto' ? 'auto' : (int) $value),
            default => null,
        };
    }

    /** Upstream's `onEnableSkillCommandsChange`: saved, and the completion list rebuilt to match. */
    private function useSkillCommands(bool $enabled): void
    {
        $this->settings->setEnableSkillCommands($enabled);
        $this->setupAutocompleteProvider();
    }

    private function applyMemorySetting(string $id, bool $enabled): void
    {
        match ($id) {
            'memory' => $this->settings->setMemoryEnabled($enabled),
            'autoRecall' => $this->settings->setMemoryAutoRecall($enabled),
            'autoExtract' => $this->settings->setMemoryAutoExtract($enabled),
            'autoDream' => $this->settings->setAutoDreamEnabled($enabled),
        };
        $this->session->syncMemorySettings($id);
    }

    private function showMemory(string $selected = 'memory'): void
    {
        if ($this->session->isIncognito() || MemoryPaths::isDisabledByEnv() || \Pig\CodingAgent\Tools\ToolSet::operations() !== null) {
            $this->sayWarning('Persistent memory is unavailable in this session.');

            return;
        }

        $enabled = $this->settings->memoryEnabled();
        $rows = [new SettingItem('memory', 'Memory', $enabled ? 'on' : 'off', values: ['on', 'off'])];
        $files = [];
        if ($enabled) {
            $rows[] = new SettingItem('autoRecall', 'Automatic recall', $this->settings->memoryAutoRecall() ? 'on' : 'off', 'Prefetch relevant topics without waiting for them', ['on', 'off']);
            $rows[] = new SettingItem('autoExtract', 'Background extraction', $this->settings->memoryAutoExtract() ? 'on' : 'off', 'Save durable preferences missed by the main agent', ['on', 'off']);
            $rows[] = new SettingItem('autoDream', 'Auto-dream', $this->settings->autoDreamEnabled() ? 'on' : 'off', 'Periodically consolidate saved topics', ['on', 'off']);

            $project = MemoryPaths::projectDir($this->cwd);
            $global = MemoryPaths::globalDir();
            foreach (['Global' => $global, 'Project' => $project] as $scope => $dir) {
                if ($dir === null) {
                    continue;
                }
                $topics = MemoryStore::topicFiles($dir);
                $files[$scope] = [MemoryStore::ENTRYPOINT_NAME => MemoryPaths::entrypoint($dir), ...$topics];
                $count = count($topics);
                $rows[] = new SettingItem($scope, "$scope memory", "$count " . ($count === 1 ? 'topic' : 'topics'), $dir, ['open']);
            }
            $last = DreamLock::readLastConsolidatedAt($project ?? $global);
            $running = $this->session->memoryTasks();
            if ($this->session->hasPendingMemoryBatch() && !in_array('Extraction', $running, true)) {
                $running[] = 'Pending batch';
            }
            $rows[] = new SettingItem('dream', 'Last consolidation', $last === 0 ? '-' : date('Y-m-d H:i', $last), 'Enter to run /dream now', ['run']);
            $rows[] = new SettingItem('results', 'Recent results', 'View', 'Latest outcome per background task and status in this session', ['open']);
            $rows[] = new SettingItem('tasks', 'Background tasks', $running === [] ? '-' : implode(', ', $running), 'Enter to cancel tasks and discard the pending batch, not the main answer', $running === [] ? [] : ['cancel']);
        }

        $list = new SettingsList($rows, 8, Themes::getSettingsListTheme());
        $list->selectItem($selected);
        $list->setCloseHandler($this->closePicker(...));
        $list->setChangeHandler(function (string $id, string $value) use ($files): void {
            if (isset($files[$id])) {
                $this->showListPicker("$id memory — preview", [...array_keys($files[$id]), 'Check index'], function (string $name) use ($files, $id): void {
                    $index = $files[$id][MemoryStore::ENTRYPOINT_NAME];
                    if ($name === 'Check index') {
                        $this->previewMemory($name, $index, dirname($index), check: true);
                    } else {
                        $this->previewMemory($name, $files[$id][$name], dirname($index));
                    }
                });

                return;
            }
            if ($id === 'dream') {
                $this->closePicker();
                $this->handleDreamCommand();

                return;
            }
            if ($id === 'results') {
                $results = $this->session->memoryResults();
                $this->showOverlay(new MemoryPreview(
                    'Memory activity',
                    $results === [] ? '-' : implode("\n", $results),
                    fn (): int => $this->tui->terminal->rows(),
                    $this->closePicker(...),
                ));

                return;
            }
            if ($id === 'tasks') {
                $this->session->cancelMemoryTasks();
            } else {
                $this->applyMemorySetting($id, $value === 'on');
            }
            $this->showMemory($id);
        });
        $this->showOverlay($list);
    }

    private function memoryFileAvailable(string $path): bool
    {
        return $this->settings->memoryEnabled() && !$this->session->isIncognito()
            && !MemoryPaths::isDisabledByEnv() && !is_link($path)
            && MemoryPaths::isWithinMemoryDir($path, $this->cwd)
            && (is_file($path) ? is_readable($path) : basename($path) === MemoryStore::ENTRYPOINT_NAME);
    }

    private function previewMemory(string $name, string $path, string $dir, bool $check = false): void
    {
        if (!$this->memoryFileAvailable($path)) {
            $this->sayWarning('This memory file is no longer available.');

            return;
        }
        $limit = MemoryStore::MAX_ENTRYPOINT_BYTES;
        if ($check) {
            try {
                $issues = MemoryIndex::issues($dir);
                $body = $issues === [] ? 'No index issues found.' : implode("\n", $issues);
            } catch (Throwable $error) {
                $this->sayError($error->getMessage());

                return;
            }
        } else {
            $body = is_file($path) ? file_get_contents($path, length: $limit + 1) : '';
        }
        if ($body === false) {
            $this->sayWarning('Cannot read memory file.');

            return;
        }
        $preview = strlen($body) > $limit ? mb_strcut($body, 0, $limit, 'UTF-8') . "\n… (preview truncated)" : $body;
        $this->showOverlay(new MemoryPreview(
            $name,
            $preview === '' ? '-' : mb_scrub($preview, 'UTF-8'),
            fn (): int => $this->tui->terminal->rows(),
            $this->closePicker(...),
            fn () => Async::spawn(function () use ($path): void {
                if (!$this->memoryFileAvailable($path)) {
                    $this->sayWarning('This memory file is no longer available.');

                    return;
                }
                MemoryPaths::ensureDir(dirname($path));
                $this->externalEditor('', $this->sayError(...), $path);
                $this->session->loadout()?->invalidateMemoryCache();
            }),
            $path === MemoryPaths::entrypoint($dir) ? null : function () use ($name, $path, $dir): void {
                $this->showListPicker("Delete $name and its index entry?", ['Cancel', 'Delete'], function (string $action) use ($name, $path, $dir): void {
                    if ($action !== 'Delete' || !$this->memoryFileAvailable($path)) {
                        return;
                    }
                    try {
                        $this->session->deleteMemoryTopic($dir, $name);
                        $this->ui->notify("Deleted $name");
                    } catch (Throwable $error) {
                        $this->sayError($error->getMessage());
                    }
                });
            },
        ));
    }

    private function handleDreamCommand(): void
    {
        if (!$this->settings->memoryEnabled() || MemoryPaths::isDisabledByEnv()) {
            $this->sayWarning('Persistent memory is disabled (enable it in /settings or unset PIG_DISABLE_MEMORY).');

            return;
        }

        if ($this->session->isIncognito()) {
            $this->sayWarning('Memory consolidation is disabled in incognito sessions.');

            return;
        }

        if (\Pig\CodingAgent\Tools\ToolSet::operations() !== null) {
            $this->sayWarning('Memory consolidation is not available in remote sandboxes.');

            return;
        }

        if (array_intersect(['Consolidation', 'Extraction'], $this->session->memoryTasks()) !== []) {
            $this->sayWarning('Memory is being updated. Wait or cancel the task in /memory first.');

            return;
        }

        $prompt = $this->session->manualDreamPrompt();

        if ($this->session->isStreaming()) {
            $this->session->steer($prompt);
            $this->showQueue();
            $this->tui->requestRender();

            return;
        }

        $this->send($prompt);
    }

    /** Upstream's `onEditorPaddingXChange`: saved, and on the editor that is up. */
    private function useEditorPaddingX(int $padding): void
    {
        $this->settings->setEditorPaddingX($padding);
        $this->defaultEditor->setPaddingX($padding);
        if ($this->editor !== $this->defaultEditor) {
            $this->editor->setPaddingX($padding);
        }
        $this->tui->requestRender();
    }

    /**
     * Upstream's `onOutputPadChange`: saved, remembered for what is drawn next, and told to
     * everything already on screen that has a `setOutputPad()`.
     *
     * @param 0|1 $padding
     */
    private function useOutputPad(int $padding): void
    {
        $this->settings->setOutputPad($padding);
        $this->outputPad = $padding;

        foreach ([$this->chat, $this->pending] as $container) {
            foreach ($container->children() as $child) {
                if (method_exists($child, 'setOutputPad')) {
                    $child->setOutputPad($padding);
                }
            }
        }

        $this->tui->requestRender();
    }

    /** Upstream's `onTuiModeChange`. */
    private function useTuiMode(string $value, SettingsList $list): void
    {
        $mode = $value === 'regular' ? 'regular' : 'fullscreen';
        if (!$this->switchTuiMode($mode)) {
            $list->setValue('tuiMode', $this->tuiMode);
            $this->say('Close active overlays before changing TUI mode');

            return;
        }
        $this->settings->setTuiMode($mode);
        $list->setValue('tuiMode', $mode);
        $this->say("TUI mode: {$mode}");
    }

    /** Upstream's `applyFullscreenScrollbarSetting()`, after saving. */
    private function useFullscreenScrollbar(string $mode): void
    {
        $mode = in_array($mode, ['always', 'hidden'], true) ? $mode : 'auto';
        $this->settings->setFullscreenScrollbar($mode);
        $this->viewport?->transcript->setScrollbar($mode);
        $this->tui->requestRender();
    }

    private function useFullscreenCopyOnSelect(bool $enabled): void
    {
        $this->settings->setFullscreenCopyOnSelect($enabled);
        if ($this->renderer instanceof TuiAltScreen) {
            $this->renderer->setCopyOnSelect($enabled);
        }
    }

    /** @param int|'auto' $lines */
    private function useFullscreenWheelScrollLines(int|string $lines): void
    {
        $this->settings->setFullscreenWheelScrollLines($lines);
        if ($this->renderer instanceof TuiAltScreen) {
            $this->renderer->setWheelScrollLines($this->settings->fullscreenWheelScrollLines());
        }
    }

    private function useThinkingLevel(string $value, bool $persistAsDefault = false): void
    {
        $level = ThinkingLevel::tryFrom($value);

        if ($level === null) {
            return;
        }

        $this->session->setThinkingLevel($level, persistAsDefault: $persistAsDefault);
        $this->footer->invalidate();
        $this->paintBorder();
    }

    /**
     * Switch to a theme by name and save it — the picker, `/theme <name>`, the `/settings` row and an
     * extension's `setTheme()`. Upstream's `themeController.setThemeName()` with the settings write.
     * A theme that does not load is reported and not saved; the controller has fallen back to the
     * system theme, as upstream's does.
     */
    private function useTheme(string $wanted): bool
    {
        // A `light/dark` pair from the settings screen's automatic mode: both names are themes
        // the screen listed, and the controller follows the terminal between them from here on.
        if (Themes::parseAutoThemeSetting($wanted) !== null) {
            $this->themeController->setThemeSetting($wanted);
            $this->settings->setTheme($wanted);
            $this->say("Theme: {$wanted} (automatic: light/dark)");

            return true;
        }

        $result = $this->themeController->setThemeName($wanted);
        if (!$result['success']) {
            $this->sayError("Failed to load theme \"{$wanted}\": {$result['error']}\nFell back to the system theme.");

            return false;
        }
        $this->settings->setTheme($wanted);
        $this->say("Theme: {$wanted}");

        return true;
    }

    /**
     * Upstream's `HTTP_IDLE_TIMEOUT_CHOICES`: what the settings row offers, label to milliseconds.
     *
     * @var array<string, int>
     */
    private const array HTTP_IDLE_TIMEOUT_CHOICES = [
        '30 sec' => 30_000,
        '1 min' => 60_000,
        '2 min' => 120_000,
        '5 min' => 300_000,
        'disabled' => 0,
    ];

    /** Upstream's `formatHttpIdleTimeoutMs()`: the choice's label, or the seconds for a value set by hand. */
    private static function formatHttpIdleTimeoutMs(int $ms): string
    {
        $label = array_search($ms, self::HTTP_IDLE_TIMEOUT_CHOICES, true);

        return $label === false ? ($ms / 1000) . ' sec' : $label;
    }

    /** Upstream's `onHttpIdleTimeoutMsChange`: saved, and applied to every request from now on. */
    private function useHttpIdleTimeoutMs(int $ms): void
    {
        $this->settings->set('httpIdleTimeoutMs', $ms === 0 ? 'disabled' : $ms);
        HttpClient::useIdleTimeout($ms / 1000);
        $this->say('HTTP idle timeout: ' . self::formatHttpIdleTimeoutMs($ms));
    }

    // ---- what the agent is doing ----------------------------------------------------------

    private function onEvent(AgentEvent $event): void
    {
        $this->footer->invalidate();
        $this->programStatus->handleEvent($event);
        // The session file, and with it the resume command, appears when the first exchange is
        // written. The reply's message_start or the run's end sees it.
        if ($event instanceof MessageStartEvent || $event instanceof \Pig\CodingAgent\Session\AgentSettledEvent) {
            $this->programResume?->reportIfNone();
        }
        $this->measureTokenSpeed($event);

        match (true) {
            $event instanceof AgentStartEvent => $this->onStart(),
            $event instanceof TurnStartEvent => $this->onTurnStart(),
            $event instanceof MessageStartEvent => $this->onMessageStart($event),
            $event instanceof MessageUpdateEvent => $this->onMessageUpdate($event),
            $event instanceof MessageEndEvent => $this->onMessageEnd($event),
            $event instanceof ToolExecutionStartEvent => $this->toolExecutionRenderer()->start($event),
            $event instanceof ToolExecutionUpdateEvent => $this->toolExecutionRenderer()->update($event),
            $event instanceof ToolExecutionEndEvent => $this->toolExecutionRenderer()->finish($event),
            $event instanceof AgentEndEvent => $this->onEnd(),

            // The session's own, from between one run and the next. See `AgentEvent`.
            $event instanceof ModelFallbackEvent => $this->onModelFallback($event),
            $event instanceof CacheWarmedEvent => $this->addCacheWarmingUsage($event->entry),
            $event instanceof RetryStartEvent => $this->onRetryStart($event),
            $event instanceof RetryEndEvent => $this->onRetryEnd($event),
            // Every compaction is announced; `/compact` draws its own loader in `compact()`, so only
            // the session's automatic ones — the threshold and overflow — are drawn from here.
            $event instanceof CompactionStartEvent && $event->reason !== 'manual' => $this->onAutoCompaction($event->reason),
            $event instanceof CompactionEndEvent && $event->reason !== 'manual' => $this->onAutoCompactionHandled($event),
            $event instanceof SummarizationRetryEvent => $this->onSummarizationRetry($event),

            default => null,
        };

        $this->tui->requestRender();
    }

    private function onStart(): void
    {
        $this->showWorking();
    }

    /**
     * Upstream's `turn_start`: the working indicator again, unless it is up already. A retry's
     * countdown, or its end, takes it down in the middle of a run, and every turn after that —
     * the model's answer to a tool's result — went on with nothing above the prompt to say so.
     */
    private function onTurnStart(): void
    {
        $this->terminalProgress(true);

        if (!$this->workingVisible) {
            if ($this->working !== null) {
                $this->hideLoader();
            }

            return;
        }

        if ($this->working?->kind !== 'working') {
            $this->showWorking();
        }
    }

    private function showWorking(): void
    {
        if (!$this->workingVisible) {
            return;
        }

        $this->showIndicator(new WorkingStatusIndicator($this->tui, $this->customWorkingMessage ?? 'Working', $this->workingIndicatorOptions), timer: true);
    }

    /**
     * A loader in the rule above the prompt, where upstream puts every status indicator.
     *
     * Upstream's `showStatusIndicator()` with `embedWorkingStatus`: working, retry, compaction
     * and branch summary all go through here, so there is one loader at a time and one place
     * that takes it down. It used to be a line of its own in `$status`, with a blank above it,
     * which grew the frame by two rows at the start of every turn and shrank it at the end; the
     * border is already there. `$status` stays for anything that is not a loader.
     */
    /**
     * @param bool $timer the elapsed time after the message, `Working · 16s` — the developer's
     *        choice, which upstream's loader does not have (docs/dev/decisions.md)
     */
    private function showLoader(string $message, bool $timer = false): StatusIndicator
    {
        $indicator = new StatusIndicator(
            'other',
            $this->tui,
            static fn (string $text): string => Themes::theme()->fg('accent', $text),
            static fn (string $text): string => Themes::theme()->fg('muted', $text),
            $message,
        );

        if ($this->workingIndicatorOptions !== null) {
            $indicator->setIndicator($this->workingIndicatorOptions);
        }

        return $this->showIndicator($indicator, $timer);
    }

    /**
     * Upstream's `showStatusIndicator()`: the one before it taken down (its countdown with it),
     * the new one in the border.
     *
     * @param bool $timer the elapsed time after the message, `Working · 16s` — the developer's
     *        choice, which upstream's loader does not have (docs/dev/decisions.md)
     */
    private function showIndicator(StatusIndicator $indicator, bool $timer = false): StatusIndicator
    {
        $this->working?->dispose();
        $this->status->clear();
        $this->paintBorder();

        if ($timer) {
            $indicator->withTimer();
        }

        $this->working = $indicator;
        $this->editor->setWorkingStatus($indicator, fn (string $text): string => $this->borderColour()($text));
        $this->tui->requestRender();

        return $indicator;
    }

    private function hideLoader(): void
    {
        $this->working?->dispose();
        $this->working = null;
        $this->editor->setWorkingStatus(null);
        $this->status->clear();
        $this->paintBorder();
    }

    /** `/settings`' row: off takes the reading off the footer at once rather than at the next answer. */
    private function useTokenSpeed(bool $enabled): void
    {
        $this->settings->setTokenSpeedEnabled($enabled);

        if (!$enabled) {
            $this->footer->setStatus(FooterComponent::INLINE_STATUS, null);
        }
    }

    /**
     * The footer's `⚡` reading (`TokenSpeed::observe()`), set as a status under the key an
     * extension measuring the same would use, so the two replace each other rather than both
     * showing.
     */
    private function measureTokenSpeed(AgentEvent $event): void
    {
        if (!$this->settings->tokenSpeedEnabled()) {
            return;
        }

        $shown = $this->tokenSpeed->observe($event, $this->session->sessionId());

        if ($shown !== null) {
            $this->footer->setStatus(FooterComponent::INLINE_STATUS, $shown);
        }
    }

    private function onMessageStart(MessageStartEvent $event): void
    {
        if ($event->message instanceof UserMessage) {
            $text = self::textOf($event->message);
            $skillBlock = \Pig\CodingAgent\Prompt\SkillBlock::parse($text);
            if ($skillBlock !== null) {
                $expandKey = $this->keybindings->display('app.tools.expand') ?: 'ctrl+o';
                $this->chat->addChild(new SkillInvocationMessageComponent(
                    $skillBlock,
                    $this->expanded,
                    $expandKey,
                    $this->outputPad,
                    $this->markdownTransformers(),
                ));
                if ($skillBlock->userMessage !== null) {
                    $this->chat->addChild(new UserMessageComponent(
                        $skillBlock->userMessage,
                        $this->markdownTransformers(),
                        $this->outputPad,
                    ));
                }
            } else {
                $this->chat->addChild(new UserMessageComponent(
                    $text,
                    $this->markdownTransformers(),
                    $this->outputPad,
                ));
            }
            $this->editor->setText('');
            $this->showQueue();

            return;
        }

        if ($event->message instanceof AssistantMessage) {
            $this->streaming = new AssistantMessageComponent(
                $event->message,
                $this->hideThinking,
                $this->markdownTransformers(),
                $this->hiddenThinkingLabel,
                $this->outputPad,
                isStreaming: true,
            );
            $this->chat->addChild($this->streaming);
        }
    }

    private function onMessageUpdate(MessageUpdateEvent $event): void
    {
        if ($this->streaming === null || !$event->message instanceof AssistantMessage) {
            return;
        }

        $this->streaming->update($event->message, true);

        // A tool call gets its component as soon as its name is known, so the arguments
        // can be watched arriving rather than appearing all at once when it runs.
        foreach ($event->message->content as $block) {
            if (!$block instanceof ToolCall) {
                continue;
            }

            if (isset($this->tools[$block->id])) {
                $this->tools[$block->id]->updateArgs($block->arguments);

                continue;
            }

            $this->addTool($block->id, $block->name, $block->arguments);
        }
    }

    private function onMessageEnd(MessageEndEvent $event): void
    {
        if ($event->message instanceof CustomMessage) {
            // A durable external call has already been drawn by the live renderer.
            if ($event->message->customType !== ToolExecutionRecord::TYPE) {
                $this->showHookMessage($event->message);
            }
            return;
        }

        if (!$event->message instanceof AssistantMessage) {
            return;
        }

        $this->streaming?->update($event->message, false);

        // A turn that stopped early leaves its tools hanging: they were announced and
        // will never run, so each one is told rather than left pending forever.
        if (in_array($event->message->stopReason, [StopReason::Aborted, StopReason::Error], true)) {
            $said = $event->message->stopReason === StopReason::Aborted
                ? 'Operation aborted'
                : ($event->message->errorMessage ?? 'Error');

            foreach ($this->tools as $tool) {
                $tool->fail($said);
            }

            $this->tools = [];

            if ($event->message->stopReason === StopReason::Error) {
                $hasContent = false;
                foreach ($event->message->content as $c) {
                    if ($c instanceof TextContent && trim($c->text) !== '') {
                        $hasContent = true;
                        break;
                    }
                }
                // The assistant component itself renders an error message for a failed turn. This
                // fallback is only for a malformed event stream that never opened a component;
                // otherwise the same provider failure is printed twice.
                if (!$hasContent && $this->streaming === null) {
                    $this->sayError($said);
                }

                if (BugReport::worthReporting($event->message)) {
                    $this->suggestBugReport();
                }
            }
        } else {
            // The message is whole, so every call in it is whole — which is the moment an
            // edit can be shown before it happens, and the last moment before a `tool_call`
            // hook may stop everything to ask about one. Upstream's own place for this.
            foreach ($this->tools as $tool) {
                $tool->setArgsComplete();
            }

            $this->maybeShowThinkingDropNotice($event->message);
            $this->maybeShowCacheMissNotice($event->message);
        }

        $this->streaming = null;
    }

    // ---- what cache traffic cost, behind the `notices.*` settings ------------------------

    /** Upstream's `addCacheWarmingUsage()`. */
    private function addCacheWarmingUsage(UsageEntry $entry): void
    {
        if (!$this->settings->notices()['cacheWarming']) {
            return;
        }

        // Back-to-back warms collapse into one line with the cumulative cost; each is still its own
        // usage entry in the session.
        $previous = $this->cacheWarmingNotice;
        $children = $this->chat->children();

        if ($previous !== null && end($children) === $previous['component'] && $previous['note'] === $entry->note) {
            $previous['total']->cost += $entry->usage->cost->total;
            $previous['component']->invalidate();

            return;
        }

        $total = new \stdClass();
        $total->cost = $entry->usage->cost->total;
        $note = $entry->note;
        $component = new ThemedText(static fn (): string => Themes::theme()->fg('dim', CacheWarmer::formatUsage($total->cost, $note)), 1, 0);
        $this->cacheWarmingNotice = ['component' => $component, 'total' => $total, 'note' => $note];
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild($component);
    }

    /** Upstream's `addCompactionCostNotice()`: what a summary billed, from the usage on its entry. */
    private function addSummaryCostNotice(CompactionEntry|BranchSummaryEntry $summary): void
    {
        if (!$this->settings->notices()['compactionCosts'] || $summary->usage === null) {
            return;
        }

        $usage = $summary->usage;
        $tokens = $usage->input + $usage->output + $usage->cacheRead + $usage->cacheWrite;
        $cost = $usage->cost->total >= 0.01 ? sprintf(' (~$%.2f)', $usage->cost->total) : '';
        $label = $summary instanceof CompactionEntry ? 'Compaction' : 'Branch summary';
        $line = "{$label}: " . FooterComponent::tokens($tokens) . " tokens billed{$cost}";
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('warning', $line), 1, 0));
    }

    /**
     * Upstream's `REASONING_DROP_DIAGNOSTICS`: the assistant diagnostics that list reasoning a
     * provider withheld from the model, by diagnostic type — the provider's name, the
     * transformation `type` of a withheld block, and its singular and plural names.
     */
    private const array REASONING_DROP_DIAGNOSTICS = [
        'anthropic_input_transformations' => ['Anthropic', 'thinking_dropped', ['thinking block', 'thinking blocks']],
        'openai_input_transformations' => ['OpenAI', 'reasoning', ['reasoning item', 'reasoning items']],
    ];

    /**
     * Upstream's `getDroppedReasoning()`: the reasoning blocks the first such diagnostic of
     * `$message` reports as withheld from its request, and their reasons in first-seen order.
     *
     * @return array{kind: string, count: int, reasons: list<string>}|null
     */
    private static function getDroppedReasoning(AssistantMessage $message): ?array
    {
        foreach ($message->diagnostics ?? [] as $diagnostic) {
            $kind = self::REASONING_DROP_DIAGNOSTICS[$diagnostic->type] ?? null;
            // Session data: diagnostics details are untyped JSON.
            $transformations = $diagnostic->details['transformations'] ?? null;

            if ($kind === null || !is_array($transformations)) {
                continue;
            }

            $count = 0;
            $reasons = [];

            foreach ($transformations as $transformation) {
                if (!is_array($transformation) || ($transformation['type'] ?? null) !== $kind[1]) {
                    continue;
                }

                $count++;

                if (is_string($transformation['reason'] ?? null)) {
                    $reasons[$transformation['reason']] = true;
                }
            }

            if ($count > 0) {
                return ['kind' => $diagnostic->type, 'count' => $count, 'reasons' => array_map('strval', array_keys($reasons))];
            }
        }

        return null;
    }

    /** Upstream's `maybeShowThinkingDropNotice()`: said when a provider dropped more reasoning than last turn. */
    private function maybeShowThinkingDropNotice(AssistantMessage $message): void
    {
        if (!$this->settings->notices()['reasoningDrops']) {
            return;
        }

        $dropped = self::getDroppedReasoning($message);

        if ($dropped === null) {
            return;
        }

        // Providers report a withheld block again on every later request that replays it, so only
        // a count above the previous response's means new losses. The file already holds this
        // message, which upstream's does not at this moment; the previous response is the last
        // assistant message before it.
        $branch = $this->session->store()?->branch() ?? [];

        for ($i = count($branch) - 1; $i >= 0; $i--) {
            $entry = $branch[$i]['message'];

            if ($entry instanceof AssistantMessage && $entry !== $message) {
                $previous = self::getDroppedReasoning($entry);

                if ($previous !== null && $previous['kind'] === $dropped['kind'] && $dropped['count'] <= $previous['count']) {
                    return;
                }

                break;
            }
        }

        [$provider, , $nouns] = self::REASONING_DROP_DIAGNOSTICS[$dropped['kind']];
        $noun = $nouns[$dropped['count'] === 1 ? 0 : 1];
        $reasons = $dropped['reasons'] !== [] ? ': ' . implode(', ', $dropped['reasons']) : '';
        $line = "{$provider} dropped {$dropped['count']} {$noun}{$reasons} (details in session)";
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('warning', $line), 1, 0));
    }

    /** Upstream's `maybeShowCacheMissNotice()`. */
    private function maybeShowCacheMissNotice(AssistantMessage $message): void
    {
        if (!$this->settings->notices()['cacheMisses']) {
            return;
        }

        $miss = CacheStats::detect($this->session->accountingMessages(), $message);

        if ($miss !== null) {
            $this->addCacheMissNotice($miss);
        }
    }

    /** Upstream's `addCacheMissNotice()`: only a miss of 20,000 tokens or ten cents is worth a line. */
    private function addCacheMissNotice(CacheMiss $miss): void
    {
        if ($miss->missedTokens < 20_000 && $miss->missedCost < 0.1) {
            return;
        }

        $cost = $miss->missedCost >= 0.01 ? sprintf(' (~$%.2f)', $miss->missedCost) : '';
        $label = match (true) {
            $miss->modelChanged => 'Cache miss after model switch',
            $miss->idleMs >= CacheStats::CACHE_TTL_MS => 'Cache miss after ' . (int) round($miss->idleMs / 60_000) . 'm idle',
            default => 'Cache miss',
        };
        $line = "{$label}: " . FooterComponent::tokens($miss->missedTokens) . " tokens re-billed{$cost}";
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('warning', $line), 1, 0));
    }

    private function toolExecutionRenderer(): ToolExecutionRenderer
    {
        return $this->toolExecutionRenderer ??= new TuiToolExecutionRenderer(
            fn (string $id): ?ToolExecutionComponent => $this->tools[$id] ?? null,
            $this->addTool(...),
            function (string $id): void {
                unset($this->tools[$id]);
            },
            fn () => $this->tui->requestRender(),
        );
    }

    private function extensionToolExecutionRenderer(): ToolExecutionRenderer
    {
        return TuiToolExecutionRenderer::standalone($this->createToolComponent(...), fn () => $this->tui->requestRender());
    }

    private function onEnd(): void
    {
        $this->terminalProgress(false);
        $this->hideLoader();
        $this->streaming = null;
        $this->tools = [];
    }

    // ---- picking a failed turn back up --------------------------------------------------

    /**
     * The provider said no, and the session is waiting before asking again.
     *
     * A loader rather than a line in the transcript, and on purpose: this is a thing that is
     * happening, not a thing that happened, and it has to say escape works — eight seconds
     * that look like a hang are eight seconds someone spends deciding whether to kill pig.
     *
     * Upstream's wording (`Retrying (1/3) in 30s... (escape to cancel)`), and not the error with
     * the countdown after it, which this used to say: the reason is already a red line in the
     * transcript by the time the retry starts, and in the prompt's border — where this is drawn
     * now — an 80-column terminal cut the error off before the one word that matters, which is
     * the key that stops it.
     */
    private function onRetryStart(RetryStartEvent $event): void
    {
        // Upstream's `RetryStatusIndicator`, countdown and all.
        $this->showIndicator(new RetryStatusIndicator($this->tui, $this->keybindings, $event->attempt, $event->maxAttempts, $event->delaySeconds));
    }

    /**
     * A summary's request is being tried again — upstream's `summarization_retry_*` arms: the
     * error, and the retry countdown in place of the summary's own loader; then the summary's
     * loader back when the retry starts (`summarization_retry_attempt_start`). The end needs
     * nothing here: the summary's own caller takes its loader down.
     */
    private function onSummarizationRetry(SummarizationRetryEvent $event): void
    {
        if ($event->phase === SummarizationRetryEvent::SCHEDULED) {
            $this->sayError($event->error ?? 'Unknown error');
            $this->onRetryStart(new RetryStartEvent($event->attempt, $event->maxAttempts, $event->delaySeconds, $event->error ?? ''));

            return;
        }

        if ($event->phase === SummarizationRetryEvent::ATTEMPT_START) {
            // The new indicator takes the retry's countdown down with the retry.
            $this->showIndicator(
                $event->source === 'branchSummary'
                    ? new BranchSummaryStatusIndicator($this->tui, $this->keybindings)
                    : new CompactionStatusIndicator($this->tui, $this->keybindings, $event->reason ?? 'manual'),
                timer: true,
            );
        }
    }

    /**
     * The model hit its quota and the session moved on to a `fallbackModels` entry.
     *
     * A line in the transcript rather than a loader: by the time this arrives the switch has
     * happened and the turn is already going again. The provider's reason is a red line above
     * already, so this says only where the conversation went — in `cycleModel()`'s words, with the
     * provider in front because the whole point is usually the same id on a different key.
     */
    private function onModelFallback(ModelFallbackEvent $event): void
    {
        $this->footer->invalidate();
        $this->paintBorder();

        $level = $this->session->thinkingLevel();
        $this->say("Quota reached on {$event->from->provider}/{$event->from->id} — model: {$event->to->provider}/{$event->to->id}"
            . ($level === ThinkingLevel::Off ? '' : " · thinking {$level->value}"));
    }

    private function onRetryEnd(RetryEndEvent $event): void
    {
        // Upstream's `clearStatusIndicator("retry")`: only the retry, its countdown with it. A
        // successful retry is announced at the end of the answer it got — mid-run, with `Working`
        // back up since the attempt's start — and taking that down left the rest of the run without it.
        if ($this->working?->kind === 'retry') {
            $this->hideLoader();
        }

        if ($event->succeeded) {
            // Nothing said: the answer it retried for is already on screen above this, and
            // "it worked" about something that never visibly failed is noise.
            return;
        }

        $this->sayError($event->error ?? 'Giving up after ' . $event->attempts . ' attempts.');
    }

    /** Upstream's `terminal.setProgress()` calls, behind `terminal.showTerminalProgress`. */
    private function terminalProgress(bool $active): void
    {
        if ($this->settings->showTerminalProgress()) {
            $this->renderer->terminal->setProgress($active);
        }
    }

    /** @param 'threshold'|'overflow' $reason */
    private function onAutoCompaction(string $reason): void
    {
        $this->terminalProgress(true);
        // Enter does nothing for the length of it, which is upstream's one use of this flag and
        // the only answer that does not lose the message. Without it the submit handler clears
        // the editor and spawns a turn that parks on the compaction — and when the compaction's
        // own carry-on starts a run, that turn wakes up to `Agent is already working` and what
        // was typed is gone, with a red line where it went. The text stays where it is and the
        // next Enter sends it.
        $this->editor->disableSubmit(true);

        $this->showIndicator(new CompactionStatusIndicator($this->tui, $this->keybindings, $reason), timer: true);
    }

    private function onAutoCompactionHandled(CompactionEndEvent $event): void
    {
        $this->terminalProgress(false);
        $this->editor->disableSubmit(false);
        $this->hideLoader();

        if ($event->summary !== null) {
            $this->chat->addChild(new CompactionComponent($event->summary, $this->expanded, $this->outputPad, $this->keybindings->keyText('app.tools.expand'), $this->markdownTransformers()));
            $this->addSummaryCostNotice($event->summary);

            return;
        }

        if ($event->aborted) {
            $this->say('Auto-compaction cancelled');

            return;
        }

        $this->sayError($event->errorMessage ?? 'Could not summarise, so the turn could not be sent again.');
    }

    /**
     * Draw a hook's message — its own way if it registered one, otherwise the ordinary way.
     *
     * A message with `display: false` is not drawn at all. That is the point of the flag: a
     * hook that puts a reminder in front of every turn is talking to the model, and a person
     * who has to scroll past it every time will stop reading the screen.
     *
     * A renderer that throws or hands back something that is not a component falls back to
     * the default **and says so**, the same as a custom tool's does and for the same reason:
     * a picture that quietly turns into plain text is a bug nobody reports.
     */
    private function showHookMessage(CustomMessage $message, ?string $messageId = null, ?string $timestamp = null): void
    {
        if (!$message->display) {
            return;
        }

        if ($message->customType === ToolExecutionRecord::TYPE && ToolExecutionRecord::replay($message, $this->extensionToolExecutionRenderer())) {
            return;
        }

        $renderer = $this->messageRenderers[$message->customType] ?? null;

        if ($renderer !== null) {
            try {
                $drawn = $renderer($message, new MessageRenderOptions($this->expanded, outputPad: $this->outputPad), Themes::theme());
            } catch (Throwable $problem) {
                $this->sayWarning("The renderer for '{$message->customType}' failed: {$problem->getMessage()}");
                $drawn = null;
            }

            if ($drawn instanceof Component) {
                // Upstream's `CustomMessageComponent` puts the blank line above a drawn one too.
                $this->chat->addChild(new Spacer(1));
                $this->chat->addChild($drawn);

                return;
            }

            // Null is "draw it normally" and is not a complaint. Anything else is.
            if ($drawn !== null) {
                $this->sayWarning(
                    "The renderer for '{$message->customType}' returned " . get_debug_type($drawn) . ', not a component.',
                );
            }
        }

        $this->chat->addChild(new CustomMessageComponent($message, $this->expanded, $this->outputPad, $this->markdownTransformers(), $messageId, $timestamp));
    }

    private function addTool(string $id, string $name, array $arguments): ToolExecutionComponent
    {
        return $this->tools[$id] = $this->createToolComponent($id, $name, $arguments);
    }

    private function createToolComponent(string $id, string $name, array $arguments): ToolExecutionComponent
    {
        // A custom tool may draw its own call and result, so the declaration is looked up
        // rather than the name being enough. Null for every built-in, which is all of them
        // unless something was loaded.
        $custom = $this->customTools?->find($name);
        $tool = ToolExecutionComponent::create(
            $name,
            $arguments,
            $custom,
            $this->extensionRunner,
            function (string $problem) use ($name): void {
                $this->sayWarning("tool {$name}: {$problem}");
            },
            showImages: $this->showImages,
            cwd: $this->cwd,
            startedAt: microtime(true),
            outputPad: $this->outputPad,
            imageWidthCells: $this->settings->imageWidthCells(),
            expandKey: $this->keybindings->keyText('app.tools.expand'),
            toolCallId: $id,
            requestRender: fn () => $this->tui->requestRender(),
        );
        $tool->setExpanded($this->expanded);
        $this->chat->addChild($tool);

        return $tool;
    }

    // ---- the two lines that are not the conversation ------------------------------------------

    /**
     * What is waiting to be sent, above the editor — upstream's `updatePendingMessagesDisplay()`.
     *
     * Each line says *which* queue it is in, because the two mean different things to the
     * person watching: `Steering:` arrives after the tool that is running, `Follow-up:` after
     * the turn. And the way back out is named under them, since a queued line that cannot be
     * taken back is a line nobody dares to queue.
     */
    private function showQueue(): void
    {
        $this->pending->clear();
        ['steering' => $steering, 'followUp' => $followUp] = $this->session->queuedByKind();

        if ($steering === [] && $followUp === []) {
            return;
        }

        $this->pending->addChild(new Spacer(1));

        foreach ($steering as $message) {
            $this->pending->addChild(new TruncatedText(Themes::theme()->fg('dim', "Steering: {$message}"), 1, 0));
        }

        foreach ($followUp as $message) {
            $this->pending->addChild(new TruncatedText(Themes::theme()->fg('dim', "Follow-up: {$message}"), 1, 0));
        }

        $key = $this->keybindings->display('app.message.dequeue');
        $this->pending->addChild(new TruncatedText(Themes::theme()->fg('dim', "↳ {$key} to edit all queued messages"), 1, 0));
    }

    /**
     * A note in the transcript — what a key did, or why something did not happen.
     *
     * A closure is a builder for the message, for the notes that colour parts of themselves: it is
     * called again on a theme change, so it builds from a snapshot (see `ThemedText`).
     *
     * @param string|Closure(): string $message
     */
    private function say(string|Closure $message): void
    {
        $this->sayThemed(static fn (): string => Themes::theme()->fg('dim', is_string($message) ? $message : $message()));
    }

    /**
     * `/usage [id]`: what is left of each plan the extensions report (`registerUsage()`), drawn by
     * `UsageView` — one look for every extension. Fetched in a fiber, one source after another, so
     * the editor stays usable while a provider answers; each answer also refreshes its footer line.
     */
    private function showUsage(string $id): void
    {
        $sources = ExtensionApi::usageSources();

        if ($id !== '') {
            $source = ExtensionApi::usageSource($id);

            if ($source === null) {
                $known = array_map(static fn (UsageSource $source): string => $source->id, $sources);
                $this->sayError("No usage named '{$id}'." . ($known === [] ? '' : ' There is ' . implode(', ', $known) . '.'));

                return;
            }

            $sources = [$source];
        }

        if ($sources === []) {
            $this->say('No extension reports usage. One that does registers it with registerUsage().');

            return;
        }

        $this->say('Fetching usage…');

        Async::spawn(function () use ($sources): void {
            foreach ($sources as $source) {
                try {
                    $report = $source->fetch();
                } catch (Throwable $error) {
                    $this->sayError("{$source->titleFor()}: {$error->getMessage()}");

                    continue;
                }

                $this->usageStatus?->show($source, $report);
                $title = count($sources) > 1 || $report->plan === null ? $source->titleFor() : null;
                $this->sayThemed(static fn (): string => UsageView::text($report, Themes::theme(), $title));
            }
        });
    }

    /**
     * A note in the transcript that picks its own colours: upstream's
     * `chatContainer.addChild(new ThemedText(...))`, which several of its commands write inline.
     *
     * A builder rather than a string, so the line follows a theme change; see `ThemedText` for what
     * the builder may read.
     *
     * @param Closure(): string $build
     */
    private function sayThemed(Closure $build): void
    {
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new ThemedText($build, 1, 0));
        $this->tui->requestRender();
    }

    /**
     * Something went wrong, in red and labelled — upstream's `showError()`.
     *
     * The label is part of the message rather than a colour on its own, because a red
     * line in a transcript that is already full of colour is not a signal. Every error
     * this mode shows goes through here, so none of them has to be recognised by its
     * colour alone.
     */
    private function sayError(string $message): void
    {
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('error', "Error: {$message}"), $this->outputPad, 0));
        $this->tui->requestRender();
    }

    /**
     * A hook that failed, in the transcript.
     *
     * A warning and not an error, because the turn carried on: the one failure that does
     * stop something is a `tool_call` hook, and that one reaches the model as a blocked
     * tool and is drawn as the tool's own error.
     */
    private function sayExtensionError(ExtensionError $error): void
    {
        $this->sayWarning('extension ' . $error->toText());
    }

    /** Not an error, but not what was asked for either — upstream's `showWarning()`. */
    private function sayWarning(string $message): void
    {
        $this->chat->addChild(new Spacer(1));
        $this->chat->addChild(new ThemedText(static fn (): string => Themes::theme()->fg('warning', "Warning: {$message}"), 1, 0));
        $this->tui->requestRender();
    }

    /**
     * Upstream c8c456c8: a session opened on a model that is gone or has no key falls back to
     * another one, and says so — "Could not restore model x/y. Using a/b" — rather than silently.
     */
    private function sayModelFallback(): void
    {
        $fallback = $this->session->takeModelFallback();

        if ($fallback !== null) {
            $this->sayWarning($fallback);
        }
    }

    /**
     * The words in a message, whoever said them.
     *
     * Any message with `content` on it: an assistant's thinking and tool calls are in
     * there too, and neither is what a transcript line or a list entry is showing.
     */
    private static function textOf(mixed $message): string
    {
        $text = '';

        foreach ($message->content ?? [] as $block) {
            if ($block instanceof TextContent) {
                $text .= $block->text;
            }
        }

        return $text;
    }
}

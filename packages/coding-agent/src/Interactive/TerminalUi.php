<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Closure;
use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\Async\Loop;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Extensions\WidgetStore;
use Pig\CodingAgent\Extensions\WorkspaceHost;
use Pig\CodingAgent\Keybindings;
use Pig\CodingAgent\Theme\Theme;
use Pig\CodingAgent\Theme\Themes;
use Pig\Tui\Components\Editor;
use Pig\Tui\Components\Input;
use Pig\Tui\Components\SelectItem;
use Pig\Tui\Components\SelectList;
use Pig\Tui\Components\Spacer;
use Pig\Tui\Components\Text;
use Pig\Tui\Component;
use Pig\Tui\Container;
use Pig\Tui\OverlayHandle;
use Pig\Tui\OverlayOptions;
use Pig\Tui\TUI;
use LogicException;
use Pig\Tui\TuiError;

/**
 * `ExtensionUi`, drawn in the terminal.
 *
 * Upstream builds this as an object literal closing over the interactive mode's
 * internals. Here it takes them: the screen to focus, the two containers it draws into (the
 * transcript, and the overlay that every focused component shares), the editor it can read
 * and write. Colours come from the global theme (`Themes::theme()`), read when each thing is drawn,
 * so a dialog opened after a theme change is drawn in the new one.
 *
 * **How blocking works.** A hook's handler runs inside the agent's fiber. `select()`
 * draws a list, gives it focus, and awaits a `Deferred`; the fiber suspends there and the
 * loop carries on serving the terminal. The keystroke that chooses an item completes the
 * deferred, the fiber resumes, and the handler gets its answer as an ordinary return
 * value. Nothing about the call site has to know any of that happened.
 *
 * **What is guarded against.** Two things, the first of which parks a turn forever:
 *
 * - Every dialog can be escaped. `SelectList` always could; `Input` was given a cancel
 *   handler for this, and the multi-line one gets escape through `CustomEditor` — because an
 *   un-escapable prompt in front of a suspended fiber is a session that has to be killed.
 * - Inline dialogs stack rather than losing the earlier question. A host picker occupying
 *   the inline container still refuses another inline dialog (`canAsk()`), so it is not erased.
 *   Extension overlays use TUI's separate overlay stack and its existing focus restoration.
 */
final class TerminalUi implements ExtensionUi, WorkspaceHost
{
    /** @var array<int, array{handler: Closure, unsubscribe: Closure(): void}> upstream's `extensionTerminalInputSubscriptions` */
    private array $terminalInputSubscriptions = [];

    /**
     * The dialogs this object has open, the visible one last — upstream's `extensionDialogs`
     * (#11166): "Dialogs form a stack: a new dialog hides the visible one, and closing the visible
     * dialog shows the previous one again. Every dialog stays answerable, so no dialog promise is
     * left pending, and dialogs opened from inside another dialog (for example a confirm from a
     * custom component) work." pig used to refuse a second one instead, which lost the question.
     *
     * @var list<array{component: object, nodes: list<object>, blocked: ?BlockedStatus}>
     */
    private array $dialogs = [];

    /** @var array<int, array{handle:OverlayHandle,blocked:?BlockedStatus,cancel:Closure}> */
    private array $customOverlays = [];

    /**
     * Whether there is room to ask something — and a word about it when there is not.
     *
     * A dialog of this object's own is no obstacle: the new one goes on top of it (`$dialogs`).
     * **Anything else in the overlay is**: a picker or `/settings` is in the same container a
     * dialog goes into, so opening one on top used to clear it — the person lost the screen they
     * were on, silently, because a tool call happened to reach this.
     *
     * Refusing is what the callers already expect. `confirm()` answers false, which is a
     * deny; `select()`, `input()`, `editor()` and `custom()` answer null, which is what
     * escape answers. So a refusal travels as an answer somebody could have given, and the
     * turn is never parked. It is **said**, because a tool that was quietly denied is a tool
     * that looks broken.
     */
    private function canAsk(): bool
    {
        if ($this->dialogs === [] && $this->overlay->children() !== []) {
            $this->notify(
                'Something is open on screen, so that question was not asked. Close it and it can be asked again.',
                'warning',
            );

            return false;
        }

        return true;
    }

    /**
     * @param Closure(string): ?string|null $externalEditor `$VISUAL` on some text, for Ctrl+G
     *        inside the dialog; null when the host cannot hand the terminal over
     */
    private readonly WidgetStore $widgets;

    /** A widget drawn as the transcript's last entry — it scrolls with the conversation. */
    private Container $widgetsTranscript;

    public function __construct(
        private readonly TUI $tui,
        private readonly Container $chat,
        private readonly Container $overlay,
        /** @var Closure(): CustomEditor the prompt as it stands — an extension may replace it */
        private readonly Closure $editor,
        private readonly FooterComponent $footer,
        private readonly ?Closure $externalEditor = null,
        private readonly Keybindings $keybindings = new Keybindings(),
        private readonly ?Container $widgetsAbove = null,
        private readonly ?Container $widgetsBelow = null,
        private readonly ?Container $customHeader = null,
        private readonly ?Container $customFooter = null,
        private readonly ?Closure $onWorkingMessage = null,
        private readonly ?Closure $onWorkingVisible = null,
        /** @var (Closure(?array): void)|null upstream's `setWorkingIndicator()` on the mode */
        private readonly ?Closure $onWorkingIndicator = null,
        private readonly ?Closure $onHiddenThinkingLabel = null,
        private readonly ?Closure $getToolsExpanded = null,
        private readonly ?Closure $setToolsExpanded = null,
        private readonly ?Closure $setTheme = null,
        /** @var (Closure(?BlockedStatus): void)|null told what a dialog waits for, and `null` when it closes */
        private readonly ?Closure $onBlocked = null,
        /** @var (Closure(Closure): void)|null upstream's `addAutocompleteProvider()` on the mode */
        private readonly ?Closure $addAutocompleteProvider = null,
        /** @var (Closure(?Closure): void)|null upstream's `setCustomEditorComponent()` on the mode */
        private readonly ?Closure $setEditorComponent = null,
        /** @var (Closure(): ?Closure)|null the factory the mode has in use */
        private readonly ?Closure $getEditorComponent = null,
    ) {
        $this->widgetsTranscript = new Container();
        $this->widgets = new WidgetStore();
    }

    private function prompt(): CustomEditor
    {
        return ($this->editor)();
    }

    #[\Override]
    public function select(string $title, array $options, array $opts = []): ?string
    {
        // The empty check first: a hook offering nothing to choose from is its own mistake
        // and does not need a line about the screen being busy.
        if ($options === [] || !$this->canAsk()) {
            return null;
        }

        $items = array_map(static fn (string $option): SelectItem => new SelectItem($option), $options);

        return $this->ask($title, new SelectList($items, 8, Themes::getSelectListTheme()), ProgramStatusReporter::dialogBlockedStatus($opts['blockedKind'] ?? 'question', $title), $opts['timeout'] ?? null, $opts['signal'] ?? null);
    }

    /**
     * Yes or no, as a two-item list.
     *
     * A list rather than a "type y" prompt because the answer is a choice from two, and
     * because escape then means the same thing here as everywhere else.
     */
    #[\Override]
    public function confirm(string $title, string $message, array $opts = []): bool
    {
        if (!$this->canAsk()) {
            return false;
        }

        // Yes first, as upstream's `showExtensionConfirm()` has it (`["Yes", "No"]`): a confirm is
        // mostly answered yes, so Enter alone does that. Escape is still the no, so the safe
        // direction has not moved — it is one key further from the cursor.
        $items = [new SelectItem('yes', 'Yes'), new SelectItem('no', 'No')];
        $list = new SelectList($items, 2, Themes::getSelectListTheme());

        return $this->ask(
            trim($message) === '' ? $title : $title . ' — ' . $message,
            $list,
            ProgramStatusReporter::dialogBlockedStatus($opts['blockedKind'] ?? 'permission', $title),
            $opts['timeout'] ?? null,
            $opts['signal'] ?? null,
        ) === 'yes';
    }

    #[\Override]
    public function input(string $title, string $placeholder = '', array $opts = []): ?string
    {
        $signal = $opts['signal'] ?? null;
        $timeout = $opts['timeout'] ?? null;
        $blockedKind = $opts['blockedKind'] ?? null;
        if (!$this->canAsk() || $signal?->aborted() === true) {
            return null;
        }

        $answer = new Deferred();
        $field = new Input();

        $cancel = function () use ($answer, $field): void {
            if (!$answer->isComplete()) {
                $this->close($field);
                $answer->complete(null);
            }
        };
        [$heading, $stopCountdown] = $this->countdown($title . ($placeholder === '' ? '' : " ({$placeholder})"), $timeout, $cancel);

        $field->setSubmitHandler(function (string $value) use ($answer, $field): void {
            $this->close($field);
            $answer->complete($value);
        });

        $field->setCancelHandler($cancel);

        // Something else answered first: the dialog goes the way escape would take it.
        $listener = $signal?->onAbort($cancel);

        $this->open(
            $heading,
            $field,
            'enter to submit, esc to cancel',
            ProgramStatusReporter::dialogBlockedStatus($blockedKind ?? 'question', $title),
        );

        try {
            $value = $answer->future->await();
        } finally {
            $stopCountdown();

            if ($signal !== null && $listener !== null) {
                $signal->removeListener($listener);
            }
        }

        return is_string($value) ? $value : null;
    }

    /**
     * A multi-line editor as a dialog.
     *
     * A `CustomEditor` rather than a bare `Editor`, which is what gets escape and Ctrl+G:
     * the bare component treats both as text, and the wrapper is exactly the piece that
     * turns them into named keys — the same piece the prompt uses, so the keys mean the
     * same thing in both places.
     */
    #[\Override]
    public function editor(string $title, string $prefill = ''): ?string
    {
        if (!$this->canAsk()) {
            return null;
        }

        $answer = new Deferred();
        $field = new CustomEditor(new Editor(Themes::getEditorTheme()), $this->keybindings);
        $field->setText($prefill);

        $field->setSubmitHandler(function (string $value) use ($answer, $field): void {
            $this->close($field);
            $answer->complete($value);
        });

        // Actions, not keys: the hook's editor answers to the same bindings as the prompt.
        $field->on('app.interrupt', function () use ($answer, $field): void {
            $this->close($field);
            $answer->complete(null);
        });

        // Ctrl+G hands the text to `$VISUAL` and puts back whatever comes out. The dialog
        // stays open and stays focused, because the person is still answering the question.
        //
        // In a fiber of its own: this handler runs inside the loop's input callback, and the
        // hand-off suspends while the editor is open — which from here would suspend the
        // loop that called it. The dialog's own fiber is parked on the deferred below and
        // cannot be borrowed for this.
        $field->on('app.editor.external', function () use ($field): void {
            Async::spawn(function () use ($field): void {
                $edited = $this->externalEditor === null ? null : ($this->externalEditor)($field->text());

                if ($edited !== null) {
                    $field->setText($edited);
                }

                // Forced: the editor drew over the whole screen, so there is no previous
                // frame to diff against.
                $this->tui->setFocus($field);
                $this->tui->requestRender(true);
            });
        });

        // Ctrl+G is named only when there is somewhere to hand the text to, which is upstream's
        // rule for the same hint: a key in the list that does nothing is worse than a key missing
        // from it.
        $this->open(
            $title,
            $field,
            'enter to finish, shift+enter for a line, esc to cancel'
            . ($this->externalEditor === null ? '' : ', ' . $this->keybindings->label('app.editor.external') . ' for $VISUAL'),
            new BlockedStatus('question', $title),
        );

        $value = $answer->future->await();

        return is_string($value) ? $value : null;
    }

    /**
     * Show whatever a hook built, and wait for it to say it is done.
     *
     * `done()` is idempotent and always closes: a component that calls it twice — a select
     * handler and a cancel handler both firing on the same key, say — resolves once rather
     * than throwing into the middle of a turn.
     *
     * What cannot be guarded from here is a component that never calls it and does not
     * handle escape. It has the keys, and nothing else can take them back. See the note on
     * `ExtensionUi::custom()`.
     */
    #[\Override]
    public function custom(Closure $factory, array $options = []): mixed
    {
        $overlay = $options['overlay'] ?? false;
        $blocked = $options['blocked'] ?? null;
        $overlayOptions = $options['overlayOptions'] ?? null;
        $onHandle = $options['onHandle'] ?? null;
        if (!is_bool($overlay) || ($blocked !== null && !$blocked instanceof BlockedStatus)
            || ($overlayOptions !== null && !$overlayOptions instanceof OverlayOptions && !is_callable($overlayOptions))
            || ($onHandle !== null && !is_callable($onHandle))) {
            throw new TuiError('Invalid custom dialog options.');
        }
        if (!$overlay && !$this->canAsk()) {
            return null;
        }

        $answer = new Deferred();
        $component = null;
        $handle = null;
        $opened = false;
        $cleaned = false;
        $cleanup = function () use (&$component, &$handle, &$opened, &$cleaned): void {
            if ($cleaned || $component === null) {
                return;
            }
            $cleaned = true;
            if ($handle !== null) {
                unset($this->customOverlays[spl_object_id($handle)]);
                $handle->hide();
                $this->reportBlocked();
            } elseif ($opened) {
                $this->close($component);
            }
            if (is_callable([$component, 'dispose'])) {
                try {
                    $component->dispose();
                } catch (\Throwable $error) {
                    $this->notify('Custom component cleanup failed: ' . $error->getMessage(), 'warning');
                }
            }
        };
        $done = static function (mixed $result = null) use ($answer, &$opened, $cleanup): void {
            if (!$answer->isComplete()) {
                $answer->complete($result);
                if ($opened) {
                    $cleanup();
                }
            }
        };

        try {
            $built = $factory($this->tui, $this->theme(), $this->keybindings, $done);
            if (!$built instanceof Component) {
                throw new TuiError('A custom dialog must return a component, got ' . get_debug_type($built));
            }
            $component = $built;
            if (!$answer->isComplete()) {
                if ($overlay) {
                    $resolved = is_callable($overlayOptions) ? $overlayOptions() : $overlayOptions;
                    if ($resolved !== null && !$resolved instanceof OverlayOptions) {
                        throw new TuiError('Custom overlay options must resolve to OverlayOptions.');
                    }
                    $handle = $this->tui->showOverlay($component, $resolved);
                    $opened = true;
                    $this->customOverlays[spl_object_id($handle)] = ['handle' => $handle, 'blocked' => $blocked, 'cancel' => $done];
                    $this->reportBlocked();
                    if ($onHandle !== null) {
                        $onHandle($handle);
                    }
                } else {
                    $this->open('', $component, blocked: $blocked);
                    $opened = true;
                }
            }
            return $answer->future->await();
        } finally {
            $cleanup();
        }
    }

    /** Close overlays belonging to an extension runtime before replacing it. @internal */
    public function withdrawCustomOverlays(): void
    {
        foreach (array_values($this->customOverlays) as $overlay) {
            ($overlay['cancel'])(null);
        }
    }

    #[\Override]
    public function notify(string $message, string $level = 'info'): void
    {
        [$colour, $prefix] = match ($level) {
            'error' => ['error', 'Error: '],
            'warning' => ['warning', 'Warning: '],
            default => ['dim', ''],
        };

        $this->chat->addChild(new Spacer(1));
        // Upstream's `showExtensionNotify()` goes to `showError()`/`showWarning()`/`showStatus()`, each a `ThemedText`.
        $this->chat->addChild(new ThemedText(static fn (): string => Themes::theme()->fg($colour, $prefix . $message), 1, 0));
        $this->tui->requestRender();
    }

    #[\Override]
    public function setStatus(string $key, ?string $text): void
    {
        $this->footer->setStatus($key, $text);
        $this->tui->requestRender();
    }

    #[\Override]
    public function setEditorText(string $text): void
    {
        $this->prompt()->setText($text);
        $this->tui->requestRender();
    }

    #[\Override]
    public function getEditorText(): string
    {
        return $this->prompt()->expandedText();
    }

    #[\Override]
    public function theme(): Theme
    {
        return Themes::theme();
    }

    #[\Override]
    public function pasteToEditor(string $text): void
    {
        $this->prompt()->insertAtCursor($text);
        $this->tui->requestRender();
    }

    /**
     * A desktop notification from this machine — `osascript` on macOS, `notify-send` where there is
     * one — or, over SSH or with neither, the terminal's own (OSC 777, which Ghostty, iTerm2 and
     * WezTerm turn into one) and a bell. Over SSH a notifier would show it on the server.
     *
     * The notifier is started through `sh -c '… &'`, so it is not waited for: `osascript` takes a
     * moment, and the screen does not stop for it.
     */
    #[\Override]
    public function systemNotify(string $title, string $body = ''): void
    {
        $command = match (true) {
            getenv('SSH_CONNECTION') !== false || getenv('SSH_TTY') !== false => null,
            PHP_OS_FAMILY === 'Darwin' => ['osascript', '-e', sprintf(
                'display notification "%s" with title "%s" sound name "default"',
                addcslashes($body, '"\\'),
                addcslashes($title, '"\\'),
            )],
            PHP_OS_FAMILY === 'Linux' && self::onPath('notify-send') => ['notify-send', '-a', 'pig', $title, $body],
            default => null,
        };

        if ($command !== null) {
            // A notifier that cannot start warns and answers false; then the terminal says it.
            set_error_handler(static fn (): bool => true);
            try {
                $process = proc_open(
                    ['/bin/sh', '-c', '"$@" >/dev/null 2>&1 &', 'sh', ...$command],
                    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                    $pipes,
                );
            } finally {
                restore_error_handler();
            }

            if (is_resource($process)) {
                proc_close($process);

                return;
            }
        }

        // `;` separates OSC 777's fields and a control character would end the sequence early.
        $clean = static fn (string $text): string => (string) preg_replace('/[\x00-\x1f\x7f;]/', ' ', $text);
        $this->tui->terminal->write("\033]777;notify;{$clean($title)};{$clean($body)}\007\007");
    }

    private static function onPath(string $name): bool
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_executable("{$dir}/{$name}")) {
                return true;
            }
        }

        return false;
    }

    #[\Override]
    public function setTitle(string $title): void
    {
        $this->tui->terminal->write("\033]0;" . \Pig\Tui\Width::replaceControlCharacters($title) . "\007");
    }

    #[\Override]
    public function setWorkingMessage(?string $message = null): void
    {
        if ($this->onWorkingMessage !== null) {
            ($this->onWorkingMessage)($message);
        }
    }

    #[\Override]
    public function setWorkingVisible(bool $visible): void
    {
        if ($this->onWorkingVisible !== null) {
            ($this->onWorkingVisible)($visible);
        }
    }

    #[\Override]
    public function setWorkingIndicator(?array $options = null): void
    {
        if ($this->onWorkingIndicator !== null) {
            ($this->onWorkingIndicator)($options);
        }
    }

    #[\Override]
    public function setHiddenThinkingLabel(?string $label = null): void
    {
        if ($this->onHiddenThinkingLabel !== null) {
            ($this->onHiddenThinkingLabel)($label);
        }
    }

    #[\Override]
    public function getToolsExpanded(): bool
    {
        return $this->getToolsExpanded !== null ? ($this->getToolsExpanded)() : false;
    }

    #[\Override]
    public function setToolsExpanded(bool $expanded): void
    {
        if ($this->setToolsExpanded !== null) {
            ($this->setToolsExpanded)($expanded);
        }
    }

    #[\Override]
    public function setWidget(string $key, array|Closure|null $content, array $options = []): void
    {
        $previous = $this->widgets->all()[$key] ?? null;
        $widget = $this->widgets->set($key, $content, $options);
        // Workspace updates should not reconstruct unrelated terminal component factories.
        if (($previous !== null && $previous['placement'] !== 'workspace')
            || ($content !== null && $widget['placement'] !== 'workspace')) {
            $this->rebuildWidgets();
        }
        $this->tui->requestRender();
    }

    public function workspaceView(
        bool $open = true,
        int $width = WorkspaceView::DEFAULT_WIDTH,
        ?Closure $remember = null,
        ?Closure $toggleHint = null,
    ): WorkspaceView {
        return new WorkspaceView($this->widgets, $open, $width, $remember, $toggleHint);
    }

    public function clearWorkspace(): void
    {
        foreach (array_keys($this->widgets->all('workspace')) as $key) {
            $this->widgets->set((string) $key, null);
        }
        $this->tui->requestRender();
    }

    public function clearWidgets(): void
    {
        $this->widgets->clear();
        $this->rebuildWidgets();
        $this->tui->requestRender();
    }

    private function rebuildWidgets(): void
    {
        $this->widgetsAbove?->clear();
        $this->widgetsBelow?->clear();

        $this->widgetsTranscript->clear();

        foreach ($this->widgets->all() as $widget) {
            $target = match ($widget['placement']) {
                'workspace' => null,
                'below' => $this->widgetsBelow,
                'transcript' => $this->widgetsTranscript,
                default => $this->widgetsAbove,
            };

            if ($target === null) {
                continue;
            }

            $content = $widget['content'];
            if (is_array($content)) {
                $target->addChild(new Text(implode("\n", $content), 0, 0));
            } elseif ($content instanceof Closure) {
                $comp = $content($this->tui, $this->theme());
                if ($comp instanceof Component) {
                    $target->addChild($comp);
                }
            }
        }

        // The transcript's own widget is its last entry, so everything said meanwhile scrolls
        // above it — `removeChild()` first, because entries are appended after it.
        $this->chat->removeChild($this->widgetsTranscript);

        if ($this->widgetsTranscript->children() !== []) {
            $this->chat->addChild($this->widgetsTranscript);
        }
    }

    #[\Override]
    public function setHeader(?Closure $factory): void
    {
        $this->customHeader?->clear();
        if ($factory !== null) {
            $comp = $factory($this->tui, $this->theme());
            if ($comp instanceof Component) {
                $this->customHeader?->addChild($comp);
            }
        }
        $this->tui->requestRender();
    }

    #[\Override]
    public function setFooter(?Closure $factory): void
    {
        $this->customFooter?->clear();
        if ($factory !== null) {
            $comp = $factory($this->tui, $this->theme(), $this->footer);
            if ($comp instanceof Component) {
                $this->customFooter?->addChild($comp);
            }
        }
        $this->tui->requestRender();
    }

    #[\Override]
    public function getAllThemes(): array
    {
        return Themes::getAvailableThemesWithPaths();
    }

    #[\Override]
    public function getTheme(string $name): ?Theme
    {
        return Themes::getThemeByName($name);
    }

    #[\Override]
    public function setTheme(string|Theme $theme): array
    {
        if ($this->setTheme === null) {
            throw new LogicException('TerminalUi was built without a setTheme handler');
        }

        return ($this->setTheme)($theme);
    }

    #[\Override]
    public function onTerminalInput(callable $handler): Closure
    {
        $listener = Closure::fromCallable($handler);
        $id = spl_object_id($listener);
        $this->terminalInputSubscriptions[$id] = [
            'handler' => $listener,
            'unsubscribe' => $this->tui->addInputListener($listener),
        ];

        return function () use ($id): void {
            $subscription = $this->terminalInputSubscriptions[$id] ?? null;
            if ($subscription === null) {
                return;
            }
            unset($this->terminalInputSubscriptions[$id]);
            ($subscription['unsubscribe'])();
        };
    }

    /**
     * Upstream's `rebindExtensionTerminalInputListeners()`: after `switchTuiMode()` the listeners
     * extensions added belong to the renderer that was replaced, so each is added to the new one.
     */
    public function rebindTerminalInputListeners(): void
    {
        foreach ($this->terminalInputSubscriptions as $id => $subscription) {
            ($subscription['unsubscribe'])();
            $this->terminalInputSubscriptions[$id]['unsubscribe'] = $this->tui->addInputListener($subscription['handler']);
        }
    }

    /**
     * Show a list under a title and wait for the answer.
     *
     * @return string|null the chosen value, or null on escape
     */
    private function ask(string $title, SelectList $list, ?BlockedStatus $blocked = null, ?int $timeout = null, ?\Pig\Async\AbortSignal $signal = null): ?string
    {
        if ($signal?->aborted() === true) {
            return null;
        }
        $answer = new Deferred();

        $cancel = function () use ($answer, $list): void {
            if (!$answer->isComplete()) {
                $this->close($list);
                $answer->complete(null);
            }
        };
        [$heading, $stopCountdown] = $this->countdown($title, $timeout, $cancel);

        $list->setSelectHandler(function (SelectItem $item) use ($answer, $list): void {
            $this->close($list);
            $answer->complete($item->value);
        });

        $list->setCancelHandler($cancel);
        $listener = $signal?->onAbort($cancel);

        $this->open($heading, $list, 'enter to choose, esc to cancel', $blocked ?? new BlockedStatus('question', $title));

        try {
            $value = $answer->future->await();
        } finally {
            $stopCountdown();
            if ($signal !== null && $listener !== null) {
                $signal->removeListener($listener);
            }
        }

        return is_string($value) ? $value : null;
    }

    /**
     * Upstream's `CountdownTimer` on a dialog with a `timeout`: the title says `(Ns)`, one second
     * fewer each second, and at nought the dialog is cancelled as escape would cancel it.
     *
     * The seconds are `ceil(timeout / 1000)`, as upstream rounds them. No timeout, or 0, is no
     * countdown: the plain title and a stop that does nothing.
     *
     * @param Closure(): void $expire
     * @return array{0: string|Closure(): string, 1: Closure(): void} the title to draw, and what
     *         stops the clock once the dialog is answered some other way
     */
    private function countdown(string $title, ?int $timeout, Closure $expire): array
    {
        if ($timeout === null || $timeout <= 0) {
            return [$title, static fn () => null];
        }

        $remaining = (int) ceil($timeout / 1000);
        $timer = null;

        $tick = function () use (&$tick, &$remaining, &$timer, $expire): void {
            $timer = null;
            $remaining--;
            $this->tui->requestRender();

            if ($remaining <= 0) {
                $expire();

                return;
            }

            $timer = Loop::get()->delay(1.0, $tick);
        };

        $timer = Loop::get()->delay(1.0, $tick);

        return [
            static function () use ($title, &$remaining): string {
                return "{$title} ({$remaining}s)";
            },
            static function () use (&$timer): void {
                if ($timer !== null) {
                    Loop::get()->cancel($timer);
                    $timer = null;
                }
            },
        ];
    }

    /**
     * Put $component in the overlay, with the title above it and the keys below, and give it the
     * keys themselves.
     *
     * **The hint is not decoration.** A hook's dialog is in front of a *parked turn*, so the line
     * saying escape works is the one that matters — without it the only way out of a dialog is to
     * guess, and guessing wrong on a screen that is holding a turn is how a session gets killed.
     * Upstream's three components each carry their own; here they are one line in one place,
     * because there is one place that opens all four. `custom()` passes none: a hook that drew its
     * own component knows its own keys, and pig does not.
     *
     * `$blocked` is what the terminal is told the dialog waits for (OSC 7501). `custom()` passes
     * what its caller gave, and none unless asked, as upstream: it also hosts loaders that ask nothing.
     */
    /** @param string|Closure(): string $title a closure for one that changes — a countdown */
    private function open(string|Closure $title, object $component, string $hint = '', ?BlockedStatus $blocked = null): void
    {
        $nodes = [new Spacer(1)];

        // An empty title draws nothing rather than a blank line: `custom()` has none, and
        // a hook that wanted one drew it itself.
        if ($title !== '') {
            // Half the screen at most, so what is being chosen from is never pushed off it.
            $nodes[] = new DialogTitle(
                static fn (): string => Themes::theme()->fg('muted', $title instanceof Closure ? $title() : $title),
                fn (): int => intdiv($this->tui->terminal->rows(), 2),
            );
        }

        $nodes[] = $component;

        if ($hint !== '') {
            $nodes[] = new ThemedText(static fn (): string => Themes::theme()->fg('dim', $hint), 1, 0);
        }

        // Upstream's `pushExtensionDialog()`: on top of whatever dialog is showing.
        $this->dialogs[] = ['component' => $component, 'nodes' => $nodes, 'blocked' => $blocked];
        $this->showTopDialog();
    }

    /**
     * Upstream's `removeExtensionDialog()`: take $component's dialog down — if it was the visible one,
     * the one under it comes back, or the prompt gets the keys.
     */
    private function close(object $component): void
    {
        foreach ($this->dialogs as $index => $dialog) {
            if ($dialog['component'] !== $component) {
                continue;
            }

            array_splice($this->dialogs, $index, 1);

            if ($index === count($this->dialogs)) {
                $this->showTopDialog();
            }

            return;
        }
    }

    /** Whether a dialog of this object's is open — upstream's `extensionDialogs.length > 0`. */
    public function hasOpenDialogs(): bool
    {
        if ($this->dialogs !== []) {
            return true;
        }
        foreach ($this->customOverlays as $overlay) {
            if ($overlay['handle']->isFocused()) {
                return true;
            }
        }
        return false;
    }

    /** Upstream's `showTopExtensionDialog()`. */
    private function showTopDialog(): void
    {
        $top = $this->dialogs === [] ? null : $this->dialogs[count($this->dialogs) - 1];
        $this->overlay->clear();

        foreach ($top['nodes'] ?? [] as $node) {
            $this->overlay->addChild($node);
        }

        $this->tui->setFocus($top['component'] ?? $this->prompt());

        $this->reportBlocked();
        $this->tui->requestRender();
    }

    private function reportBlocked(): void
    {
        if ($this->onBlocked === null) {
            return;
        }
        $top = $this->dialogs === [] ? null : $this->dialogs[count($this->dialogs) - 1];
        $blocked = $top['blocked'] ?? null;
        if ($blocked === null) {
            // An extension overlay stays blocked until done, including while setHidden() is used.
            foreach (array_reverse($this->customOverlays) as $overlay) {
                if ($overlay['blocked'] !== null) {
                    $blocked = $overlay['blocked'];
                    break;
                }
            }
        }
        ($this->onBlocked)($blocked);
    }

    #[\Override]
    public function addAutocompleteProvider(Closure $factory): void
    {
        if ($this->addAutocompleteProvider !== null) {
            ($this->addAutocompleteProvider)($factory);
        }
    }

    #[\Override]
    public function setEditorComponent(?Closure $factory): void
    {
        if ($this->setEditorComponent !== null) {
            ($this->setEditorComponent)($factory);
        }
    }

    #[\Override]
    public function getEditorComponent(): ?Closure
    {
        return $this->getEditorComponent === null ? null : ($this->getEditorComponent)();
    }
}

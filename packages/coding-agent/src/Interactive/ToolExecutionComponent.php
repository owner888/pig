<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Closure;
use Pig\Agent\AgentError;
use Pig\Agent\AgentToolResult;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\Ai\Utils\Utf8;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Extensions\ToolRenderContext;
use Pig\CodingAgent\Extensions\ToolRenderResultOptions;
use Pig\CodingAgent\Theme\CodeHighlighter;
use Pig\CodingAgent\Theme\Highlight;
use Pig\CodingAgent\Theme\Themes;
use Pig\CodingAgent\Tools\EditDiff;
use Pig\CodingAgent\ToolPresentation;
use Pig\CodingAgent\Tools\Shell;
use Pig\Tui\Ansi;
use Pig\Tui\Component;
use Pig\Tui\Components\Box;
use Pig\Tui\Components\Image;
use Pig\Tui\Components\ImageOptions;
use Pig\Tui\Components\ImageTheme;
use Pig\Tui\Components\Spacer;
use Pig\Tui\Components\Text;
use Pig\Tui\Container;
use Pig\Tui\Images\TerminalImage;
use Pig\Tui\ProgressBar;
use Pig\Tui\Style;
use Throwable;

/**
 * One tool call and what came back, redrawn as both arrive.
 *
 * The background carries the state — pending, then green or red — because that is the
 * one thing someone scrolling wants to see without reading anything. Each tool gets a
 * heading naming what it did to what, and output cut to a few lines unless expanded,
 * since a thousand-line read would bury the conversation it belongs to.
 *
 * An image in the result is drawn rather than named, on terminals that can draw one —
 * `pig/tui`'s `Image` falls back to a label by itself elsewhere, so there is nothing to
 * decide here. It sits under the text, because the text is what says which image it is.
 *
 * A custom tool may draw its own heading and its own result, and then none of the
 * formatting below applies to it — a tool whose result is a table is not served by a tool
 * view built for files and commands. A renderer that throws falls back to the default view
 * *and says so once*, because a picture that silently turns into plain text is a bug nobody
 * reports.
 *
 * Ported from upstream's `components/tool-execution.ts`.
 */
final class ToolExecutionComponent extends Container
{
    /** How much of a file to show before it is expanded. */
    private const int FILE_LINES = 10;

    /** Upstream's `WRITE_PARTIAL_FULL_HIGHLIGHT_LINES`. */
    private const int WRITE_PREFIX_LINES = 50;

    /** A listing is scanned, not read, so more of it fits usefully. */
    private const int LIST_LINES = 20;

    private const int MATCH_LINES = 15;

    /** Upstream's `FALLBACK_PREVIEW_LINES`, for a tool with no display of its own. */
    private const int FALLBACK_LINES = 10;

    /**
     * A command says what happened at the end, so only the end is kept.
     *
     * Upstream's `tool-execution.ts` `BASH_PREVIEW_LINES`, for a command the *model* ran. One
     * typed with `!` is `BashExecutionComponent`, with upstream's own twenty.
     */
    private const int BASH_LINES = 5;

    /** Tabs are three spaces here: a diff or a listing is narrow enough already. */
    private const string TAB = '   ';

    private readonly Box $box;

    private readonly Text $body;

    private readonly BashOutputComponent $bash;

    /** Pictures from the result, under the text. Empty for every tool that returns none. */
    private readonly Container $images;

    private ?AgentToolResult $result = null;

    private bool $failed = false;

    private bool $partial = true;

    private bool $expanded = false;

    /** One complaint per call, however many times a broken renderer is asked. */
    private bool $reported = false;

    /**
     * The path and edits the preview was computed for, or null before there is one.
     *
     * Compared rather than a flag, because `setArgsComplete()` can be called again for the
     * same call and the file read is not free — upstream keys the same cache on a
     * `JSON.stringify` of them.
     *
     * @var array{0: string, 1: list<array{oldText: string, newText: string}>}|null
     */
    private ?array $previewOf = null;

    private string $previewDiff = '';

    private ?int $previewLine = null;

    private ?string $previewError = null;

    private ?float $endedAt = null;

    /** Upstream's `result.durationMs`: the recorded execution time of a final result, when it has one. */
    private ?int $durationMs = null;

    /**
     * Upstream's write row `highlighter`: a streamed call highlights its first lines on every
     * delta, which stop changing once the file is longer, and a complete call the whole file on
     * every update and expand toggle, so the row reuses its last highlighting.
     */
    private ?CodeHighlighter $writeHighlighter = null;

    /**
     * Upstream's `WriteHighlightCache`: a write call's content highlighted line by line while it
     * still streams — each new line on its own, the first `WRITE_PREFIX_LINES` together.
     *
     * @var array{rawPath: string, lang: string, rawContent: string, normalizedLines: list<string>, highlightedLines: list<string>}|null
     */
    private ?array $writeCache = null;

    /** Upstream's `context.argsComplete`: the message holding the call has ended. */
    private bool $argsComplete = false;

    private bool $executionStarted = false;
    private bool $redrawPending = false;
    private readonly string $toolCallId;
    private readonly \stdClass $rendererState;
    private ?Component $callRendererComponent = null;
    private ?Component $resultRendererComponent = null;
    private readonly Container|Box $customShell;

    /**
     * @param array<string, mixed>          $arguments still arriving, so any of them may be missing
     * @param ToolDefinition|null               $custom    the declaration, when this is a tool
     *        somebody wrote — for `renderCall` and `renderResult`
     * @param Closure(string): void|null    $onError   told once when a renderer throws
     * @param int  $bashLines  how much command output to keep unexpanded
     * @param bool $showImages the person's `terminal.showImages`. Off draws the same label a
     *        terminal that cannot draw pictures gets, so the two look alike
     * @param string|null $cwd where the project is, for `setArgsComplete()` to read the file
     *        an edit is about. Null means nobody said, and then there is no preview — which
     *        is what the two `!command` call sites want, since neither is ever an edit
     */
    public function __construct(
        private readonly string $tool,
        private array $arguments,
        private readonly ?ToolDefinition $custom = null,
        private readonly ?Closure $onError = null,
        // Trailing, and they stay trailing: everything before them is passed positionally
        // from three call sites and a test, and a parameter inserted above this line is a
        // handful of silent off-by-ones.
        private readonly int $bashLines = self::BASH_LINES,
        private bool $showImages = true,
        private readonly ?string $cwd = null,
        /** @var array{renderShell?: 'default'|'self', renderCall?: Closure, renderResult?: Closure}|null */
        private readonly ?array $toolRenderers = null,
        private ?float $startedAt = null,
        /** Upstream's `options.outputPad`: the blank column either side of the box. */
        private int $outputPad = 1,
        /** Upstream's `options.imageWidthCells`: how wide a picture is drawn, in cells. */
        private int $imageWidthCells = 60,
        /** `keyText("app.tools.expand")`, for the `ctrl+o to expand` hints. */
        private readonly string $expandKey = 'ctrl+o',
        ?string $toolCallId = null,
        private readonly ?Closure $requestRender = null,
    ) {
        $this->toolCallId = $toolCallId ?? bin2hex(random_bytes(12));
        $this->rendererState = new \stdClass();
        $this->addChild(new Spacer(1));

        $this->box = new Box($outputPad, 1, static fn (string $text): string => Themes::theme()->bg('toolPendingBg', $text));
        $this->body = new Text('', $outputPad, 1, static fn (string $text): string => Themes::theme()->bg('toolPendingBg', $text));
        // Upstream's `formatHint`: `... (N earlier lines, ctrl+o to expand)`.
        $this->bash = new BashOutputComponent(
            $bashLines,
            fn (int $dropped): string => Themes::theme()->fg('muted', "... ({$dropped} earlier lines,")
                . ' ' . $this->keyHint('to expand') . Themes::theme()->fg('muted', ')'),
        );

        // bash is the one tool whose output has to be cut at render width rather than by
        // newlines, so it is the one that needs a box with a component inside it — and a
        // custom tool hands back components too, so it needs the same.
        $this->customShell = $this->usesSelfShell() ? new Container() : $this->box;
        $this->addChild($this->drawsItself() ? $this->customShell : ($this->tool === 'bash' ? $this->box : $this->body));

        $this->images = new Container();
        $this->addChild($this->images);

        $this->draw();
    }

    /** Shared native renderer construction for the transcript and extension-owned tool records. */
    public static function create(
        string $tool,
        array $arguments,
        ?ToolDefinition $custom = null,
        ?ExtensionRunner $runner = null,
        ?Closure $onError = null,
        bool $showImages = true,
        ?string $cwd = null,
        ?float $startedAt = null,
        int $outputPad = 1,
        int $imageWidthCells = 60,
        string $expandKey = 'ctrl+o',
        ?string $toolCallId = null,
        ?Closure $requestRender = null,
    ): self {
        $base = $custom === null ? null : static fn (): array => array_filter([
            'renderShell' => $custom->renderShell,
            'renderCall' => $custom->renderCall,
            'renderResult' => $custom->renderResult,
        ]);
        return new self($tool, $arguments, $custom, $onError,
            showImages: $showImages, cwd: $cwd,
            toolRenderers: $runner?->resolveToolRenderers($tool, $base),
            startedAt: $startedAt, outputPad: $outputPad, imageWidthCells: $imageWidthCells, expandKey: $expandKey,
            toolCallId: $toolCallId, requestRender: $requestRender);
    }

    /** @param array<string, mixed> $arguments */
    public function updateArgs(array $arguments): void
    {
        $this->arguments = $arguments;
        if ($this->drawsItself()) {
            $this->scheduleRedraw();
        } else {
            $this->draw();
        }
    }

    public function markExecutionStarted(): void
    {
        if (!$this->executionStarted) {
            $this->executionStarted = true;
            $this->argsComplete = true;
            $this->draw();
        }
    }

    private function scheduleRedraw(): void
    {
        $this->redrawPending = true;
        if ($this->requestRender !== null) {
            ($this->requestRender)();
        }
    }

    #[\Override]
    public function render(int $width): array
    {
        if ($this->redrawPending) {
            $this->invalidate();
        }
        $lines = parent::render($width);
        return $this->usesSelfShell() && $lines === [''] ? [] : $lines;
    }

    /**
     * The arguments have stopped arriving, so an edit can be shown before it is made.
     *
     * Upstream's `setArgsComplete()`, called once the assistant message has ended — every
     * tool call in it is then whole, and the ones that are edits can be read off the file
     * as it still stands. See `EditDiff::preview()` for what that window is worth.
     *
     * A refusal is kept and drawn in place of the diff, because "Found 3 occurrences" is
     * worth reading before the call runs rather than after it has failed.
     */
    public function setArgsComplete(): void
    {
        if (!$this->argsComplete) {
            $this->argsComplete = true;

            // A streamed write was highlighted line by line; whole, it is highlighted as a file.
            if ($this->tool === 'write' || $this->drawsItself()) {
                $this->draw();
            }
        }

        if ($this->tool !== 'edit' || $this->cwd === null) {
            return;
        }

        $path = $this->arguments['path'] ?? null;
        $edits = ToolPresentation::edits($this->arguments);

        // Either may still be missing: a turn can end on a call whose arguments never
        // finished arriving, and then there is nothing to preview.
        if (!is_string($path) || $edits === null) {
            return;
        }

        if ($this->previewOf === [$path, $edits]) {
            return;
        }

        $this->previewOf = [$path, $edits];

        try {
            [$this->previewDiff, $this->previewLine] = EditDiff::preview($path, $edits, $this->cwd);
            $this->previewError = null;
        } catch (AgentError $problem) {
            $this->previewDiff = '';
            $this->previewLine = null;
            $this->previewError = $problem->getMessage();
        }

        $this->draw();
    }

    /** @param int|null $durationMs the execution time of a final result — the end event's, or the saved message's */
    public function updateResult(AgentToolResult $result, bool $failed = false, bool $partial = false, ?int $durationMs = null): void
    {
        $this->result = $result;
        $this->failed = $failed || $result->isError === true;
        $this->partial = $partial;
        $this->durationMs = $partial ? null : $durationMs;
        if (!$partial || $failed) {
            $this->endedAt ??= microtime(true);
        }
        $this->draw();
    }

    /** What a tool that never finished shows — an abort, or a failed turn. */
    public function fail(string $message): void
    {
        $this->endedAt ??= microtime(true);
        $this->updateResult(new AgentToolResult([new TextContent($message)], isError: true), true);
    }

    /** Redrawn so a theme change reaches the text drawn into it, as upstream's `invalidate()` does. */
    #[\Override]
    public function invalidate(): void
    {
        parent::invalidate();
        $this->draw();
    }

    public function setExpanded(bool $expanded): void
    {
        $this->expanded = $expanded;
        $this->draw();
    }

    /** Upstream's `setOutputPad()`: both shells, since either may be the one on screen. */
    public function setOutputPad(int $outputPad): void
    {
        $this->outputPad = $outputPad;
        $this->box->setPaddingX($outputPad);
        $this->body->setPaddingX($outputPad);
        $this->draw();
    }

    private function draw(): void
    {
        $this->redrawPending = false;
        $this->drawImages();

        $backgroundToken = match (true) {
            $this->partial => 'toolPendingBg',
            $this->failed => 'toolErrorBg',
            default => 'toolSuccessBg',
        };
        $background = static fn (string $text): string => Themes::theme()->bg($backgroundToken, $text);

        if ($this->drawsItself()) {
            $this->box->setBackground($background);
            $this->customShell->clear();
            $this->drawCustom();

            return;
        }

        if ($this->tool === 'bash') {
            $this->box->setBackground($background);
            $this->box->clear();
            $this->drawBash();

            return;
        }

        $this->body->setBackground($background);
        $this->body->setText($this->format());
    }

    /**
     * Rebuild the pictures from the result.
     *
     * Rebuilt rather than added to, because a result arrives more than once while a tool
     * is still running and the same image would otherwise be drawn on every update.
     */
    private function drawImages(): void
    {
        $this->images->clear();

        // Upstream's: a picture is drawn, a blank line above it, only where the terminal can draw
        // one and the person wants it; otherwise its label is a line of the text (`output()`).
        if (!$this->drawsPictures()) {
            return;
        }

        foreach ($this->result?->content ?? [] as $block) {
            if (!$block instanceof ImageContent) {
                continue;
            }

            $this->images->addChild(new Spacer(1));
            $this->images->addChild(new Image(
                $block->data,
                $block->mimeType,
                new ImageTheme(fn (string $text): string => Themes::theme()->fg('toolOutput', $text)),
                new ImageOptions(maxWidthCells: $this->imageWidthCells),
            ));
        }
    }

    /**
     * Draw pictures, or name them.
     *
     * Upstream's `setShowImages`, and it exists for the same reason `setExpanded` does: the
     * setting is changed from `/settings` while a transcript is already on screen, and a
     * transcript that keeps the answer from when it was drawn is a setting that only applies
     * to what happens next.
     */
    public function setShowImages(bool $show): void
    {
        if ($show === $this->showImages) {
            return;
        }

        $this->showImages = $show;
        $this->draw();
    }

    /** Upstream's `setImageWidthCells()`, for the `/settings` row while a transcript is on screen. */
    public function setImageWidthCells(int $width): void
    {
        $width = max(1, $width);

        if ($width === $this->imageWidthCells) {
            return;
        }

        $this->imageWidthCells = $width;
        $this->drawImages();
    }

    private function drawsPictures(): bool
    {
        return $this->showImages && TerminalImage::getCapabilities()->images !== null;
    }

    private function usesSelfShell(): bool
    {
        return ($this->toolRenderers['renderShell'] ?? $this->custom?->renderShell) === 'self';
    }

    /** Whether this tool brought a custom renderer or shell. */
    private function drawsItself(): bool
    {
        return $this->usesSelfShell()
            || ($this->toolRenderers['renderCall'] ?? $this->custom?->renderCall) !== null
            || ($this->toolRenderers['renderResult'] ?? $this->custom?->renderResult) !== null;
    }

    // ---- a tool that draws itself ------------------------------------------------------

    /**
     * The tool's own heading and its own result, each falling back on its own.
     *
     * Two independent halves, as upstream has them: a tool may draw its heading and leave
     * the result to the default text, or the other way round.
     */
    private function drawCustom(): void
    {
        $renderCall = $this->toolRenderers['renderCall'] ?? $this->custom?->renderCall;
        $this->callRendererComponent = $renderCall === null ? null : $this->drawnBy(
            'renderCall',
            fn (): mixed => $renderCall($this->arguments, Themes::theme(), $this->renderContext($this->callRendererComponent)),
        );

        // Upstream's `createCallFallback()`: the name and its arguments.
        $this->customShell->addChild($this->callRendererComponent ?? new Text($this->callWithArgs(), 0, 0));

        if ($this->result === null) {
            return;
        }

        $renderResult = $this->toolRenderers['renderResult'] ?? $this->custom?->renderResult;
        $this->resultRendererComponent = $renderResult === null ? null : $this->drawnBy(
            'renderResult',
            fn (): mixed => $renderResult(
                $this->result,
                new ToolRenderResultOptions($this->expanded, $this->partial),
                Themes::theme(),
                $this->renderContext($this->resultRendererComponent),
            ),
        );

        // Straight under the heading, as upstream adds it: a renderer that wants a gap draws one.
        if ($this->resultRendererComponent !== null) {
            $this->customShell->addChild($this->resultRendererComponent);

            return;
        }

        // No renderer for the result, or one that failed: upstream's `createResultFallback()`.
        $fallback = $this->resultFallback();

        if ($fallback !== '') {
            $this->customShell->addChild(new Text($fallback, 0, 0));
        }
    }

    private function renderContext(?Component $last): ToolRenderContext
    {
        $cwd = $this->cwd ?? getcwd();
        if ($cwd === false) {
            throw new \RuntimeException('Cannot resolve tool renderer working directory.');
        }
        return new ToolRenderContext(
            $this->arguments, $this->toolCallId, $this->scheduleRedraw(...), $last, $this->rendererState,
            $cwd, $this->executionStarted, $this->argsComplete, $this->partial, $this->expanded,
            $this->showImages, $this->failed, $this->durationMs, $this->outputPad, $this->timerText(),
        );
    }

    /**
     * Upstream's `toolTimerText()`: "A final result's recorded duration wins: it is monotonic and
     * survives reloads. The renderer's own clock is the fallback for live progress and for results
     * stored without one."
     */
    private function timerText(): ?string
    {
        if (!$this->partial && $this->durationMs !== null) {
            return 'Took ' . self::formatDuration($this->durationMs / 1000);
        }

        if ($this->startedAt === null) {
            return null;
        }

        return ($this->partial ? 'Elapsed' : 'Took') . ' ' . self::formatDuration(($this->endedAt ?? microtime(true)) - $this->startedAt);
    }

    /**
     * Call one of the tool's renderers, or answer null.
     *
     * Null for three different reasons on purpose — no renderer, a renderer that returned
     * nothing, a renderer that threw — because the caller does the same thing in all three:
     * draw the default. The difference is that the third is reported, once per call, since
     * `draw()` runs again on every update and a broken renderer would otherwise fill the
     * transcript with its own failure.
     *
     * @param Closure(): mixed $call
     */
    private function drawnBy(string $which, Closure $call): ?Component
    {
        try {
            $drawn = $call();
        } catch (Throwable $error) {
            $this->complain("{$which} failed: " . $error::class . ': ' . $error->getMessage());

            return null;
        }

        if ($drawn === null || $drawn instanceof Component) {
            return $drawn;
        }

        $this->complain("{$which} returned " . get_debug_type($drawn) . ', expected a component');

        return null;
    }

    private function complain(string $message): void
    {
        if ($this->reported || $this->onError === null) {
            return;
        }

        $this->reported = true;
        ($this->onError)($message);
    }

    // ---- bash ----------------------------------------------------------------------

    private function drawBash(): void
    {
        $this->box->addChild(new Text($this->displayHeading(), 0, 0));
        $output = trim($this->output());
        if (!$this->partial) {
            $output = ToolPresentation::bashOutput($output, $this->details());
        }

        if ($output !== '') {
            $this->bash->setRows($this->expanded ? PHP_INT_MAX : $this->bashLines);
            $this->bash->setText(implode("\n", array_map(
                fn (string $line): string => Themes::theme()->fg('toolOutput', self::tabs($line)),
                explode("\n", $output),
            )));

            $this->box->addChild(new Spacer(1));
            $this->box->addChild($this->bash);
        }

        $this->drawBashStatus();
    }

    private function drawBashStatus(): void
    {
        $warning = ToolPresentation::warningText('bash', $this->details());
        if ($warning !== '') {
            $this->box->addChild(new Text("\n" . Themes::theme()->fg('warning', $warning), 0, 0));
        }

        $timer = $this->timerText();

        if ($timer !== null) {
            $this->box->addChild(new Text("\n" . Themes::theme()->fg('muted', $timer), 0, 0));
        }
    }

    public static function formatDuration(float $seconds): string
    {
        if ($seconds < 60) {
            return sprintf('%.1fs', $seconds);
        }

        $totalSeconds = (int) floor($seconds);
        $minutes = (int) floor($totalSeconds / 60);
        $remainder = $totalSeconds % 60;
        if ($minutes < 60) {
            return "{$minutes}m {$remainder}s";
        }

        $hours = (int) floor($minutes / 60);
        $remainderMinutes = $minutes % 60;

        return "{$hours}h {$remainderMinutes}m {$remainder}s";
    }

    // ---- everything else -------------------------------------------------------------

    private function format(): string
    {
        return match ($this->tool) {
            'read' => $this->read(),
            'write' => $this->write(),
            'edit' => $this->edit(),
            'ls', 'find', 'grep' => $this->withOutput($this->displayHeading(), $this->tool === 'grep' ? self::MATCH_LINES : self::LIST_LINES),
            default => $this->generic(),
        };
    }

    private function read(): string
    {
        $raw = $this->rawPath();
        $text = $this->displayHeading();

        // Collapsed, a read is its heading alone, as upstream's: the file is a ctrl+o away.
        if ($this->result === null || (!$this->expanded && !$this->failed)) {
            return $text;
        }

        $output = $this->output();
        $language = !$this->failed && $raw !== '' ? Highlight::languageFromPath($raw) : null;
        $lines = self::trimTrailingEmpty($language === null ? explode("\n", $output) : Themes::highlightCode(self::tabs($output), $language));
        $shown = $this->expanded ? $lines : array_slice($lines, 0, self::FILE_LINES);
        $remaining = count($lines) - count($shown);

        $text .= "\n\n" . implode("\n", array_map(
            fn (string $line): string => $language === null ? Themes::theme()->fg('toolOutput', self::tabs($line)) : self::tabs($line),
            $shown,
        ));

        if ($remaining > 0) {
            $text .= $this->moreLines("{$remaining} more lines");
        }

        $warning = ToolPresentation::warningText('read', $this->details());
        if ($warning !== '') {
            $text .= "\n" . Themes::theme()->fg('warning', $warning);
        }

        return $text;
    }

    private function write(): string
    {
        $text = $this->displayHeading();
        $content = $this->arguments['content'] ?? '';

        if (!is_string($content)) {
            $text .= "\n\n" . Themes::theme()->fg('error', '[invalid content arg - expected string]');
        } elseif ($content !== '') {
            // Drawn from the arguments, as upstream's: what is being written is the point.
            $raw = $this->rawPath();
            $language = $raw === '' ? null : Highlight::languageFromPath($raw);
            $display = str_replace("\r", '', $content);
            $this->writeHighlighter ??= new CodeHighlighter();
            $this->writeCache = $this->argsComplete ? null : $this->updateWriteCache($raw, $content, $language);
            $lines = self::trimTrailingEmpty(match (true) {
                $language === null => explode("\n", $display),
                $this->writeCache !== null => $this->writeCache['highlightedLines'],
                default => $this->writeHighlighter->highlight(self::tabs($display), $language),
            });
            $total = count($lines);
            $shown = $this->expanded ? $lines : array_slice($lines, 0, self::FILE_LINES);
            $remaining = $total - count($shown);

            $text .= "\n\n" . implode("\n", array_map(
                fn (string $line): string => $language === null ? Themes::theme()->fg('toolOutput', self::tabs($line)) : $line,
                $shown,
            ));

            if ($remaining > 0) {
                $text .= $this->moreLines("{$remaining} more lines, {$total} total");
            }
        }

        // Upstream's `formatWriteResult()`: only a failure says anything, in red, under the content.
        if ($this->failed && $this->result !== null) {
            $said = $this->output();

            if ($said !== '') {
                $text .= "\n\n" . Themes::theme()->fg('error', $said);
            }
        }

        return $text;
    }

    private function edit(): string
    {
        $details = $this->details();
        $text = $this->displayHeading();

        if ($this->failed) {
            $said = $this->output();

            $said = $said === '' ? (string) $this->previewError : $said;

            return $said === '' ? $text : $text . "\n\n" . Themes::theme()->fg('error', $said);
        }

        // The result's diff once there is one — upstream draws it when it differs from the
        // preview — and the preview's until then.
        $diff = (string) ($details['diff'] ?? $this->previewDiff);

        if ($diff === '' && $this->previewError !== null) {
            return $text . "\n\n" . Themes::theme()->fg('error', $this->previewError);
        }

        return $diff === '' ? $text : $text . "\n\n" . DiffView::render($diff);
    }

    /** Upstream's two fallbacks for a tool with no display of its own: the call, then the result straight under it. */
    private function generic(): string
    {
        $text = $this->callWithArgs();
        $result = $this->result === null ? '' : $this->resultFallback();

        return $result === '' ? $text : $text . "\n" . $result;
    }

    /**
     * Upstream's `formatToolCallWithArgs()`: collapsed, `key=value` pairs on the title line in
     * muted, cut to 100 characters; expanded, a `key: value` line each below it.
     */
    private function callWithArgs(): string
    {
        $header = $this->drawHeading(ToolPresentation::genericHeading($this->tool, $this->arguments, $this->expanded));

        if ($this->arguments === []) {
            return $header;
        }

        $json = static fn (mixed $value, int $flags = 0): string => (string) json_encode($value, $flags | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($this->expanded) {
            $lines = [];

            foreach ($this->arguments as $key => $value) {
                $text = is_string($value) ? $value : $json($value, JSON_PRETTY_PRINT);
                $lines[] = "  {$key}: " . str_replace("\n", "\n    ", str_replace("\r", '', self::tabs($text)));
            }

            return $header . "\n" . Themes::theme()->fg('muted', implode("\n", $lines));
        }

        return $header;
    }

    /**
     * Upstream's `createResultFallback()`: ten lines of the text, then the hint.
     *
     * pig's own: while the tool runs, an update whose `details.progress` is a fraction is a bar
     * and the update's first line — `[███░░░░░░░] Searching…` — so a tool says how far it is
     * without drawing it itself, and `pig web` draws the same bar from the same field.
     */
    private function resultFallback(): string
    {
        $output = $this->output();
        $progress = $this->details()['progress'] ?? null;

        if ($this->partial && !$this->failed && (is_int($progress) || is_float($progress)) && $progress >= 0 && $progress <= 1) {
            $label = explode("\n", $output)[0];

            return Themes::theme()->fg('accent', '[' . ProgressBar::cells((float) $progress) . ']')
                . ($label === '' ? '' : ' ' . Themes::theme()->fg('toolOutput', $label));
        }

        if ($output === '') {
            return '';
        }

        $lines = explode("\n", $output);
        $shown = $this->expanded ? $lines : array_slice($lines, 0, self::FALLBACK_LINES);
        $remaining = count($lines) - count($shown);
        $text = implode("\n", array_map(static fn (string $line): string => Themes::theme()->fg('toolOutput', $line), $shown));

        return $remaining > 0 ? $text . $this->moreLines("{$remaining} more lines") : $text;
    }

    // ---- the pieces they share --------------------------------------------------------

    private function displayHeading(): string
    {
        $parts = ToolPresentation::heading($this->tool, $this->arguments, $this->cwd, $this->expanded);
        $text = $this->drawHeading($parts);
        if ($this->tool === 'read' && $parts[0][0] !== 'read') {
            $text .= Themes::theme()->fg('dim', " ({$this->expandKey} to expand)");
        }
        return $text;
    }

    private function drawHeading(array $parts): string
    {
        return implode('', array_map(static fn (array $part): string => $part[0] === '' ? '' : Themes::theme()->fg(
            $part[1],
            in_array($part[1], ['toolTitle', 'customMessageLabel'], true) ? Style::bold($part[0]) : $part[0],
        ), $parts));
    }

    private function withOutput(string $heading, int $lines): string
    {
        if ($this->result === null) {
            return $heading;
        }

        $text = $heading;
        $output = trim($this->output());

        if ($output !== '') {
            $all = explode("\n", $output);
            $shown = $this->expanded ? $all : array_slice($all, 0, $lines);
            $remaining = count($all) - count($shown);
            $text .= "\n\n" . implode("\n", array_map(static fn (string $line): string => Themes::theme()->fg('toolOutput', $line), $shown));

            if ($remaining > 0) {
                $text .= $this->moreLines("{$remaining} more lines");
            }
        }

        $warning = ToolPresentation::warningText($this->tool, $this->details());
        if ($warning !== '') {
            $text .= ($output === '' ? "\n\n" : "\n") . Themes::theme()->fg('warning', $warning);
        }

        return $text;
    }

    /** Upstream's `... (N more lines, ctrl+o to expand)`, on a line of its own. */
    private function moreLines(string $counted): string
    {
        return Themes::theme()->fg('muted', "\n... ({$counted},") . ' ' . $this->keyHint('to expand') . Themes::theme()->fg('muted', ')');
    }

    /** Upstream's `keyHint()`: the key dim, the words muted. */
    private function keyHint(string $description): string
    {
        return Themes::theme()->fg('dim', $this->expandKey) . Themes::theme()->fg('muted', " {$description}");
    }

    /** @return array<string, mixed> */
    private function details(): array
    {
        $details = $this->result?->details;

        return is_array($details) ? $details : [];
    }

    /**
     * Upstream's `updateWriteHighlightCacheIncremental()`: the cache brought up to `content`. Content
     * that only grew highlights the line it grew on and each new one alone, then the first lines
     * together, through the row's highlighter so unchanged ones are not highlighted again; anything
     * else — a new path or language, an edit — highlights the whole content afresh.
     *
     * @return array{rawPath: string, lang: string, rawContent: string, normalizedLines: list<string>, highlightedLines: list<string>}|null
     */
    private function updateWriteCache(string $rawPath, string $content, ?string $language): ?array
    {
        if ($language === null) {
            return null;
        }

        $cache = $this->writeCache;

        if ($cache === null || $cache['lang'] !== $language || $cache['rawPath'] !== $rawPath || !str_starts_with($content, $cache['rawContent'])) {
            $normalized = self::tabs(str_replace("\r", '', $content));

            return [
                'rawPath' => $rawPath,
                'lang' => $language,
                'rawContent' => $content,
                'normalizedLines' => explode("\n", $normalized),
                'highlightedLines' => Themes::highlightCode($normalized, $language),
            ];
        }

        if (strlen($content) === strlen($cache['rawContent'])) {
            return $cache;
        }

        $delta = self::tabs(str_replace("\r", '', substr($content, strlen($cache['rawContent']))));
        $cache['rawContent'] = $content;

        if ($cache['normalizedLines'] === []) {
            $cache['normalizedLines'][] = '';
            $cache['highlightedLines'][] = '';
        }

        $segments = explode("\n", $delta);
        $last = count($cache['normalizedLines']) - 1;
        $cache['normalizedLines'][$last] .= $segments[0];
        $cache['highlightedLines'][$last] = self::highlightLine($cache['normalizedLines'][$last], $language);

        foreach (array_slice($segments, 1) as $segment) {
            $cache['normalizedLines'][] = $segment;
            $cache['highlightedLines'][] = self::highlightLine($segment, $language);
        }

        // Upstream's `refreshWriteHighlightPrefix()`: the first lines highlighted together, so a
        // construct spanning them (a comment, a string) colours as it will in the whole file.
        $prefixCount = min(self::WRITE_PREFIX_LINES, count($cache['normalizedLines']));
        $this->writeHighlighter ??= new CodeHighlighter();
        $prefix = $this->writeHighlighter->highlight(implode("\n", array_slice($cache['normalizedLines'], 0, $prefixCount)), $language);

        for ($i = 0; $i < $prefixCount; $i++) {
            $cache['highlightedLines'][$i] = $prefix[$i] ?? self::highlightLine($cache['normalizedLines'][$i], $language);
        }

        return $cache;
    }

    /** Upstream's `highlightSingleLine()`. */
    private static function highlightLine(string $line, string $language): string
    {
        return Themes::highlightCode($line, $language)[0] ?? '';
    }

    /** @param list<string> $lines */
    private static function trimTrailingEmpty(array $lines): array
    {
        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        return $lines;
    }

    /**
     * What the tool said, as text a frame can hold.
     *
     * Every byte of it came from a file or a subprocess, so it goes through `Shell::sanitize()`, whose
     * docblock is where the three reasons are — and the reason there is a class rather than
     * three copies of the rule is that this was the only one of the three sites that had it.
     */
    private function output(): string
    {
        if ($this->result === null) {
            return '';
        }

        $parts = [];
        $labels = [];

        foreach ($this->result->content as $block) {
            if ($block instanceof TextContent) {
                $parts[] = str_replace("\r", '', Shell::sanitize($block->text));

                continue;
            }

            // Upstream's `getTextOutput()`: a picture that is not drawn is named in the text.
            if ($block instanceof ImageContent && !$this->drawsPictures()) {
                $labels[] = TerminalImage::imageFallback($block->mimeType, TerminalImage::getImageDimensions($block->data, $block->mimeType));
            }
        }

        $text = implode("\n", $parts);

        if ($labels !== []) {
            $text = $text === '' ? implode("\n", $labels) : $text . "\n" . implode("\n", $labels);
        }

        return $text;
    }


    private function rawPath(): string
    {
        return ToolPresentation::rawPath($this->arguments);
    }

    private static function tabs(string $text): string
    {
        return str_replace("\t", self::TAB, $text);
    }
}

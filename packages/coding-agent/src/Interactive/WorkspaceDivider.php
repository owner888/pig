<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Closure;
use Pig\CodingAgent\Theme\Themes;
use Pig\Tui\Component;
use Pig\Tui\MouseHandler;
use Pig\Tui\TuiMouseEvent;
use Pig\Tui\TuiMouseEventResult;
use Pig\Tui\Width;

/** Stable mouse target between the transcript and Workspace, including the collapsed rail. */
final class WorkspaceDivider implements Component, MouseHandler
{
    private ?int $startX = null;
    private int $startWidth = 0;
    private int $startPreferredWidth = 0;

    /**
     * @param Closure(): int $columns
     * @param Closure(): int $rows
     */
    public function __construct(
        private readonly WorkspaceView $workspace,
        private readonly Closure $columns,
        private readonly Closure $rows,
    ) {
    }

    #[\Override]
    public function invalidate(): void
    {
    }

    #[\Override]
    public function render(int $width): array
    {
        $theme = Themes::theme();
        $open = $this->workspace->isOpen();
        $lines = [];
        for ($row = 0, $height = max(1, ($this->rows)()); $row < $height; $row++) {
            $label = $row === 0 ? ($open ? '▶' : '◀') : ($open ? '│' : ('Workspace'[$row - 1] ?? '│'));
            $lines[] = $theme->fg($row === 0 ? 'accent' : 'muted', Width::truncate($label . ' ', $width));
        }

        return $lines;
    }

    #[\Override]
    public function handleMouse(TuiMouseEvent $event): ?TuiMouseEventResult
    {
        if ($event->type === 'press' && $event->button === 'left') {
            $this->startX = $event->screenX;
            $this->startWidth = $this->workspace->effectiveWidth(($this->columns)());
            $this->startPreferredWidth = $this->workspace->preferredWidth();

            return new TuiMouseEventResult(handled: true, capture: true, render: false);
        }
        if (in_array($event->type, ['drag', 'release'], true) && $this->startX !== null) {
            $previous = $this->workspace->preferredWidth();
            if ($this->workspace->isOpen() && $this->workspace->hasSections()) {
                $columns = ($this->columns)();
                if ($event->screenX === $this->startX) {
                    // Returning to the press point restores even a preference clamped by the window.
                    $this->workspace->resize($this->startPreferredWidth, commit: false);
                } else {
                    $maximum = $columns - WorkspaceView::MIN_CHAT_WIDTH - WorkspaceView::DIVIDER_WIDTH;
                    $width = WorkspaceView::clampWidth(min($maximum, $this->startWidth + $this->startX - $event->screenX));
                    if ($width !== $this->workspace->effectiveWidth($columns)) {
                        $this->workspace->resize($width, commit: false);
                    }
                }
            }
            if ($event->type === 'release') {
                if ($this->workspace->preferredWidth() !== $this->startPreferredWidth) {
                    $this->workspace->remember();
                }
                $this->startX = null;
            }

            return new TuiMouseEventResult(handled: true, render: $previous !== $this->workspace->preferredWidth());
        }
        if ($event->type === 'click' && $event->button === 'left' && ($event->y === 0 || !$this->workspace->isOpen())) {
            $this->workspace->toggle();

            return new TuiMouseEventResult(handled: true, render: true);
        }

        return null;
    }
}

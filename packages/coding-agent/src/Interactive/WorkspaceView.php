<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Closure;
use Pig\CodingAgent\Extensions\WidgetStore;
use Pig\CodingAgent\Theme\Themes;
use Pig\Tui\Ansi;
use Pig\Tui\Component;
use Pig\Tui\MouseHandler;
use Pig\Tui\TextWrap;
use Pig\Tui\TuiMouseEvent;
use Pig\Tui\TuiMouseEventResult;
use Pig\Tui\Width;

/** Terminal presentation and preferences; the shared WidgetStore holds only section data. */
final class WorkspaceView implements Component, MouseHandler
{
    public const int DEFAULT_WIDTH = 36;
    public const int MIN_WIDTH = 24;
    public const int MAX_WIDTH = 72;
    public const int WIDE_THRESHOLD = 110;
    public const int MIN_CHAT_WIDTH = 70;
    public const int DIVIDER_WIDTH = 2;

    private int $preferredWidth;

    /** @param (Closure(bool, int): void)|null $remember */
    public function __construct(
        private readonly WidgetStore $widgets,
        private bool $open = true,
        int $width = self::DEFAULT_WIDTH,
        private readonly ?Closure $remember = null,
        /** @var (Closure(): string)|null */
        private readonly ?Closure $toggleHint = null,
    ) {
        $this->preferredWidth = self::clampWidth($width);
    }

    public function hasSections(): bool
    {
        return $this->widgets->all('workspace') !== [];
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function toggle(): void
    {
        $this->open = !$this->open;
        $this->remember();
    }

    public static function clampWidth(int $width): int
    {
        return max(self::MIN_WIDTH, min(self::MAX_WIDTH, $width));
    }

    public function preferredWidth(): int
    {
        return $this->preferredWidth;
    }

    public function effectiveWidth(int $columns): int
    {
        return min($this->preferredWidth, max(self::MIN_WIDTH, $columns - self::MIN_CHAT_WIDTH - self::DIVIDER_WIDTH));
    }

    public function resize(int $width, bool $commit = true): void
    {
        $width = self::clampWidth($width);
        if ($width === $this->preferredWidth) {
            return;
        }
        $this->preferredWidth = $width;
        if ($commit) {
            $this->remember();
        }
    }

    public function remember(): void
    {
        if ($this->remember !== null) {
            ($this->remember)($this->open, $this->preferredWidth);
        }
    }

    #[\Override]
    public function invalidate(): void
    {
        // Read the current sections and palette on each render.
    }

    #[\Override]
    public function render(int $width): array
    {
        if (!$this->hasSections() || $width < 1) {
            return [];
        }
        $theme = Themes::theme();
        $hint = $this->toggleHint === null ? '' : ($this->toggleHint)();
        $heading = ($this->open ? '▾' : '▸') . ' Workspace' . ($hint !== '' ? ' · ' . $hint : '');
        $lines = [$theme->fg('accent', Width::truncate($heading, $width))];
        if (!$this->open) {
            return $lines;
        }
        foreach ($this->widgets->all('workspace') as $section) {
            $title = (string) preg_replace('/[\x00-\x1f\x7f]/', ' ', Ansi::strip($section['title']));
            $lines[] = '';
            $lines[] = $theme->fg('accent', Width::truncate($title, $width));
            foreach ($section['content'] as $line) {
                foreach (TextWrap::wrap($line, $width) as $row) {
                    $lines[] = Width::truncate($row, $width);
                }
            }
        }

        return $lines;
    }

    #[\Override]
    public function handleMouse(TuiMouseEvent $event): ?TuiMouseEventResult
    {
        if ($event->button !== 'left' || $event->y !== 0 || !$this->hasSections()) {
            return null;
        }
        if ($event->type === 'click') {
            $this->toggle();

            return new TuiMouseEventResult(handled: true, render: true);
        }

        return $event->type === 'press' ? new TuiMouseEventResult(handled: true) : null;
    }
}

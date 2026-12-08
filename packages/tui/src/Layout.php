<?php

declare(strict_types=1);

namespace Pig\Tui;

use Closure;
use Pig\Tui\Components\ScrollView;
use Pig\Tui\Components\Stack;
use Pig\Tui\Images\TerminalImage;

/**
 * The fullscreen layout engine — upstream's `layout.ts`.
 *
 * Gives every `LayoutComponent` (stacks, scroll views) a rectangle, renders the leaves into
 * theirs, clips, and paints one frame exactly `$height` rows tall. A leaf taller than its
 * rectangle is scrolled so the line holding `TUI::CURSOR_MARKER` stays inside it.
 */
final class Layout
{
    private const string OSC133_ZONE_PREFIX = '/^(?:\x1b\]133;[ABC](?:\x07|\x1b\\\\))+/';

    /** @param Closure(): void $requestRender */
    /**
     * Lay out and paint one frame.
     *
     * `$reusableOutput` is an earlier frame's `renderCache`; its output is used instead of calling
     * `render()`. Pass it only when no component changed since that frame, e.g. when only a scroll
     * position moved: the frame then costs O(viewport) instead of re-rendering the whole scrollable
     * document. Each frame keeps only the output it used, so reuse never accumulates across frames.
     *
     * @param \SplObjectStorage<Component, array<int, list<string>>>|null $reusableOutput
     */
    public static function renderLayoutFrame(Component $root, int $width, int $height, Closure $requestRender, ?\SplObjectStorage $reusableOutput = null): LayoutFrame
    {
        $safeWidth = max(1, $width);
        $safeHeight = max(1, $height);
        $context = new LayoutContext(new LayoutViewport($safeWidth, $safeHeight), $requestRender, $reusableOutput);
        $rootBox = self::layoutComponent($context, $root, 0, 0, $safeWidth, $safeHeight, new LayoutRect(0, 0, $safeWidth, $safeHeight));
        $lines = array_fill(0, $safeHeight, '');
        self::paintBox($rootBox, $lines, $safeWidth);

        return new LayoutFrame($rootBox, $safeWidth, $safeHeight, $lines, $context->primaryScrollView, $context->renderCache);
    }

    /**
     * The visual hit path from the deepest component to the layout root.
     *
     * @return list<LayoutBox>
     */
    public static function getLayoutBoxesAt(LayoutFrame $frame, int $x, int $y): array
    {
        $result = [];
        $visit = static function (LayoutBox $box, int $depth) use (&$visit, &$result, $x, $y): void {
            if (!$box->clip->contains($x, $y)) {
                return;
            }
            $result[] = [$box, $depth];
            foreach ($box->children as $child) {
                $visit($child, $depth + 1);
            }
        };
        $visit($frame->root, 0);
        usort($result, static fn (array $a, array $b): int => $b[0]->layer - $a[0]->layer ?: $b[1] - $a[1]);

        return array_map(static fn (array $entry): LayoutBox => $entry[0], $result);
    }

    public static function getScrollViewBox(LayoutFrame $frame, ScrollView $scrollView): ?LayoutBox
    {
        $visit = static function (LayoutBox $box) use (&$visit, $scrollView): ?LayoutBox {
            if ($box->scrollView === $scrollView) {
                return $box;
            }
            foreach ($box->children as $child) {
                $match = $visit($child);
                if ($match !== null) {
                    return $match;
                }
            }

            return null;
        };

        return $visit($frame->root);
    }

    /** @return list<ScrollView> deepest first */
    public static function getScrollViewsAt(LayoutFrame $frame, int $x, int $y): array
    {
        $result = [];
        $visit = static function (LayoutBox $box, int $depth) use (&$visit, &$result, $x, $y): void {
            if (!$box->clip->contains($x, $y)) {
                return;
            }
            if ($box->scrollView !== null && $box->rect->contains($x, $y)) {
                $result[] = [$box->scrollView, $depth];
            }
            foreach ($box->children as $child) {
                $visit($child, $depth + 1);
            }
        };
        $visit($frame->root, 0);
        usort($result, static fn (array $a, array $b): int => $b[1] - $a[1]);

        return array_map(static fn (array $entry): ScrollView => $entry[0], $result);
    }

    public static function getScrollbarGeometry(LayoutBox $box, bool $includeHiddenAuto = false): ?ScrollbarGeometry
    {
        $view = $box->scrollView;
        if ($view === null || $box->rect->width <= 0 || $box->rect->height <= 0) {
            return null;
        }

        $contentHeight = isset($box->children[0]) ? $box->children[0]->rect->height : count($box->scrollContentLines ?? []);
        $trackHeight = $box->rect->height;
        $canRevealHiddenAuto = $includeHiddenAuto && $view->scrollbar() === 'auto' && $contentHeight > $trackHeight;
        if (!$view->isScrollbarVisible() && !$canRevealHiddenAuto) {
            return null;
        }

        $minThumbHeight = min(2, $trackHeight);
        $thumbHeight = max($minThumbHeight, min($trackHeight, (int) round(($trackHeight * $trackHeight) / max(1, $contentHeight))));
        $maxScrollTop = max(0, $contentHeight - $trackHeight);
        $maxThumbTop = $trackHeight - $thumbHeight;
        $thumbOffset = $maxScrollTop === 0 ? 0 : (int) round(($view->scrollTop() / $maxScrollTop) * $maxThumbTop);
        $column = $box->rect->x + $box->rect->width - 1;
        if ($column < $box->clip->x || $column >= $box->clip->x + $box->clip->width) {
            return null;
        }

        return new ScrollbarGeometry($column, $box->rect->y, $trackHeight, $box->rect->y + $thumbOffset, $thumbHeight, $maxScrollTop);
    }

    /** @return list<string> */
    private static function renderCached(LayoutContext $context, Component $component, int $width): array
    {
        $safeWidth = max(1, $width);
        if (!isset($context->renderCache[$component])) {
            $context->renderCache[$component] = [];
        }
        $widths = $context->renderCache[$component];
        if (!isset($widths[$safeWidth])) {
            $reusable = $context->reusableOutput !== null && isset($context->reusableOutput[$component])
                ? $context->reusableOutput[$component][$safeWidth] ?? null
                : null;
            $widths[$safeWidth] = $reusable ?? $component->render($safeWidth);
            $context->renderCache[$component] = $widths;
        }

        return $widths[$safeWidth];
    }

    /**
     * Render a scroll view's content for the rows it shows, and have the rest of this frame use
     * that. pig's own — see `ViewportAware`. Upstream renders the content whole, which at a new
     * width re-wraps the entire conversation for a viewport of fifty rows.
     */
    private static function renderViewport(LayoutContext $context, ViewportAware $content, ScrollLayoutState $state, int $width, int $viewportHeight): void
    {
        // A view-only frame: what the content drew last is still what it holds, unless part of it
        // was drawn at an earlier width and waits for `refine()` — then the rows now in view are
        // drawn, as on any other frame.
        $reusable = $context->reusableOutput !== null && isset($context->reusableOutput[$content])
            ? $context->reusableOutput[$content][$width] ?? null
            : null;
        if ($reusable !== null && $content->staleCount() === 0) {
            $context->renderCache[$content] = [$width => $reusable];

            return;
        }

        $following = $state instanceof ScrollView && $state->isFollowingEnd();
        $lines = $content->renderWindow($width, $following ? null : $state->scrollTop(), $viewportHeight);

        // Shorter at this width than the scroll position allows for: the layout below will clamp
        // the position to the end, so the end is what has to be drawn.
        if (!$following && $state->scrollTop() > max(0, count($lines) - $viewportHeight)) {
            $lines = $content->renderWindow($width, null, $viewportHeight);
        }

        $context->renderCache[$content] = [$width => $lines];
    }

    private static function measureHeight(LayoutContext $context, Component $component, int $width): int
    {
        return count(self::renderCached($context, $component, $width));
    }

    private static function measureWidth(LayoutContext $context, Component $component, int $width): int
    {
        $max = 0;
        foreach (self::renderCached($context, $component, $width) as $line) {
            $max = max($max, Width::visible($line));
        }

        return $max;
    }

    private static function translateBox(LayoutBox $box, int $deltaY): void
    {
        $box->rect->y += $deltaY;
        foreach ($box->children as $child) {
            self::translateBox($child, $deltaY);
        }
    }

    private static function updateClips(LayoutBox $box, LayoutRect $parentClip): void
    {
        $box->clip = $parentClip->intersect($box->rect);
        foreach ($box->children as $child) {
            self::updateClips($child, $box->clip);
        }
    }

    private static function layoutComponent(LayoutContext $context, Component $component, int $x, int $y, int $width, ?int $height, LayoutRect $clip): LayoutBox
    {
        $safeWidth = max(1, $width);
        $node = $component instanceof LayoutComponent ? $component->layoutNode() : null;

        if ($node === null) {
            $lines = self::renderCached($context, $component, $safeWidth);
            $allocatedHeight = $height === null ? count($lines) : max(0, $height);
            $lineOffset = 0;
            if (count($lines) > $allocatedHeight && $allocatedHeight > 0) {
                $cursorLine = -1;
                foreach ($lines as $index => $line) {
                    if (str_contains($line, TUI::CURSOR_MARKER)) {
                        $cursorLine = $index;
                        break;
                    }
                }
                if ($cursorLine >= $allocatedHeight) {
                    $lineOffset = $cursorLine - $allocatedHeight + 1;
                }
            }
            $rect = new LayoutRect($x, $y, $safeWidth, $allocatedHeight);

            return new LayoutBox($component, $rect, $clip->intersect($rect), lines: $lines, lineOffset: $lineOffset);
        }

        if ($node instanceof ScrollLayoutNode) {
            $state = $node->state;
            $previousScrollTop = $state->scrollTop();
            $contentWidth = $state->getContentWidth($safeWidth);
            if ($node->component instanceof ViewportAware && $height !== null) {
                self::renderViewport($context, $node->component, $state, $contentWidth, max(0, $height));
            }
            $childBox = self::layoutComponent($context, $node->component, $x, $y - $previousScrollTop, $contentWidth, null, $clip);
            $contentHeight = $childBox->rect->height;
            $viewportHeight = $height === null ? $contentHeight : max(0, $height);
            $state->updateLayout($contentHeight, $viewportHeight, $context->requestRender);
            self::translateBox($childBox, $previousScrollTop - $state->scrollTop());
            $scrollView = $state instanceof ScrollView ? $state : null;
            if ($scrollView !== null && ($scrollView->primary || $context->primaryScrollView === null)) {
                $context->primaryScrollView = $scrollView;
            }
            $rect = new LayoutRect($x, $y, $safeWidth, $viewportHeight);
            $childClip = $clip->intersect($rect);
            $box = new LayoutBox(
                $component,
                $rect,
                $childClip,
                children: [$childBox],
                scrollView: $scrollView,
                scrollContentLines: self::renderCached($context, $node->component, $contentWidth),
            );
            $childBox->parent = $box;
            self::updateClips($childBox, $childClip);

            return $box;
        }

        $entries = Stack::visibleStackEntries($node->entries, $context->viewport);
        $gapTotal = max(0, count($entries) - 1) * $node->gap;

        if ($node->type === 'vstack') {
            $intrinsicHeights = array_map(
                static fn (StackLayoutEntry $entry): int => is_int($entry->basis) ? $entry->basis : self::measureHeight($context, $entry->component, $safeWidth),
                $entries,
            );
            $sizes = Stack::allocateStackSizes($entries, $intrinsicHeights, $height, $node->gap);
            $naturalHeight = array_sum($sizes) + $gapTotal;
            $allocatedHeight = $height === null ? $naturalHeight : max(0, $height);
            $rect = new LayoutRect($x, $y, $safeWidth, $allocatedHeight);
            $box = new LayoutBox($component, $rect, $clip->intersect($rect));
            $childY = $y;
            foreach ($entries as $index => $entry) {
                $child = self::layoutComponent($context, $entry->component, $x, $childY, $safeWidth, $sizes[$index], $box->clip);
                $child->parent = $box;
                $box->children[] = $child;
                $childY += $sizes[$index] + $node->gap;
            }

            return $box;
        }

        $intrinsicWidths = array_map(
            static fn (StackLayoutEntry $entry): int => is_int($entry->basis) ? $entry->basis : self::measureWidth($context, $entry->component, $safeWidth),
            $entries,
        );
        $widths = Stack::allocateStackSizes($entries, $intrinsicWidths, $safeWidth, $node->gap);
        $intrinsicHeights = [];
        foreach ($entries as $index => $entry) {
            // A stretched child in a bounded row already has its height. Measuring it here
            // would render a nested scroll view's entire document before layout can window it.
            $intrinsicHeights[] = $height !== null && $node->align === 'stretch'
                ? $height
                : self::measureHeight($context, $entry->component, max(1, $widths[$index]));
        }
        $allocatedHeight = $height === null ? ($intrinsicHeights === [] ? 0 : max($intrinsicHeights)) : max(0, $height);
        $rect = new LayoutRect($x, $y, $safeWidth, $allocatedHeight);
        $box = new LayoutBox($component, $rect, $clip->intersect($rect));
        $childX = $x;
        foreach ($entries as $index => $entry) {
            $naturalChildHeight = $intrinsicHeights[$index];
            $childHeight = $node->align === 'stretch' ? $allocatedHeight : min($allocatedHeight, $naturalChildHeight);
            $childY = $y;
            if ($node->align === 'center') {
                $childY += intdiv($allocatedHeight - $childHeight, 2);
            } elseif ($node->align === 'end') {
                $childY += $allocatedHeight - $childHeight;
            }
            $childWidth = $widths[$index];
            if ($childWidth === 0) {
                $box->children[] = new LayoutBox(
                    $entry->component,
                    new LayoutRect($childX, $childY, 0, $childHeight),
                    new LayoutRect($childX, $childY, 0, 0),
                    parent: $box,
                );
            } else {
                $child = self::layoutComponent($context, $entry->component, $childX, $childY, $childWidth, $childHeight, $box->clip);
                $child->parent = $box;
                $box->children[] = $child;
            }
            $childX += $childWidth + $node->gap;
        }

        return $box;
    }

    /** How many rows `replaceScrollbarCell()` remembers before starting over: a few screens. */
    private const int SCROLLBAR_CELL_CACHE_SIZE = 1024;

    /** @var array<string, string> */
    private static array $scrollbarCells = [];

    /**
     * Remembered, because a scroll frame paints the bar over rows the frame before painted too: a
     * wheel notch moves the view three rows, so forty of forty-three come back. Cutting a row at a
     * column is four passes over it, and a fullscreen scroll frame spent most of its time here once
     * the transcript was no longer rendered for it. Not in upstream, whose slicing is cheap enough
     * in V8; the answer depends on nothing but the arguments.
     */
    private static function replaceScrollbarCell(string $line, int $column, int $totalWidth, string $replacement, bool $preserveTargetBackground): string
    {
        $key = $column . ':' . $totalWidth . ':' . ($preserveTargetBackground ? '1' : '0') . ':' . $replacement . "\0" . $line;
        if (isset(self::$scrollbarCells[$key])) {
            return self::$scrollbarCells[$key];
        }
        if (count(self::$scrollbarCells) >= self::SCROLLBAR_CELL_CACHE_SIZE) {
            self::$scrollbarCells = [];
        }

        return self::$scrollbarCells[$key] = self::cutScrollbarCell($line, $column, $totalWidth, $replacement, $preserveTargetBackground);
    }

    private static function cutScrollbarCell(string $line, int $column, int $totalWidth, string $replacement, bool $preserveTargetBackground): string
    {
        if (TerminalImage::isImageLine($line)) {
            return $line;
        }

        $range = Width::graphemeCellRange($line, $column);
        $start = $range['start'] ?? $column;
        $end = $range['end'] ?? $column + 1;
        $before = Width::sliceByColumn($line, 0, $start, true);
        $target = Width::sliceByColumn($line, $start, $end - $start, true);
        $after = Width::sliceByColumn($line, $end, max(0, $totalWidth - $end), true);

        $targetPrefix = '';
        $targetIndex = 0;
        while (($code = Ansi::at($target, $targetIndex)) !== null) {
            $targetPrefix .= $code[0];
            $targetIndex += $code[1];
        }
        $beforePadding = str_repeat(' ', max(0, $start - Width::visible($before)));
        $cellPaddingBefore = str_repeat(' ', max(0, $column - $start));
        $cellPaddingAfter = str_repeat(' ', max(0, $end - $column - 1));
        $targetStyle = "\x1b[0m\x1b]8;;\x07" . ($preserveTargetBackground ? Width::activeBackgroundAnsi($targetPrefix) : '');

        return $before . $beforePadding . $targetStyle . $cellPaddingBefore . $replacement . $cellPaddingAfter . $after;
    }

    /** @param list<string> $screen */
    private static function paintScrollbar(LayoutBox $box, array &$screen, int $totalWidth): void
    {
        $geometry = self::getScrollbarGeometry($box);
        $view = $box->scrollView;
        if ($geometry === null || $view === null) {
            return;
        }

        for ($offset = 0; $offset < $geometry->trackHeight; $offset++) {
            $row = $geometry->trackTop + $offset;
            if ($row < $box->clip->y || $row >= $box->clip->y + $box->clip->height || $row < 0 || $row >= count($screen)) {
                continue;
            }
            $isThumb = $row >= $geometry->thumbTop && $row < $geometry->thumbTop + $geometry->thumbHeight;
            $replacement = $isThumb
                ? ($view->scrollbarThumbStyle)($view->isScrollbarActive() ? '█' : '┃')
                : ($view->scrollbarTrackStyle)('│');
            $screen[$row] = self::replaceScrollbarCell($screen[$row] ?? '', $geometry->column, $totalWidth, $replacement, $view->scrollbar() !== 'always');
        }
    }

    /** @param list<string> $screen */
    private static function paintBox(LayoutBox $box, array &$screen, int $totalWidth): void
    {
        if ($box->lines !== null) {
            $offset = $box->lineOffset;
            $firstRow = max($box->rect->y, $box->clip->y, 0);
            $lastRow = min($box->rect->y + $box->rect->height, $box->clip->y + $box->clip->height, count($screen));
            for ($row = $firstRow; $row < $lastRow; $row++) {
                $sourceLine = $box->lines[$offset + $row - $box->rect->y] ?? null;
                if ($sourceLine === null) {
                    continue;
                }
                $line = (string) preg_replace(self::OSC133_ZONE_PREFIX, '', $sourceLine);
                $imageMetadata = TerminalImage::getKittyImageMetadata($line);
                if ($imageMetadata !== null) {
                    $clipBottom = min(count($screen), $box->clip->y + $box->clip->height);
                    $visibleRows = min($imageMetadata->rows, $clipBottom - $row);
                    if ($visibleRows < $imageMetadata->rows) {
                        $line = TerminalImage::cropKittyImageLine($line, 0, $visibleRows);
                    }
                }
                // Fast path: a full-width box painting onto an untouched row uses the line as it is.
                if ($box->rect->x === 0 && $box->rect->width >= $totalWidth && (TerminalImage::isImageLine($line) || $screen[$row] === '')) {
                    $screen[$row] = $line;
                } else {
                    $screen[$row] = Width::composite($screen[$row], $line, $box->rect->x, $box->rect->width, $totalWidth);
                }
            }
        }

        foreach ($box->children as $child) {
            self::paintBox($child, $screen, $totalWidth);
        }

        // A Kitty image whose first line is scrolled above the view: paint the visible part of it,
        // cropped, on the view's first row.
        if ($box->scrollView !== null && $box->scrollContentLines !== null && $box->scrollView->scrollTop() > 0 && $box->rect->height > 0) {
            // The nearest image line above the view. The rows under an image line can hold padding,
            // a border or text beside the image, so what bounds the search is the tallest image
            // there is, not what a row contains: a boxed image stopped it at its first row of
            // border and vanished whole once its top scrolled out.
            $scrollTop = $box->scrollView->scrollTop();
            $minRow = max(0, $scrollTop - TerminalImage::maxKittyImageRows());
            for ($imageRow = $scrollTop - 1; $imageRow >= $minRow; $imageRow--) {
                $imageLine = $box->scrollContentLines[$imageRow] ?? '';
                if (!TerminalImage::isImageLine($imageLine)) {
                    continue;
                }
                $metadata = TerminalImage::getKittyImageMetadata($imageLine);
                if ($metadata === null) {
                    continue;
                }
                $hiddenRows = $scrollTop - $imageRow;
                if ($hiddenRows < $metadata->rows) {
                    $visibleRows = min($box->rect->height, $metadata->rows - $hiddenRows);
                    $cropped = TerminalImage::cropKittyImageLine($imageLine, $hiddenRows, $visibleRows);
                    if ($box->rect->x === 0 && $box->rect->width >= $totalWidth) {
                        $screen[$box->rect->y] = $cropped;
                    }
                }
                break;
            }
        }

        self::paintScrollbar($box, $screen, $totalWidth);
    }
}

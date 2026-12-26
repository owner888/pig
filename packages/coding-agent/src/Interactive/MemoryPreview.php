<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Interactive;

use Closure;
use Pig\CodingAgent\Theme\Themes;
use Pig\Tui\CapturesViewportInput;
use Pig\Tui\Component;
use Pig\Tui\InputHandler;
use Pig\Tui\Keybindings;
use Pig\Tui\TextWrap;
use Pig\Tui\Width;

/** Local, transient text only: never add a memory body to the chat or interpret terminal escapes. */
final class MemoryPreview implements Component, InputHandler, CapturesViewportInput
{
    private int $offset = 0;
    private int $width = 0;
    /** @var list<string> */
    private array $lines = [];

    public function __construct(
        private readonly string $title,
        private readonly string $content,
        private readonly Closure $rows,
        private readonly Closure $close,
        private readonly ?Closure $edit = null,
        private readonly ?Closure $delete = null,
    ) {
    }

    #[\Override]
    public function invalidate(): void
    {
        $this->width = 0;
    }

    #[\Override]
    public function capturesViewportInput(): bool
    {
        return true;
    }

    private function pageSize(): int
    {
        return max(1, min(14, ($this->rows)() - 8));
    }

    #[\Override]
    public function render(int $width): array
    {
        if ($this->width !== $width) {
            $this->width = $width;
            $safe = array_map(Width::replaceControlCharacters(...), explode("\n", $this->content));
            $this->lines = TextWrap::wrap(implode("\n", $safe), $width);
        }
        $height = $this->pageSize();
        $this->offset = min($this->offset, max(0, count($this->lines) - $height));
        $theme = Themes::theme();
        $actions = ($this->edit !== null ? ' · Enter edit' : '') . ($this->delete !== null ? ' · d delete' : '');

        return [
            $theme->fg('accent', Width::truncate(Width::replaceControlCharacters($this->title), $width)),
            ...array_slice($this->lines, $this->offset, $height),
            $theme->fg('muted', Width::truncate("↑↓ scroll{$actions} · Esc close", $width)),
        ];
    }

    #[\Override]
    public function handleInput(string $data): void
    {
        $keys = Keybindings::getKeybindings();
        if ($keys->matches($data, 'tui.select.cancel')) {
            ($this->close)();
        } elseif ($this->edit !== null && $keys->matches($data, 'tui.select.confirm')) {
            ($this->close)();
            ($this->edit)();
        } elseif ($this->delete !== null && \Pig\Tui\Keys::matchesName($data, 'd')) {
            ($this->close)();
            ($this->delete)();
        } else {
            $delta = match (true) {
                $keys->matches($data, 'tui.select.down') => 1,
                $keys->matches($data, 'tui.select.up') => -1,
                $keys->matches($data, 'tui.select.pageDown') => $this->pageSize(),
                $keys->matches($data, 'tui.select.pageUp') => -$this->pageSize(),
                default => 0,
            };
            $this->offset = max(0, $this->offset + $delta);
        }
    }
}

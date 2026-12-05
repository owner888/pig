<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Pig\CodingAgent\Keybindings;
use Pig\CodingAgent\Theme\Themes;
use Pig\Tui\Keybindings as TuiKeybindings;

/** Upstream's KeybindingHints, shared by renderer contexts. */
trait RenderKeybindingHints
{
    public function keyText(string $keybinding): string
    {
        $keybindings = TuiKeybindings::getKeybindings();

        return $keybindings instanceof Keybindings
            ? $keybindings->keyText($keybinding)
            : implode('/', $keybindings->getKeys($keybinding));
    }

    public function keyHint(string $keybinding, string $description): string
    {
        return Themes::theme()->fg('dim', $this->keyText($keybinding)) . Themes::theme()->fg('muted', " {$description}");
    }
}

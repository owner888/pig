<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

/** Upstream's EntryRenderOptions, for custom entry renderers. */
final readonly class EntryRenderOptions
{
    use RenderKeybindingHints;

    public function __construct(public bool $expanded = false)
    {
    }
}

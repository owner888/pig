<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

/** Upstream's MessageRenderOptions, for custom message renderers. */
final readonly class MessageRenderOptions
{
    use RenderKeybindingHints;

    public function __construct(
        public bool $expanded = false,
        public int $outputPad = 1,
    ) {
    }
}

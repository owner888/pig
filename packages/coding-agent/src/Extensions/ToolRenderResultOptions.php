<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

/** Upstream's ToolRenderResultOptions. Row-specific rendering data is in ToolRenderContext. */
final readonly class ToolRenderResultOptions
{
    public function __construct(
        public bool $expanded = false,
        public bool $isPartial = false,
    ) {
    }
}

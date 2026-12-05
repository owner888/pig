<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use Pig\Tui\Component;
use stdClass;

/** Upstream's ToolRenderContext: a snapshot of one render, with state shared by the tool row. */
final readonly class ToolRenderContext
{
    use RenderKeybindingHints;

    /**
     * @param array<string, mixed> $args
     * @param Closure(): void $invalidate redraw this row on the next frame
     */
    public function __construct(
        public array $args,
        public string $toolCallId,
        public Closure $invalidate,
        public ?Component $lastComponent,
        public stdClass $state,
        public string $cwd,
        public bool $executionStarted,
        public bool $argsComplete,
        public bool $isPartial,
        public bool $expanded,
        public bool $showImages,
        public bool $isError,
        public ?int $durationMs,
        public int $outputPad,
        /** pig's elapsed/final duration label, including the live clock. */
        public ?string $timer,
    ) {
    }
}

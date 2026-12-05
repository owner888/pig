<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions\Results;

/**
 * A replacement for what a tool produced.
 *
 * Every field is optional and null means "leave it alone", which is why `isError` is a nullable
 * bool: a plain `false` default would claim, of every result, that somebody had said it was fine.
 *
 * **`isError: true` turns a success into a failure; `false` does not turn a failure into a
 * success.** Upstream now supports overriding either verdict. pig deliberately keeps failures
 * failures, including thrown errors; the hooks can annotate a returned failure but cannot turn
 * the original execution into success. A thrown error is still rethrown unchanged after reporting.
 */
final readonly class ToolResultEventResult
{
    /** @param list<\Pig\Ai\UserContent>|null $content */
    public function __construct(
        public ?array $content = null,
        public mixed $details = null,
        public ?bool $isError = null,
        public mixed $structuredContent = null,
        public ?\Pig\Ai\Usage $usage = null,
    ) {
    }
}

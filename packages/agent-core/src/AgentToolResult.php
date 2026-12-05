<?php

declare(strict_types=1);

namespace Pig\Agent;

use Pig\Ai\TextContent;
use Pig\Ai\Usage;
use Throwable;

/**
 * What a tool produced.
 *
 * Two audiences, deliberately separate: `content` goes to the model, `details` goes to
 * the UI. A file edit sends the model "ok, 3 lines changed" and hands the UI the diff.
 *
 * `usage` is a third thing: what the tool itself spent on models while it ran (a codemode
 * script's classifier calls). It goes onto the tool result message, where the session's bill
 * counts it, and is "not part of main LLM context accounting" — upstream's
 * `AgentToolResult.usage`.
 *
 * `structuredContent` is a fourth: upstream's `AgentToolResult.structuredContent`, the
 * "machine-readable result matching the tool's `outputSchema`, for programmatic callers" — a
 * codemode script gets it in place of the text. Never sent to the model and, unlike `details`,
 * never written to the session: `bash` puts up to 1 MiB of output here.
 */
final readonly class AgentToolResult
{
    /**
     * @param list<\Pig\Ai\UserContent> $content what the model is shown
     * @param mixed                     $details what the UI is shown, and never the model
     */
    public function __construct(
        public array $content,
        public mixed $details = null,
        public ?Usage $usage = null,
        public mixed $structuredContent = null,
        public ?bool $terminate = null,
        /** Upstream's non-throwing failure result; content and details remain intact. */
        public ?bool $isError = null,
    ) {
    }

    /** The same failed-result shape used by native and nested call finalization. */
    public static function fromThrowable(Throwable $error): self
    {
        return $error instanceof AgentError
            ? new self([new TextContent($error->getMessage())], $error->details, $error->usage, $error->structuredContent, isError: true)
            : new self([new TextContent($error->getMessage())], isError: true);
    }
}

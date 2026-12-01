<?php

declare(strict_types=1);

namespace Pig\Ai\Utils;

use Pig\Ai\Providers\AssistantMessageBuilder;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\ToolCall;

/**
 * Upstream's `utils/openrouter-finish-reason.ts` (#11931, #12407): OpenRouter's
 * `native_finish_reason`, the upstream provider's own finish reason, which OpenRouter sends next to
 * the OpenAI-style `finish_reason` it normalizes it into. Recorded for diagnostics, and used to
 * catch upstream failures that OpenRouter reports as an empty `stop`.
 */
final class OpenRouterFinishReason
{
    /**
     * Upstream's `readOpenRouterNativeFinishReason()`: the choice's `native_finish_reason`, when it
     * is a non-empty string.
     *
     * @param array<string, mixed> $choice
     */
    public static function read(array $choice): ?string
    {
        $native = $choice['native_finish_reason'] ?? null;

        return is_string($native) && $native !== '' ? $native : null;
    }

    /**
     * Upstream's `applyOpenRouterNativeFinishReason()`: a native reason that differs from the
     * finish reason the stop reason was already mapped from makes the raw stop reason e.g.
     * `stop.MALFORMED_RESPONSE`, and is appended to an error message — appended, not replaced,
     * because retry matching relies on the finish_reason message prefix. The stop reason is unchanged.
     */
    public static function apply(AssistantMessageBuilder $builder, string $finishReason, string $nativeReason): void
    {
        if ($nativeReason === $finishReason) {
            return;
        }

        $builder->setRawStopReason("{$finishReason}.{$nativeReason}");
        $message = $builder->errorMessage();

        if ($builder->stopReason() === StopReason::Error && $message !== null && $message !== '') {
            $builder->setErrorMessage("{$message} (native_finish_reason: {$nativeReason})");
        }
    }

    /**
     * Upstream's `flagOpenRouterEmptyStop()`: an OpenRouter `stop` with
     * `native_finish_reason: "MALFORMED_RESPONSE"` and no visible output becomes a retryable error.
     *
     * OpenRouter reports Gemini's transient MALFORMED_RESPONSE as `stop` when reasoning has already
     * streamed, which would otherwise end the turn silently with only a thinking block. Matching
     * `malformed_response` directly (case-insensitively) avoids keeping a copy of OpenRouter's
     * unpublished clean-stop mapping (upstream 4bd98dd6); other empty stops keep `stop` with the raw
     * stop reason recorded. Visible output is text or tool calls; reasoning does not count. The
     * message matches the retry pattern for OpenRouter's own "Provider returned an empty response".
     */
    public static function flagEmptyStop(AssistantMessageBuilder $builder, string $nativeReason): void
    {
        if ($builder->stopReason() !== StopReason::Stop || strtolower($nativeReason) !== 'malformed_response') {
            return;
        }

        foreach ($builder->snapshot()->content as $block) {
            if ($block instanceof ToolCall || ($block instanceof TextContent && trim($block->text) !== '')) {
                return;
            }
        }

        $builder->setStopReason(StopReason::Error);
        $builder->setErrorMessage("OpenRouter returned an empty response (native_finish_reason: {$nativeReason})");
    }
}

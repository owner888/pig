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
     * Native reasons OpenRouter treats as a clean stop; see `flagOpenRouterEmptyStop()` for why they
     * matter. Two of OpenRouter's entries are left out because their providers document them as
     * failures: Gemini's `OTHER` ("stopped for a reason not otherwise specified"; `GoogleShared`
     * maps it to an error) and DeepSeek's `insufficient_system_resource`.
     *
     * OpenRouter does not publish this list, so it can drift. It is an allowlist on purpose: a missing
     * clean reason costs a few retries of an empty turn, while a missing failure reason would end the
     * turn silently. Lowercase, compared case-insensitively ("STOP", "stop").
     */
    private const array CLEAN_STOP_NATIVE_REASONS = [
        'stop',
        'end_turn',
        'stop_sequence',
        'eos',
        'complete',
        'completed',
        'pause_turn',
        'compaction',
        'end_of_stream',
    ];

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
     * Upstream's `flagOpenRouterEmptyStop()`: an OpenRouter `stop` that is really an upstream
     * failure becomes a retryable error.
     *
     * OpenRouter reports any upstream finish reason it has no failure case for as `stop`, so some
     * failures — Gemini's transient MALFORMED_RESPONSE after streamed reasoning — arrive as `stop`
     * and only the native reason still names them; the turn used to end silently with nothing but a
     * thinking block. A legitimately empty turn (Claude's empty `end_turn` after a tool result) also
     * arrives as `stop` and still ends quietly: a turn without visible output — text or tool calls;
     * reasoning does not count — is flagged unless its native reason is a clean stop. The message
     * matches the retry pattern for OpenRouter's own "Provider returned an empty response".
     */
    public static function flagEmptyStop(AssistantMessageBuilder $builder, string $nativeReason): void
    {
        if (
            $builder->stopReason() !== StopReason::Stop
            || in_array(strtolower($nativeReason), self::CLEAN_STOP_NATIVE_REASONS, true)
        ) {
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

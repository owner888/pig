<?php

declare(strict_types=1);

namespace Pig\Ai\Providers;

use Pig\Ai\AssistantImages;
use Pig\Ai\ImageContent;
use Pig\Ai\ImageModel;
use Pig\Ai\StopReason;
use Pig\Ai\Usage;
use Pig\Ai\Utils\OpenRouterCost;
use stdClass;

/**
 * Upstream's `api/openrouter-images-shared.ts`: what OpenRouter's two image APIs —
 * `OpenRouterChatImages` (`/chat/completions`) and `OpenRouterImages` (`POST /images`) — read the
 * same way: an error object, a `data:` URL, and the usage.
 */
final class OpenRouterImagesShared
{
    /** Upstream's `failImageResult()`: an error result that keeps the response id and usage. */
    public static function fail(ImageModel $model, int $timestamp, ?string $responseId, ?Usage $usage, string $message): AssistantImages
    {
        return new AssistantImages($model->api, $model->provider, $model->id, [], StopReason::Error, $timestamp, $responseId, $usage, $message);
    }

    /**
     * Upstream's `parseOpenRouterError()`: an error's trimmed message, else `Provider error (<code>)`,
     * else nothing — a blank error is no error.
     */
    public static function parseError(mixed $value): ?string
    {
        if (!$value instanceof stdClass) {
            return null;
        }

        $message = $value->message ?? null;

        if (is_string($message) && trim($message) !== '') {
            return trim($message);
        }

        $code = $value->code ?? null;
        $code = is_string($code) || is_int($code) || is_float($code) ? trim((string) $code) : '';

        return $code !== '' ? "Provider error ({$code})" : null;
    }

    /** Upstream's `parseDataUrl()`: `data:<type>;base64,<data>` as an image, anything else none. */
    public static function parseDataUrl(string $value): ?ImageContent
    {
        if (preg_match('/^data:([^;]+);base64,(.+)$/', $value, $matches) !== 1) {
            return null;
        }

        return new ImageContent($matches[2], $matches[1]);
    }

    /**
     * Upstream's `parseOpenRouterImageUsage()`: the cached prompt tokens less the cache writes as
     * reads, the rest of the prompt as input; reasoning and image tokens as the parts of the
     * completion they are (image tokens left unknown when OpenRouter does not split them out, as 0
     * would claim there were none); priced by `calculateCost()`, then OpenRouter's billed cost when
     * it reports one. `POST /images` "may report `usage.cost` directly without `is_byok`", which
     * `$allowDirectCostWithoutByok` takes as the total.
     */
    public static function parseUsage(mixed $value, ImageModel $model, bool $allowDirectCostWithoutByok = false): ?Usage
    {
        if (!$value instanceof stdClass) {
            return null;
        }

        $details = ($value->prompt_tokens_details ?? null) instanceof stdClass ? $value->prompt_tokens_details : new stdClass();
        $completionDetails = ($value->completion_tokens_details ?? null) instanceof stdClass ? $value->completion_tokens_details : new stdClass();
        $promptTokens = self::finiteNonNegative($value->prompt_tokens ?? null);
        $reportedCachedTokens = self::finiteNonNegative($details->cached_tokens ?? null);
        $cacheWriteTokens = self::finiteNonNegative($details->cache_write_tokens ?? null);
        $cacheReadTokens = $cacheWriteTokens > 0 ? max(0, $reportedCachedTokens - $cacheWriteTokens) : $reportedCachedTokens;
        $input = max(0, $promptTokens - $cacheReadTokens - $cacheWriteTokens);
        $output = self::finiteNonNegative($value->completion_tokens ?? null);
        $imageTokens = $completionDetails->image_tokens ?? null;

        $usage = (new Usage(
            $input,
            $output,
            $cacheReadTokens,
            $cacheWriteTokens,
            max($input + $output + $cacheReadTokens + $cacheWriteTokens, self::finiteNonNegative($value->total_tokens ?? null)),
            // "completion_tokens already includes reasoning_tokens."
            reasoning: self::finiteNonNegative($completionDetails->reasoning_tokens ?? null),
            imageOutput: (is_int($imageTokens) || is_float($imageTokens)) && is_finite((float) $imageTokens) && $imageTokens >= 0 ? (int) $imageTokens : null,
        ))->withCost($model);

        if (is_bool($value->is_byok ?? null)) {
            return OpenRouterCost::apply($usage, json_decode((string) json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
        }

        $cost = $value->cost ?? null;

        if ($allowDirectCostWithoutByok && (is_int($cost) || is_float($cost)) && is_finite((float) $cost) && $cost >= 0) {
            return $usage->withProviderTotal((float) $cost);
        }

        return $usage;
    }

    /** Upstream's `finiteNonNegative()`: a finite, non-negative number, else 0. */
    private static function finiteNonNegative(mixed $value): int
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 ? (int) $value : 0;
    }
}

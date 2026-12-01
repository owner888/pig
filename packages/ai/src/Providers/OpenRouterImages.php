<?php

declare(strict_types=1);

namespace Pig\Ai\Providers;

use Pig\Ai\ClientIdentity;
use Pig\Ai\AssistantImages;
use Pig\Ai\Http\HttpClient;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Ai\Http\Response;
use Pig\Ai\ImageContent;
use Pig\Ai\ImageModel;
use Pig\Ai\ImagesContext;
use Pig\Ai\ImagesOptions;
use Pig\Ai\ProviderError;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\Timestamp;
use Pig\Ai\Usage;
use Pig\Ai\Utils\ErrorBody;
use Pig\Ai\Utils\ProviderHeaders;
use Pig\Ai\Utils\JsJson;
use Pig\Ai\Utils\OpenRouterCost;
use Pig\Ai\Utils\OpenRouterFinishReason;
use Pig\Ai\Utils\ProviderRetry;
use Pig\Ai\Utils\SdkHeaders;
use Pig\Ai\Utils\Utf8;
use stdClass;
use Throwable;

/**
 * Upstream's `api/openrouter-images.ts`: "Image generation over OpenRouter's chat completions
 * endpoint" — one non-streaming `POST <baseUrl>/chat/completions` through the `openai` SDK, with
 * the prompt as the user message's parts and `modalities: ["image"]` (and `"text"` for a model whose
 * `output` has it); the answer's text and its `data:` image URLs become the output.
 *
 * The SDK's part is `SdkRequest::send()` and `OpenAiCompletions::sdkHeaders()`, as the completions
 * provider's: the Stainless headers, `Authorization: Bearer <key>`, the timeout around the wait for
 * the response, `Connection error.` / `Request timed out.`, and a refusal as the SDK's `APIError`.
 * The usage is priced by `Usage::withCost()` (upstream's `calculateCost()`: tiers, and image tokens at
 * the image rate), and OpenRouter's billed cost replaces the total when it reports one. A response
 * with no choice, an error, or a finish reason other than `stop` / `end` is an error result that
 * keeps the response id and usage.
 */
final class OpenRouterImages
{
    public function __construct(private readonly HttpTransport $http = new HttpClient())
    {
    }

    public function generateImages(ImageModel $model, ImagesContext $context, ?ImagesOptions $options = null): AssistantImages
    {
        $timestamp = Timestamp::nowMs();

        try {
            $apiKey = $options?->apiKey;

            if ($apiKey === null || $apiKey === '') {
                throw new ProviderError("No API key for provider: {$model->provider}");
            }

            $params = self::buildParams($model, $context, $options);
            $nextParams = $options?->onPayload !== null ? ($options->onPayload)($params, $model) : null;

            if ($nextParams !== null) {
                $params = $nextParams;
            }

            $timeoutMs = $options?->timeoutMs ?? SdkHeaders::STAINLESS_DEFAULT_TIMEOUT_MS;
            // `createClient()`: `defaultHeaders: providerHeadersToRecord(getIdentityHeaders(model, identity),
            // model.headers, optionsHeaders)`.
            $defaultHeaders = ProviderHeaders::providerHeadersToRecord(ClientIdentity::headers($model, $options?->identity), $model->headers, $options?->headers) ?? [];
            $request = new Request(
                'POST',
                rtrim($model->baseUrl, '/') . '/chat/completions',
                OpenAiCompletions::sdkHeaders($apiKey, $defaultHeaders, $timeoutMs),
                SystemOneShared::encode($params),
            );
            $signal = $options?->signal;
            $response = ProviderRetry::retryProviderRequest(
                fn (): Response => SdkRequest::send($this->http, $request, $signal, $timeoutMs, static function (int $status, string $body): array {
                    $norm = ErrorBody::openAiApiError($status, $body);

                    return [$norm['message'], ErrorBody::format($norm)];
                }),
                // "Image generation is billed per completed image, so default to no automatic retries."
                $options?->maxRetries ?? 0,
                $options?->maxRetryDelayMs,
                $signal,
                onErrorResponse: $options?->onResponse !== null ? static fn (array $errorResponse): mixed => ($options->onResponse)($errorResponse, $model) : null,
            );

            if ($options?->onResponse !== null) {
                ($options->onResponse)(['status' => $response->status, 'headers' => $response->headers], $model);
            }

            $imageResponse = JsJson::parse($response->body->all(), false);
            $output = [];
            $responseId = $imageResponse instanceof stdClass && is_string($imageResponse->id ?? null) ? $imageResponse->id : null;
            $rawUsage = $imageResponse instanceof stdClass ? ($imageResponse->usage ?? null) : null;
            $usage = $rawUsage instanceof stdClass ? self::parseUsage($rawUsage, $model) : null;
            $choice = $imageResponse instanceof stdClass && is_array($imageResponse->choices ?? null) ? ($imageResponse->choices[0] ?? null) : null;
            $fail = static fn (string $message): AssistantImages => new AssistantImages($model->api, $model->provider, $model->id, [], StopReason::Error, $timestamp, $responseId, $usage, $message);

            if (!$choice instanceof stdClass) {
                return $fail(self::formatError($imageResponse instanceof stdClass ? ($imageResponse->error ?? null) : null) ?? 'Provider returned no choices');
            }

            $choiceError = self::formatError($choice->error ?? null) ?? self::formatError($imageResponse->error ?? null);

            if ($choiceError !== null) {
                return $fail($choiceError);
            }

            $finishReason = $choice->finish_reason ?? null;

            if (is_string($finishReason) && $finishReason !== '' && $finishReason !== 'stop' && $finishReason !== 'end') {
                $nativeReason = OpenRouterFinishReason::read((array) $choice);

                return $fail($nativeReason !== null && $nativeReason !== $finishReason
                    ? "Provider finish_reason: {$finishReason} (native_finish_reason: {$nativeReason})"
                    : "Provider finish_reason: {$finishReason}");
            }

            if (($choice->message ?? null) instanceof stdClass) {
                $content = $choice->message->content ?? null;

                if (is_string($content) && $content !== '') {
                    $output[] = new TextContent($content);
                }

                foreach (is_array($choice->message->images ?? null) ? $choice->message->images : [] as $image) {
                    $imageUrl = $image instanceof stdClass
                        ? (is_string($image->image_url ?? null) ? $image->image_url : (($image->image_url ?? null) instanceof stdClass ? ($image->image_url->url ?? null) : null))
                        : null;

                    if (!is_string($imageUrl) || !str_starts_with($imageUrl, 'data:')) {
                        continue;
                    }

                    if (preg_match('/^data:([^;]+);base64,(.+)$/', $imageUrl, $matches) !== 1) {
                        continue;
                    }

                    $output[] = new ImageContent($matches[2], $matches[1]);
                }
            }

            return new AssistantImages($model->api, $model->provider, $model->id, $output, StopReason::Stop, $timestamp, $responseId, $usage);
        } catch (Throwable $error) {
            return new AssistantImages(
                $model->api,
                $model->provider,
                $model->id,
                [],
                ($options?->signal?->aborted() ?? false) ? StopReason::Aborted : StopReason::Error,
                $timestamp,
                errorMessage: SdkRequest::errorMessage($error),
            );
        }
    }

    /** @return array<string, mixed> */
    private static function buildParams(ImageModel $model, ImagesContext $context, ?ImagesOptions $options): array
    {
        $content = array_map(static fn (TextContent|ImageContent $item): array => $item instanceof TextContent
            ? ['type' => 'text', 'text' => Utf8::sanitize($item->text)]
            : ['type' => 'image_url', 'image_url' => ['url' => "data:{$item->mimeType};base64,{$item->data}"]], $context->input);
        // `aspectRatio` and `size` go to OpenRouter's `image_config` unchanged; an empty one is not sent.
        $imageConfig = [
            ...(($options?->aspectRatio ?? '') !== '' ? ['aspect_ratio' => $options?->aspectRatio] : []),
            ...(($options?->size ?? '') !== '' ? ['image_size' => $options?->size] : []),
        ];

        return [
            'model' => $model->id,
            'messages' => [['role' => 'user', 'content' => $content]],
            'stream' => false,
            'modalities' => in_array('text', $model->output, true) ? ['image', 'text'] : ['image'],
            ...($imageConfig !== [] ? ['image_config' => $imageConfig] : []),
        ];
    }

    /**
     * Upstream's `formatOpenRouterError()`: an error's trimmed message, else `Provider error (<code>)`,
     * else nothing — a blank error is no error.
     */
    private static function formatError(mixed $error): ?string
    {
        if (!$error instanceof stdClass) {
            return null;
        }

        $message = $error->message ?? null;

        if (is_string($message) && trim($message) !== '') {
            return trim($message);
        }

        $code = $error->code ?? null;
        $code = is_string($code) || is_int($code) || is_float($code) ? trim((string) $code) : '';

        return $code !== '' ? "Provider error ({$code})" : null;
    }

    /**
     * Upstream's `parseUsage()`: the cached prompt tokens less the cache writes as reads, the rest of
     * the prompt as input; reasoning and image tokens as the parts of the completion they are (image
     * tokens left unknown when OpenRouter does not split them out, as 0 would claim there were none);
     * priced by `calculateCost()`, then OpenRouter's billed cost when it reports one.
     */
    private static function parseUsage(stdClass $rawUsage, ImageModel $model): Usage
    {
        $number = static fn (mixed $value): int => (is_int($value) || is_float($value)) && $value ? (int) $value : 0;
        $details = ($rawUsage->prompt_tokens_details ?? null) instanceof stdClass ? $rawUsage->prompt_tokens_details : new stdClass();
        $completionDetails = ($rawUsage->completion_tokens_details ?? null) instanceof stdClass ? $rawUsage->completion_tokens_details : new stdClass();
        $promptTokens = $number($rawUsage->prompt_tokens ?? null);
        $reportedCachedTokens = $number($details->cached_tokens ?? null);
        $cacheWriteTokens = $number($details->cache_write_tokens ?? null);
        $cacheReadTokens = $cacheWriteTokens > 0 ? max(0, $reportedCachedTokens - $cacheWriteTokens) : $reportedCachedTokens;
        $input = max(0, $promptTokens - $cacheReadTokens - $cacheWriteTokens);
        $output = $number($rawUsage->completion_tokens ?? null);
        $imageTokens = $completionDetails->image_tokens ?? null;

        $usage = (new Usage(
            $input,
            $output,
            $cacheReadTokens,
            $cacheWriteTokens,
            $input + $output + $cacheReadTokens + $cacheWriteTokens,
            // "completion_tokens already includes reasoning_tokens."
            reasoning: $number($completionDetails->reasoning_tokens ?? null),
            imageOutput: is_int($imageTokens) || is_float($imageTokens) ? (int) $imageTokens : null,
        ))->withCost($model);

        return OpenRouterCost::apply($usage, json_decode((string) json_encode($rawUsage, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
    }
}

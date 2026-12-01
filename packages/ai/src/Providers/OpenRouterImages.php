<?php

declare(strict_types=1);

namespace Pig\Ai\Providers;

use Pig\Ai\AssistantImages;
use Pig\Ai\Http\HttpClient;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\ImageContent;
use Pig\Ai\ImageModel;
use Pig\Ai\ImagesContext;
use Pig\Ai\ImagesOptions;
use Pig\Ai\ProviderError;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\Timestamp;
use Pig\Ai\Utils\ErrorBody;
use Pig\Ai\Utils\Utf8;
use stdClass;
use Throwable;

/**
 * Upstream's `api/openrouter-images.ts` since c80b089f: "Image generation over OpenRouter's
 * `POST /api/v1/images` endpoint", for the image models OpenRouter does not serve on
 * `/chat/completions` (the chat one is `OpenRouterChatImages`). The text parts joined by a blank line
 * are the `prompt`, the images go as `input_references`, `aspectRatio` and `size` as top-level
 * `aspect_ratio` and `resolution`, and the answer's `data[].b64_json` are the images.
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
            // "Image generation is billed per completed image, so default to no automatic retries."
            $body = JsonRequest::post(
                $this->http,
                'OpenRouter Images',
                rtrim($model->baseUrl, '/') . '/images',
                $model,
                self::buildParams($model, $context, $options),
                new ImagesOptions(...[...($options ?? new ImagesOptions())->args(), 'maxRetries' => $options?->maxRetries ?? 0]),
            );

            return self::parseResponse($body, $model, $timestamp);
        } catch (Throwable $error) {
            return new AssistantImages(
                $model->api,
                $model->provider,
                $model->id,
                [],
                ($options?->signal?->aborted() ?? false) ? StopReason::Aborted : StopReason::Error,
                $timestamp,
                errorMessage: ErrorBody::format(ErrorBody::normalizeProviderError($error)),
            );
        }
    }

    /** @return array<string, mixed> */
    private static function buildParams(ImageModel $model, ImagesContext $context, ?ImagesOptions $options): array
    {
        $promptParts = [];
        $inputReferences = [];

        foreach ($context->input as $item) {
            if ($item instanceof TextContent) {
                $promptParts[] = Utf8::sanitize($item->text);
            } else {
                $inputReferences[] = ['type' => 'image_url', 'image_url' => ['url' => "data:{$item->mimeType};base64,{$item->data}"]];
            }
        }

        $prompt = trim(implode("\n\n", $promptParts));

        if ($prompt === '') {
            throw new ProviderError('Image generation request requires a text prompt');
        }

        return [
            'model' => $model->id,
            'prompt' => $prompt,
            'response_format' => 'b64_json',
            ...(($options?->aspectRatio ?? '') !== '' ? ['aspect_ratio' => $options?->aspectRatio] : []),
            ...(($options?->size ?? '') !== '' ? ['resolution' => $options?->size] : []),
            ...($inputReferences !== [] ? ['input_references' => $inputReferences] : []),
        ];
    }

    /** Upstream's `parseResponse()`. */
    private static function parseResponse(mixed $body, ImageModel $model, int $timestamp): AssistantImages
    {
        if (!$body instanceof stdClass) {
            return OpenRouterImagesShared::fail($model, $timestamp, null, null, 'Provider returned an unexpected response');
        }

        $usage = OpenRouterImagesShared::parseUsage($body->usage ?? null, $model, allowDirectCostWithoutByok: true);
        $responseError = OpenRouterImagesShared::parseError($body->error ?? null);

        if ($responseError !== null) {
            return OpenRouterImagesShared::fail($model, $timestamp, null, $usage, $responseError);
        }

        if (!is_array($body->data ?? null) || $body->data === []) {
            return OpenRouterImagesShared::fail($model, $timestamp, null, $usage, 'Provider returned no images');
        }

        $images = [];

        foreach ($body->data as $item) {
            if (!$item instanceof stdClass || !is_string($item->b64_json ?? null) || $item->b64_json === '') {
                continue;
            }

            $dataUrl = OpenRouterImagesShared::parseDataUrl($item->b64_json);

            if ($dataUrl !== null) {
                $images[] = $dataUrl;

                continue;
            }

            // "OpenRouter omits `media_type` when it cannot determine the format; guessing one would
            // mislabel the image."
            $mimeType = is_string($item->media_type ?? null) ? trim($item->media_type) : '';

            if ($mimeType === '') {
                return OpenRouterImagesShared::fail($model, $timestamp, null, $usage, 'Provider returned an image without a media type');
            }

            $images[] = new ImageContent($item->b64_json, $mimeType);
        }

        if ($images === []) {
            return OpenRouterImagesShared::fail($model, $timestamp, null, $usage, 'Provider returned no inline image data');
        }

        return new AssistantImages($model->api, $model->provider, $model->id, $images, StopReason::Stop, $timestamp, null, $usage);
    }
}

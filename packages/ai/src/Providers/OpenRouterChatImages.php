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
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\Timestamp;
use Pig\Ai\Utils\ErrorBody;
use Pig\Ai\Utils\OpenRouterFinishReason;
use Pig\Ai\Utils\Utf8;
use stdClass;
use Throwable;

/**
 * Upstream's `api/openrouter-chat-images.ts` (`openrouter-images` until upstream 9a815637): "Image
 * generation over OpenRouter's chat completions endpoint" — one non-streaming
 * `POST <baseUrl>/chat/completions` through `JsonRequest::post()`, with the prompt as the user
 * message's parts and `modalities: ["image"]` (and `"text"` for a model whose `output` has it); the
 * answer's text and its `data:` image URLs become the output.
 *
 * A response with no choice, an error, or a finish reason other than `stop` / `end` is an error
 * result that keeps the response id and usage.
 */
final class OpenRouterChatImages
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
                rtrim($model->baseUrl, '/') . '/chat/completions',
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

    /** Upstream's `parseChatResponse()`. */
    private static function parseResponse(mixed $body, ImageModel $model, int $timestamp): AssistantImages
    {
        if (!$body instanceof stdClass) {
            return OpenRouterImagesShared::fail($model, $timestamp, null, null, 'Provider returned an unexpected response');
        }

        $responseId = is_string($body->id ?? null) && $body->id !== '' ? $body->id : null;
        $usage = OpenRouterImagesShared::parseUsage($body->usage ?? null, $model);
        $choice = is_array($body->choices ?? null) && ($body->choices[0] ?? null) instanceof stdClass ? $body->choices[0] : null;

        if ($choice === null) {
            return OpenRouterImagesShared::fail($model, $timestamp, $responseId, $usage, OpenRouterImagesShared::parseError($body->error ?? null) ?? 'Provider returned no choices');
        }

        $choiceError = OpenRouterImagesShared::parseError($choice->error ?? null) ?? OpenRouterImagesShared::parseError($body->error ?? null);

        if ($choiceError !== null) {
            return OpenRouterImagesShared::fail($model, $timestamp, $responseId, $usage, $choiceError);
        }

        $finishReason = is_string($choice->finish_reason ?? null) ? $choice->finish_reason : null;

        if ($finishReason !== null && $finishReason !== '' && $finishReason !== 'stop' && $finishReason !== 'end') {
            $nativeReason = OpenRouterFinishReason::read((array) $choice);

            return OpenRouterImagesShared::fail($model, $timestamp, $responseId, $usage, $nativeReason !== null && $nativeReason !== $finishReason
                ? "Provider finish_reason: {$finishReason} (native_finish_reason: {$nativeReason})"
                : "Provider finish_reason: {$finishReason}");
        }

        $output = [];
        $message = ($choice->message ?? null) instanceof stdClass ? $choice->message : null;

        if (is_string($message?->content ?? null) && $message->content !== '') {
            $output[] = new TextContent($message->content);
        }

        foreach (is_array($message?->images ?? null) ? $message->images : [] as $image) {
            if (!$image instanceof stdClass) {
                continue;
            }

            $imageUrl = is_string($image->image_url ?? null)
                ? $image->image_url
                : (($image->image_url ?? null) instanceof stdClass && is_string($image->image_url->url ?? null) ? $image->image_url->url : null);
            $parsed = $imageUrl !== null ? OpenRouterImagesShared::parseDataUrl($imageUrl) : null;

            if ($parsed !== null) {
                $output[] = $parsed;
            }
        }

        return new AssistantImages($model->api, $model->provider, $model->id, $output, StopReason::Stop, $timestamp, $responseId, $usage);
    }
}

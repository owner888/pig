<?php

declare(strict_types=1);

namespace Pig\Ai\Providers;

use Closure;
use Pig\Ai\ClientIdentity;
use JsonException;
use Pig\Ai\ClassifierBoolAnswer;
use Pig\Ai\ClassifierBoolQuestion;
use Pig\Ai\ClassifierChoiceAnswer;
use Pig\Ai\ClassifierChoiceQuestion;
use Pig\Ai\ClassifierContext;
use Pig\Ai\ClassifierModel;
use Pig\Ai\ClassifierOptions;
use Pig\Ai\ClassifierResult;
use Pig\Ai\ClassifierScoreAnswer;
use Pig\Ai\ClassifierScoreQuestion;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Ai\Http\Response;
use Pig\Ai\ProviderError;
use Pig\Ai\StopReason;
use Pig\Ai\SystemOneCompat;
use Pig\Ai\Timestamp;
use Pig\Ai\Usage;
use Pig\Ai\Utils\ErrorBody;
use Pig\Ai\Utils\ProviderHeaders;
use Pig\Ai\Utils\JsJson;
use Pig\Ai\Utils\OpenRouterCost;
use Pig\Ai\Utils\ProviderHttpError;
use Pig\Ai\Utils\ProviderRetry;
use Pig\Ai\Utils\TextDecoder;
use Pig\Async\AbortController;
use Pig\Async\AbortSignal;
use Pig\Async\Loop;
use stdClass;
use Throwable;

/**
 * Upstream's `api/system-one-shared.ts`: one System One classification over a transport — the
 * request (`wireRequest()`: a public `bool` question goes out as TypeSafe's wire-level `noul`), the
 * POST with retries, and the answers read back and checked against the questions asked.
 *
 * The HTTP half (`postJson()`, `requestHeaders()`, `parseUsage()`, `requiredNumber()`) is what
 * upstream moved into `classifier-shared.ts` for the Decisions API; it stays here under the name
 * the first caller gave it, and `OpenAiDecisions` is its second.
 *
 * Failures are the result, never thrown: `stopReason` error (or aborted, when the caller's signal
 * was) and `formatProviderError(normalizeProviderError(error), "<label> error")` as the message — so
 * a refusal reads `System One API error (401): <body>`. A usage the service reported is kept even
 * when its answers are malformed: "a request with malformed answers was still billed".
 */
final class SystemOneShared
{
    /** "TypeSafe's opt-in header for its experimental image input." */
    private const array IMAGE_OPT_IN_HEADERS = ['TypeSafe-Danger-Zone-Images' => 'true'];

    /** Upstream's `ASSET_FORMATS`: the image types System One assets take. */
    private const array ASSET_FORMATS = ['image/png' => 'png', 'image/jpeg' => 'jpeg'];

    /** Upstream's `DATA_URL_TYPES`: the image types Clef's `images` list takes. */
    private const array DATA_URL_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    /** "Clef accepts at most this many images per request." */
    private const int MAX_DATA_URL_IMAGES = 4;

    /** "Runs one System One classification over the given transport." */
    public static function classifySystemOne(
        SystemOneTransport $transport,
        ClassifierModel $model,
        ClassifierContext $context,
        ?ClassifierOptions $options,
        HttpTransport $http,
    ): ClassifierResult {
        $timestamp = Timestamp::nowMs();
        $usage = null;
        $responseId = null;

        try {
            if ($model->api !== $transport->api()) {
                throw new ProviderError("Unsupported classifier API: {$model->api->value}");
            }

            $request = self::wireRequest($context);
            $optionsHeaders = $options?->headers;

            if ($context->images !== []) {
                if (!in_array('image', $model->input, true)) {
                    throw new ProviderError("{$transport->label()} does not support image input for {$model->id}");
                }

                $detected = $transport->detectCompat($model);
                self::addImages($transport->label(), $model, $model->compat?->imageInput ?? $detected->imageInput, $context->images, $request);

                if ($model->compat?->sendImageOptInHeader ?? $detected->sendImageOptInHeader) {
                    $optionsHeaders = [...self::IMAGE_OPT_IN_HEADERS, ...($optionsHeaders ?? [])];
                }
            }

            $apiKey = $options?->apiKey;

            if ($apiKey === null || $apiKey === '') {
                throw new ProviderError("No API key for provider: {$model->provider}");
            }

            $payload = $transport->payload($model, $request);
            $transformed = $options?->onPayload !== null ? ($options->onPayload)($payload, $model) : null;

            if ($transformed !== null) {
                $payload = $transformed;
            }

            $headers = self::requestHeaders($model, $apiKey, $optionsHeaders, $options?->identity);
            $body = self::encode($payload);
            [, $decoded] = ProviderRetry::retryProviderRequest(
                static fn (): array => self::postJson(
                    $http,
                    $transport->url($model),
                    $headers,
                    $body,
                    $options?->signal,
                    $options?->timeoutMs,
                    $transport->label(),
                    $options?->onResponse !== null ? static fn (array $response): mixed => ($options->onResponse)($response, $model) : null,
                ),
                $options?->maxRetries ?? 2,
                $options?->maxRetryDelayMs,
                $options?->signal,
            );

            $result = $transport->output($decoded);
            // OpenRouter's generation id (bff71c70).
            $responseId = is_string($result->id ?? null) && $result->id !== '' ? $result->id : null;
            // "Set before parsing answers: a request with malformed answers was still billed."
            $usage = self::parseUsage($result->usage ?? null, $model);

            if ($usage !== null && OpenRouterCost::isOpenRouterModel($model)) {
                $usage = OpenRouterCost::apply($usage, json_decode((string) json_encode($result->usage, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
            }

            $answers = self::parseAnswers($transport->label(), $result->answers ?? null, $context);

            return new ClassifierResult($model->api, $model->provider, $model->id, $answers, StopReason::Stop, $timestamp, $usage, responseId: $responseId);
        } catch (Throwable $error) {
            return new ClassifierResult(
                $model->api,
                $model->provider,
                $model->id,
                [],
                ($options?->signal?->aborted() ?? false) ? StopReason::Aborted : StopReason::Error,
                $timestamp,
                $usage,
                ErrorBody::format(ErrorBody::normalizeProviderError($error), "{$transport->label()} error"),
                $responseId,
            );
        }
    }

    /** Upstream's `isRecord()`: a JSON object — decoded here as `stdClass`. */
    public static function isRecord(mixed $value): bool
    {
        return $value instanceof stdClass;
    }

    /**
     * One attempt of upstream's `fetch(url, {method: "POST", headers, body, signal})` and
     * `next.json()`, as both the System One and the llama.cpp APIs make it: `AbortSignal.timeout(timeoutMs)`
     * beside the caller's signal for the request and the body, a refusal as `httpError()` — `<label>
     * returned <status>` with the status, the headers and the body text — and a timeout that was not
     * the caller's as `timeoutError()`, "Request timed out after <ms>ms". Both carry a status (or
     * none) and headers, so `retryProviderRequest()` retries them as it retries an SDK's errors; a
     * fetch that never got a response is Node's `fetch failed`, which it does not.
     *
     * `$onResponse` is upstream's `options.onResponse` call inside the attempt: "Reported before the
     * body is read, so a body that fails to arrive still reports its status" — every attempt's
     * response, a refused or retried one too.
     *
     * @param array<string, string> $headers
     * @param (Closure(array{status: int, headers: array<string, string>}): mixed)|null $onResponse
     * @return array{0: Response, 1: mixed} the response and its body, objects as `stdClass`
     */
    public static function postJson(HttpTransport $http, string $url, array $headers, string $body, ?AbortSignal $signal, ?int $timeoutMs, string $label, ?Closure $onResponse = null): array
    {
        $signal?->throwIfAborted();
        $requestSignal = $signal;
        $timer = null;
        $listener = null;
        $timedOut = false;

        if ($timeoutMs !== null) {
            $controller = new AbortController();
            $timer = Loop::get()->delay(max(0, $timeoutMs) / 1000, static function () use ($controller, &$timedOut): void {
                $timedOut = true;
                $controller->abort('The operation was aborted due to timeout');
            });
            $listener = $signal?->onAbort(static function (string $reason) use ($controller): void {
                $controller->abort($reason);
            });
            $requestSignal = $controller->signal;
        }

        $responded = false;
        $observing = false;

        try {
            $response = $http->send(new Request('POST', $url, $headers, $body), $requestSignal);
            $responded = true;

            if ($onResponse !== null) {
                $observing = true;
                $onResponse(['status' => $response->status, 'headers' => $response->headers]);
                $observing = false;
            }

            $text = (new TextDecoder())->decode($response->body->all(), false);

            if (!$response->isSuccessful()) {
                throw new ProviderHttpError("{$label} returned {$response->status}", $response->status, $response->headers, body: $text);
            }

            return [$response, JsJson::parse($text, false)];
        } catch (ProviderHttpError | JsonException $error) {
            throw $error;
        } catch (Throwable $error) {
            if ($observing) {
                // The hook's own failure, as upstream's `await options.onResponse?.(...)` throws it.
                throw $error;
            }

            if ($timedOut && !($signal?->aborted() ?? false)) {
                // Upstream's `timeoutError()` has no cause, so `withCauseDetail()` leaves it as it is:
                // the abort under it would only repeat "timed out" in other words.
                throw new ProviderHttpError("Request timed out after {$timeoutMs}ms");
            }

            if ($signal?->aborted() ?? false) {
                throw $error;
            }

            // Node's fetch: `fetch failed` before a response, undici's `terminated` while its body is read.
            throw new ProviderError($responded ? SdkRequest::BODY_TERMINATED : 'fetch failed', previous: $error);
        } finally {
            if ($timer !== null) {
                Loop::get()->cancel($timer);
            }

            if ($listener !== null) {
                $signal?->removeListener($listener);
            }
        }
    }

    /** `JSON.stringify(payload)`. */
    public static function encode(mixed $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            throw new ProviderError('Cannot encode the request: ' . json_last_error_msg());
        }

        return $json;
    }

    /**
     * Upstream's `requiredNumber()`: a finite number, else `<label> returned an invalid <field>`.
     */
    public static function requiredNumber(string $label, mixed $value, string $field): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
            throw new ProviderError("{$label} returned an invalid {$field}");
        }

        return (float) $value;
    }

    /** @return array<string, float> */
    private static function probabilities(string $label, mixed $value, string $id): array
    {
        if (!self::isRecord($value)) {
            throw new ProviderError("{$label} returned invalid probabilities for {$id}");
        }

        $out = [];

        foreach (get_object_vars($value) as $key => $probability) {
            $out[(string) $key] = self::requiredNumber($label, $probability, "probability for {$id}.{$key}");
        }

        return $out;
    }

    /**
     * Upstream's `parseAnswers()`: an answer of the asked type for every question, in the order the
     * questions were asked — `noul` back to the public `bool`.
     *
     * @return array<string, ClassifierChoiceAnswer|ClassifierScoreAnswer|ClassifierBoolAnswer>
     */
    private static function parseAnswers(string $label, mixed $value, ClassifierContext $context): array
    {
        if (!self::isRecord($value)) {
            throw new ProviderError("{$label} returned an unexpected response");
        }

        $answers = [];

        foreach ($context->questions as $id => $question) {
            $id = (string) $id;
            $answer = property_exists($value, $id) ? $value->{$id} : null;

            if (!self::isRecord($answer)) {
                throw new ProviderError("{$label} did not return an answer for {$id}");
            }

            $type = $answer->type ?? null;

            if ($question instanceof ClassifierChoiceQuestion) {
                if ($type !== 'choice' || !is_string($answer->choice ?? null)) {
                    throw new ProviderError("{$label} did not return a choice answer for {$id}");
                }

                $answers[$id] = new ClassifierChoiceAnswer(
                    $answer->choice,
                    self::probabilities($label, $answer->probabilities ?? null, $id),
                    self::requiredNumber($label, $answer->confidence ?? null, "confidence for {$id}"),
                );
            } elseif ($question instanceof ClassifierScoreQuestion) {
                if ($type !== 'score') {
                    throw new ProviderError("{$label} did not return a score answer for {$id}");
                }

                $answers[$id] = new ClassifierScoreAnswer(
                    self::requiredNumber($label, $answer->score ?? null, "score for {$id}"),
                    self::requiredNumber($label, $answer->confidence ?? null, "confidence for {$id}"),
                );
            } else {
                if ($type !== 'noul') {
                    throw new ProviderError("{$label} did not return a bool answer for {$id}");
                }

                $answers[$id] = new ClassifierBoolAnswer(self::requiredNumber($label, $answer->noul ?? null, "probability for {$id}"));
            }
        }

        return $answers;
    }

    /** Upstream's `tokenCount()`: a finite positive number, else 0. */
    private static function tokenCount(mixed $value): int
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value > 0 ? (int) $value : 0;
    }

    /**
     * Upstream's `parseUsage()`: "Usage from System One's `{ input_tokens, output_tokens }`, priced
     * from the model catalog like chat usage. A missing or malformed usage object leaves the result
     * without usage instead of failing it." `input_tokens_details.cached_tokens` and `cache_write_tokens`
     * "are included in `input_tokens`, as in the Responses API, so they are split out of `input`"
     * (e5d93ea0) — the Decisions API reports them.
     */
    public static function parseUsage(mixed $value, ClassifierModel $model): ?Usage
    {
        if (!self::isRecord($value) || (!property_exists($value, 'input_tokens') && !property_exists($value, 'output_tokens'))) {
            return null;
        }

        $totalInput = self::tokenCount($value->input_tokens ?? null);
        $output = self::tokenCount($value->output_tokens ?? null);
        $details = self::isRecord($value->input_tokens_details ?? null) ? $value->input_tokens_details : new stdClass();
        $cacheRead = min(self::tokenCount($details->cached_tokens ?? null), $totalInput);
        $cacheWrite = min(self::tokenCount($details->cache_write_tokens ?? null), $totalInput - $cacheRead);

        return (new Usage($totalInput - $cacheRead - $cacheWrite, $output, $cacheRead, $cacheWrite, $totalInput + $output))->withCost($model);
    }

    /**
     * Upstream's `wireRequest()`: "Maps public `bool` questions to TypeSafe's wire-level `noul` type."
     *
     * @return array{state: array<string, mixed>|stdClass, questions: stdClass}
     */
    private static function wireRequest(ClassifierContext $context): array
    {
        $questions = new stdClass();

        foreach ($context->questions as $id => $question) {
            $questions->{(string) $id} = match (true) {
                $question instanceof ClassifierChoiceQuestion => ['type' => 'choice', 'instructions' => $question->instructions, 'criteria' => (object) $question->criteria],
                $question instanceof ClassifierScoreQuestion => ['type' => 'score', 'instructions' => $question->instructions, 'criteria' => array_values($question->criteria)],
                $question instanceof ClassifierBoolQuestion => ['type' => 'noul', 'instructions' => $question->instructions, 'criteria' => (object) $question->criteria],
            };
        }

        return ['state' => $context->stateForJson(), 'questions' => $questions];
    }

    /**
     * Upstream's `addImages()`: "Adds the context images to `request` in the service's form."
     *
     * - `assets`: TypeSafe's `assets` map, `{"<image-1>": {type: "image", format, data_base64}}`, with
     *   the names placed before the state: `state: ["<image-1>", state]`. PNG and JPEG only.
     * - `images`: Clef's `images` list of data URLs, which the model reads before the state. PNG,
     *   JPEG and WebP, at most four.
     * - `state-image-urls`: OpenRouter's form, data URL parts placed before the state.
     *
     * @param list<\Pig\Ai\ImageContent> $images
     * @param array<string, mixed> $request
     */
    private static function addImages(string $label, ClassifierModel $model, string $input, array $images, array &$request): void
    {
        if ($input === SystemOneCompat::IMAGES) {
            if (count($images) > self::MAX_DATA_URL_IMAGES) {
                throw new ProviderError("{$label} accepts at most " . self::MAX_DATA_URL_IMAGES . " images for {$model->id}, got " . count($images));
            }

            $request['images'] = array_map(static function ($image) use ($label, $model): string {
                if (!in_array($image->mimeType, self::DATA_URL_TYPES, true)) {
                    throw new ProviderError("{$label} accepts PNG, JPEG, and WebP images for {$model->id}, got {$image->mimeType}");
                }

                return "data:{$image->mimeType};base64,{$image->data}";
            }, $images);

            return;
        }

        if ($input === SystemOneCompat::STATE_IMAGE_URLS) {
            // "OpenRouter validates the images against the model that serves the request."
            $parts = array_map(static fn ($image): array => [
                'type' => 'image_url',
                'image_url' => ['url' => "data:{$image->mimeType};base64,{$image->data}"],
            ], $images);
            $request['state'] = [...$parts, $request['state']];

            return;
        }

        $assets = [];

        foreach (array_values($images) as $index => $image) {
            $format = self::ASSET_FORMATS[$image->mimeType] ?? null;

            if ($format === null) {
                throw new ProviderError("{$label} accepts PNG and JPEG images for {$model->id}, got {$image->mimeType}");
            }

            $assets['<image-' . ($index + 1) . '>'] = ['type' => 'image', 'format' => $format, 'data_base64' => $image->data];
        }

        $request['assets'] = $assets;
        // "Every asset must be referenced from the request. The names go before the state, where
        // Clef also places its images."
        $request['state'] = [...array_keys($assets), $request['state']];
    }

    /**
     * Upstream's `requestHeaders()`: the identity's headers, `{authorization: Bearer <key>, content-type: application/json}`,
     * the model's, then the caller's — merged whatever the case, a null removing one.
     *
     * @param array<string, string|null>|null $optionsHeaders
     * @return array<string, string>
     */
    public static function requestHeaders(ClassifierModel $model, string $apiKey, ?array $optionsHeaders, ?ClientIdentity $identity = null): array
    {
        return ProviderHeaders::providerHeadersToRecord(
            ClientIdentity::headers($model, $identity),
            ['authorization' => "Bearer {$apiKey}", 'content-type' => 'application/json'],
            $model->headers,
            $optionsHeaders,
        ) ?? [];
    }
}

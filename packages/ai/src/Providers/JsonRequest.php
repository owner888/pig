<?php

declare(strict_types=1);

namespace Pig\Ai\Providers;

use Pig\Ai\ClassifierModel;
use Pig\Ai\ClassifierOptions;
use Pig\Ai\ClientIdentity;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\ImageModel;
use Pig\Ai\ImagesOptions;
use Pig\Ai\ProviderError;
use Pig\Ai\Utils\ProviderHeaders;
use Pig\Ai\Utils\ProviderRetry;

/**
 * Upstream's `api/json-request.ts` `postJsonRequest()`: "Posts one JSON provider request with bearer
 * auth, `onPayload`/`onResponse` hooks, a fresh timeout per attempt, and provider retries. Returns the
 * parsed response body; throws on failure."
 *
 * One attempt is `SystemOneShared::postJson()`, which the classifier APIs already send through: a
 * refusal is `<label> returned <status>` carrying the status, headers and body, a timeout that was
 * not the caller's `Request timed out after <ms>ms`, and `onResponse` called with every attempt's
 * response before its body is read. `maxRetries` defaults to 2, as upstream's; `noRetryStatuses`
 * "lists HTTP statuses that fail at once although they are normally retried".
 */
final class JsonRequest
{
    /**
     * @param list<int> $noRetryStatuses
     * @return mixed the response body, objects as `stdClass`
     */
    public static function post(
        HttpTransport $http,
        string $label,
        string $url,
        ImageModel|ClassifierModel $model,
        mixed $body,
        ImagesOptions|ClassifierOptions|null $options,
        array $noRetryStatuses = [],
    ): mixed {
        $apiKey = $options?->apiKey;

        if ($apiKey === null || $apiKey === '') {
            throw new ProviderError("No API key for provider: {$model->provider}");
        }

        $payload = $body;
        $transformed = $options->onPayload !== null ? ($options->onPayload)($payload, $model) : null;

        if ($transformed !== null) {
            $payload = $transformed;
        }

        $headers = ProviderHeaders::providerHeadersToRecord(
            ClientIdentity::headers($model, $options->identity),
            ['authorization' => "Bearer {$apiKey}", 'content-type' => 'application/json'],
            $model->headers,
            $options->headers,
        ) ?? [];
        $encoded = SystemOneShared::encode($payload);
        $onResponse = $options->onResponse !== null ? static fn (array $response): mixed => ($options->onResponse)($response, $model) : null;
        [, $decoded] = ProviderRetry::retryProviderRequest(
            static fn (): array => SystemOneShared::postJson($http, $url, $headers, $encoded, $options->signal, $options->timeoutMs, $label, $onResponse),
            $options->maxRetries ?? 2,
            $options->maxRetryDelayMs,
            $options->signal,
            $noRetryStatuses,
        );

        return $decoded;
    }
}

<?php

declare(strict_types=1);

namespace Pig\Ai\Providers;

use Pig\Ai\ClassifierModel;
use Pig\Ai\Http\HttpClient;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Ai\ImageModel;
use Pig\Ai\Model;
use Pig\Async\AbortSignal;
use RuntimeException;

/**
 * The OpenCode Go models a key may use. pig's own, as OpenRouter's `GET /models/user` is upstream's
 * (`OpenRouterUserModels`): upstream lists every Go model to every key, so `/model` offered models
 * the key's workspace cannot use.
 *
 * OpenCode's model list (opencode.ai/docs/console/api/models): `GET /inference/go/v1/models` lists
 * every public Go model without a key, and "with a key, only the models that key's workspace can
 * use", in OpenAI's list shape. It is asked with the key the requests use, so no other sign-in is
 * needed. Its host is the one the catalog's rows send requests to — `…/inference/go/openai/v1` for
 * chat completions, `…/inference/go/v1` for messages — so a row a `models.json` pointed elsewhere
 * (a proxy) is not narrowed: there is no list to ask.
 *
 * `Pig\CodingAgent\ModelRefresh` asks for the list on each refresh, narrows the catalog with it,
 * saves the result in the models store and puts it in place of the catalog, offline too.
 */
final class OpenCodeGoModels
{
    public const string BASE_URL = 'https://opencode.ai/inference/go';

    private const float TIMEOUT_SECONDS = 15.0;

    /**
     * `…/inference/go` from a Go row's base URL, or null for a base URL that is not OpenCode Go's
     * shape.
     */
    public static function root(string $baseUrl): ?string
    {
        return preg_match('#^(https?://[^/]+(?:/[^/]+)*?/inference/go)(?:/|$)#', $baseUrl, $match) === 1 ? $match[1] : null;
    }

    /**
     * The ids of the key's models — or null when the endpoint rejects the key or is not there, and
     * the catalog stays as it is.
     *
     * @return list<string>|null
     * @throws RuntimeException on any other failure: "OpenCode Go model list request failed: <status>"
     */
    public static function fetch(string $key, ?string $root = null, ?HttpTransport $http = null, ?AbortSignal $signal = null): ?array
    {
        $response = ($http ?? new HttpClient(timeout: self::TIMEOUT_SECONDS))->send(new Request(
            'GET',
            rtrim($root ?? self::BASE_URL, '/') . '/v1/models',
            ['accept' => 'application/json', 'authorization' => "Bearer {$key}"],
        ), $signal);
        $text = $response->body->all();

        if (in_array($response->status, [401, 403, 404], true)) {
            return null;
        }

        if (!$response->isSuccessful()) {
            throw new RuntimeException("OpenCode Go model list request failed: {$response->status}");
        }

        $body = json_decode($text, true);

        if (!is_array($body) || !is_array($body['data'] ?? null) || !array_is_list($body['data'])) {
            throw new RuntimeException('Invalid OpenCode Go model list response');
        }

        $ids = [];

        foreach ($body['data'] as $entry) {
            if (is_array($entry) && is_string($entry['id'] ?? null)) {
                $ids[] = $entry['id'];
            }
        }

        return $ids;
    }

    /**
     * The catalog's models the key lists, of every type, as they are; the rest dropped.
     *
     * @param list<Model|ClassifierModel|ImageModel> $catalog
     * @param list<string>                           $allowed what `fetch()` answered
     * @return list<Model|ClassifierModel|ImageModel>
     */
    public static function personalize(array $catalog, array $allowed): array
    {
        $allowed = array_flip($allowed);

        return array_values(array_filter($catalog, static fn ($model): bool => isset($allowed[$model->id])));
    }
}

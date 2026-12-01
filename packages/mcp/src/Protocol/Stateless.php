<?php

declare(strict_types=1);

namespace Pig\Mcp\Protocol;

/**
 * Wire rules of the stateless MCP revision (2026-07-28): request metadata, result types, and the
 * `server/discover` result — upstream's `protocol/stateless.ts`.
 */
final class Stateless
{
    /** Error code of a request whose `Mcp-*` headers do not match its body (MCP 2026-07-28). */
    public const int HEADER_MISMATCH_ERROR_CODE = -32020;

    /**
     * Error codes MCP 2026-07-28 reserves: header mismatch, missing required client capability, and
     * unsupported protocol version. Only servers of that revision send them.
     */
    public const array ERROR_CODES = [self::HEADER_MISMATCH_ERROR_CODE, -32021, -32022];

    private const array SUBSCRIPTION_FLAGS = ['toolsListChanged', 'promptsListChanged', 'resourcesListChanged'];

    /**
     * `$params` with the stateless request metadata added to its `_meta`, keeping the `_meta` keys
     * it has.
     *
     * @param array<string, mixed>|null $params
     * @param array{clientInfo: array<string, string>, clientCapabilities: array<string, mixed>|\stdClass, logLevel: ?string} $meta
     * @return array<string, mixed>
     */
    public static function withMeta(?array $params, array $meta): array
    {
        $existing = JsonRpc::isObject($params['_meta'] ?? null) ? $params['_meta'] : [];

        return [
            ...($params ?? []),
            '_meta' => [
                ...$existing,
                'io.modelcontextprotocol/protocolVersion' => Protocol::STATELESS_VERSION,
                'io.modelcontextprotocol/clientInfo' => $meta['clientInfo'],
                'io.modelcontextprotocol/clientCapabilities' => $meta['clientCapabilities'],
                ...($meta['logLevel'] === null ? [] : ['io.modelcontextprotocol/logLevel' => $meta['logLevel']]),
            ],
        ];
    }

    /**
     * Read the `resultType` of a stateless result (wire input). A result without one is complete;
     * unknown result types are invalid.
     *
     * @return array{kind: 'complete', result: array<string, mixed>}|array{kind: 'input_required', inputRequests: array<string, array{method: string, params?: array<string, mixed>}>, requestState: ?string}
     */
    public static function readResult(string $method, mixed $value): array
    {
        if (!JsonRpc::isObject($value)) {
            throw self::invalid("Invalid MCP {$method} result");
        }

        $resultType = $value['resultType'] ?? null;

        if (!array_key_exists('resultType', $value) || $resultType === 'complete') {
            return ['kind' => 'complete', 'result' => $value];
        }

        if ($resultType !== 'input_required') {
            throw self::invalid("Unsupported MCP {$method} result type: " . (is_scalar($resultType) ? (string) $resultType : json_encode($resultType)));
        }

        $inputRequests = $value['inputRequests'] ?? null;
        $requestState = $value['requestState'] ?? null;

        if ($inputRequests !== null && !self::isInputRequests($inputRequests)) {
            throw self::invalid("Invalid input requests in MCP {$method} result");
        }

        if ($requestState !== null && !is_string($requestState)) {
            throw self::invalid("Invalid request state in MCP {$method} result");
        }

        if ($inputRequests === null && $requestState === null) {
            throw self::invalid("MCP {$method} result requires input but names neither input requests nor request state");
        }

        return ['kind' => 'input_required', 'inputRequests' => $inputRequests ?? [], 'requestState' => $requestState];
    }

    /**
     * Validate a `server/discover` result (wire input), with the server's name and version from its
     * `_meta`.
     *
     * @return array{result: array<string, mixed>, serverInfo: ?array<string, string>}
     */
    public static function validateDiscoverResult(mixed $value): array
    {
        if (!JsonRpc::isObject($value)
            || !is_array($value['supportedVersions'] ?? null)
            || ($value['supportedVersions'] !== [] && !array_is_list($value['supportedVersions']))
            || array_filter($value['supportedVersions'], static fn (mixed $version): bool => !is_string($version)) !== []
            || !JsonRpc::isObject($value['capabilities'] ?? null)
            || (array_key_exists('instructions', $value) && !is_string($value['instructions']))
        ) {
            throw self::invalid('Invalid MCP server/discover result');
        }

        // Servers SHOULD name themselves, but need not.
        $info = JsonRpc::isObject($value['_meta'] ?? null) ? ($value['_meta']['io.modelcontextprotocol/serverInfo'] ?? null) : null;

        if (!JsonRpc::isObject($info) || !is_string($info['name'] ?? null) || !is_string($info['version'] ?? null)) {
            return ['result' => $value, 'serverInfo' => null];
        }

        return ['result' => $value, 'serverInfo' => [
            'name' => $info['name'],
            'version' => $info['version'],
            ...(is_string($info['title'] ?? null) ? ['title' => $info['title']] : []),
        ]];
    }

    /** The subscription a notification belongs to (`_meta`), by the id of its `subscriptions/listen` request. */
    public static function subscriptionIdOf(mixed $params): mixed
    {
        return JsonRpc::isObject($params) && JsonRpc::isObject($params['_meta'] ?? null)
            ? ($params['_meta']['io.modelcontextprotocol/subscriptionId'] ?? null)
            : null;
    }

    /**
     * The notification types a `notifications/subscriptions/acknowledged` agrees to (wire input);
     * others are left out.
     *
     * @return array{toolsListChanged?: bool, promptsListChanged?: bool, resourcesListChanged?: bool, resourceSubscriptions?: list<string>}
     */
    public static function readSubscriptionFilter(mixed $params): array
    {
        $value = JsonRpc::isObject($params) ? ($params['notifications'] ?? null) : null;

        if (!JsonRpc::isObject($value)) {
            return [];
        }

        $filter = [];

        foreach (self::SUBSCRIPTION_FLAGS as $key) {
            if (is_bool($value[$key] ?? null)) {
                $filter[$key] = $value[$key];
            }
        }

        $uris = $value['resourceSubscriptions'] ?? null;

        if (is_array($uris) && ($uris === [] || array_is_list($uris)) && array_filter($uris, static fn (mixed $uri): bool => !is_string($uri)) === []) {
            $filter['resourceSubscriptions'] = $uris;
        }

        return $filter;
    }

    private static function isInputRequests(mixed $value): bool
    {
        if (!JsonRpc::isObject($value)) {
            return false;
        }

        foreach ($value as $request) {
            if (!JsonRpc::isObject($request)
                || !is_string($request['method'] ?? null)
                || (array_key_exists('params', $request) && !JsonRpc::isObject($request['params']))
            ) {
                return false;
            }
        }

        return true;
    }

    private static function invalid(string $message): McpError
    {
        return new McpError(JsonRpc::INVALID_REQUEST, $message);
    }
}

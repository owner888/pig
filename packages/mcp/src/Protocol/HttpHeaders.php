<?php

declare(strict_types=1);

namespace Pig\Mcp\Protocol;

/**
 * HTTP headers that MCP 2026-07-28 mirrors from the request body: `Mcp-Method`, `Mcp-Name`, and
 * `Mcp-Param-*` for tool arguments a tool's input schema marks with `x-mcp-header` — upstream's
 * `protocol/http-headers.ts`.
 *
 * A binding is one tool argument mirrored into a header: the `properties` path to it and the
 * header name part.
 */
final class HttpHeaders
{
    private const string HEADER_ANNOTATION = 'x-mcp-header';

    private const string BASE64_SENTINEL = '/^=\?base64\?.*\?=$/sD';

    /** RFC 9110 token characters. */
    private const string HEADER_TOKEN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D';

    private const array PRIMITIVE_TYPES = ['string', 'integer', 'boolean'];

    /** Input schemas come from the server; deeper nesting is not worth walking. */
    private const int MAX_SCHEMA_DEPTH = 64;

    /** Keywords whose values are instance data, not schemas, so an `x-mcp-header` key in them is no annotation. */
    private const array DATA_KEYWORDS = ['const', 'default', 'enum', 'examples'];

    /**
     * A header value for `$value`: as is when it is plain ASCII without leading or trailing
     * whitespace, otherwise Base64 of its UTF-8 in the `=?base64?…?=` form. Values that look like
     * that form are encoded too, so they are not mistaken for it.
     */
    public static function encodeValue(string $value): string
    {
        $plain = $value === trim($value, " \t\n\r\0\x0B\f") && preg_match(self::BASE64_SENTINEL, $value) !== 1
            && preg_match('/^[\x20-\x7e]*$/D', $value) === 1;

        return $plain ? $value : '=?base64?' . base64_encode($value) . '?=';
    }

    /**
     * `Mcp-Method`, and `Mcp-Name` for the methods that name a tool, prompt, or resource.
     *
     * @return array<string, string>
     */
    public static function standardRequestHeaders(string $method, mixed $params): array
    {
        $headers = ['Mcp-Method' => $method];
        $name = match ($method) {
            'resources/read' => JsonRpc::isObject($params) ? ($params['uri'] ?? null) : null,
            'tools/call', 'prompts/get' => JsonRpc::isObject($params) ? ($params['name'] ?? null) : null,
            default => null,
        };

        if (is_string($name)) {
            $headers['Mcp-Name'] = self::encodeValue($name);
        }

        return $headers;
    }

    /**
     * The arguments a tool mirrors into headers (wire input). Annotations are valid only on
     * `string`, `integer`, and `boolean` properties reached from the schema root through
     * `properties` alone, with non-empty token names that are unique ignoring case. Clients on HTTP
     * exclude tools with an invalid annotation.
     *
     * @param array<string, mixed> $inputSchema
     * @return array{kind: 'valid', bindings: list<array{path: list<string>, header: string}>}|array{kind: 'invalid', reason: string}
     */
    public static function toolBindings(array $inputSchema): array
    {
        $bindings = [];
        $seen = [];
        $problem = null;

        $visit = static function (mixed $schema, ?array $path, int $depth) use (&$visit, &$bindings, &$seen, &$problem): void {
            if ($problem !== null || $depth > self::MAX_SCHEMA_DEPTH || !is_array($schema)) {
                return;
            }

            if ($schema !== [] && array_is_list($schema)) {
                foreach ($schema as $item) {
                    $visit($item, null, $depth + 1);
                }

                return;
            }

            if (array_key_exists(self::HEADER_ANNOTATION, $schema)) {
                if ($path === null) {
                    $problem = self::HEADER_ANNOTATION . ' outside of nested properties';

                    return;
                }

                $annotation = self::readAnnotation($schema, $seen);

                if (isset($annotation['reason'])) {
                    $problem = $annotation['reason'];

                    return;
                }

                $seen[strtolower($annotation['header'])] = true;
                $bindings[] = ['path' => $path, 'header' => $annotation['header']];
            }

            foreach ($schema as $key => $value) {
                if ($key === 'properties' && $path !== null && JsonRpc::isObject($value)) {
                    foreach ($value as $name => $property) {
                        $visit($property, [...$path, (string) $name], $depth + 1);
                    }
                } elseif ($key !== self::HEADER_ANNOTATION && !in_array($key, self::DATA_KEYWORDS, true)) {
                    $visit($value, null, $depth + 1);
                }
            }
        };

        if (JsonRpc::isObject($inputSchema['properties'] ?? null)) {
            foreach ($inputSchema['properties'] as $name => $property) {
                $visit($property, [(string) $name], 1);
            }
        }

        foreach ($inputSchema as $key => $value) {
            if ($key === self::HEADER_ANNOTATION) {
                $problem ??= self::HEADER_ANNOTATION . ' on the schema root';
            } elseif ($key !== 'properties' && !in_array($key, self::DATA_KEYWORDS, true)) {
                $visit($value, null, 1);
            }
        }

        return $problem !== null ? ['kind' => 'invalid', 'reason' => $problem] : ['kind' => 'valid', 'bindings' => $bindings];
    }

    /**
     * `Mcp-Param-*` headers for a tool call. Arguments that are absent, null, or not primitive get
     * no header.
     *
     * @param list<array{path: list<string>, header: string}> $bindings
     * @param array<string, mixed>|\stdClass|null $arguments
     * @return array<string, string>
     */
    public static function toolParamHeaders(array $bindings, array|\stdClass|null $arguments): array
    {
        $headers = [];

        foreach ($bindings as ['path' => $path, 'header' => $header]) {
            $value = $arguments;

            foreach ($path as $key) {
                $value = JsonRpc::isObject($value) ? ($value[$key] ?? null) : null;
            }

            $encoded = match (true) {
                is_string($value) => self::encodeValue($value),
                is_bool($value) => $value ? 'true' : 'false',
                is_int($value) => (string) $value,
                // JSON `1.0` decodes as a float and is an integer to JavaScript.
                is_float($value) && is_finite($value) && floor($value) === $value => (string) (int) $value,
                default => null,
            };

            if ($encoded !== null) {
                $headers["Mcp-Param-{$header}"] = $encoded;
            }
        }

        return $headers;
    }

    /**
     * The header name of a property's annotation, or why the annotation is invalid.
     *
     * @param array<string, mixed> $schema
     * @param array<string, true> $seen
     * @return array{header: string}|array{reason: string}
     */
    private static function readAnnotation(array $schema, array $seen): array
    {
        $header = $schema[self::HEADER_ANNOTATION];
        $invalid = static fn (string $reason): array => ['reason' => self::HEADER_ANNOTATION . " {$reason}"];

        if (!is_string($header) || $header === '') {
            return $invalid('must be a non-empty string');
        }

        if (preg_match(self::HEADER_TOKEN, $header) !== 1) {
            return $invalid("\"{$header}\" is not a valid header name");
        }

        if (isset($seen[strtolower($header)])) {
            return $invalid("\"{$header}\" is not unique");
        }

        $type = $schema['type'] ?? null;
        $types = is_array($type) ? array_values(array_filter($type, static fn (mixed $t): bool => $t !== 'null')) : [$type];

        if (count($types) !== 1 || !is_string($types[0]) || !in_array($types[0], self::PRIMITIVE_TYPES, true)) {
            return $invalid("\"{$header}\" must be on a string, integer, or boolean property");
        }

        return ['header' => $header];
    }
}

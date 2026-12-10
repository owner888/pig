<?php

declare(strict_types=1);

namespace Pig\Codemode;

/**
 * Schemas as one-line types for one `api()` answer — upstream's `TypeWriter` in `discovery.ts`,
 * in `Declarations`' notation (PHPStan array shapes) where upstream writes TypeScript. "A nested
 * object schema with a `title` is declared once per answer" — here as `@phpstan-type <Title>`
 * — "and named where it is used; a different schema under a title already declared is written
 * out."
 */
final class DiscoveryTypes
{
    /** "Characters of a parameter note in a summary." */
    private const int NOTE_CHARS = 120;

    /** "Levels of an output type a summary shows before `{…}`." */
    private const int OUTLINE_DEPTH = 2;

    /** "Local `$ref` expansions per rendered schema, so shared definitions cannot blow up the output." */
    private const int MAX_REF_EXPANSIONS = 32;

    private const string IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /** @var array<string, array{schema: array<string, mixed>, notes: string, text: string}> titled types declared so far */
    private array $named = [];

    /** "A copy whose declarations can be kept or dropped." */
    public function fork(): self
    {
        return clone $this;
    }

    /** @return list<string> */
    public function declarations(): array
    {
        $out = [];

        foreach ($this->named as $name => $type) {
            $out[] = "/** @phpstan-type {$name} {$type['text']} */";
        }

        return $out;
    }

    /**
     * "Inputs show parameter notes; outputs show field notes only in full, and summaries outline them."
     *
     * @param 'summary'|'full' $detail
     * @param 'input'|'output' $role
     */
    public function render(mixed $schema, string $detail, string $role): string
    {
        $context = [
            'root' => $schema,
            'resolving' => [],
            'expansions' => 0,
            'notes' => $role === 'input' ? ($detail === 'full' ? 'whole' : 'short') : ($detail === 'full' ? 'whole' : 'none'),
            'depthLimit' => $role === 'output' && $detail === 'summary' ? self::OUTLINE_DEPTH : PHP_INT_MAX,
        ];

        return $this->type($schema, 0, $context);
    }

    /** @param array<string, mixed> $context */
    private function type(mixed $schema, int $depth, array &$context): string
    {
        if ($schema === true || $schema === null) {
            return 'mixed';
        }

        if ($schema === false) {
            return 'never';
        }

        if (!Discovery::isRecord($schema)) {
            return 'mixed';
        }

        if (is_string($schema['$ref'] ?? null)) {
            return $this->reference($schema['$ref'], $depth, $context);
        }

        if (array_key_exists('const', $schema)) {
            return self::literal($schema['const']);
        }

        if (is_array($schema['enum'] ?? null)) {
            return self::union(array_map(self::literal(...), array_values($schema['enum'])));
        }

        $variants = is_array($schema['anyOf'] ?? null) ? $schema['anyOf'] : (is_array($schema['oneOf'] ?? null) ? $schema['oneOf'] : null);

        if ($variants !== null) {
            $types = [];

            foreach ($variants as $variant) {
                $types[] = $this->type($variant, $depth, $context);
            }

            return self::union($types);
        }

        if (is_array($schema['allOf'] ?? null)) {
            $parts = [];

            foreach ($schema['allOf'] as $part) {
                $type = $this->type($part, $depth, $context);

                if ($type !== 'mixed') {
                    $parts[] = str_contains($type, '|') ? "({$type})" : $type;
                }
            }

            return $parts === [] ? 'mixed' : implode('&', $parts);
        }

        $type = $schema['type'] ?? null;

        if (is_array($type)) {
            $types = [];

            foreach ($type as $entry) {
                $types[] = $this->type([...$schema, 'type' => $entry], $depth, $context);
            }

            return self::union($types);
        }

        switch ($type) {
            case 'string':
                return 'string';
            case 'number':
                return 'float';
            case 'integer':
                return 'int';
            case 'boolean':
                return 'bool';
            case 'null':
                return 'null';
            case 'array':
                $items = $schema['items'] ?? null;

                return 'list<' . $this->type(is_array($items) && array_is_list($items) && $items !== [] ? null : $items, $depth, $context) . '>';
            case 'object':
                return $this->object($schema, $depth, $context);
            case null:
                if (Discovery::isRecord($schema['properties'] ?? null) || array_key_exists('additionalProperties', $schema)) {
                    return $this->object($schema, $depth, $context);
                }

                if (array_key_exists('items', $schema)) {
                    return $this->type([...$schema, 'type' => 'array'], $depth, $context);
                }

                return 'mixed';
            default:
                return 'mixed';
        }
    }

    /** @param array<string, mixed> $context */
    private function reference(string $ref, int $depth, array &$context): string
    {
        if (isset($context['resolving'][$ref]) || $context['expansions'] >= self::MAX_REF_EXPANSIONS) {
            return 'mixed';
        }

        $target = Declarations::resolveSchemaRef($ref, $context['root']);

        if ($target === null) {
            return 'mixed';
        }

        $context['expansions']++;
        $context['resolving'][$ref] = true;

        try {
            return $this->type($target, $depth, $context);
        } finally {
            unset($context['resolving'][$ref]);
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $context
     */
    private function object(array $schema, int $depth, array &$context): string
    {
        $properties = Discovery::isRecord($schema['properties'] ?? null) ? $schema['properties'] : [];

        if ($properties === []) {
            $additional = $schema['additionalProperties'] ?? null;

            if (Discovery::isRecord($additional)) {
                return 'array<string, ' . $this->type($additional, $depth + 1, $context) . '>';
            }

            return array_key_exists('properties', $schema) && $additional !== true ? 'array{}' : 'array';
        }

        if ($depth >= $context['depthLimit']) {
            return 'array{…}';
        }

        // "A titled type is declared once, drawn whole; an outline cuts it at a depth that depends
        // on where it is used, and a use with other notes than its declaration's is written out,
        // so no use shows another's detail."
        $title = $depth > 0 && $context['depthLimit'] === PHP_INT_MAX && is_string($schema['title'] ?? null) && preg_match(self::IDENTIFIER, $schema['title']) === 1
            ? $schema['title']
            : null;
        $declared = $title === null ? null : ($this->named[$title] ?? null);

        if ($declared !== null && $declared['schema'] === $schema && $declared['notes'] === $context['notes']) {
            return (string) $title;
        }

        $required = array_flip(array_filter(is_array($schema['required'] ?? null) ? $schema['required'] : [], 'is_string'));
        $members = [];

        foreach ($properties as $name => $property) {
            $name = (string) $name;
            $key = preg_match(self::IDENTIFIER, $name) === 1 ? $name : self::literal($name);
            $optional = isset($required[$name]) ? '' : '?';
            $members[] = "{$key}{$optional}: " . $this->type($property, $depth + 1, $context) . self::note($property, $context['notes']);
        }

        $text = 'array{' . implode(', ', $members) . '}';

        if ($title === null || $declared !== null) {
            return $text;
        }

        $this->named[$title] = ['schema' => $schema, 'notes' => $context['notes'], 'text' => $text];

        return $title;
    }

    /** "A property's description as ` /* note *\/`, cut to `NOTE_CHARS` in summaries." */
    private static function note(mixed $property, string $notes): string
    {
        if ($notes === 'none' || !Discovery::isRecord($property) || !is_string($property['description'] ?? null)) {
            return '';
        }

        $text = (string) preg_replace('/\.$/', '', trim((string) preg_replace('/\s+/u', ' ', $property['description'])));

        if ($text === '') {
            return '';
        }

        if ($notes === 'short' && mb_strlen($text) > self::NOTE_CHARS) {
            $text = rtrim(mb_substr($text, 0, self::NOTE_CHARS - 1)) . '…';
        }

        return ' /* ' . DiscoveryAnswer::comment($text) . ' */';
    }

    private static function literal(mixed $value): string
    {
        return match (true) {
            is_string($value) => "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'",
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            is_int($value), is_float($value) => (string) json_encode($value),
            default => 'mixed',
        };
    }

    /** @param list<string> $types */
    private static function union(array $types): string
    {
        $unique = array_values(array_unique($types));

        if (in_array('mixed', $unique, true)) {
            return 'mixed';
        }

        return $unique === [] ? 'never' : implode('|', $unique);
    }
}

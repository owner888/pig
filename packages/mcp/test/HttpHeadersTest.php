<?php

declare(strict_types=1);

namespace Pig\Mcp\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pig\Mcp\Protocol\HttpHeaders;

/** The `Mcp-*` headers of MCP 2026-07-28 — upstream's `http-headers.test.ts`. */
final class HttpHeadersTest extends TestCase
{
    /** The examples of the 2026-07-28 Streamable HTTP spec. */
    public static function encodings(): array
    {
        return [
            ['us-west1', 'us-west1'],
            ['us west 1', 'us west 1'],
            ['', ''],
            ['Hello, 世界', '=?base64?SGVsbG8sIOS4lueVjA==?='],
            [' padded ', '=?base64?IHBhZGRlZCA=?='],
            ["line1\nline2", '=?base64?bGluZTEKbGluZTI=?='],
            ["\tindented", '=?base64?CWluZGVudGVk?='],
            ['=?base64?literal?=', '=?base64?PT9iYXNlNjQ/bGl0ZXJhbD89?='],
        ];
    }

    #[DataProvider('encodings')]
    public function testEncodesAHeaderValue(string $value, string $encoded): void
    {
        $this->assertSame($encoded, HttpHeaders::encodeValue($value));
    }

    public function testStandardHeadersNameTheMethodAndTheToolPromptOrResourceWhereItHasOne(): void
    {
        $this->assertSame(['Mcp-Method' => 'tools/list'], HttpHeaders::standardRequestHeaders('tools/list', []));
        $this->assertSame(['Mcp-Method' => 'tools/call', 'Mcp-Name' => 'my-tool'], HttpHeaders::standardRequestHeaders('tools/call', ['name' => 'my-tool']));
        $this->assertSame(['Mcp-Method' => 'prompts/get', 'Mcp-Name' => 'greet'], HttpHeaders::standardRequestHeaders('prompts/get', ['name' => 'greet']));
        $this->assertSame(
            ['Mcp-Method' => 'resources/read', 'Mcp-Name' => 'file:///a%20b.txt'],
            HttpHeaders::standardRequestHeaders('resources/read', ['uri' => 'file:///a%20b.txt']),
        );
        $this->assertSame('=?base64?Y2Fmw6k=?=', HttpHeaders::standardRequestHeaders('tools/call', ['name' => 'café'])['Mcp-Name']);
    }

    public function testBindingsAreCollectedThroughPropertiesIncludingNestedObjects(): void
    {
        $this->assertSame([
            'kind' => 'valid',
            'bindings' => [
                ['path' => ['region'], 'header' => 'Region'],
                ['path' => ['options', 'verbose'], 'header' => 'Verbose'],
                ['path' => ['count'], 'header' => 'Count'],
            ],
        ], HttpHeaders::toolBindings([
            'type' => 'object',
            'properties' => [
                'region' => ['type' => 'string', 'x-mcp-header' => 'Region'],
                'options' => [
                    'type' => 'object',
                    'properties' => ['verbose' => ['type' => ['boolean', 'null'], 'x-mcp-header' => 'Verbose']],
                ],
                'count' => ['type' => 'integer', 'x-mcp-header' => 'Count'],
                'query' => ['type' => 'string'],
            ],
        ]));
    }

    public function testTheKeyInInstanceDataIsNoAnnotation(): void
    {
        $this->assertSame(['kind' => 'valid', 'bindings' => []], HttpHeaders::toolBindings([
            'type' => 'object',
            'properties' => ['config' => ['type' => 'object', 'default' => ['x-mcp-header' => 'nope']]],
        ]));
    }

    /** The invalid tools of the conformance scenario `http-invalid-tool-headers`. */
    public static function invalidAnnotations(): array
    {
        return [
            'empty' => [['value' => ['type' => 'string', 'x-mcp-header' => '']]],
            'object' => [['data' => ['type' => 'object', 'x-mcp-header' => 'Data']]],
            'array' => [['items' => ['type' => 'array', 'items' => ['type' => 'string'], 'x-mcp-header' => 'Items']]],
            'null' => [['nil' => ['type' => 'null', 'x-mcp-header' => 'Nil']]],
            'number' => [['ratio' => ['type' => 'number', 'x-mcp-header' => 'Ratio']]],
            'untyped' => [['value' => ['x-mcp-header' => 'Value']]],
            'duplicate' => [['field1' => ['type' => 'string', 'x-mcp-header' => 'Region'], 'field2' => ['type' => 'string', 'x-mcp-header' => 'Region']]],
            'duplicate ignoring case' => [['field1' => ['type' => 'string', 'x-mcp-header' => 'MyField'], 'field2' => ['type' => 'string', 'x-mcp-header' => 'myfield']]],
            'space' => [['value' => ['type' => 'string', 'x-mcp-header' => 'My Region']]],
            'colon' => [['value' => ['type' => 'string', 'x-mcp-header' => 'Region:Primary']]],
            'non-ASCII' => [['value' => ['type' => 'string', 'x-mcp-header' => 'Région']]],
            'control character' => [['value' => ['type' => 'string', 'x-mcp-header' => "Region\t1"]]],
            'array items' => [['list' => ['type' => 'array', 'items' => ['type' => 'string', 'x-mcp-header' => 'Item']]]],
            'composition' => [['value' => ['anyOf' => [['type' => 'string', 'x-mcp-header' => 'Value']]]]],
        ];
    }

    #[DataProvider('invalidAnnotations')]
    public function testAnInvalidAnnotationIsRejected(array $properties): void
    {
        $this->assertSame('invalid', HttpHeaders::toolBindings(['type' => 'object', 'properties' => $properties])['kind']);
    }

    public function testAnnotationsInDefinitionsAndOnTheRootAreRejected(): void
    {
        $this->assertSame('invalid', HttpHeaders::toolBindings(['type' => 'object', '$defs' => ['id' => ['type' => 'string', 'x-mcp-header' => 'Id']]])['kind']);
        $this->assertSame('invalid', HttpHeaders::toolBindings(['type' => 'object', 'x-mcp-header' => 'Root'])['kind']);
    }

    /** @return list<array{path: list<string>, header: string}> */
    private static function bindings(): array
    {
        return [
            ['path' => ['region'], 'header' => 'Region'],
            ['path' => ['priority'], 'header' => 'Priority'],
            ['path' => ['verbose'], 'header' => 'Verbose'],
            ['path' => ['options', 'mode'], 'header' => 'Mode'],
        ];
    }

    public function testParamHeadersMirrorStringsIntegersAndBooleansEncodingUnsafeStrings(): void
    {
        $this->assertSame([
            'Mcp-Param-Region' => '=?base64?IHVzLXdlc3Qx?=',
            'Mcp-Param-Priority' => '42',
            'Mcp-Param-Verbose' => 'false',
            'Mcp-Param-Mode' => 'fast',
        ], HttpHeaders::toolParamHeaders(self::bindings(), ['region' => ' us-west1', 'priority' => 42, 'verbose' => false, 'options' => ['mode' => 'fast']]));
    }

    public function testParamHeadersOmitAbsentNullAndNonPrimitiveValues(): void
    {
        $this->assertSame([], HttpHeaders::toolParamHeaders(self::bindings(), ['region' => null, 'priority' => 1.5, 'options' => 'flat']));
        $this->assertSame([], HttpHeaders::toolParamHeaders(self::bindings(), null));
    }
}

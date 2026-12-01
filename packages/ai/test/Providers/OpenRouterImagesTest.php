<?php

declare(strict_types=1);

namespace Pig\Ai\Test\Providers;

use PHPUnit\Framework\TestCase;
use Pig\Ai\AssistantImages;
use Pig\Ai\ImageApi;
use Pig\Ai\ImageContent;
use Pig\Ai\ImageModel;
use Pig\Ai\ImagesContext;
use Pig\Ai\ImagesOptions;
use Pig\Ai\Models;
use Pig\Ai\Pricing;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Async\AbortController;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Test\ScriptedServer;
use Pig\Test\WithoutProviderKeys;

/**
 * Upstream's `openrouter-images.test.ts` since c80b089f: OpenRouter's `POST /api/v1/images`
 * (which fakes `fetch`; here a server answers).
 */
final class OpenRouterImagesTest extends TestCase
{
    use WithoutProviderKeys;

    private ?ScriptedServer $server = null;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        $this->forgetProviderKeys();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->restoreProviderKeys();
    }

    public function testPromptOptionsAndReferencesArePostedToImagesAndTheInlineImagesAndUsageRead(): void
    {
        $model = $this->answering(200, [
            'created' => 1790885807,
            'data' => [['b64_json' => 'ZmFrZS1wbmc=', 'media_type' => 'image/png']],
            'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 4175, 'total_tokens' => 4187, 'cost' => 0.041],
        ]);
        $context = new ImagesContext([new TextContent('Generate a dog'), new ImageContent('/9j/4AAQ', 'image/jpeg')]);
        $options = new ImagesOptions(
            apiKey: 'test',
            aspectRatio: '16:9',
            size: '2K',
            onPayload: static fn (mixed $payload): array => [...$payload, 'provider' => ['data_collection' => 'deny']],
        );

        $output = self::generate($model, $context, $options);

        $this->assertSame(StopReason::Stop, $output->stopReason, (string) $output->errorMessage);
        $this->assertEquals([new ImageContent('ZmFrZS1wbmc=', 'image/png')], $output->output);
        $this->assertSame([12, 4175, 4187], [$output->usage?->input, $output->usage?->output, $output->usage?->totalTokens]);
        // `usage.cost` without `is_byok` is the total on this endpoint.
        $this->assertSame(0.041, $output->usage?->cost->total);
        $this->assertTrue($output->usage?->cost->totalFromProvider);
        $this->assertNull($output->usage?->imageOutput);

        $request = $this->server()->requests[0];
        $this->assertSame('/api/v1/images', $request['path']);
        $this->assertSame('Bearer test', $request['headers']['authorization'] ?? null);
        $this->assertSame([
            'model' => 'black-forest-labs/flux-3-image',
            'prompt' => 'Generate a dog',
            'response_format' => 'b64_json',
            'aspect_ratio' => '16:9',
            'resolution' => '2K',
            'input_references' => [['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,/9j/4AAQ']]],
            'provider' => ['data_collection' => 'deny'],
        ], json_decode($request['body'], true));
    }

    public function testACancelledRequestIsAborted(): void
    {
        $model = $this->answering(200, ['data' => []]);
        $controller = new AbortController();
        $controller->abort();

        $output = self::generate($model, new ImagesContext([new TextContent('Generate a dog')]), new ImagesOptions(apiKey: 'test', signal: $controller->signal));

        $this->assertSame(StopReason::Aborted, $output->stopReason);
        $this->assertSame('Request aborted', $output->errorMessage);
        $this->assertSame([], $this->server()->requests);
    }

    public function testAnHttpFailureIsNotRetriedByDefault(): void
    {
        $model = $this->answering(500, ['error' => ['message' => 'Resolution not supported']]);

        $output = self::generate($model, new ImagesContext([new TextContent('A compass')]), new ImagesOptions(apiKey: 'test'));

        $this->assertSame(StopReason::Error, $output->stopReason);
        $this->assertStringContainsString('500', (string) $output->errorMessage);
        $this->assertStringContainsString('Resolution not supported', (string) $output->errorMessage);
        $this->assertCount(1, $this->server()->requests);
    }

    public function testNoImagesOrAnImageWithoutAMediaTypeIsAnError(): void
    {
        $empty = self::generate($this->answering(200, ['data' => []]), new ImagesContext([new TextContent('A compass')]), new ImagesOptions(apiKey: 'test'));

        $this->assertSame(StopReason::Error, $empty->stopReason);
        $this->assertSame('Provider returned no images', $empty->errorMessage);

        $this->server?->stop();
        $untyped = self::generate($this->answering(200, ['created' => 1, 'data' => [
            ['b64_json' => 'ZmFrZS1wbmc=', 'media_type' => 'image/png'],
            // "Guessing one would mislabel the image."
            ['b64_json' => 'ZmFrZS1wbmc='],
        ]]), new ImagesContext([new TextContent('A compass')]), new ImagesOptions(apiKey: 'test'));

        $this->assertSame(StopReason::Error, $untyped->stopReason);
        $this->assertSame([], $untyped->output);
        $this->assertSame('Provider returned an image without a media type', $untyped->errorMessage);
    }

    public function testAPromptWithoutTextIsRefusedBeforeSending(): void
    {
        $model = $this->answering(200, ['data' => []]);

        $output = self::generate($model, new ImagesContext([new ImageContent('aGk=', 'image/png')]), new ImagesOptions(apiKey: 'test'));

        $this->assertSame(StopReason::Error, $output->stopReason);
        $this->assertSame('Image generation request requires a text prompt', $output->errorMessage);
        $this->assertSame([], $this->server()->requests);
    }

    /** @param array<string, mixed> $body what the server answers */
    private function answering(int $status, array $body): ImageModel
    {
        $this->server = new ScriptedServer();
        $base = $this->server->start(static fn (): array => [$status, ['content-type' => 'application/json'], (string) json_encode($body)]);

        return new ImageModel('black-forest-labs/flux-3-image', 'Black Forest Labs: FLUX 3 Image', ImageApi::OpenRouterImages, 'openrouter', $base . '/api/v1', ['text', 'image'], ['image'], new Pricing(0.0, 0.0, imageOutput: 9.82));
    }

    private function server(): ScriptedServer
    {
        $this->assertNotNull($this->server);

        return $this->server;
    }

    private static function generate(ImageModel $model, ImagesContext $context, ImagesOptions $options): AssistantImages
    {
        return Async::run(static fn (): AssistantImages => Models::generateImages($model, $context, $options));
    }
}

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
use Pig\Ai\ModelType;
use Pig\Ai\Pricing;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Async\AbortController;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Test\ScriptedServer;
use Pig\Test\WithoutProviderKeys;

/**
 * Upstream's `openrouter-chat-images.test.ts` (which fakes `fetch`; here a server answers its one
 * request) and the catalogue half of `images-models.test.ts` / `image-model-data.test.ts`.
 */
final class OpenRouterChatImagesTest extends TestCase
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

    public function testTextAndImagesBothReachTheOutput(): void
    {
        $model = $this->served(['text', 'image'], ['HTTP-Referer' => 'https://example.com']);

        $output = self::generate($model, new ImagesContext([new TextContent('Generate a dog')]), new ImagesOptions(apiKey: 'test'));

        $this->assertSame(StopReason::Stop, $output->stopReason, (string) $output->errorMessage);
        $this->assertSame('img-1', $output->responseId);
        $this->assertEquals(new TextContent('Here is your image.'), $output->output[0]);
        $this->assertEquals(new ImageContent('ZmFrZS1wbmc=', 'image/png'), $output->output[1]);

        $request = $this->server()->requests[0];
        $this->assertSame('/api/v1/chat/completions', $request['path']);
        $this->assertSame('Bearer test', $request['headers']['authorization'] ?? null);
        $this->assertSame('https://example.com', $request['headers']['http-referer'] ?? null);
        $params = json_decode($request['body'], true);
        $this->assertFalse($params['stream']);
        $this->assertSame(['image', 'text'], $params['modalities']);
        $this->assertSame(['type' => 'text', 'text' => 'Generate a dog'], $params['messages'][0]['content'][0]);
        $this->assertArrayNotHasKey('image_config', $params);
        // Upstream's own `parseUsage()`: the prompt at the input rate, the completion at the output's.
        $this->assertSame([12, 34, 46], [$output->usage?->input, $output->usage?->output, $output->usage?->totalTokens]);
        $this->assertEqualsWithDelta(0.015 / 1e6 * 12 + 0.03 / 1e6 * 34, $output->usage?->cost->total, 1e-15);
    }

    public function testAnImageOnlyModelDoesNotAskForTextAndReferenceImagesGoAsDataUrls(): void
    {
        $model = $this->served(['image']);

        $output = self::generate($model, new ImagesContext([new TextContent('Make it red'), new ImageContent('aGk=', 'image/jpeg')]), new ImagesOptions(apiKey: 'test'));

        $this->assertTrue((bool) array_filter($output->output, static fn ($item): bool => $item instanceof ImageContent));
        $params = json_decode($this->server()->requests[0]['body'], true);
        // "Image-only models must not request text output."
        $this->assertSame(['image'], $params['modalities']);
        $this->assertSame(['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,aGk=']], $params['messages'][0]['content'][1]);
    }

    /** Upstream's "maps aspectRatio and size options to OpenRouter image_config" (c863bdf1). */
    public function testAspectRatioAndSizeGoToOpenRoutersImageConfig(): void
    {
        $model = $this->served(['image', 'text']);

        $output = self::generate($model, new ImagesContext([new TextContent('A landscape')]), new ImagesOptions(apiKey: 'test', aspectRatio: '16:9', size: '2K'));

        $this->assertSame(StopReason::Stop, $output->stopReason, (string) $output->errorMessage);
        $params = json_decode($this->server()->requests[0]['body'], true);
        $this->assertSame(['aspect_ratio' => '16:9', 'image_size' => '2K'], $params['image_config']);
    }

    /** Upstream's "returns stopReason error and preserves reported zero cost on OpenRouter finish_reason error" (596540d4). */
    public function testAnErrorFinishReasonIsAnErrorThatKeepsTheReportedZeroCost(): void
    {
        $model = $this->answering([
            'id' => 'gen-err-1',
            'usage' => [
                'prompt_tokens' => 12, 'completion_tokens' => 556, 'cost' => 0, 'is_byok' => false,
                'cost_details' => ['upstream_inference_cost' => 0.00568, 'upstream_inference_prompt_cost' => 0.00012, 'upstream_inference_completions_cost' => 0.00556],
            ],
            'choices' => [['finish_reason' => 'error', 'native_finish_reason' => null, 'message' => ['role' => 'assistant', 'content' => null]]],
        ], new Pricing(10.0, 10.0, 1.25, 0.0));

        $output = self::generate($model, new ImagesContext([new TextContent('A compass rose')]), new ImagesOptions(apiKey: 'test'));

        $this->assertSame(StopReason::Error, $output->stopReason);
        $this->assertSame('Provider finish_reason: error', $output->errorMessage);
        $this->assertSame([], $output->output);
        $this->assertSame('gen-err-1', $output->responseId);
        $this->assertSame(0.0, $output->usage?->cost->total);
        $this->assertTrue($output->usage?->cost->totalFromProvider);
    }

    /** Upstream's "returns stopReason error when OpenRouter returns no choices or a choice error" (596540d4). */
    public function testNoChoicesOrAChoiceErrorIsAnError(): void
    {
        $cases = [
            'Provider returned no choices' => ['id' => 'gen-empty', 'error' => ['message' => null, 'code' => null], 'choices' => []],
            // A blank choice error falls back to the response's.
            'Top-level error' => ['id' => 'gen-choice-err', 'error' => ['code' => 503, 'message' => 'Top-level error'], 'choices' => [
                ['finish_reason' => 'error', 'error' => ['message' => '   ', 'code' => ''], 'message' => ['role' => 'assistant', 'content' => null]],
            ]],
            'Provider finish_reason: error (native_finish_reason: IMAGE_SAFETY)' => ['id' => 'gen-native-reason', 'choices' => [
                ['finish_reason' => 'error', 'native_finish_reason' => 'IMAGE_SAFETY', 'message' => ['role' => 'assistant', 'content' => null]],
            ]],
            // Only a code: the code is named.
            'Provider error (429)' => ['id' => 'gen-code', 'choices' => [['finish_reason' => 'stop', 'error' => ['code' => 429], 'message' => ['content' => 'x']]]],
        ];

        foreach ($cases as $message => $body) {
            $this->server?->stop();
            $model = $this->answering($body, new Pricing(10.0, 10.0, 1.25, 0.0));

            $output = self::generate($model, new ImagesContext([new TextContent('A compass rose')]), new ImagesOptions(apiKey: 'test'));

            $this->assertSame(StopReason::Error, $output->stopReason, $message);
            $this->assertSame($message, $output->errorMessage);
            $this->assertSame([], $output->output, $message);
        }
    }

    /** Upstream's "applies OpenRouter reported usage.cost on successful image generation" (596540d4, d02145c4, a512c3fe). */
    public function testTheReportedCostIsTheTotalOnSuccess(): void
    {
        $model = $this->answering([
            'id' => 'gen-ok-1',
            'usage' => ['prompt_tokens' => 15, 'completion_tokens' => 1290, 'cost' => 0.042, 'is_byok' => false, 'cost_details' => null],
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => null, 'images' => [['image_url' => 'data:image/png;base64,ZmFrZS1wbmc=']]]]],
        ], new Pricing(0.3, 2.5, 0.03, 0.083333));

        $output = self::generate($model, new ImagesContext([new TextContent('A compass rose')]), new ImagesOptions(apiKey: 'test'));

        $this->assertSame(StopReason::Stop, $output->stopReason, (string) $output->errorMessage);
        $this->assertSame(0.042, $output->usage?->cost->total);
        $this->assertTrue($output->usage?->cost->totalFromProvider);
        $this->assertSame(0, $output->usage?->reasoning);
        // Not reported, so not 0: 0 would claim there were no image tokens.
        $this->assertNull($output->usage?->imageOutput);
    }

    /** Upstream's "reports reasoning and image tokens as subsets of output tokens" (d02145c4, a512c3fe, ccda1f74). */
    public function testReasoningAndImageTokensAreSubsetsOfOutputAndImageTokensCostTheImageRate(): void
    {
        $model = $this->answering([
            'id' => 'gen-reasoning-1',
            'usage' => ['prompt_tokens' => 15, 'completion_tokens' => 2290, 'completion_tokens_details' => ['reasoning_tokens' => 1000, 'image_tokens' => 1120]],
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => null, 'images' => [['image_url' => 'data:image/png;base64,ZmFrZS1wbmc=']]]]],
        ], new Pricing(2.0, 12.0, 0.2, 0.375, imageOutput: 120.0));

        $output = self::generate($model, new ImagesContext([new TextContent('A compass rose')]), new ImagesOptions(apiKey: 'test'));

        $this->assertSame(2290, $output->usage?->output);
        $this->assertSame(1000, $output->usage?->reasoning);
        $this->assertSame(1120, $output->usage?->imageOutput);
        // Without a reported cost, 1120 image tokens cost $120/M and the other 1170 output tokens $12/M.
        $this->assertEqualsWithDelta((1120 * 120 + 1170 * 12) / 1_000_000, $output->usage?->cost->output, 1e-9);
        $this->assertFalse($output->usage?->cost->totalFromProvider);
    }

    public function testACancelledRequestIsAbortedAndSaysSo(): void
    {
        $model = $this->served(['image']);
        $controller = new AbortController();
        $controller->abort();

        $output = self::generate($model, new ImagesContext([new TextContent('Generate a dog')]), new ImagesOptions(apiKey: 'test', signal: $controller->signal));

        $this->assertSame(StopReason::Aborted, $output->stopReason);
        $this->assertSame('Request aborted', $output->errorMessage);
        $this->assertSame([], $this->server()->requests);
    }

    public function testARefusalCarriesTheStatusAndTheBodyAndIsNotAThrow(): void
    {
        $this->server = new ScriptedServer();
        $base = $this->server->start(static fn (): array => [402, [], '{"error":{"message":"Insufficient credits","code":402}}']);
        $model = new ImageModel('black-forest-labs/flux.2-pro', 'FLUX.2 Pro', ImageApi::OpenRouterChatImages, 'openrouter', $base . '/api/v1', ['text', 'image'], ['image']);

        $output = self::generate($model, new ImagesContext([new TextContent('x')]), new ImagesOptions(apiKey: 'test', maxRetries: 0));

        $this->assertSame(StopReason::Error, $output->stopReason);
        // Upstream 47396cfb's `postJsonRequest()`: the status and the whole body, no SDK in between.
        $this->assertSame('402: {"error":{"message":"Insufficient credits","code":402}}', $output->errorMessage);
    }

    /** Upstream 47396cfb: "billed per completed image", so no automatic retry unless asked; 8a57d42a: the refusal is reported. */
    public function testAFailureIsNotRetriedByDefaultAndReachesOnResponse(): void
    {
        $this->server = new ScriptedServer();
        $base = $this->server->start(static fn (): array => [503, ['retry-after-ms' => '0'], '{"error":{"message":"busy"}}']);
        $model = new ImageModel('black-forest-labs/flux.2-pro', 'FLUX.2 Pro', ImageApi::OpenRouterChatImages, 'openrouter', $base . '/api/v1', ['text', 'image'], ['image']);
        $statuses = [];
        $onResponse = static function (array $response) use (&$statuses): void {
            $statuses[] = $response['status'];
        };

        $output = self::generate($model, new ImagesContext([new TextContent('x')]), new ImagesOptions(apiKey: 'test', onResponse: $onResponse));

        $this->assertSame(StopReason::Error, $output->stopReason);
        $this->assertCount(1, $this->server->requests, 'one request: a retry could bill a second image');
        $this->assertSame([503], $statuses);

        self::generate($model, new ImagesContext([new TextContent('x')]), new ImagesOptions(apiKey: 'test', maxRetries: 1, onResponse: $onResponse));
        $this->assertCount(3, $this->server->requests, 'an explicit maxRetries still retries');
        $this->assertSame([503, 503, 503], $statuses);
    }

    public function testWithoutAKeyTheProviderIsNotConfigured(): void
    {
        $model = Models::findOfType(ModelType::Image, 'openrouter', 'black-forest-labs/flux.2-pro');
        $this->assertInstanceOf(ImageModel::class, $model);

        $output = Models::generateImages($model, new ImagesContext([new TextContent('x')]));

        $this->assertSame(StopReason::Error, $output->stopReason);
        $this->assertSame('Provider is not configured: openrouter', $output->errorMessage);
    }

    public function testOpenRoutersImageModelsAreImageModelsOnly(): void
    {
        $images = Models::allOfType(ModelType::Image);

        // The catalogue's count as last generated from models.dev and OpenRouter: seven new batch
        // image rows in December 2026. Every row below must still have image output and a valid API.
        $this->assertCount(77, $images);

        foreach ($images as $model) {
            $this->assertSame(['openrouter', 'https://openrouter.ai/api/v1'], [$model->provider, $model->baseUrl], $model->id);
            $this->assertContains($model->api, [ImageApi::OpenRouterChatImages, ImageApi::OpenRouterImages], $model->id);
            $this->assertContains('image', $model->output, $model->id);
            // `applyImageInputMetadata()`: the default resize on a model that takes images, nothing otherwise.
            $this->assertSame(in_array('image', $model->input, true) ? ['images' => ['resize' => ['maxWidth' => 2000, 'maxHeight' => 2000, 'maxBytes' => 4_718_592, 'jpegQuality' => 80]]] : null, $model->inputLimits, $model->id);
        }

        // ccda1f74: image tokens at OpenRouter's `image_output` rate, the text at `completion`'s.
        $nanoBanana = Models::findOfType(ModelType::Image, 'openrouter', 'google/gemini-3.1-flash-image');
        $this->assertInstanceOf(ImageModel::class, $nanoBanana);
        $this->assertSame([3.0, 60.0], [$nanoBanana->pricing->output, $nanoBanana->pricing->imageOutput]);

        // c80b089f: a model OpenRouter serves only on `POST /images` is on that API, one it also
        // serves on chat completions stays on the chat one.
        $this->assertSame(ImageApi::OpenRouterImages, Models::findOfType(ModelType::Image, 'openrouter', 'black-forest-labs/flux.2-pro')?->api);
        $this->assertSame(ImageApi::OpenRouterChatImages, $nanoBanana->api);

        // An id served for chat and for images is two entries, one per operation.
        $this->assertNotNull(Models::find('openrouter', 'openrouter/auto'));
        $this->assertInstanceOf(ImageModel::class, Models::findOfType(ModelType::Image, 'openrouter', 'openrouter/auto'));
        $this->assertNull(Models::find('openrouter', 'black-forest-labs/flux.2-pro'));
    }

    /**
     * @param list<string> $output
     * @param array<string, string> $headers
     */
    private function served(array $output, array $headers = []): ImageModel
    {
        $this->server = new ScriptedServer();
        $base = $this->server->start(static fn (): array => [200, [], json_encode([
            'id' => 'img-1',
            'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 34, 'prompt_tokens_details' => ['cached_tokens' => 0]],
            'choices' => [['message' => ['content' => 'Here is your image.', 'images' => [['image_url' => 'data:image/png;base64,ZmFrZS1wbmc=']]]]],
        ])]);

        return new ImageModel('google/gemini-3.1-flash-image-preview', 'Gemini 3.1 Flash Image Preview', ImageApi::OpenRouterChatImages, 'openrouter', $base . '/api/v1', ['text', 'image'], $output, new Pricing(0.015, 0.03), $headers);
    }

    /** @param array<string, mixed> $body what the server answers */
    private function answering(array $body, Pricing $pricing): ImageModel
    {
        $this->server = new ScriptedServer();
        $base = $this->server->start(static fn (): array => [200, [], (string) json_encode($body)]);

        return new ImageModel('openai/gpt-5-image', 'GPT-5 Image', ImageApi::OpenRouterChatImages, 'openrouter', $base . '/api/v1', ['text', 'image'], ['image', 'text'], $pricing);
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

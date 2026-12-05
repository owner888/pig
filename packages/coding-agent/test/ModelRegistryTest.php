<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\ClassifierContext;
use Pig\Ai\Cost;
use Pig\Ai\Model;
use Pig\Ai\Models;
use Pig\Ai\ModelType;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\Usage;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\ModelRegistry;
use Pig\CodingAgent\Session\UsageEntry;
use Pig\CodingAgent\UsageCostBreakdown;
use Pig\Test\WithoutProviderKeys;

/**
 * `ctx.modelRegistry` — upstream's `ModelRegistry` facade over pig's static registry — and the
 * per-model cost breakdown `/session` shows (upstream's `getUsageCostBreakdown()`).
 */
final class ModelRegistryTest extends TestCase
{
    use WithoutProviderKeys;

    #[\Override]
    protected function setUp(): void
    {
        $this->forgetProviderKeys();
        Models::forgetRegistered();
        \Pig\Ai\Extension\ProviderRegistry::forget();
        \Pig\CodingAgent\VirtualModelRegistry::reset();
        Models::register([new Model('m', 'M', Api::OpenAiCompletions, 'zzreg', 'http://127.0.0.1:1', 1_000, 100)]);
        putenv('ZZREG_KEY');
    }

    #[\Override]
    protected function tearDown(): void
    {
        \Pig\Ai\Extension\ProviderRegistry::forget();
        \Pig\CodingAgent\VirtualModelRegistry::reset();
        Models::forgetRegistered();
        $this->restoreProviderKeys();
    }

    public function testAnExtensionContextCarriesAModelRegistry(): void
    {
        $ctx = new ExtensionContext('.');

        $this->assertInstanceOf(ModelRegistry::class, $ctx->modelRegistry);
        $this->assertSame('m', $ctx->modelRegistry->find('zzreg', 'm')?->id);
        $this->assertNull($ctx->modelRegistry->find('zzreg', 'nope'));
    }

    public function testFindOfTypeAndTheTypedListsTakeUpstreamsTypeNames(): void
    {
        $registry = new ModelRegistry(Auth::inMemory());

        $this->assertSame('jev-latest', $registry->findOfType('classifier', 'typesafe', 'jev-latest')?->id);
        $this->assertSame('jev-latest', $registry->getModelOfType(ModelType::Classifier, 'typesafe', 'jev-latest')?->id);
        $this->assertSame(['m'], array_map(static fn ($m): string => $m->id, $registry->getModelsOfType('chat', 'zzreg')));
        $this->assertSame([], $registry->getAvailableOfType('chat', 'zzreg'), 'no key for it');
    }

    public function testGetProviderReturnsTheActualBuiltinAndModelOnlyProviderCapabilities(): void
    {
        $registry = new ModelRegistry(Auth::inMemory());
        $anthropic = $registry->getProvider('anthropic');
        $this->assertInstanceOf(\Pig\Ai\Extension\Provider::class, $anthropic);
        $this->assertSame('Anthropic', $anthropic->name);
        $this->assertSame(\Pig\Ai\Utils\Oauth\OauthProvider::Anthropic, $anthropic->oauth);
        $this->assertSame('Anthropic API key', $anthropic->apiKeyAuth?->name());
        $this->assertSame($registry->getModelsOfType('chat', 'anthropic'), $anthropic->models);
        $this->assertSame(\Pig\Ai\Stream::envApiKeyNames('anthropic'), $anthropic->envKeys);
        $this->assertNull($anthropic->api, 'native models retain their actual protocol API');
        $typesafe = $registry->getProvider('typesafe');
        $this->assertNotEmpty($typesafe->classifiers);
        $this->assertSame($registry->getModelsOfType('classifier', 'typesafe'), $typesafe->classifiers);
        $google = $registry->getProvider('google');
        $this->assertSame($registry->getModelsOfType('image', 'google'), $google->images);
        $this->assertSame(['m'], array_map(static fn (Model $model) => $model->id, $registry->getProvider('zzreg')->models));
        $this->assertNull($registry->getProvider('fixture-nobody'));
    }

    public function testProviderReadViewTracksCatalogueReplacementWithoutChangingRegistrationIdentity(): void
    {
        $old = new Model('first', 'First', Api::OpenAiCompletions, 'fixture-provider', 'http://127.0.0.1:1', 1000, 100);
        $new = new Model('second', 'Second', Api::OpenAiCompletions, 'fixture-provider', 'http://127.0.0.1:1', 2000, 200);
        $definition = new \Pig\Ai\Extension\Provider('fixture-provider', 'Fixture Provider', [$old], replacesModels: true);
        \Pig\Ai\Extension\ProviderRegistry::register($definition);
        $registry = new ModelRegistry(Auth::inMemory());
        $before = $registry->getProvider('fixture-provider');
        $this->assertSame([$old], $before->models);
        Models::replaceProvider('fixture-provider', [$new]);
        $after = $registry->getProvider('fixture-provider');
        $this->assertSame([$new], $after->models);
        $this->assertSame([$old], $before->models, 'previous read views are snapshots');
        $this->assertSame($definition, \Pig\Ai\Extension\ProviderRegistry::get('fixture-provider'), 'ownership is the original registration');
        $this->assertSame('Fixture Provider', $after->name);
        \Pig\Ai\Extension\ProviderRegistry::unregister('fixture-provider');
        $this->assertNull($registry->getProvider('fixture-provider'));
    }

    public function testNativeOAuthOverrideIsOneActualSignInAndRestoresTheNativeFlowWhenRemoved(): void
    {
        $flow = $this->createStub(\Pig\Ai\Extension\OauthFlow::class);
        $flow->method('id')->willReturn('anthropic');
        $flow->method('label')->willReturn('Fixture sign-in');
        $definition = new \Pig\Ai\Extension\Provider('anthropic', 'Fixture Anthropic', [], oauth: $flow);
        \Pig\Ai\Extension\ProviderRegistry::register($definition);
        $registry = new ModelRegistry(Auth::inMemory());
        $this->assertSame($flow, $registry->getProvider('anthropic')->oauth);
        $this->assertSame($flow, Auth::signIn('anthropic'));
        $ids = array_map(static fn ($oauth) => $oauth instanceof \Pig\Ai\Utils\Oauth\OauthProvider ? $oauth->value : $oauth->id(), Auth::signIns());
        $this->assertCount(1, array_keys($ids, 'anthropic', true));
        $row = \Pig\CodingAgent\Cli\AuthLogin::find('anthropic');
        $this->assertSame('Fixture Anthropic', $row['name']);
        $this->assertSame($flow, $row['oauth']);
        \Pig\Ai\Extension\ProviderRegistry::unregister('anthropic');
        $this->assertSame(\Pig\Ai\Utils\Oauth\OauthProvider::Anthropic, $registry->getProvider('anthropic')->oauth);
    }

    public function testAvailabilityAndProviderAuthAreTheRunsCredentials(): void
    {
        $auth = Auth::inMemory();
        $auth->setRuntimeApiKey('zzreg', 'sk-runtime');
        $registry = new ModelRegistry($auth);

        $this->assertTrue($registry->hasConfiguredAuth(Models::find('zzreg', 'm') ?? throw new \LogicException()));
        $this->assertContains('m', array_map(static fn (Model $m): string => $m->id, $registry->getAvailable()));
        $this->assertSame('sk-runtime', $registry->getProviderAuth('zzreg')?->auth->apiKey);
        $this->assertNull($registry->getProviderAuth('nobody'));
        $this->assertSame('zzreg', $registry->getProviderDisplayName('zzreg'));
    }

    public function testProviderAuthStatusReportsSourceWithoutReturningCredentials(): void
    {
        $auth = Auth::inMemory();
        $registry = new ModelRegistry($auth);
        $this->assertSame(['configured' => false], $registry->getProviderAuthStatus('zzreg'));
        $auth->setRuntimeApiKey('zzreg', 'fixture-runtime');
        $this->assertSame(['configured' => true, 'source' => 'runtime'], $registry->getProviderAuthStatus('zzreg'));
        $this->assertSame('fixture-runtime', $registry->getApiKeyForProvider('zzreg'));
        $auth->setCredentials('openai-codex', new \Pig\Ai\Utils\Oauth\OauthCredentials('fixture-refresh', 'fixture-access', PHP_INT_MAX, accountId: 'fixture'));
        $oauth = Models::find('openai-codex', 'gpt-6.1-sol') ?? throw new \LogicException('fixture model missing');
        $this->assertTrue($registry->isUsingOAuth($oauth));
        $this->assertSame(['configured' => true, 'source' => 'stored'], $registry->getProviderAuthStatus('openai-codex'));
        $auth->setRuntimeApiKey('openai-codex', 'fixture-override');
        $this->assertFalse($registry->isUsingOAuth($oauth));
        $auth->setCustomProviderKeys(['lab' => '!false']);
        $this->assertSame(['configured' => true, 'source' => 'models_json_command'], $registry->getProviderAuthStatus('lab'));
        $auth->removeRuntimeApiKey('zzreg');
        $name = 'PIG_REGISTRY_MISSING_' . bin2hex(random_bytes(4));
        $auth->setApiKey('zzreg', '$' . $name);
        $this->assertSame(['configured' => false, 'source' => 'stored'], $registry->getProviderAuthStatus('zzreg'));
        $this->assertSame('Anthropic', $registry->getProviderDisplayName('anthropic'));
    }

    public function testGetErrorReportsLocalModelConfigDiagnostics(): void
    {
        $home = sys_get_temp_dir() . '/pig-registry-error-' . bin2hex(random_bytes(4));
        mkdir($home, 0700);
        $old = [];
        foreach (['PIG_CODING_AGENT_DIR', 'PI_HOME', 'PI_CODING_AGENT_DIR'] as $name) {
            $old[$name] = getenv($name);
            putenv($name . '=' . $home);
        }
        try {
            file_put_contents($home . '/models.json', '{invalid');
            $error = (new ModelRegistry(Auth::inMemory()))->getError();
            $this->assertNotNull($error);
            $this->assertStringContainsString('models.json', $error);
        } finally {
            foreach ($old as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
            unlink($home . '/models.json');
            rmdir($home);
        }
    }

    public function testStreamAndCompleteKeepProviderOptionsAndApplyResolvedAuth(): void
    {
        [$model, $api] = $this->fixtureProvider($this->fixtureAuth());
        $registry = new ModelRegistry(Auth::inMemory());
        $this->assertSame(['ok' => true, 'apiKey' => 'fixture-key', 'headers' => ['X-Base' => 'base', 'X-Auth' => 'fixture-auth'], 'baseUrl' => 'https://resolved.invalid', 'env' => ['FIXTURE_CONFIG' => 'fixture']], $registry->getApiKeyAndHeaders($model));
        $result = \Pig\Async\Async::run(static fn () => $registry->complete($model, new \Pig\Ai\Context([]), new \Pig\Ai\Providers\OpenAiOptions(reasoning: \Pig\Ai\ReasoningEffort::High, headers: ['x-auth' => 'caller'])));
        $this->assertSame('fixture answer', $result->content[0]->text);
        [$sentModel, $sentOptions] = $api->requests[0];
        $this->assertSame('https://resolved.invalid', $sentModel->baseUrl);
        $this->assertInstanceOf(\Pig\Ai\Providers\OpenAiOptions::class, $sentOptions);
        $this->assertSame(\Pig\Ai\ReasoningEffort::High, $sentOptions->reasoning);
        $this->assertSame('fixture-key', $sentOptions->apiKey);
        $this->assertSame(['X-Auth' => 'fixture-auth', 'x-auth' => 'caller'], $sentOptions->headers);
        $this->assertSame(['FIXTURE_CONFIG' => 'fixture'], $sentOptions->env);
        \Pig\Async\Async::run(static fn () => $registry->complete($model, new \Pig\Ai\Context([]), new \Pig\Ai\StreamOptions(apiKey: 'explicit-fixture')));
        [$explicitModel, $explicitOptions] = $api->requests[1];
        $this->assertSame($model->baseUrl, $explicitModel->baseUrl);
        $this->assertSame('explicit-fixture', $explicitOptions->apiKey);
        $this->assertNull($explicitOptions->headers);
        $this->assertNull($explicitOptions->env);
    }

    public function testVirtualDirectRequestsDoNotForwardTheVirtualProvidersAuthToAnotherProvider(): void
    {
        [$model, $api] = $this->fixtureProvider();
        $auth = Auth::inMemory();
        $auth->setRuntimeApiKey($model->provider, 'physical-fixture-key');
        \Pig\CodingAgent\VirtualModelRegistry::current()->register(new \Pig\CodingAgent\VirtualModelDefinition('virtual-fixture', 'auto', 'Auto', static fn ($request) => new \Pig\CodingAgent\ModelRoute($model, $request->thinkingLevel)));
        $virtual = Models::find('virtual-fixture', 'auto');
        $registry = new ModelRegistry($auth);
        \Pig\Async\Async::run(static fn () => $registry->streamSimple($virtual, new \Pig\Ai\Context([]), new \Pig\Ai\SimpleStreamOptions(apiKey: 'virtual-fixture-key', headers: ['X-Virtual' => 'virtual'], env: ['VIRTUAL_FIXTURE' => 'virtual'], maxTokens: 500))->result()->await());
        [$sentModel, $sentOptions] = $api->requests[0];
        $this->assertSame($model->provider, $sentModel->provider);
        $this->assertSame('physical-fixture-key', $sentOptions->apiKey);
        $this->assertNull($sentOptions->headers);
        $this->assertNull($sentOptions->env);
        $this->assertSame($model->maxTokens, $sentOptions->maxTokens);
    }

    public function testOtherModelTypesUseTheSameResolvedRequestAuth(): void
    {
        $classifier = new \Pig\Ai\ClassifierModel('classify', 'Fixture classifier', \Pig\Ai\ClassifierApi::Extension, 'zzreg-media', 'https://fixture.invalid', 1000);
        $image = new \Pig\Ai\ImageModel('image', 'Fixture image', \Pig\Ai\ImageApi::Extension, 'zzreg-media', 'https://fixture.invalid');
        $api = new class implements \Pig\Ai\Extension\ProviderClassifier, \Pig\Ai\Extension\ProviderImages {
            public array $requests = [];
            public function classify(\Pig\Ai\ClassifierModel $model, ClassifierContext $context, \Pig\Ai\ClassifierOptions $options): \Pig\Ai\ClassifierResult
            {
                $this->requests[] = [$model, $options];
                return new \Pig\Ai\ClassifierResult($model->api, $model->provider, $model->id, [], StopReason::Stop, 1);
            }
            public function generateImages(\Pig\Ai\ImageModel $model, \Pig\Ai\ImagesContext $context, \Pig\Ai\ImagesOptions $options): \Pig\Ai\AssistantImages
            {
                $this->requests[] = [$model, $options];
                return new \Pig\Ai\AssistantImages($model->api, $model->provider, $model->id, [], StopReason::Stop, 1);
            }
        };
        \Pig\Ai\Extension\ProviderRegistry::register(new \Pig\Ai\Extension\Provider('zzreg-media', 'Fixture media', [], apiKeyAuth: $this->fixtureAuth(), classifiers: [$classifier], images: [$image], imageApi: $api, classifierApi: $api));
        $registry = new ModelRegistry(Auth::inMemory());
        $this->assertSame(StopReason::Stop, $registry->classify($classifier, new ClassifierContext(['message' => 'fixture'], []))->stopReason);
        $this->assertSame(StopReason::Stop, $registry->generateImages($image, new \Pig\Ai\ImagesContext([new TextContent('fixture')]))->stopReason);
        foreach ($api->requests as [$model, $options]) {
            $this->assertSame('https://resolved.invalid', $model->baseUrl);
            $this->assertSame('fixture-key', $options->apiKey);
            $this->assertSame(['X-Auth' => 'fixture-auth'], $options->headers);
            $this->assertSame(['FIXTURE_CONFIG' => 'fixture'], $options->env);
        }
    }

    private function fixtureAuth(): \Pig\Ai\Extension\ApiKeyAuth
    {
        return new class implements \Pig\Ai\Extension\ApiKeyAuth {
            public function name(): string { return 'Fixture'; }
            public function login(\Closure $onPrompt, ?\Pig\Async\AbortSignal $signal = null): ?\Pig\Ai\Extension\ApiKeyCredential { return null; }
            public function check(?\Pig\Ai\Extension\ApiKeyCredential $credential): ?string { return 'fixture source'; }
            public function resolve(?\Pig\Ai\Extension\ApiKeyCredential $credential): ?\Pig\Ai\Extension\AuthResult {
                return new \Pig\Ai\Extension\AuthResult(new \Pig\Ai\Extension\ModelAuth('fixture-key', ['X-Auth' => 'fixture-auth'], 'https://resolved.invalid'), ['FIXTURE_CONFIG' => 'fixture'], 'fixture source');
            }
        };
    }

    /** A provider with a completed synthetic response and no network transport. */
    private function fixtureProvider(?\Pig\Ai\Extension\ApiKeyAuth $flow = null): array
    {
        $model = new Model('fixture', 'Fixture', Api::Extension, 'zzreg-request', 'https://fixture.invalid', 1000, 100, headers: ['X-Base' => 'base']);
        $api = new class implements \Pig\Ai\Extension\StreamApi {
            public array $requests = [];
            public function translate(Model $model, ?\Pig\Ai\SimpleStreamOptions $options, string $apiKey): \Pig\Ai\StreamOptions {
                return $options ?? new \Pig\Ai\StreamOptions(apiKey: $apiKey);
            }
            public function stream(Model $model, \Pig\Ai\TranscriptContext $context, \Pig\Ai\StreamOptions $options): \Pig\Ai\Utils\AssistantMessageEventStream {
                $this->requests[] = [$model, $options];
                $stream = new \Pig\Ai\Utils\AssistantMessageEventStream();
                $message = new AssistantMessage([new TextContent('fixture answer')], $model->api, $model->provider, $model->id, new Usage(), StopReason::Stop);
                $stream->push(new \Pig\Ai\DoneEvent(StopReason::Stop, $message));
                $stream->end();
                return $stream;
            }
        };
        \Pig\Ai\Extension\ProviderRegistry::register(new \Pig\Ai\Extension\Provider($model->provider, 'Fixture', [$model], api: $api, apiKeyAuth: $flow));
        return [$model, $api];
    }

    /** "Classify structured state with request-time authentication. Never rejects." */
    public function testClassifyWithoutCredentialsIsAnErrorResultNotAThrow(): void
    {
        $model = Models::findOfType(ModelType::Classifier, 'typesafe', 'jev-latest');
        $this->assertNotNull($model);

        $result = (new ModelRegistry(Auth::inMemory()))->classify($model, new ClassifierContext(['message' => 'x'], []));

        $this->assertNotNull($result->errorMessage);
        $this->assertStringContainsString('not configured', (string) $result->errorMessage);
    }

    public function testTheCostBreakdownIsPerPhysicalModelWithToolsAndSummariesApart(): void
    {
        $usage = static fn (float $cost, int $input): Usage => new Usage(input: $input, cost: new Cost(total: $cost));
        $answer = static fn (string $model, float $cost, ?string $responseModel = null): AssistantMessage => new AssistantMessage(
            [new TextContent('x')], Api::AnthropicMessages, 'lab', $model, $usage($cost, 10), StopReason::Stop, responseModel: $responseModel,
        );

        $breakdown = UsageCostBreakdown::of([
            $answer('fast', 0.01),
            $answer('smart', 0.5),
            $answer('auto', 0.03, responseModel: 'routed-elsewhere'),
            $answer('fast', 0.01),
            new ToolResultMessage('call', 'note', [new TextContent('noted')], usage: $usage(0.001, 5)),
            new UsageEntry('cache-warm', 'lab', 'smart', $usage(0.1, 100)),
            $answer('free', 0.0),
        ]);

        $this->assertSame(
            [
                ['key' => 'lab/smart', 'cost' => 0.6, 'tokens' => 110],
                ['key' => 'lab/routed-elsewhere', 'cost' => 0.03, 'tokens' => 10],
                ['key' => 'lab/fast', 'cost' => 0.02, 'tokens' => 20],
                ['key' => 'Tools/summaries', 'cost' => 0.001, 'tokens' => 5],
                ['key' => 'lab/free', 'cost' => 0.0, 'tokens' => 10],
            ],
            array_map(static fn (array $e): array => [...$e, 'cost' => round($e['cost'], 6)], $breakdown),
        );
    }
}

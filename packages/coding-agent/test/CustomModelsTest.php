<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pig\Ai\AnthropicMessagesCompat;
use Pig\Ai\Api;
use Pig\Ai\BedrockCompat;
use Pig\Ai\Models;
use Pig\Ai\OpenAiCompat;
use Pig\Ai\Pricing;
use Pig\Ai\ModelCostTier;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\CustomModels;

/**
 * Providers declared in `models.json`.
 *
 * Two halves worth testing separately: what a good file produces, and what a bad one says.
 * The second is most of the file, because this is the one config a person writes by hand with
 * no schema in front of them, and every way it can be wrong lands on a model that silently is
 * not there.
 */
final class CustomModelsTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/pig-models-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Or every test after these ones sees `my-box`. `Models` is static by design, so the
        // cleanup is the price of the seam.
        Models::forgetRegistered();

        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
        putenv('MY_BOX_KEY');
    }

    /**
     * pi's file and pig's are both read, pig's laid over pi's a provider at a time. It was "pig's,
     * or pi's when pig has none", and a pig file written for one provider made every provider in
     * pi's file disappear from pig while pi went on using it.
     */
    public function testDiscoverReadsPisFileAndPigsAndPigsWinsAProviderWhole(): void
    {
        $pi = $this->directory . '/pi';
        $pig = $this->directory . '/pig';
        mkdir($pi);
        mkdir($pig);
        $box = static fn (string $id, ?string $key): array => array_filter([
            'baseUrl' => 'http://box.example/v1', 'api' => 'openai-completions', 'apiKey' => $key,
            'models' => [['id' => $id]],
        ]);
        file_put_contents($pi . '/models.json', (string) json_encode(['providers' => [
            'gateway' => $box('only-in-pi', 'sk-pi-gateway'),
            'shared' => $box('pis-model', 'sk-pi-shared'),
        ]]));
        file_put_contents($pig . '/models.json', (string) json_encode(['providers' => [
            'shared' => $box('pigs-model', null),
            'mine' => $box('only-in-pig', 'sk-pig'),
        ]]));

        $saved = [];
        foreach (['PI_CODING_AGENT_DIR' => $pi, 'PIG_CODING_AGENT_DIR' => $pig] as $name => $value) {
            $saved[$name] = getenv($name);
            putenv("{$name}={$value}");
        }

        try {
            $models = CustomModels::discover();
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
            foreach (["{$pi}/models.json", "{$pig}/models.json"] as $file) {
                unlink($file);
            }
            rmdir($pi);
            rmdir($pig);
        }

        $this->assertSame([], $models->problems);
        $this->assertEqualsCanonicalizing(
            ['gateway/only-in-pi', 'shared/pigs-model', 'mine/only-in-pig'],
            array_map(static fn ($m): string => "{$m->provider}/{$m->id}", $models->models),
        );
        // pig's entry for `shared` says no key, so pi's does not ride along on it.
        $this->assertSame(['gateway' => 'sk-pi-gateway', 'mine' => 'sk-pig'], $models->keys);
    }

    private function write(string $json): string
    {
        $path = $this->directory . '/models.json';
        file_put_contents($path, $json);

        return $path;
    }

    /** @param array<string, mixed> $provider */
    private function load(array $provider, string $name = 'my-box'): CustomModels
    {
        return CustomModels::load($this->write((string) json_encode(['providers' => [$name => $provider]])));
    }

    /** @param array<string, mixed> $overrides */
    private static function provider(array $overrides = []): array
    {
        return [
            'baseUrl' => 'http://192.168.1.9:8080/v1',
            // A literal rather than `MY_BOX_KEY`: a variable name with nothing behind it is now a
            // complaint of its own, and a fixture shared by thirty tests should not carry one.
            'apiKey' => 'sk-a-literal-key',
            'api' => 'openai-completions',
            'models' => [self::model()],
            ...$overrides,
        ];
    }

    /** @param array<string, mixed> $overrides */
    private static function model(array $overrides = []): array
    {
        return [
            'id' => 'qwen3-coder',
            'name' => 'Qwen3 Coder',
            'reasoning' => false,
            'input' => ['text'],
            'contextWindow' => 262_144,
            'maxTokens' => 32_768,
            ...$overrides,
        ];
    }

    // ---- a good file -----------------------------------------------------------------------

    public function testAProvidersBaseUrlAndCompatReachItsClassifierModels(): void
    {
        // Upstream 7f225f25d: "models.json provider compat now applies to classifiers" — a proxy in
        // front of OpenRouter's classifiers says there how the service takes images.
        $this->load(['baseUrl' => 'https://proxy.example/v1/', 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]], 'typesafe')->install();

        $jev = Models::findOfType(\Pig\Ai\ModelType::Classifier, 'typesafe', 'jev-latest');

        $this->assertInstanceOf(\Pig\Ai\ClassifierModel::class, $jev);
        $this->assertSame('https://proxy.example/v1', rtrim($jev->baseUrl, '/'));
        $this->assertEquals(new \Pig\Ai\SystemOneCompat('state-image-urls', false), $jev->compat);
    }

    public function testADeclaredModelBecomesOneTheRegistryKnows(): void
    {
        $this->load(self::provider())->install();

        $model = Models::find('my-box', 'qwen3-coder');

        $this->assertNotNull($model);
        $this->assertSame('Qwen3 Coder', $model->name);
        $this->assertSame(Api::OpenAiCompletions, $model->api);
        $this->assertSame(262_144, $model->contextWindow);

        // Which is the whole point: everything downstream asks `Models` by id, so a model
        // only `--models` could see would be one that stops working the moment it is used.
        $this->assertSame('my-box', Models::get('qwen3-coder')?->provider);
    }

    // ---- what a model calls each thinking level -------------------------------------------

    public function testAThinkingLevelMapIsCarriedOverFromTheFile(): void
    {
        // Upstream's key and upstream's spelling, so a `models.json` written for pi keeps
        // working here — which is this file's whole standing rule.
        $model = $this->load(self::provider([
            'models' => [self::model(['reasoning' => true, 'thinkingLevelMap' => [
                'off' => null,
                'minimal' => null,
                'high' => 'max',
            ]])],
        ]))->models[0];

        $this->assertNull($model->thinkingEffort('off'));
        $this->assertFalse($model->hasThinkingLevel('minimal'));
        $this->assertSame('max', $model->thinkingEffort('high'));
        // Not mentioned, so not changed — a partial map says only what is unusual.
        $this->assertSame('low', $model->thinkingEffort('low'));
    }

    public function testAMissingKeyAndAKeySetToNullStayDifferentThroughTheFile(): void
    {
        // JSON can express both and PHP can lose the difference in a dozen ways on the way in.
        // `"medium": null` means the model has no medium; leaving `medium` out means it does.
        $model = $this->load(self::provider([
            'models' => [self::model(['reasoning' => true, 'thinkingLevelMap' => ['medium' => null]])],
        ]))->models[0];

        $this->assertFalse($model->hasThinkingLevel('medium'));
        $this->assertTrue($model->hasThinkingLevel('high'));
    }

    public function testALevelPigHasNoNameForIsKeptRatherThanRefused(): void
    {
        // Upstream has a `max` level and pig does not. Refusing the file over it would break the
        // promise that a `models.json` written for pi works here; nothing ever asks for it.
        $problems = $this->load(self::provider([
            'models' => [self::model(['reasoning' => true, 'thinkingLevelMap' => ['max' => 'max']])],
        ]))->problems;

        $this->assertSame([], $problems);
    }

    /**
     * Upstream's `ThinkingLevelMapSchema`: each level a string or null. A number there is a schema
     * error that refuses the model, as upstream refuses the file over it; a key that is no level is
     * the schema's business only in what it does not name, so it is kept and never asked for.
     */
    public function testANonStringInTheMapRefusesTheModel(): void
    {
        $custom = $this->load(self::provider([
            'models' => [self::model(['reasoning' => true, 'thinkingLevelMap' => ['high' => 7, 'low' => 'low']])],
        ]));

        $this->assertSame([], $custom->models);
        $this->assertStringEndsWith(
            'model "qwen3-coder": invalid models.json schema: providers.my-box.models.0.thinkingLevelMap.high: must be string; '
            . 'providers.my-box.models.0.thinkingLevelMap.high: must be null; providers.my-box.models.0.thinkingLevelMap.high: must match a schema in anyOf',
            $custom->problems[0],
        );

        $kept = $this->load(self::provider([
            'models' => [self::model(['reasoning' => true, 'thinkingLevelMap' => ['nonsense' => 'x', 'low' => 'low']])],
        ]));
        $this->assertSame([], $kept->problems);
        $this->assertSame('low', $kept->models[0]->thinkingEffort('low'));
    }

    public function testTheBaseUrlLosesItsTrailingSlash(): void
    {
        $model = $this->load(self::provider(['baseUrl' => 'http://box:8080/v1/']))->models[0];

        // Every caller appends `/chat/completions`, so a kept slash is a double one.
        $this->assertSame('http://box:8080/v1', $model->baseUrl);
    }

    public function testAModelsOwnApiWinsOverTheProvidersDefault(): void
    {
        $custom = $this->load(self::provider(['models' => [
            self::model(),
            self::model(['id' => 'claude-ish', 'api' => 'anthropic-messages']),
        ]]));

        $this->assertSame(Api::OpenAiCompletions, $custom->models[0]->api);
        $this->assertSame(Api::AnthropicMessages, $custom->models[1]->api);
    }

    public function testVertexAndBedrockAreApisAModelCanSpeak(): void
    {
        // Upstream's `api` values for the two, so a `models.json` written for pi — a Gemini on a
        // private Vertex endpoint, a Bedrock inference profile behind a gateway — works unchanged.
        $custom = $this->load(self::provider(['models' => [
            self::model(['id' => 'gemini-private', 'api' => 'google-vertex']),
            self::model(['id' => 'us.anthropic.claude-x', 'api' => 'bedrock-converse-stream']),
        ]]));

        $this->assertSame(Api::GoogleVertex, $custom->models[0]->api);
        $this->assertSame(Api::BedrockConverseStream, $custom->models[1]->api);
    }

    public function testAzureAndCodexAreApisAModelCanSpeak(): void
    {
        // Upstream's `KnownApi` values: an Azure resource's deployment and a Codex backend behind a
        // gateway. Its `"pi-messages"` is pi's own service protocol, which pig does not speak
        // (`docs/dev/decisions.md`, "No pi services").
        $custom = $this->load(self::provider(['models' => [
            self::model(['id' => 'my-deployment', 'api' => 'azure-openai-responses']),
            self::model(['id' => 'gpt-codex', 'api' => 'openai-codex-responses']),
        ]]));

        $this->assertSame(Api::AzureOpenAiResponses, $custom->models[0]->api);
        $this->assertSame(Api::OpenAiCodexResponses, $custom->models[1]->api);
    }

    public function testABedrockModelsCompatBlockIsUpstreamsBedrockCompat(): void
    {
        // `BedrockCompatSchema`: one key, "Whether the model supports Bedrock strict tool schemas."
        // The OpenAI keys mean nothing to a Bedrock model and are not read as if they did.
        $model = $this->load(self::provider(['api' => 'bedrock-converse-stream', 'models' => [
            self::model(['compat' => ['supportsStrictMode' => true, 'supportsStore' => false]]),
        ]]))->models[0];

        $this->assertInstanceOf(BedrockCompat::class, $model->compat);
        $this->assertTrue($model->compat->supportsStrictMode);
    }

    public function testHeadersMergeWithTheModelsOwnWinning(): void
    {
        $model = $this->load(self::provider([
            'headers' => ['X-Tenant' => 'acme', 'X-Keep' => 'yes'],
            'models' => [self::model(['headers' => ['X-Tenant' => 'other']])],
        ]))->models[0];

        $this->assertSame(['X-Tenant' => 'other', 'X-Keep' => 'yes'], $model->headers);
    }

    public function testCostIsOptionalBecauseALocalModelIsFree(): void
    {
        $model = $this->load(self::provider())->models[0];

        $this->assertSame(0.0, $model->pricing->input);
        $this->assertSame(0.0, $model->pricing->output);
    }

    /**
     * And a `cost` block that *is* there is read, in dollars per million tokens.
     *
     * Only the absent case had a test, so the reading was right and nothing would have caught a
     * regression in it — which is also how a live run reporting `the model is priced at zero` came
     * to look like a missing feature rather than a `models.json` with no prices in it. The four
     * names and the unit are upstream's, so a file written for pi carries its prices over.
     */
    public function testACostBlockIsReadInDollarsPerMillionTokens(): void
    {
        $model = $this->load(self::provider(['models' => [self::model([
            'cost' => ['input' => 0.28, 'output' => 0.42, 'cacheRead' => 0.028, 'cacheWrite' => 1],
        ])]]))->models[0];

        $this->assertSame(0.28, $model->pricing->input);
        $this->assertSame(0.42, $model->pricing->output);
        $this->assertSame(0.028, $model->pricing->cacheRead);

        // A whole number in the file is still a price.
        $this->assertSame(1.0, $model->pricing->cacheWrite);
    }

    /**
     * A price that is not a number is named, not read as free — and a cost block says all four.
     *
     * `"input": "0.28"` with the quotes left on is the mistake to expect, and `/session`, the
     * footer and `--list-models` all report money — so a model that silently costs nothing
     * misreports it every turn. Checked as upstream's `ModelCostSchema` checks it and said in its
     * words: the four rates are **required** when there is a block at all, so `{"input": 3}` — which
     * used to price output and the cache at nothing — is refused, as upstream refuses it.
     */
    #[DataProvider('everyWayACostCanBeWrong')]
    public function testAPriceThatIsNotANumberIsRefusedRatherThanReadAsFree(mixed $cost, string $says): void
    {
        $custom = $this->load(self::provider(['models' => [self::model(['cost' => $cost])]]));

        $this->assertSame([], $custom->models);
        $this->assertCount(1, $custom->problems);
        $this->assertStringEndsWith('model "qwen3-coder": invalid models.json schema: ' . $says, $custom->problems[0]);
    }

    /** @return iterable<string, array{0: mixed, 1: string}> */
    public static function everyWayACostCanBeWrong(): iterable
    {
        $full = ['input' => 1, 'output' => 2, 'cacheRead' => 0.1, 'cacheWrite' => 0];

        yield 'a quoted number' => [[...$full, 'input' => '0.28'], 'providers.my-box.models.0.cost.input: must be number'];
        yield 'null in a field' => [[...$full, 'cacheRead' => null], 'providers.my-box.models.0.cost.cacheRead: must be number'];
        yield 'rates left out' => [['input' => 3], 'providers.my-box.models.0.cost.output: must have required properties output, cacheRead, cacheWrite'];
        yield 'not an object' => ['0.28', 'providers.my-box.models.0.cost: must be object'];
        // `[]` is a JSON array, not an object — told apart from `{}`, which upstream does too.
        yield 'an empty list' => [[], 'providers.my-box.models.0.cost: must be object'];
        yield 'an empty object' => [new \stdClass(), 'providers.my-box.models.0.cost.input: must have required properties input, output, cacheRead, cacheWrite'];
    }

    public function testANegativePriceIsWhatUpstreamsSchemaAllows(): void
    {
        // `Type.Number()` and no bound: pig used to refuse a negative rate on its own authority.
        $model = $this->load(self::provider(['models' => [self::model(['cost' => ['input' => 1, 'output' => -1, 'cacheRead' => 0, 'cacheWrite' => 0]])]]))->models[0];

        $this->assertSame(-1.0, $model->pricing->output);
    }

    public function testNoCompatBlockLeavesItToBeWorkedOutFromTheUrl(): void
    {
        // Null rather than a set of defaults, so `OpenAiCompat::detect()` still runs — which
        // is what gets a local llama.cpp the loose settings it needs with nothing written.
        $this->assertNull($this->load(self::provider())->models[0]->compat);
    }

    public function testACompatBlockUsesUpstreamsSpellings(): void
    {
        $model = $this->load(self::provider(['models' => [self::model(['compat' => [
            'supportsStore' => false,
            'supportsReasoningEffort' => false,
            'maxTokensField' => 'max_tokens',
        ]])]]))->models[0];

        // All eight of upstream's key names, so a `models.json` written for pi works here
        // unchanged. This used to assert three of them and this method used to be right about
        // three of them: upstream declares all eight and pig read four under names of its own.
        $this->assertNotNull($model->compat);
        $this->assertFalse($model->compat->store);
        $this->assertFalse($model->compat->reasoningEffort);
        $this->assertSame('max_tokens', $model->compat->maxTokensField);
        // An unmentioned key is null — "not said" — and detection decides it later
        // (`OpenAiCompat::resolve()`). This used to assert `true`, the default it was filled
        // with, which is what made a one-key block switch detection off for every other key.
        $this->assertNull($model->compat->developerRole, 'unmentioned keys are left to detection');
    }

    public function testTheKeysWithARequiresPrefixAreUpstreamsToo(): void
    {
        $model = $this->load(self::provider(['models' => [self::model(['compat' => [
            'requiresToolResultName' => true,
            'requiresAssistantAfterToolResult' => true,
            'requiresThinkingAsText' => true,
            'requiresMistralToolIds' => true,
        ]])]]))->models[0];

        // Read under pig's own shorter spellings, these were silently ignored. The fourth,
        // `requiresMistralToolIds`, is gone from upstream's schema with Mistral's move to its own
        // API — which makes its nine-character ids itself — and so from pig's: a file that still
        // says it is not refused (extra keys are allowed), and it means nothing.
        $this->assertInstanceOf(OpenAiCompat::class, $model->compat);
        $this->assertTrue($model->compat->toolResultName);
        $this->assertTrue($model->compat->assistantAfterToolResult);
        $this->assertTrue($model->compat->thinkingAsText);
        $this->assertFalse(property_exists($model->compat, 'mistralToolIds'));
    }

    public function testTheCompletionsKeysPortedThisRoundAreReadUnderUpstreamsNames(): void
    {
        $model = $this->load(self::provider(['models' => [self::model(['compat' => [
            'supportsUsageInStreaming' => false,
            'supportsFinishReason' => false,
            'zaiToolStream' => true,
            'thinkingTokenBudgetField' => 'thinking_budget_tokens',
            'supportsThinkingTokenBudget' => true,
            'vllmPriority' => -2,
            'supportsMidConvoSystemMessages' => true,
            'supportsMidConvoToolAdditions' => true,
        ]])]]))->models[0];

        $this->assertInstanceOf(OpenAiCompat::class, $model->compat);
        $this->assertFalse($model->compat->supportsUsageInStreaming);
        $this->assertFalse($model->compat->supportsFinishReason);
        $this->assertTrue($model->compat->zaiToolStream);
        $this->assertSame('thinking_budget_tokens', $model->compat->thinkingTokenBudgetField);
        $this->assertTrue($model->compat->supportsThinkingTokenBudget);
        $this->assertSame(-2, $model->compat->vllmPriority);
        $this->assertTrue($model->compat->supportsMidConvoSystemMessages);
        $this->assertTrue($model->compat->supportsMidConvoToolAdditions);

        // And Mistral's own API is one a file may name, now that pig speaks it.
        $mistral = $this->load(self::provider(['api' => 'mistral-conversations']))->models[0];
        $this->assertSame(\Pig\Ai\Api::MistralConversations, $mistral->api);
    }

    public function testRequiresReasoningContentOnAssistantMessagesIsReadFromACompatBlock(): void
    {
        // Upstream's compat key for DeepSeek-style endpoints. Detection only finds `deepseek.com`
        // or a provider called `deepseek`; a proxy in front of DeepSeek needs to say it in
        // `models.json`, and pig ignored the key, so that proxy kept answering 400.
        $model = $this->load(self::provider(['models' => [self::model(['compat' => [
            'requiresReasoningContentOnAssistantMessages' => true,
        ]])]]))->models[0];

        $this->assertNotNull($model->compat);
        $this->assertTrue($model->compat->reasoningContentOnAssistantMessages);

        $plain = $this->load(self::provider(['models' => [self::model(['compat' => [
            'supportsStore' => false,
        ]])]]))->models[0];

        $this->assertNotNull($plain->compat);
        // Null and not `false`: left to detection, which turns it on for DeepSeek. The old
        // `false` here meant a DeepSeek model whose block only said `supportsStore` lost the flag.
        $this->assertNull($plain->compat->reasoningContentOnAssistantMessages, 'unmentioned keys are left to detection');
    }

    /**
     * The fix end to end: a DeepSeek endpoint declared with a `compat` block that says one thing
     * still gets everything detection says about DeepSeek for the rest — upstream's
     * `getCompat()`, `model.compat.x ?? detected.x`. Before, the block replaced detection, so
     * this model was sent `store`, the `developer` role and `max_completion_tokens` (which
     * DeepSeek ignores, leaving the output uncapped) and lost the `reasoning_content` filler.
     */
    public function testACompatBlockIsLaidOverDetectionKeyByKey(): void
    {
        $model = $this->load(self::provider([
            'baseUrl' => 'https://api.deepseek.com/v1',
            'models' => [self::model(['reasoning' => true, 'compat' => ['requiresThinkingAsText' => true]])],
        ]))->models[0];

        $resolved = OpenAiCompat::resolve($model);

        $this->assertTrue($resolved->thinkingAsText, 'what the block says');
        $this->assertFalse($resolved->store);
        $this->assertFalse($resolved->developerRole);
        $this->assertSame('max_tokens', $resolved->maxTokensField);
        $this->assertTrue($resolved->reasoningContentOnAssistantMessages);
    }

    /**
     * Upstream's `mergeCompat(providerConfig.compat, definition.compat)`: a provider-level block
     * applies to each of its models, and a model's own keys win over it. pig read only the
     * model's, so a block written once for the provider — the way pi's docs show it — did nothing.
     */
    public function testAProviderCompatBlockAppliesToItsModelsAndAModelsOwnKeysWin(): void
    {
        $models = $this->load(self::provider([
            'compat' => ['supportsStore' => false, 'maxTokensField' => 'max_tokens'],
            'models' => [
                self::model(),
                self::model(['id' => 'other', 'compat' => ['maxTokensField' => 'max_completion_tokens']]),
            ],
        ]))->models;

        $this->assertFalse($models[0]->compat?->store);
        $this->assertSame('max_tokens', $models[0]->compat?->maxTokensField);
        $this->assertFalse($models[1]->compat?->store, 'the provider\'s key, which the model does not set');
        $this->assertSame('max_completion_tokens', $models[1]->compat?->maxTokensField, 'the model\'s own key');
    }

    /**
     * `thinkingFormat` and its template values, under upstream's names. A provider's
     * `chatTemplateKwargs` and a model's are merged a level deeper rather than one replacing the
     * other — upstream's `mergeCompat()` treats the template objects that way.
     */
    public function testAThinkingFormatAndItsTemplateValuesAreReadAndMergedKeyByKey(): void
    {
        $model = $this->load(self::provider([
            'compat' => ['thinkingFormat' => 'chat-template', 'chatTemplateKwargs' => ['a' => 1, 'b' => 2]],
            'models' => [self::model(['compat' => ['chatTemplateKwargs' => ['b' => 3, 'c' => ['$var' => 'thinking.enabled']]]])],
        ]))->models[0];

        $this->assertInstanceOf(OpenAiCompat::class, $model->compat);
        $this->assertSame('chat-template', $model->compat->thinkingFormat);
        $this->assertSame(['a' => 1, 'b' => 3, 'c' => ['$var' => 'thinking.enabled']], $model->compat->chatTemplateKwargs);
        $this->assertNull($model->compat->chatTemplateArgs, 'not said');
    }

    /**
     * Upstream's `openRouterRouting` and `vercelGatewayRouting`, read under its names and merged
     * provider → model one level deep by `mergeCompat()` (both are on its list of object keys), so
     * a provider-wide preference and a model's own order both reach the request. These keys were
     * read as nothing before: a pi `models.json` routing OpenRouter lost its routing here.
     */
    public function testRoutingObjectsAreReadAndMergedFromProviderToModelKeyByKey(): void
    {
        $model = $this->load(self::provider([
            'compat' => [
                'openRouterRouting' => ['allow_fallbacks' => false, 'order' => ['a']],
                'vercelGatewayRouting' => ['only' => ['bedrock']],
            ],
            'models' => [self::model(['compat' => ['openRouterRouting' => ['order' => ['anthropic']]]])],
        ]))->models[0];

        $this->assertInstanceOf(OpenAiCompat::class, $model->compat);
        $this->assertSame(['allow_fallbacks' => false, 'order' => ['anthropic']], $model->compat->openRouterRouting);
        $this->assertSame(['only' => ['bedrock']], $model->compat->vercelGatewayRouting);

        // Not said is null — not sent.
        $plain = $this->load(self::provider(['compat' => ['supportsStore' => false]]))->models[0];
        $this->assertInstanceOf(OpenAiCompat::class, $plain->compat);
        $this->assertNull($plain->compat->openRouterRouting);
        $this->assertNull($plain->compat->vercelGatewayRouting);

        // A list is not an object: upstream's `OpenRouterRoutingSchema` refuses it, and so the provider.
        $list = $this->load(self::provider(['compat' => ['openRouterRouting' => ['a', 'b']]]));
        $this->assertSame([], $list->models);
        $this->assertStringEndsWith('provider "my-box": invalid models.json schema: providers.my-box.compat.openRouterRouting: must be object', $list->problems[0]);
    }

    /** Upstream's `supportsOpenAIGrammarTools`, the flag that sends a grammar tool as an OpenAI custom tool. */
    public function testTheGrammarToolsFlagIsReadUnderUpstreamsName(): void
    {
        $model = $this->load(self::provider(['compat' => ['supportsOpenAIGrammarTools' => true]]))->models[0];

        $this->assertInstanceOf(OpenAiCompat::class, $model->compat);
        $this->assertTrue($model->compat->grammarTools);
    }

    /**
     * Upstream sends `openRouterRouting` as the request's `provider` field exactly as the file wrote
     * it. Decoded into PHP arrays, a nested `{}` became `[]` — `"max_price": {}` went out as
     * `"max_price": []`, which is neither what the file said nor a shape OpenRouter documents. The
     * routing values are now read from an object-preserving decode, so the wire JSON is the file's.
     */
    public function testANestedEmptyObjectInARoutingValueStaysAnObjectOnTheWire(): void
    {
        $model = $this->load(self::provider([
            'compat' => ['openRouterRouting' => ['max_price' => new \stdClass(), 'only' => []]],
            'models' => [self::model(['compat' => ['openRouterRouting' => ['sort' => ['by' => 'price']]]])],
        ]))->models[0];

        $this->assertInstanceOf(OpenAiCompat::class, $model->compat);
        // An empty list stays a list, and an empty object an object.
        $this->assertSame(
            '{"max_price":{},"only":[],"sort":{"by":"price"}}',
            json_encode($model->compat->openRouterRouting),
        );

        // The value itself is still the array every reader expects, `[]` when it is `{}`.
        $empty = $this->load(self::provider(['compat' => ['openRouterRouting' => new \stdClass()]]))->models[0];
        $this->assertInstanceOf(OpenAiCompat::class, $empty->compat);
        $this->assertSame([], $empty->compat->openRouterRouting);
    }

    public function testTheTemplateValuesKeepTheirObjectsAndRefuseAnyOtherObject(): void
    {
        // The same object-preserving read for `chatTemplateKwargs` and `chatTemplateArgs`, which
        // reach the wire whole through `StreamProxy`: a `$var` reference stays an object.
        $model = $this->load(self::provider([
            'compat' => [
                'thinkingFormat' => 'chat-template',
                'chatTemplateKwargs' => ['enable' => ['$var' => 'thinking.enabled', 'omitWhenOff' => true], 'flags' => null],
                'chatTemplateArgs' => ['budget' => ['$var' => 'thinking.budget']],
            ],
        ]))->models[0];

        $this->assertInstanceOf(OpenAiCompat::class, $model->compat);
        $this->assertSame('{"enable":{"$var":"thinking.enabled","omitWhenOff":true},"flags":null}', json_encode($model->compat->chatTemplateKwargs));
        $this->assertSame('{"budget":{"$var":"thinking.budget"}}', json_encode($model->compat->chatTemplateArgs));

        // Upstream's `ChatTemplateKwargValueSchema`: a scalar, null, or a `$var` reference — any other
        // object refuses the provider.
        $refused = $this->load(self::provider(['compat' => ['chatTemplateKwargs' => ['options' => ['extra' => new \stdClass()]]]]));
        $this->assertSame([], $refused->models);
        $this->assertStringContainsString('providers.my-box.compat.chatTemplateKwargs.options.$var: must have required properties $var', $refused->problems[0]);
    }

    public function testATieredPriceIsReadFromTheCostBlock(): void
    {
        // Upstream's `cost.tiers`, which `Usage::withCost()` now prices by.
        $model = $this->load(self::provider([
            'models' => [self::model(['cost' => [
                'input' => 1, 'output' => 2, 'cacheRead' => 0.1, 'cacheWrite' => 0,
                'tiers' => [['inputTokensAbove' => 200_000, 'input' => 2, 'output' => 4, 'cacheRead' => 0.2, 'cacheWrite' => 0]],
            ]])],
        ]))->models[0];

        $this->assertEquals([new ModelCostTier(200_000, 2.0, 4.0, 0.2, 0.0)], $model->pricing->tiers);
    }

    /**
     * A tier is checked as upstream's `ModelCostTierSchema` checks it, and the problem is said in
     * its words. pig used to drop a tier with no integer threshold and read a missing rate as free —
     * so `{"inputTokensAbove": 200000, "input": 6}` priced the long prompt's output at nothing,
     * every turn, where upstream refuses the file and says which fields are missing.
     */
    #[DataProvider('everyWayATierCanBeWrong')]
    public function testACostTierIsValidatedWithUpstreamsSchemaMessages(mixed $tiers, string $says): void
    {
        $custom = $this->load(self::provider(['models' => [self::model(['cost' => [
            'input' => 3, 'output' => 15, 'cacheRead' => 0.3, 'cacheWrite' => 3.75, 'tiers' => $tiers,
        ]])]]));

        $this->assertSame([], $custom->models);
        $this->assertCount(1, $custom->problems);
        $this->assertStringEndsWith('model "qwen3-coder": invalid models.json schema: ' . $says, $custom->problems[0]);
    }

    /**
     * The messages are TypeBox 1.3.27's — the version pi pins — as upstream's
     * `formatValidationPath()` writes them, checked against TypeBox itself: a `required` error's
     * path names the first missing property, `required` comes before the properties' own errors,
     * and the properties go in the schema's order.
     *
     * @return iterable<string, array{0: mixed, 1: string}>
     */
    public static function everyWayATierCanBeWrong(): iterable
    {
        yield 'not a list' => [['a' => 1], 'providers.my-box.models.0.cost.tiers: must be array'];
        // `{}` is an object and not the empty list it decodes to in PHP — upstream says so.
        yield 'an empty object' => [new \stdClass(), 'providers.my-box.models.0.cost.tiers: must be array'];
        yield 'a tier that is not an object' => [[5], 'providers.my-box.models.0.cost.tiers.0: must be object'];
        yield 'a tier that is an empty list' => [[[]], 'providers.my-box.models.0.cost.tiers.0: must be object'];
        yield 'an empty tier' => [[new \stdClass()], 'providers.my-box.models.0.cost.tiers.0.inputTokensAbove: must have required properties inputTokensAbove, input, output, cacheRead, cacheWrite'];
        yield 'rates left out' => [
            [['inputTokensAbove' => 200_000, 'input' => 6]],
            'providers.my-box.models.0.cost.tiers.0.output: must have required properties output, cacheRead, cacheWrite',
        ];
        yield 'a quoted rate' => [
            [['inputTokensAbove' => 200_000, 'input' => '6', 'output' => 22.5, 'cacheRead' => 0.6, 'cacheWrite' => 7.5]],
            'providers.my-box.models.0.cost.tiers.0.input: must be number',
        ];
        yield 'a null rate' => [
            [['inputTokensAbove' => 200_000, 'input' => null, 'output' => 22.5, 'cacheRead' => 0.6, 'cacheWrite' => 7.5]],
            'providers.my-box.models.0.cost.tiers.0.input: must be number',
        ];
        yield 'missing and wrong, both said' => [
            [['inputTokensAbove' => '200000', 'input' => 6]],
            'providers.my-box.models.0.cost.tiers.0.output: must have required properties output, cacheRead, cacheWrite; '
                . 'providers.my-box.models.0.cost.tiers.0.inputTokensAbove: must be number',
        ];
        yield 'the second tier' => [
            [
                ['inputTokensAbove' => 1, 'input' => 1, 'output' => 1, 'cacheRead' => 1, 'cacheWrite' => 1],
                ['inputTokensAbove' => true, 'input' => 1, 'output' => 1, 'cacheRead' => 1, 'cacheWrite' => 1],
            ],
            'providers.my-box.models.0.cost.tiers.1.inputTokensAbove: must be number',
        ];
    }

    public function testATierTypeBoxWouldAcceptIsAccepted(): void
    {
        // `Type.Number()` and no more: a fractional threshold and a negative rate pass upstream, and
        // so here. The threshold is compared in whole tokens, where 200000.5 and 200000 agree.
        $model = $this->load(self::provider(['models' => [self::model(['cost' => [
            'input' => 3, 'output' => 15, 'cacheRead' => 0.3, 'cacheWrite' => 3.75,
            'tiers' => [['inputTokensAbove' => 200_000.5, 'input' => -1, 'output' => 22.5, 'cacheRead' => 0.6, 'cacheWrite' => 7.5, 'note' => 'extra keys are allowed']],
        ]])]]))->models[0];

        $this->assertEquals([new ModelCostTier(200_000, -1.0, 22.5, 0.6, 7.5)], $model->pricing->tiers);
    }

    public function testInputLimitsAndPromptCacheAreReadAndCheckedAsUpstreamsSchemaChecksThem(): void
    {
        // Upstream's `ModelDefinitionSchema` carries both; `provider-composer` hands them on as
        // written, with no defaults. pig read neither, so a proxy that declared its cache lifetimes
        // or its image limits lost them on the way in.
        $model = $this->load(self::provider(['models' => [self::model([
            'inputLimits' => ['maxRequestBytes' => 1_000_000, 'images' => ['maxPerRequest' => 4, 'resize' => ['maxWidth' => 1024, 'jpegQuality' => 80]]],
            'promptCache' => ['short' => 300, 'long' => 3600.5],
        ])]]))->models[0];

        $this->assertSame(['maxRequestBytes' => 1_000_000, 'images' => ['maxPerRequest' => 4, 'resize' => ['maxWidth' => 1024, 'jpegQuality' => 80]]], $model->inputLimits);
        $this->assertSame(['short' => 300, 'long' => 3600.5], $model->promptCache);
        $this->assertNull($this->load(self::provider())->models[0]->promptCache, 'not said is not set');

        // TypeBox's bounds and types, in the schema's order: `inputLimits` before `promptCache`, and
        // a number of the wrong kind checked against its bound as well.
        $custom = $this->load(self::provider(['models' => [self::model([
            'promptCache' => ['short' => 0],
            'inputLimits' => ['maxRequestBytes' => 0.5, 'images' => ['resize' => ['jpegQuality' => 101, 'maxWidth' => 0]]],
        ])]]));
        $this->assertSame([], $custom->models);
        $this->assertStringEndsWith(
            'invalid models.json schema: providers.my-box.models.0.inputLimits.maxRequestBytes: must be integer; '
            . 'providers.my-box.models.0.inputLimits.maxRequestBytes: must be >= 1; '
            . 'providers.my-box.models.0.inputLimits.images.resize.maxWidth: must be >= 1; '
            . 'providers.my-box.models.0.inputLimits.images.resize.jpegQuality: must be <= 100; '
            . 'providers.my-box.models.0.promptCache.short: must be > 0',
            $custom->problems[0],
        );
    }

    public function testTheCompletionsCachingAndSessionKeysAreReadUnderUpstreamsNames(): void
    {
        $model = $this->load(self::provider(['models' => [self::model(['compat' => [
            'sendSessionAffinityHeaders' => true,
            'cacheControlFormat' => 'anthropic',
        ]])]]))->models[0];

        $this->assertInstanceOf(OpenAiCompat::class, $model->compat);
        $this->assertTrue($model->compat->sendSessionAffinityHeaders);
        $this->assertSame('anthropic', $model->compat->cacheControlFormat);
    }

    public function testTheCachingSessionAndFallbackKeysAreReadUnderUpstreamsNames(): void
    {
        $anthropic = $this->load(self::provider([
            'api' => 'anthropic-messages',
            'models' => [self::model(['compat' => [
                'supportsLongCacheRetention' => false,
                'sendSessionAffinityHeaders' => true,
                'sessionAffinityFormat' => 'openrouter',
                'supportsCacheControlOnTools' => false,
                'allowEmptySignature' => true,
                'allowedFallbackModels' => [
                    ['provider' => 'my-box', 'model' => 'backup', 'cost' => ['input' => 1, 'output' => 2, 'cacheRead' => 0, 'cacheWrite' => 0]],
                ],
            ]])],
        ]))->models[0];

        $this->assertInstanceOf(AnthropicMessagesCompat::class, $anthropic->compat);
        $this->assertFalse($anthropic->compat->supportsLongCacheRetention);
        $this->assertTrue($anthropic->compat->sendSessionAffinityHeaders);
        $this->assertSame('openrouter', $anthropic->compat->sessionAffinityFormat);
        $this->assertFalse($anthropic->compat->supportsCacheControlOnTools);
        $this->assertTrue($anthropic->compat->allowEmptySignature);
        $this->assertEquals(
            [['provider' => 'my-box', 'model' => 'backup', 'cost' => new Pricing(1.0, 2.0)]],
            $anthropic->compat->allowedFallbackModels,
        );

        // A fallback upstream's schema refuses refuses the model here too, said in its words — its
        // cost checked as any cost is, tiers included. pig used to leave such an entry out and
        // price a fallback's missing rate at nothing.
        $refused = $this->load(self::provider([
            'api' => 'anthropic-messages',
            'models' => [self::model(['compat' => ['allowedFallbackModels' => [
                ['model' => 'no provider'],
                ['provider' => '', 'model' => 'm', 'cost' => ['input' => 1, 'output' => 2, 'cacheRead' => 0, 'cacheWrite' => 0, 'tiers' => [['inputTokensAbove' => 1, 'input' => 2]]]],
            ]]])],
        ]));
        $this->assertSame([], $refused->models);
        $this->assertStringEndsWith(
            'invalid models.json schema: '
            . 'providers.my-box.models.0.compat.allowedFallbackModels.0.provider: must have required properties provider, cost; '
            . 'providers.my-box.models.0.compat.allowedFallbackModels.1.provider: must not have fewer than 1 characters; '
            . 'providers.my-box.models.0.compat.allowedFallbackModels.1.cost.tiers.0.output: must have required properties output, cacheRead, cacheWrite',
            $refused->problems[0],
        );

        // At most three, and a provider's own list is checked where it is written.
        $entry = ['provider' => 'p', 'model' => 'm', 'cost' => ['input' => 1, 'output' => 1, 'cacheRead' => 0, 'cacheWrite' => 0]];
        $refused = $this->load(self::provider([
            'api' => 'anthropic-messages',
            'compat' => ['allowedFallbackModels' => [$entry, $entry, $entry, $entry]],
        ]));
        $this->assertSame([], $refused->models);
        $this->assertStringEndsWith(
            'provider "my-box": invalid models.json schema: providers.my-box.compat.allowedFallbackModels: must not have more than 3 items',
            $refused->problems[0],
        );

        $responses = $this->load(self::provider([
            'api' => 'openai-responses',
            'models' => [self::model(['compat' => [
                'sessionAffinityFormat' => 'openai-nosession',
                'supportsLongCacheRetention' => false,
                'supportsExplicitPromptCacheMode' => true,
                'supportsMaxOutputTokens' => false,
            ]])],
        ]))->models[0];

        $this->assertInstanceOf(OpenAiCompat::class, $responses->compat);
        $this->assertSame('openai-nosession', $responses->compat->sessionAffinityFormat);
        $this->assertFalse($responses->compat->supportsLongCacheRetention);
        $this->assertTrue($responses->compat->supportsExplicitPromptCacheMode);
        $this->assertFalse($responses->compat->supportsMaxOutputTokens);
    }

    /**
     * An `anthropic-messages` model's block is upstream's `AnthropicMessagesCompat`: the way to say
     * a proxied Claude takes adaptive thinking only, now that nothing at request time reads the id —
     * and, under upstream's names, the three keys the Anthropic provider now reads besides:
     * `supportsTemperature`, `supportsEagerToolInputStreaming` and `supportsMidConvoEffort`.
     */
    public function testAnAnthropicModelsCompatBlockIsAnthropicsOwn(): void
    {
        $model = $this->load(self::provider([
            'api' => 'anthropic-messages',
            'models' => [self::model(['compat' => [
                'forceAdaptiveThinking' => true,
                'supportsStrictTools' => true,
                'supportsTemperature' => false,
                'supportsEagerToolInputStreaming' => false,
                'supportsMidConvoEffort' => true,
            ]])],
        ]))->models[0];

        $this->assertInstanceOf(AnthropicMessagesCompat::class, $model->compat);
        $this->assertTrue($model->compat->forceAdaptiveThinking);
        $this->assertTrue($model->compat->strictTools);
        $this->assertFalse($model->compat->supportsTemperature);
        $this->assertFalse($model->compat->supportsEagerToolInputStreaming);
        $this->assertTrue($model->compat->supportsMidConvoEffort);
    }

    public function testAnAnthropicModelsMidConversationTranscriptKeysAreRead(): void
    {
        // Upstream's `AnthropicMessagesCompat` transcript keys, carried like the OpenAI ones: nothing
        // in pig reads them yet, but a `models.json` that says them is understood and passed on.
        $model = $this->load(self::provider([
            'api' => 'anthropic-messages',
            'models' => [self::model(['compat' => [
                'supportsMidConvoSystemMessages' => true,
                'supportsMidConvoToolChanges' => false,
            ]])],
        ]))->models[0];

        $this->assertInstanceOf(AnthropicMessagesCompat::class, $model->compat);
        $this->assertTrue($model->compat->supportsMidConvoSystemMessages);
        $this->assertFalse($model->compat->supportsMidConvoToolChanges);
    }

    // ---- the key ---------------------------------------------------------------------------

    public function testADollarReferenceInTheKeyIsReadFromTheEnvironment(): void
    {
        putenv('MY_BOX_KEY=sk-from-the-environment');

        $auth = Auth::inMemory();
        $this->load(self::provider(['apiKey' => '$MY_BOX_KEY']))->install($auth);
        $this->assertSame('sk-from-the-environment', $auth->apiKey('my-box'));

        // `${NAME}` is the same reference, and text around it stays.
        $this->load(self::provider(['apiKey' => 'pre-${MY_BOX_KEY}']))->install($auth);
        $this->assertSame('pre-sk-from-the-environment', $auth->apiKey('my-box'));
    }

    /** Upstream's `resolveConfigValue()`: a bare name is a literal, not a variable. */
    public function testABareNameIsTheKeyItselfAsUpstreamReadsIt(): void
    {
        putenv('MY_BOX_KEY=sk-from-the-environment');

        $auth = Auth::inMemory();
        $this->load(self::provider(['apiKey' => 'MY_BOX_KEY']))->install($auth);

        $this->assertSame('MY_BOX_KEY', $auth->apiKey('my-box'));
    }

    public function testAKeyIsUsedAsItself(): void
    {
        $auth = Auth::inMemory();
        $this->load(self::provider(['apiKey' => 'sk-written-in-the-file']))->install($auth);

        $this->assertSame('sk-written-in-the-file', $auth->apiKey('my-box'));
    }

    /** "Commands in `models.json` run at request time and are not cached by pig." */
    public function testACommandKeyRunsForEveryRequest(): void
    {
        $counter = $this->directory . '/count';
        $auth = Auth::inMemory();
        $this->load(self::provider(['apiKey' => "!echo x >> {$counter}; echo sk-from-a-command"]))->install($auth);

        $this->assertTrue($auth->hasKeyFor('my-box'), 'a command counts as configured without being run');
        $this->assertFileDoesNotExist($counter);
        $this->assertSame('sk-from-a-command', $auth->apiKey('my-box'));
        $this->assertSame('sk-from-a-command', $auth->apiKey('my-box'));
        $this->assertSame("x\nx\n", file_get_contents($counter));
    }

    public function testAReferenceWithNothingBehindItIsNotAKeyAndSaysWhich(): void
    {
        putenv('MY_BOX_KEY');

        $auth = Auth::inMemory();
        $custom = $this->load(self::provider(['apiKey' => '$MY_BOX_KEY']));
        $custom->install($auth);

        $this->assertFalse($auth->hasKeyFor('my-box'), 'and so the models are not offered');
        $this->assertCount(1, $custom->problems);
        $this->assertStringContainsString('"apiKey" references $MY_BOX_KEY, which is not set', $custom->problems[0]);

        $this->assertNull($auth->apiKey('my-box'), 'not configured, as upstream\'s check() answers');
    }

    /** A command that answers nothing is upstream's `resolveConfigValueOrThrow()` error, at request time. */
    public function testACommandKeyThatAnswersNothingIsAnErrorNamingTheCommand(): void
    {
        $auth = Auth::inMemory();
        $this->load(self::provider(['apiKey' => '!true']))->install($auth);

        $this->assertTrue($auth->hasKeyFor('my-box'));

        try {
            $auth->apiKey('my-box');
            $this->fail('a command with no output is an error');
        } catch (\RuntimeException $error) {
            $this->assertSame('Failed to resolve API key for provider "my-box" from shell command: true', $error->getMessage());
        }
    }

    /** Upstream's "accepts custom compatibility settings and rejects malformed known fields". */
    public function testUnknownCompatSettingsAreAcceptedAndMalformedKnownOnesRefused(): void
    {
        $compat = ['customOption' => 'value', 'supportsStore' => true, 'supportsAdditionalTools' => true];
        $this->assertSame([], $this->load(['api' => 'openai-completions', 'compat' => $compat], 'demo')->problems);

        $custom = $this->load(['compat' => ['supportsLongCacheRetention' => 'yes']], 'demo');
        $this->assertCount(1, $custom->problems);
        $this->assertStringEndsWith('provider "demo": invalid models.json schema: providers.demo.compat.supportsLongCacheRetention: must be boolean', $custom->problems[0]);
    }

    /** Upstream's "validates $schema in models.json at runtime". */
    public function testASchemaReferenceIsAcceptedAndMustBeAString(): void
    {
        $file = static fn (mixed $schema, array|\stdClass $providers): string => (string) json_encode(['$schema' => $schema, 'providers' => $providers]);
        $url = 'https://pigagent.dev/schemas/models.schema.json';

        $custom = CustomModels::load($this->write($file($url, ['demo' => ['baseUrl' => 'http://localhost:8080/v1', 'api' => 'openai-completions', 'models' => [['id' => 'demo']]]])));
        $this->assertSame([], $custom->problems);
        $this->assertSame('demo', $custom->models[0]->id);

        $empty = CustomModels::load($this->write($file($url, ['demo' => ['models' => [['id' => '']]]])));
        $this->assertSame([], $empty->models);
        $this->assertStringContainsString('invalid models.json schema', $empty->problems[0]);

        $number = CustomModels::load($this->write($file(42, new \stdClass())));
        $this->assertSame([], $number->models);
        $this->assertStringEndsWith('models.json: invalid models.json schema: $schema: must be string', $number->problems[0]);
    }

    public function testAnEmptyApiKeyIsASchemaErrorThatRefusesTheProvider(): void
    {
        $auth = Auth::inMemory();
        $custom = $this->load(self::provider(['apiKey' => '']));
        $custom->install($auth);

        $this->assertSame([], $custom->models);
        $this->assertNull($auth->apiKey('my-box'));
        $this->assertCount(1, $custom->problems);
        $this->assertStringContainsString('invalid models.json schema: providers.my-box.apiKey: must not have fewer than 1 characters', $custom->problems[0]);
    }

    public function testAuthHeaderPutsTheResolvedKeyInTheHeaders(): void
    {
        putenv('MY_BOX_KEY=sk-resolved');

        $model = $this->load(self::provider(['apiKey' => '$MY_BOX_KEY', 'authHeader' => true]))->models[0];

        $this->assertSame('Bearer sk-resolved', $model->headers['Authorization']);
    }

    /** And with no key to put there, the header is left off rather than sent empty. */
    public function testAuthHeaderWithNoKeyBehindItAddsNoHeader(): void
    {
        putenv('MY_BOX_KEY');

        $model = $this->load(self::provider(['apiKey' => '$MY_BOX_KEY', 'authHeader' => true]))->models[0];

        $this->assertArrayNotHasKey('Authorization', $model->headers);
    }

    public function testWithoutAuthHeaderNothingIsAddedToTheHeaders(): void
    {
        $this->assertArrayNotHasKey('Authorization', $this->load(self::provider())->models[0]->headers);
    }

    public function testHeaderValuesAreConfigValuesToo(): void
    {
        putenv('MY_BOX_KEY=tenant-from-env');

        $model = $this->load(self::provider([
            'headers' => ['X-Tenant' => '${MY_BOX_KEY}', 'X-Price' => '$$5', 'X-Cmd' => '!echo from-cmd'],
        ]))->models[0];

        $this->assertSame(['X-Tenant' => 'tenant-from-env', 'X-Price' => '$5', 'X-Cmd' => 'from-cmd'], $model->headers);
    }

    public function testAHeaderThatCannotBeResolvedRefusesWhatItBelongsTo(): void
    {
        putenv('MY_BOX_KEY');

        $custom = $this->load(self::provider(['headers' => ['X-Tenant' => '$MY_BOX_KEY']]));

        $this->assertSame([], $custom->models);
        $this->assertStringContainsString('Failed to resolve provider "my-box" header "X-Tenant" from environment variable: MY_BOX_KEY', $custom->problems[0]);
    }

    public function testAProviderWhoseModelsAllFailedStillHandsOverItsKey(): void
    {
        $auth = Auth::inMemory();
        $custom = $this->load(self::provider(['models' => [self::model(['id' => ''])]]));
        $custom->install($auth);

        // So a fixed file next run does not also need the key put somewhere new.
        $this->assertSame([], $custom->models);
        $this->assertSame('sk-a-literal-key', $auth->apiKey('my-box'));
    }

    // ---- what a definition leaves out ----------------------------------------------------------

    public function testADefinitionNeedsOnlyAnIdAsUpstreamsModelFromJsonHasIt(): void
    {
        $model = $this->load(self::provider(['models' => [['id' => 'qwen2.5-coder:7b']]]))->models[0];

        $this->assertSame('qwen2.5-coder:7b', $model->name);
        $this->assertSame(128_000, $model->contextWindow);
        $this->assertSame(16_384, $model->maxTokens);
        $this->assertFalse($model->reasoning);
        $this->assertSame(['text'], $model->input);
    }

    public function testAModelsOwnBaseUrlWinsOverTheProviders(): void
    {
        $custom = $this->load(self::provider(['models' => [self::model(['baseUrl' => 'http://elsewhere/v1/'])]]));

        $this->assertSame('http://elsewhere/v1', $custom->models[0]->baseUrl);
    }

    // ---- an existing provider -----------------------------------------------------------------

    /** Upstream's `applyModelsJson()`: a `models` entry replaces the model with the same id. */
    public function testAFileReplacesAShippedModelWithTheSameIdAndKeepsTheRest(): void
    {
        $shipped = Models::all();
        $other = null;

        foreach ($shipped as $model) {
            if ($model->provider === 'anthropic' && $model->id !== 'claude-sonnet-4-6') {
                $other = $model;
                break;
            }
        }

        $this->assertNotNull($other);

        $this->load([
            'models' => [self::model(['id' => 'claude-sonnet-4-6', 'name' => 'Mine'])],
        ], name: 'anthropic')->install();

        $replaced = Models::find('anthropic', 'claude-sonnet-4-6');
        $this->assertSame('Mine', $replaced?->name);
        // `api` and `baseUrl` from the provider's models, as `findModelDefaults()` takes them.
        $this->assertSame(Api::AnthropicMessages, $replaced?->api);
        $this->assertSame('https://api.anthropic.com', $replaced?->baseUrl);
        $this->assertSame($other->name, Models::find('anthropic', $other->id)?->name, 'the rest stay');
    }

    public function testAProviderBaseUrlAndHeadersAreLaidOverEveryModelItHas(): void
    {
        $count = count(Models::baseModelsOf('anthropic'));

        $this->load(['baseUrl' => 'http://proxy/v1', 'headers' => ['X-Proxy' => 'yes']], name: 'anthropic')->install();

        $models = array_values(array_filter(Models::all(), static fn ($m): bool => $m->provider === 'anthropic'));
        $this->assertCount($count, $models, 'the list is kept');

        foreach ($models as $model) {
            $this->assertSame('http://proxy/v1', $model->baseUrl);
            $this->assertSame('yes', $model->headers['X-Proxy']);
        }

        // Reading the file again replaces what the last read installed.
        CustomModels::load($this->write('{"providers": {}}'))->install();
        $this->assertNotSame('http://proxy/v1', Models::find('anthropic', $models[0]->id)?->baseUrl);
    }

    public function testModelOverridesChangeFieldsOfAnExistingModelById(): void
    {
        $before = Models::find('anthropic', 'claude-sonnet-4-6');
        $this->assertNotNull($before);

        $custom = $this->load(['modelOverrides' => [
            'claude-sonnet-4-6' => [
                'name' => 'Sonnet, mine',
                'contextWindow' => 1_000_000,
                'cost' => ['input' => 1.5],
                'thinkingLevelMap' => ['minimal' => null],
                'promptCache' => ['long' => 7200],
                'headers' => ['X-Override' => 'on'],
            ],
            'no-such-model' => ['name' => 'ignored'],
        ]], name: 'anthropic');
        $custom->install();

        $this->assertSame([], $custom->problems, 'an unknown id is ignored, not a problem');
        $after = Models::find('anthropic', 'claude-sonnet-4-6');
        $this->assertSame('Sonnet, mine', $after?->name);
        $this->assertSame(1_000_000, $after?->contextWindow);
        $this->assertSame(1.5, $after?->pricing->input);
        $this->assertSame($before->pricing->output, $after?->pricing->output, 'the rates it does not name are kept');
        $this->assertFalse($after?->hasThinkingLevel('minimal'));
        $this->assertSame(['short' => 300, 'long' => 7200], $after?->promptCache);
        $this->assertSame('on', $after?->headers['X-Override']);
        $this->assertSame($before->maxTokens, $after?->maxTokens);
        $this->assertNull(Models::find('anthropic', 'no-such-model'));
    }

    public function testACostOverrideKeepsTheModelsImageOutputRateUnlessItNamesOne(): void
    {
        // Upstream: `imageOutput: override.cost.imageOutput ?? model.cost.imageOutput`.
        $this->load(self::provider([
            'models' => [['id' => 'painter', 'cost' => ['input' => 1, 'output' => 2, 'cacheRead' => 0, 'cacheWrite' => 0, 'imageOutput' => 30]]],
            'modelOverrides' => ['painter' => ['cost' => ['input' => 1.5]]],
        ]))->install();
        $this->assertSame(30.0, Models::find('my-box', 'painter')?->pricing->imageOutput, 'a cost override without it keeps the rate');
        $this->assertSame(1.5, Models::find('my-box', 'painter')?->pricing->input);

        $this->load(self::provider([
            'models' => [['id' => 'painter', 'cost' => ['input' => 1, 'output' => 2, 'cacheRead' => 0, 'cacheWrite' => 0, 'imageOutput' => 30]]],
            'modelOverrides' => ['painter' => ['cost' => ['imageOutput' => 40]]],
        ]))->install();
        $this->assertSame(40.0, Models::find('my-box', 'painter')?->pricing->imageOutput);
    }

    public function testModelOverridesApplyToModelsTheFileDeclaresToo(): void
    {
        $this->load(self::provider(['modelOverrides' => ['qwen3-coder' => ['maxTokens' => 999]]]))->install();

        $this->assertSame(999, Models::find('my-box', 'qwen3-coder')?->maxTokens);
    }

    public function testAnOverrideTheSchemaRefusesIsNamedAndDropped(): void
    {
        $custom = $this->load(['modelOverrides' => ['claude-sonnet-4-6' => ['contextWindow' => 0, 'cost' => ['input' => 'cheap']]]], name: 'anthropic');
        $custom->install();

        $this->assertCount(1, $custom->problems);
        $this->assertStringContainsString('modelOverrides "claude-sonnet-4-6": invalid models.json schema: providers.anthropic.modelOverrides.claude-sonnet-4-6.cost.input: must be number; providers.anthropic.modelOverrides.claude-sonnet-4-6.contextWindow: must be > 0', $custom->problems[0]);
        $this->assertNotSame(0, Models::find('anthropic', 'claude-sonnet-4-6')?->contextWindow);
    }

    // ---- a bad file names what is wrong ---------------------------------------------------

    public function testAFileThatIsNotJsonIsNamedRatherThanIgnored(): void
    {
        $custom = CustomModels::load($this->write('{ "providers": '));

        $this->assertSame([], $custom->models);
        $this->assertCount(1, $custom->problems);
        $this->assertStringContainsString('not valid JSON', $custom->problems[0]);
    }

    public function testAFileWithNoProvidersSaysSo(): void
    {
        $custom = CustomModels::load($this->write('{"models": []}'));

        $this->assertStringContainsString('no "providers"', $custom->problems[0]);
    }

    public function testAFileThatIsNotThereIsNotAProblem(): void
    {
        $custom = CustomModels::load($this->directory . '/nothing.json');

        // Not having one is the normal case, and a warning on every start would train people
        // to ignore the warnings that matter.
        $this->assertSame([], $custom->models);
        $this->assertSame([], $custom->problems);
    }

    /**
     * @return list<array{0: array<string, mixed>, 1: string}>
     */
    public static function badProviders(): array
    {
        return [
            [['apiKey' => 'K', 'api' => 'openai-completions', 'models' => [self::model()]], '"baseUrl" is required when defining custom models'],
            [[], 'must specify "baseUrl", "headers", "compat", "modelOverrides", or "models"'],
            [self::provider(['api' => null, 'models' => [self::model()]]), 'providers.my-box.api: must be string'],
            [self::provider(['api' => 'telepathy']), '"api" must be one of'],
            [['baseUrl' => 'http://b', 'models' => [self::model()]], 'no "api" specified'],
            [self::provider(['models' => [self::model(['id' => ''])]]), 'providers.my-box.models.0.id: must not have fewer than 1 characters'],
            [self::provider(['models' => [self::model(['name' => ''])]]), 'providers.my-box.models.0.name: must not have fewer than 1 characters'],
            [self::provider(['models' => [self::model(['contextWindow' => 0])]]), 'providers.my-box.models.0.contextWindow: must be > 0'],
            [self::provider(['models' => [self::model(['contextWindow' => 'lots'])]]), 'providers.my-box.models.0.contextWindow: must be number'],
            [self::provider(['models' => [self::model(['maxTokens' => -1])]]), 'providers.my-box.models.0.maxTokens: must be > 0'],
            // Upstream's schema takes any positive number; pig's model holds whole tokens.
            [self::provider(['models' => [self::model(['maxTokens' => 1.5])]]), '"maxTokens" must be a positive whole number'],
        ];
    }

    /** @param array<string, mixed> $provider */
    #[\PHPUnit\Framework\Attributes\DataProvider('badProviders')]
    public function testEveryWayAProviderCanBeWrongIsNamed(array $provider, string $expected): void
    {
        $custom = $this->load($provider);

        $this->assertSame([], $custom->models, $expected);
        $this->assertNotSame([], $custom->problems);
        $this->assertStringContainsString($expected, $custom->problems[0]);

        // And it says *where*, because a file with four providers in it needs more than a
        // description of the mistake.
        $this->assertStringContainsString('my-box', $custom->problems[0]);
        $this->assertStringContainsString('models.json', $custom->problems[0]);
    }

    public function testOneBadModelDoesNotTakeTheGoodOnesWithIt(): void
    {
        $custom = $this->load(self::provider(['models' => [
            self::model(),
            self::model(['id' => 'broken', 'maxTokens' => 0]),
            self::model(['id' => 'fine']),
        ]]));

        // A bad line loses only itself — the same rule `Settings` and the skill loader follow.
        $this->assertSame(['qwen3-coder', 'fine'], array_map(static fn ($m): string => $m->id, $custom->models));
        $this->assertCount(1, $custom->problems);
        $this->assertStringContainsString('broken', $custom->problems[0]);
    }
}

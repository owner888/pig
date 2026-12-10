<?php

declare(strict_types=1);

namespace Pig\Ai;

use Pig\Ai\Providers\Anthropic;
use Pig\Ai\Providers\AnthropicFederation;
use Pig\Ai\Providers\AnthropicOptions;
use Pig\Ai\Providers\Azure;
use Pig\Ai\Providers\AzureOpenAiResponses;
use Pig\Ai\Providers\AzureOpenAiResponsesOptions;
use Pig\Ai\Providers\Bedrock;
use Pig\Ai\Providers\Cloudflare;
use Pig\Ai\Providers\BedrockOptions;
use Pig\Ai\Providers\Google;
use Pig\Ai\Providers\GoogleOptions;
use Pig\Ai\Providers\GoogleShared;
use Pig\Ai\Providers\GoogleInteractions;
use Pig\Ai\Providers\GoogleInteractionsOptions;
use Pig\Ai\Providers\GoogleVertex;
use Pig\Ai\Providers\GoogleVertexOptions;
use Pig\Ai\Providers\Mistral;
use Pig\Ai\Providers\MistralOptions;
use Pig\Ai\Providers\OpenAiCodexResponses;
use Pig\Ai\Providers\OpenAiCodexResponsesOptions;
use Pig\Ai\Providers\OpenAiCompletions;
use Pig\Ai\Providers\OpenAiOptions;
use Pig\Ai\Providers\OpenAiResponses;
use Pig\Ai\Providers\OpenCodeHeaders;
use Pig\Ai\Utils\AssistantMessageEventStream;
use Pig\Ai\Utils\Transcript;

/**
 * Picks the provider and translates the options it wants.
 *
 * Two doors, as upstream has: `simple()` takes options that mean the same thing
 * everywhere — "think hard" — and turns them into whatever the chosen provider calls
 * that; `start()` takes options already in the provider's own dialect. The agent loop
 * only ever uses the first.
 *
 * Upstream names these `streamSimple()` and `stream()`; `Stream::stream()` would stutter,
 * so the low-level one is `start()`.
 */
final class Stream
{
    /** Upstream's `CONTEXT_SAFETY_TOKENS`: what `clampMaxTokensToContext()` keeps clear of the window. */
    private const int CONTEXT_SAFETY_TOKENS = 4096;

    /**
     * Upstream's `CONTEXT_SAFETY_RATIO` (#11712): OpenRouter counts the input with its own tokenizer
     * and rejects input + max_tokens above the window before routing — prose up to 12% above the
     * provider's count — so the margin is 15% of the estimated input when that is more than 4,096.
     */
    private const float CONTEXT_SAFETY_RATIO = 0.15;

    /**
     * Upstream's `MIN_OUTPUT_WITH_RATIO_MARGIN`: the 15% margin is kept only while it leaves this
     * much output. Otherwise (a nearly full large window, or any small one) only the fixed margin
     * is kept, and the output is capped at this, so an overcount still fits for a while.
     */
    private const int MIN_OUTPUT_WITH_RATIO_MARGIN = 32768;

    /** Upstream's `MIN_MAX_TOKENS`. */
    private const int MIN_MAX_TOKENS = 1;

    /**
     * Upstream's `MIN_ANSWER_TOKENS`: "Tokens always left for the answer when a thinking budget
     * shares the response ceiling."
     */
    private const int MIN_ANSWER_TOKENS = 1024;

    /**
     * Upstream's `AMBIENT_AUTH_MARKER` in `compat.ts`: what `envApiKey()` answers for Vertex and Bedrock
     * when credentials are there but are not a key — ADC, an AWS profile, a role — so that a provider
     * counts as signed in without any key being sent.
     */
    public const string AMBIENT_AUTH_MARKER = '<authenticated>';

    /** Upstream's `DEFAULT_THINKING_BUDGETS`, for the token-budget thinking models. */
    private const array DEFAULT_THINKING_BUDGETS = [
        'minimal' => 1024,
        'low' => 2048,
        'medium' => 8192,
        'high' => 16384,
    ];

    /**
     * Upstream's `thinkingBudgetForLevel()`: the caller's budget for the level over the defaults,
     * `xhigh` and `max` counting as `high`.
     *
     * @param array<string, int>|null $custom
     */
    public static function thinkingBudgetForLevel(string $level, ?array $custom = null): int
    {
        $level = in_array($level, ['xhigh', 'max'], true) ? 'high' : $level;

        return [...self::DEFAULT_THINKING_BUDGETS, ...($custom ?? [])][$level];
    }

    /**
     * Provider-independent options, mapped and sent.
     *
     * Upstream: streamSimple(), which folds the context's `systemPrompt` and `tools` into a leading
     * system message (`normalizeContext()`) before anything else looks at it.
     *
     * Takes a `TranscriptContext` as well, which is what the agent loop hands its stream function:
     * upstream's `TranscriptContext` is a `Context` structurally (it has `messages` and nothing to
     * fold), and PHP has no structural typing, so the union says the same thing.
     */
    public static function simple(Model $model, Context|TranscriptContext $context, ?SimpleStreamOptions $options = null): AssistantMessageEventStream
    {
        $transcript = self::normalize($context);

        return self::start($model, $transcript, self::translate($model, $transcript, $options));
    }

    /** Upstream's `normalizeContext()` at the entry points; a transcript is already normalized. */
    private static function normalize(Context|TranscriptContext $context): TranscriptContext
    {
        return $context instanceof TranscriptContext ? $context : Transcript::normalizeContext($context);
    }

    /**
     * Options already in the provider's dialect.
     *
     * Throws rather than returning a failed stream when no key can be found: that is a
     * misconfiguration, not a request that went wrong, and upstream throws here too.
     *
     * Upstream: stream().
     */
    public static function start(Model $model, Context|TranscriptContext $context, ?StreamOptions $options = null): AssistantMessageEventStream
    {
        $context = self::normalize($context);

        // Upstream's `withEnvApiKey()`: an explicit key, else the environment's (`options.env` first).
        // The ambient marker is not a key the caller gave: it says "signed in", and the environment
        // says how.
        $explicit = $options?->apiKey !== null && trim($options->apiKey) !== '' && $options->apiKey !== self::AMBIENT_AUTH_MARKER;
        $apiKey = self::withoutAmbientMarker($explicit ? $options->apiKey : self::envApiKey($model->provider, $options?->env));

        // What the provider's own auth adds to the request before its API sees it — upstream's
        // `Models.applyAuth()` over the provider's `resolve()`, which only Cloudflare's two use for
        // more than a key: the account and gateway ids into the env and the base URL
        // (`cloudflareStreams()`), and for the gateway its `cf-aig-authorization` header.
        $requestAuth = [];
        $headers = $options?->headers;

        // And Anthropic's for `ANTHROPIC_AUTH_TOKEN`, with no key given: `{headers: {Authorization:
        // "Bearer …"}}` and no key, ahead of the two key variables — a header the caller set wins.
        $tokenHeaders = $explicit ? null : self::envAuthHeaders($model->provider, $options?->env);

        if ($tokenHeaders !== null) {
            $apiKey = null;
            $headers = Utils\ProviderHeaders::has($headers, 'authorization') ? $headers : [...$tokenHeaders, ...($headers ?? [])];
            $requestAuth = ['headers' => $headers];
        }

        if (Cloudflare::isCloudflare($model->provider)) {
            $resolved = Cloudflare::resolveCloudflareEnv($model->provider, $apiKey, $options?->env)
                ?? throw new ProviderError("Provider is not configured: {$model->provider}");
            $env = [...$resolved['env'], ...($options?->env ?? [])];
            $model = Cloudflare::resolveCloudflareModel($model, $env);
            $apiKey = $resolved['apiKey'];
            $headers = $model->provider === Cloudflare::AI_GATEWAY
                ? Cloudflare::mergeHeaders(Cloudflare::gatewayAuthHeaders($resolved['apiKey']), $headers)
                : $headers;
            $requestAuth = ['headers' => $headers, 'env' => $env];
        }

        // Each API's own refusal, which upstream's `streamSimple()`s throw before anything is sent:
        // Anthropic goes without a key when an auth header (`options.headers`) or workload identity
        // federation stands in for it, the OpenAI APIs when an `authorization` or
        // `cf-aig-authorization` header does; Gemini, Mistral and an extension need the key.
        $headerAuth = match ($model->api) {
            Api::AnthropicMessages => AnthropicFederation::hasRequestAuth($apiKey, $headers)
                || AnthropicFederation::config($model, $apiKey, $headers, $options?->env) !== null,
            Api::OpenAiCompletions, Api::OpenAiResponses => Utils\ProviderHeaders::has($headers, 'authorization')
                || Utils\ProviderHeaders::has($headers, 'cf-aig-authorization'),
            // Neither of upstream's two refuses a missing key: Vertex falls back on Application
            // Default Credentials and Bedrock on the AWS credential chain, and each says so itself
            // when there is nothing there either.
            Api::GoogleVertex, Api::BedrockConverseStream => true,
            // Refused below by name rather than as a missing key.
            Api::Virtual => true,
            default => false,
        };

        if (($apiKey === null || $apiKey === '') && !$headerAuth) {
            throw new ProviderError("No API key for provider: {$model->provider}");
        }

        return match ($model->api) {
            Api::AnthropicMessages => (new Anthropic())->stream($model, $context, self::anthropic($model, $options, $apiKey, $requestAuth)),
            // Upstream's `azureProvider()` serves Chat Completions through `azureStreams()`: the
            // endpoint and the deployment resolved the Azure way first. Keyed on the provider, as
            // upstream's provider registry is — a `models.json` row under `azure` takes the same path.
            Api::OpenAiCompletions => $model->provider === Azure::PROVIDER
                ? Azure::stream($model, $context, self::openAi($model, $options, $apiKey), static fn (Model $m, TranscriptContext $c, OpenAiOptions $o): Utils\AssistantMessageEventStream => (new OpenAiCompletions())->stream($m, $c, $o))
                : (new OpenAiCompletions())->stream($model, $context, self::openAi($model, $options, $apiKey, $requestAuth)),
            Api::OpenAiResponses => (new OpenAiResponses())->stream($model, $context, self::openAi($model, $options, $apiKey, $requestAuth)),
            Api::AzureOpenAiResponses => (new AzureOpenAiResponses())->stream($model, $context, self::azure($options, $apiKey)),
            Api::OpenAiCodexResponses => (new OpenAiCodexResponses())->stream($model, $context, self::codex($options, $apiKey)),
            Api::GoogleGenerativeAi => (new Google())->stream($model, $context, self::google($model, $options, (string) $apiKey)),
            Api::GoogleVertex => (new GoogleVertex())->stream($model, $context, self::vertex($options, $apiKey)),
            Api::GoogleInteractions => (new GoogleInteractions())->stream($model, $context, self::interactions($model, $options, (string) $apiKey)),
            Api::BedrockConverseStream => (new Bedrock())->stream($model, $context, self::bedrock($options, $apiKey)),
            Api::MistralConversations => (new Mistral())->stream($model, $context, self::mistral($options, (string) $apiKey)),
            // Still no `default`: this arm names the one case that is not a built-in, and the
            // registry is what answers for it. The options are already in the extension's own
            // dialect by the time they reach here — `translate()` asked it — or are what the
            // caller built; either way they carry the key.
            Api::Extension => self::extensionApi($model)->stream($model, $context, self::withKey($options, (string) $apiKey)),
            Api::Virtual => throw self::unrouted($model),
        };
    }

    /**
     * The protocol an extension registered for this model's provider, or a refusal that names it.
     *
     * A model saying `Api::Extension` with no provider behind it is one that was in a session
     * file or a settings file when the extension was installed and is not any more — and "no
     * API key" or a null three layers down is the wrong sentence for that.
     */
    private static function extensionApi(Model $model): Extension\StreamApi
    {
        return Extension\ProviderRegistry::apiFor($model)
            ?? throw new ProviderError("No extension provides the protocol for {$model->provider}/{$model->id}. Is its extension loaded?");
    }

    /**
     * The options as they came, with the key on them.
     *
     * `translate()` hands the extension the key and the extension puts it on what it builds, so
     * the common path arrives here with one already. A caller of `start()` with options that
     * carry none — the shape the four built-in `anthropic()`/`openAi()`/`google()` helpers also
     * handle — gets the base options with the key, which is the most this can build without
     * knowing the extension's subclass.
     */
    private static function withKey(?StreamOptions $options, string $apiKey): StreamOptions
    {
        if ($options !== null && $options->apiKey !== null) {
            return $options;
        }

        return new StreamOptions(...[...($options ?? new StreamOptions())->baseArgs(), 'apiKey' => $apiKey]);
    }

    /**
     * Upstream's `withEnvApiKey()` drops the ambient marker rather than sending it as a key. pig's
     * `Auth` hands the environment's answer back as the explicit key — upstream's coding agent resolves
     * ambient credentials to `auth: {}` instead — so the marker is dropped from either source here.
     */
    private static function withoutAmbientMarker(?string $apiKey): ?string
    {
        return $apiKey === self::AMBIENT_AUTH_MARKER ? null : $apiKey;
    }

    /**
     * The request headers a provider's environment authenticates with instead of a key, or null —
     * upstream's Anthropic `resolve()`: `ANTHROPIC_AUTH_TOKEN` is `{auth: {headers: {Authorization:
     * "Bearer <token>"}}}` with no key, and it is asked before `ANTHROPIC_OAUTH_TOKEN` and
     * `ANTHROPIC_API_KEY`. `envApiKey()` skips it, as upstream's `getEnvApiKey()` does ("requests must
     * pass it as Authorization: Bearer"). A bearer token over the API-key client, not an OAuth one:
     * no Claude Code identity is put on the request.
     *
     * @param array<string, string>|null $env
     * @return array<string, string>|null
     */
    public static function envAuthHeaders(string $provider, ?array $env = null): ?array
    {
        if ($provider !== 'anthropic') {
            return null;
        }

        $token = StreamOptions::providerEnvValue('ANTHROPIC_AUTH_TOKEN', $env);

        return $token === null ? null : ['Authorization' => "Bearer {$token}"];
    }

    /**
     * The environment variables a provider's key is read from, in the order they are asked —
     * `envApiKey()`'s table, on its own so a host can say *which* variable would do, as the web
     * page's key panel does. Empty for a provider with no key variable (Bedrock's credentials are
     * AWS's, not a key).
     *
     * @return list<string>
     */
    public static function envApiKeyNames(string $provider): array
    {
        return match ($provider) {
            'anthropic' => ['ANTHROPIC_OAUTH_TOKEN', 'ANTHROPIC_API_KEY'],
            'github-copilot' => ['COPILOT_GITHUB_TOKEN', 'GH_TOKEN', 'GITHUB_TOKEN'],
            'openai' => ['OPENAI_API_KEY'],
            'azure' => ['AZURE_OPENAI_API_KEY'],
            'google' => ['GEMINI_API_KEY'],
            'google-vertex' => ['GOOGLE_CLOUD_API_KEY'],
            'amazon-bedrock' => [],
            'groq' => ['GROQ_API_KEY'],
            'cerebras' => ['CEREBRAS_API_KEY'],
            'xai' => ['XAI_API_KEY'],
            'typesafe' => ['TYPESAFE_API_KEY'],
            'openrouter' => ['OPENROUTER_API_KEY'],
            'zai' => ['ZAI_API_KEY'],
            'mistral' => ['MISTRAL_API_KEY'],
            'ant-ling' => ['ANT_LING_API_KEY'],
            // Qwen Token Plan: the per-plan variable first, then the region variable both plans used
            // to share (upstream #11773).
            'qwen-token-plan' => ['QWEN_TOKEN_PLAN_TEAM_API_KEY', 'QWEN_TOKEN_PLAN_API_KEY'],
            'qwen-token-plan-cn' => ['QWEN_TOKEN_PLAN_TEAM_CN_API_KEY', 'QWEN_TOKEN_PLAN_CN_API_KEY'],
            'qwen-token-plan-individual' => ['QWEN_TOKEN_PLAN_INDIVIDUAL_API_KEY', 'QWEN_TOKEN_PLAN_API_KEY'],
            'qwen-token-plan-individual-cn' => ['QWEN_TOKEN_PLAN_INDIVIDUAL_CN_API_KEY', 'QWEN_TOKEN_PLAN_CN_API_KEY'],
            'nvidia' => ['NVIDIA_API_KEY'],
            'deepseek' => ['DEEPSEEK_API_KEY'],
            'vercel-ai-gateway' => ['AI_GATEWAY_API_KEY'],
            'zai-coding-cn' => ['ZAI_CODING_CN_API_KEY'],
            'minimax' => ['MINIMAX_API_KEY'],
            'minimax-cn' => ['MINIMAX_CN_API_KEY'],
            'moonshotai', 'moonshotai-cn' => ['MOONSHOT_API_KEY'],
            'huggingface' => ['HF_TOKEN'],
            'fireworks' => ['FIREWORKS_API_KEY'],
            'together' => ['TOGETHER_API_KEY'],
            'baseten' => ['BASETEN_API_KEY'],
            'opencode', 'opencode-go' => ['OPENCODE_API_KEY'],
            'kimi-coding' => ['KIMI_API_KEY'],
            'meta' => ['META_API_KEY'],
            'xiaomi' => ['XIAOMI_API_KEY'],
            'xiaomi-token-plan-cn' => ['XIAOMI_TOKEN_PLAN_CN_API_KEY'],
            'xiaomi-token-plan-ams' => ['XIAOMI_TOKEN_PLAN_AMS_API_KEY'],
            'xiaomi-token-plan-sgp' => ['XIAOMI_TOKEN_PLAN_SGP_API_KEY'],
            'cloudflare-workers-ai', 'cloudflare-ai-gateway' => ['CLOUDFLARE_API_KEY'],
            default => self::defaultEnvApiKeyNames($provider),
        };
    }

    /** @return list<string> */
    private static function defaultEnvApiKeyNames(string $provider): array
    {
        $extensionKeys = Extension\ProviderRegistry::envKeysFor($provider);
        if ($extensionKeys !== []) {
            return $extensionKeys;
        }

        $canonical = strtoupper(str_replace(['-', '.', ' '], '_', $provider)) . '_API_KEY';

        return [$canonical];
    }

    /**
     * The key for a provider, from the environment.
     *
     * Upstream: getEnvApiKey(). An OAuth token wins over an API key where both exist. Vertex and
     * Bedrock can be signed in without a key — Application Default Credentials with a project and a
     * location, or any of the AWS sources upstream lists — and answer `AMBIENT_AUTH_MARKER` then.
     */
    public static function envApiKey(string $provider, ?array $env = null): ?string
    {
        // Upstream's `withVirtualModels()` gives a provider of nothing but virtual models an
        // `apiKey` auth whose `resolve()` answers `{auth: {}, source: "virtual"}`: it needs no
        // credentials, because nothing of it is ever streamed — the request goes to the physical
        // model it routes to, with that one's key. The marker is how pig says "signed in, no key".
        if (Models::isVirtualOnlyProvider($provider)) {
            return self::AMBIENT_AUTH_MARKER;
        }

        foreach (self::envApiKeyNames($provider) as $name) {
            $value = StreamOptions::providerEnvValue($name, $env);

            if ($value !== null) {
                return $value;
            }
        }

        // "Vertex AI supports either an explicit API key or Application Default Credentials. Auth is
        // configured via `gcloud auth application-default login`."
        if ($provider === 'google-vertex'
            && self::hasVertexAdcCredentials($env)
            && (StreamOptions::providerEnvValue('GOOGLE_CLOUD_PROJECT', $env) ?? StreamOptions::providerEnvValue('GCLOUD_PROJECT', $env)) !== null
            && StreamOptions::providerEnvValue('GOOGLE_CLOUD_LOCATION', $env) !== null) {
            return self::AMBIENT_AUTH_MARKER;
        }

        // "Amazon Bedrock supports multiple credential sources: AWS_PROFILE, AWS_ACCESS_KEY_ID +
        // AWS_SECRET_ACCESS_KEY, AWS_BEARER_TOKEN_BEDROCK, AWS_CONTAINER_CREDENTIALS_RELATIVE_URI,
        // AWS_CONTAINER_CREDENTIALS_FULL_URI (ECS task roles), AWS_WEB_IDENTITY_TOKEN_FILE (IRSA)."
        if ($provider === 'amazon-bedrock') {
            $set = static fn (string $name): bool => StreamOptions::providerEnvValue($name, $env) !== null;

            if ($set('AWS_PROFILE')
                || ($set('AWS_ACCESS_KEY_ID') && $set('AWS_SECRET_ACCESS_KEY'))
                || $set('AWS_BEARER_TOKEN_BEDROCK')
                || $set('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI')
                || $set('AWS_CONTAINER_CREDENTIALS_FULL_URI')
                || $set('AWS_WEB_IDENTITY_TOKEN_FILE')) {
                return self::AMBIENT_AUTH_MARKER;
            }
        }

        return null;
    }

    /**
     * Upstream's `hasVertexAdcCredentials()`: a scoped `GOOGLE_APPLICATION_CREDENTIALS` that exists,
     * else the process's, else `~/.config/gcloud/application_default_credentials.json`. Upstream caches
     * the process-level answer for the life of the process (its `fs` import is asynchronous); this asks
     * the file system each time, so a file written after startup is seen.
     *
     * @param array<string, string>|null $env
     */
    private static function hasVertexAdcCredentials(?array $env): bool
    {
        $explicit = $env['GOOGLE_APPLICATION_CREDENTIALS'] ?? null;

        if (is_string($explicit) && $explicit !== '') {
            return file_exists($explicit);
        }

        $gacPath = StreamOptions::providerEnvValue('GOOGLE_APPLICATION_CREDENTIALS', $env);

        if ($gacPath !== null) {
            return file_exists($gacPath);
        }

        $home = getenv('HOME');

        return is_string($home) && $home !== '' && file_exists($home . '/.config/gcloud/application_default_credentials.json');
    }

    /**
     * Upstream: mapOptionsForApi().
     *
     * **One arm per API and no `default`**, which is how `start()` below has always been written
     * and how this should have been: the `default` that used to sit here handed back plain
     * `StreamOptions`, so an API with no arm got no thinking configuration and said nothing about
     * it — which is exactly what happened to the Gemini CLI provider for twelve models. Upstream's own
     * default is an exhaustiveness check that throws. Without a `default`, a new `Api` case fails
     * here loudly instead of quietly asking the provider for its defaults.
     */
    private static function translate(Model $model, TranscriptContext $context, ?SimpleStreamOptions $options): StreamOptions
    {
        // Upstream's `buildBaseOptions()`, which every one of its `streamSimple()`s starts from:
        // `maxTokens: clampMaxTokensToContext(model, context, options?.maxTokens ?? model.maxTokens)`.
        // The model's own ceiling when nobody said, cut to the room the conversation leaves. This
        // used to be `min(model.maxTokens, 32_000)` here and `intdiv(model.maxTokens, 3)` in
        // `Anthropic`, neither of which upstream has any more.
        $maxTokens = self::clampMaxTokensToContext($model, $context, $options?->maxTokens ?? $model->maxTokens);
        $explicit = $options?->apiKey !== null && trim($options->apiKey) !== '' && $options->apiKey !== self::AMBIENT_AUTH_MARKER;
        // No key for an `ANTHROPIC_AUTH_TOKEN`: `start()` sends it as the `Authorization` header.
        $apiKey = self::withoutAmbientMarker($explicit
            ? $options->apiKey
            : (self::envAuthHeaders($model->provider, $options?->env) !== null ? null : self::envApiKey($model->provider, $options?->env)));
        // Upstream's `buildBaseOptions()`: every request-level field the caller gave travels on
        // whatever the API's options are — headers, callbacks, timeouts, retries, env.
        $base = [...($options ?? new SimpleStreamOptions())->baseArgs(), 'maxTokens' => $maxTokens, 'apiKey' => $apiKey];
        return match ($model->api) {
            // Upstream's `streamSimple()` in `openai-completions.ts`, the same as the responses arm
            // below: the level clamped to the ones the model has (`clampThinkingLevel()`, which
            // reads the `thinkingLevelMap`), `off` meaning none, and the caller's `toolChoice`
            // passed on. The provider then sends what the map calls the level.
            Api::OpenAiCompletions => new OpenAiOptions(
                ...$base,
                reasoning: self::clampedReasoning($model, $options?->reasoning),
                toolChoice: $options?->toolChoice,
                thinkingBudgets: $options?->thinkingBudgets,
            ),
            // Upstream's `streamSimple()` in `openai-responses.ts`: the level clamped to the ones
            // the model has (`clampThinkingLevel()`, which reads the `thinkingLevelMap`), `off`
            // meaning none, and the caller's `toolChoice` passed on. `serviceTier` is forwarded only
            // for OpenAI targets (not xAI, Copilot, OpenCode, etc. sharing this wire API).
            Api::OpenAiResponses => new OpenAiOptions(
                ...$base,
                reasoning: self::clampedReasoning($model, $options?->reasoning),
                toolChoice: $options?->toolChoice,
                serviceTier: self::supportsServiceTier($model) ? self::effectiveServiceTier($options?->serviceTier) : null,
            ),
            // Upstream's `streamSimple()` in `azure-openai-responses.ts`: the same as the Responses
            // arm above, under Azure's option names.
            Api::AzureOpenAiResponses => new AzureOpenAiResponsesOptions(
                ...$base,
                reasoningEffort: self::clampedReasoning($model, $options?->reasoning),
                toolChoice: $options?->toolChoice,
            ),
            // Upstream's `streamSimple()` in `openai-codex-responses.ts`: the level clamped, and the key
            // required up front. Off — asked for, or no level at all — is the effort `none` on a model
            // that reasons, "so with configuration_update items switching to it keeps the cache" (#12269).
            Api::OpenAiCodexResponses => new OpenAiCodexResponsesOptions(
                ...$base,
                reasoningEffort: self::clampedReasoning($model, $options?->reasoning)?->value ?? ($model->reasoning ? 'none' : null),
                serviceTier: self::effectiveServiceTier($options?->serviceTier),
                toolChoice: $options?->toolChoice,
            ),
            Api::GoogleGenerativeAi => self::gemini($model, $options, $base),
            Api::GoogleVertex => self::vertexSimple($model, $options, $base),
            Api::GoogleInteractions => self::interactionsSimple($model, $options, $base),
            Api::BedrockConverseStream => self::bedrockSimple($model, $context, $options, $base),
            Api::AnthropicMessages => self::anthropicSimple($model, $context, $options, $base),
            Api::MistralConversations => self::mistralSimple($model, $options, $base),
            Api::Extension => self::extensionApi($model)->translate($model, $options, $apiKey
                ?? throw new ProviderError("No API key for provider: {$model->provider}")),
            Api::Virtual => throw self::unrouted($model),
        };
    }

    /**
     * Whether `$model` accepts OpenAI's `service_tier` processing modes (`fast`, `ultrafast`,
     * `priority`, `flex`). True for Codex Responses and for OpenAI's own Responses endpoints — not
     * for third-party providers (xAI, Copilot, OpenCode, etc.) that share `Api::OpenAiResponses`.
     */
    public static function supportsServiceTier(Model $model): bool
    {
        if ($model->api === Api::OpenAiCodexResponses) {
            return true;
        }

        return $model->api === Api::OpenAiResponses
            && ($model->provider === 'openai' || str_contains($model->baseUrl, 'api.openai.com'));
    }

    /**
     * Normalise a requested service tier: `default` or blank means omit `service_tier` on the wire
     * so standard requests stay identical to an unset option.
     */
    public static function effectiveServiceTier(?string $serviceTier): ?string
    {
        if ($serviceTier === null) {
            return null;
        }

        $trimmed = trim($serviceTier);

        return $trimmed === '' || $trimmed === 'default' ? null : $trimmed;
    }

    /**
     * Upstream's `unroutedStream()`: a virtual model reaching a provider is a request nobody
     * routed — the session routes it before streaming (`Pig\CodingAgent\VirtualModelRegistry`).
     */
    private static function unrouted(Model $model): ProviderError
    {
        return new ProviderError("Virtual model {$model->provider}/{$model->id} must be routed before streaming");
    }

    /**
     * Upstream's `clampMaxTokensToContext()`: the request's ceiling, cut so the conversation plus
     * the answer plus a margin fit in the window — never below 1. The margin is 15% of the
     * estimated input, at least 4,096; when that would leave less than 32,768 for the answer,
     * the margin is 4,096 and the answer is capped at 32,768. A model with no window (0) is not cut.
     */
    private static function clampMaxTokensToContext(Model $model, TranscriptContext $context, int $maxTokens): int
    {
        if ($model->contextWindow <= 0) {
            return max(self::MIN_MAX_TOKENS, $maxTokens);
        }

        $input = Utils\Estimate::contextTokens($context);
        $margin = max(self::CONTEXT_SAFETY_TOKENS, (int) ceil($input * self::CONTEXT_SAFETY_RATIO));
        $room = $model->contextWindow - $input - $margin;

        if ($room < self::MIN_OUTPUT_WITH_RATIO_MARGIN) {
            $room = min(self::MIN_OUTPUT_WITH_RATIO_MARGIN, $model->contextWindow - $input - self::CONTEXT_SAFETY_TOKENS);
        }

        return min($maxTokens, max(self::MIN_MAX_TOKENS, $room));
    }

    /**
     * Upstream's `streamSimple()` in `anthropic-messages.ts`, arm for arm.
     *
     * - No reasoning asked for: `thinkingEnabled: false`, which `Anthropic` sends as `thinking:
     *   {type: "disabled"}` unless the model cannot switch it off.
     * - A `forceAdaptiveThinking` model: an effort level (`mapThinkingLevelToEffort()`).
     * - Anything else thinks on a token budget: upstream's `adjustMaxTokensForThinking()` raises
     *   the ceiling by the level's budget (minimal 1,024, low 2,048, medium 8,192, high 16,384;
     *   xhigh and max count as high) up to the model's own, keeps 1,024 for the answer when the
     *   budget would take it all, clamps the result to the context again, and the budget to what
     *   is left above 1,024.
     *
     * A caller's `thinkingBudgets` replace the defaults level by level.
     */
    /** @param array<string, mixed> $base `buildBaseOptions()` as named arguments */
    private static function anthropicSimple(Model $model, TranscriptContext $context, ?SimpleStreamOptions $options, array $base): AnthropicOptions
    {
        $reasoning = $options?->reasoning;
        $toolChoice = $options?->toolChoice;
        $maxTokens = $base['maxTokens'];

        if ($reasoning === null) {
            return new AnthropicOptions(...$base, thinkingEnabled: false, toolChoice: $toolChoice);
        }

        $compat = $model->compat instanceof AnthropicMessagesCompat ? $model->compat : null;

        if ($compat?->forceAdaptiveThinking === true) {
            return new AnthropicOptions(
                ...$base,
                thinkingEnabled: true,
                effort: self::anthropicEffort($model, $reasoning),
                toolChoice: $toolChoice,
            );
        }

        // `adjustMaxTokensForThinking(base.maxTokens, model.maxTokens, reasoning)`: the base is
        // always set here (`buildBaseOptions()` sets it), so the ceiling is the base plus the budget,
        // capped at the model's.
        $thinkingBudget = self::thinkingBudgetForLevel($reasoning->value, $options->thinkingBudgets);
        $adjusted = min($maxTokens + $thinkingBudget, $model->maxTokens);

        if ($adjusted <= $thinkingBudget) {
            $thinkingBudget = min($thinkingBudget, max(0, $adjusted - self::MIN_ANSWER_TOKENS));
        }

        $ceiling = self::clampMaxTokensToContext($model, $context, $adjusted);

        return new AnthropicOptions(
            ...[...$base, 'maxTokens' => $ceiling],
            thinkingEnabled: true,
            thinkingBudgetTokens: min($thinkingBudget, max(0, $ceiling - self::MIN_ANSWER_TOKENS)),
            toolChoice: $toolChoice,
        );
    }

    /**
     * Upstream's `clampThinkingLevel(model, reasoning)` for both OpenAI APIs, with `off` meaning no
     * reasoning. Every level the clamp can land on is a `ReasoningEffort`, `max` included.
     */
    private static function clampedReasoning(Model $model, ?ReasoningEffort $reasoning): ?ReasoningEffort
    {
        if ($reasoning === null) {
            return null;
        }

        $clamped = $model->clampThinkingLevel($reasoning->value);

        if ($clamped === 'off') {
            return null;
        }

        return ReasoningEffort::from($clamped);
    }

    /** @param array<string, mixed> $requestAuth see `base()` */
    private static function anthropic(Model $model, ?StreamOptions $options, ?string $apiKey, array $requestAuth = []): AnthropicOptions
    {
        $base = self::base($model, $options, $apiKey, $requestAuth);

        if ($options instanceof AnthropicOptions) {
            return new AnthropicOptions(
                ...$base,
                thinkingEnabled: $options->thinkingEnabled,
                thinkingBudgetTokens: $options->thinkingBudgetTokens,
                interleavedThinking: $options->interleavedThinking,
                effort: $options->effort,
                thinkingDisplay: $options->thinkingDisplay,
                toolChoice: $options->toolChoice,
            );
        }

        return new AnthropicOptions(...$base);
    }

    /**
     * Upstream's `mapThinkingLevelToEffort()`: the model's `thinkingLevelMap` entry when it is a
     * string, else minimal and low are `low`, medium `medium`, anything else `high`.
     */
    private static function anthropicEffort(Model $model, ?ReasoningEffort $reasoning): string
    {
        $mapped = $reasoning !== null ? ($model->thinkingLevelMap[$reasoning->value] ?? null) : null;
        if (is_string($mapped)) {
            return $mapped;
        }

        return match ($reasoning?->value) {
            'minimal', 'low' => 'low',
            'medium' => 'medium',
            'high', 'xhigh' => 'high',
            default => 'high',
        };
    }

    /**
     * How hard Gemini should think, said the way the model in question understands it.
     *
     * Upstream's `streamSimple()` in `google-generative-ai.ts`. A level model takes a named level
     * and ignores a budget; 2.5 takes a budget in tokens and has different ceilings for pro and
     * flash. And saying nothing means *dynamic* thinking, not none — so a turn that did not ask
     * for thinking has to ask for none, which `Google` words per model.
     *
     * Upstream clamps the level to the model's own levels here (`clampThinkingLevel()`, which reads
     * the `thinkingLevelMap` — Gemma 4's map has only `minimal` and `high`, so a `low` asked for
     * goes out as `HIGH`), and `off` after the clamp is no thinking. The resolved level then comes
     * through the map (`resolveGoogleThinkingLevel()`) as one of Google's five (`xhigh` → `XHIGH`;
     * a budget model gives it the high budget). This used to cut `xhigh` to `high` and send the level
     * unclamped, which is the agent's clamp (`ThinkingLevel::clampedFor()`) and not this package's.
     */
    /** @param array<string, mixed> $base `buildBaseOptions()` as named arguments */
    private static function gemini(Model $model, ?SimpleStreamOptions $options, array $base): GoogleOptions
    {
        $clamped = $options?->reasoning !== null ? $model->clampThinkingLevel($options->reasoning->value) : 'off';

        if ($clamped === 'off') {
            return new GoogleOptions(...$base, thinkingEnabled: false);
        }

        $resolvedLevel = GoogleShared::resolveGoogleThinkingLevel($model, $clamped);

        // Upstream's `usesGoogleThinkingLevel()`, a regex over the id. It replaces
        // `str_contains($id, 'gemini-3')`, which matched every 3.x id but missed
        // `gemini-flash-latest`, `gemini-flash-lite-latest` and Gemma 4, which all take a level too.
        if (GoogleShared::usesGoogleThinkingLevel($model)) {
            return new GoogleOptions(...$base, thinkingEnabled: true, thinkingLevel: GoogleShared::toGoogleThinkingLevel($resolvedLevel));
        }

        return new GoogleOptions(...$base, thinkingEnabled: true, thinkingBudget: GoogleShared::getGoogleBudget($model, $resolvedLevel, $options?->thinkingBudgets));
    }

    /**
     * Upstream's `streamSimple()` in `google-interactions.ts`: "Gemini 4 models cannot turn thinking
     * off; clamping picks the nearest supported level" — `off` sends no level at all.
     *
     * @param array<string, mixed> $base `buildBaseOptions()` as named arguments
     */
    private static function interactionsSimple(Model $model, ?SimpleStreamOptions $options, array $base): GoogleInteractionsOptions
    {
        $level = $model->clampThinkingLevel($options?->reasoning?->value ?? 'off');

        return new GoogleInteractionsOptions(
            ...$base,
            toolChoice: $options?->toolChoice,
            thinkingLevel: $level === 'off' ? null : GoogleShared::resolveGoogleThinkingLevel($model, $level),
        );
    }

    /**
     * Upstream's `streamSimple()` in `google-vertex.ts`: `gemini()`'s rules — the level clamped to the
     * model's own, `off` meaning thinking disabled, a level model sent a level and the rest a budget —
     * and the same shared `getGoogleBudget()`.
     *
     * @param array<string, mixed> $base `buildBaseOptions()` as named arguments
     */
    private static function vertexSimple(Model $model, ?SimpleStreamOptions $options, array $base): GoogleVertexOptions
    {
        $toolChoice = $options?->toolChoice;
        $clamped = $options?->reasoning !== null ? $model->clampThinkingLevel($options->reasoning->value) : 'off';

        if ($clamped === 'off') {
            return new GoogleVertexOptions(...$base, thinkingEnabled: false, toolChoice: $toolChoice);
        }

        $resolvedLevel = GoogleShared::resolveGoogleThinkingLevel($model, $clamped);

        if (GoogleShared::usesGoogleThinkingLevel($model)) {
            return new GoogleVertexOptions(...$base, thinkingEnabled: true, thinkingLevel: GoogleShared::toGoogleThinkingLevel($resolvedLevel), toolChoice: $toolChoice);
        }

        return new GoogleVertexOptions(...$base, thinkingEnabled: true, thinkingBudget: GoogleShared::getGoogleBudget($model, $resolvedLevel, $options?->thinkingBudgets), toolChoice: $toolChoice);
    }

    /**
     * Upstream's `streamSimple()` in `bedrock-converse-stream.ts`. The level is passed on as asked —
     * Bedrock's provider maps it itself — and only a Claude model that thinks on a token budget has the
     * ceiling raised: `adjustMaxTokensForThinking()` (the level's budget added, capped at the model's
     * own), clamped to the context again, and the budget cut to what that leaves above 1,024. "Do not
     * coerce to 0 here, or the thinking budget would become the entire maxTokens value."
     *
     * @param array<string, mixed> $base `buildBaseOptions()` as named arguments
     */
    private static function bedrockSimple(Model $model, TranscriptContext $context, ?SimpleStreamOptions $options, array $base): BedrockOptions
    {
        $toolChoice = $options?->toolChoice;
        $reasoning = $options?->reasoning?->value;

        if ($reasoning === null) {
            return new BedrockOptions(...$base, toolChoice: $toolChoice);
        }

        $custom = $options?->thinkingBudgets;

        if (Bedrock::isAnthropicClaudeModel($model) && !Bedrock::supportsAdaptiveThinking($model)) {
            $level = $reasoning === 'xhigh' || $reasoning === 'max' ? 'high' : $reasoning;
            $thinkingBudget = self::thinkingBudgetForLevel($level, $custom);
            $adjusted = min($base['maxTokens'] + $thinkingBudget, $model->maxTokens);

            if ($adjusted <= $thinkingBudget) {
                $thinkingBudget = min($thinkingBudget, max(0, $adjusted - self::MIN_ANSWER_TOKENS));
            }

            $maxTokens = self::clampMaxTokensToContext($model, $context, $adjusted);

            return new BedrockOptions(
                ...[...$base, 'maxTokens' => $maxTokens],
                toolChoice: $toolChoice,
                reasoning: $reasoning,
                thinkingBudgets: [...($custom ?? []), $level => min($thinkingBudget, max(0, $maxTokens - self::MIN_ANSWER_TOKENS))],
            );
        }

        return new BedrockOptions(...$base, toolChoice: $toolChoice, reasoning: $reasoning, thinkingBudgets: $custom);
    }

    /** The key is resolved late; a caller's own Vertex options are otherwise kept whole. */
    private static function vertex(?StreamOptions $options, ?string $apiKey): GoogleVertexOptions
    {
        $base = [...($options ?? new StreamOptions())->baseArgs(), 'apiKey' => $apiKey];

        if ($options instanceof GoogleVertexOptions) {
            return new GoogleVertexOptions(
                ...$base,
                thinkingEnabled: $options->thinkingEnabled,
                thinkingBudget: $options->thinkingBudget,
                thinkingLevel: $options->thinkingLevel,
                toolChoice: $options->toolChoice,
                project: $options->project,
                location: $options->location,
            );
        }

        return new GoogleVertexOptions(...$base);
    }

    /** The key is resolved late; a caller's own Bedrock options are otherwise kept whole. */
    private static function bedrock(?StreamOptions $options, ?string $apiKey): BedrockOptions
    {
        $base = [...($options ?? new StreamOptions())->baseArgs(), 'apiKey' => $apiKey];

        if ($options instanceof BedrockOptions) {
            return new BedrockOptions(
                ...$base,
                region: $options->region,
                profile: $options->profile,
                toolChoice: $options->toolChoice,
                reasoning: $options->reasoning,
                thinkingBudgets: $options->thinkingBudgets,
                interleavedThinking: $options->interleavedThinking,
                thinkingDisplay: $options->thinkingDisplay,
                requestMetadata: $options->requestMetadata,
                bearerToken: $options->bearerToken,
            );
        }

        return new BedrockOptions(...$base);
    }

    /**
     * Upstream's `streamSimple()` in `mistral-conversations.ts`: the level clamped to the model's own
     * (`clampThinkingLevel()`), `off` meaning none. "Models with a thinking level map use
     * `reasoning_effort`; other reasoning models use `prompt_mode`": a reasoning model with a map
     * sends the map's word for the level — `high` when the map has none for it — or, with thinking
     * off, the map's `off` when it has one; a reasoning model without a map sends
     * `prompt_mode: "reasoning"` when thinking is on and nothing when it is off.
     */
    /** @param array<string, mixed> $base `buildBaseOptions()` as named arguments */
    private static function mistralSimple(Model $model, ?SimpleStreamOptions $options, array $base): MistralOptions
    {
        $clamped = $options?->reasoning !== null ? $model->clampThinkingLevel($options->reasoning->value) : null;
        $reasoning = $clamped === 'off' ? null : $clamped;
        // `model.reasoning ? model.thinkingLevelMap : undefined` — pig's "no map" is an empty one.
        $effortMap = $model->reasoning && $model->thinkingLevelMap !== [] ? $model->thinkingLevelMap : null;
        $reasoningEffort = $effortMap !== null
            ? ($reasoning !== null ? ($effortMap[$reasoning] ?? 'high') : ($effortMap['off'] ?? null))
            : null;

        return new MistralOptions(
            ...$base,
            toolChoice: $options?->toolChoice,
            promptMode: $model->reasoning && $effortMap === null && $reasoning !== null ? 'reasoning' : null,
            reasoningEffort: $reasoningEffort,
        );
    }

    /** The same shape as `anthropic()`: the key is resolved late, everything else is kept. */
    private static function mistral(?StreamOptions $options, string $apiKey): MistralOptions
    {
        $base = [...($options ?? new StreamOptions())->baseArgs(), 'apiKey' => $apiKey];

        if ($options instanceof MistralOptions) {
            return new MistralOptions(
                ...$base,
                toolChoice: $options->toolChoice,
                promptMode: $options->promptMode,
                reasoningEffort: $options->reasoningEffort,
            );
        }

        return new MistralOptions(...$base);
    }

    /** The key is resolved late; a caller's own Google options are otherwise kept whole. */
    private static function interactions(Model $model, ?StreamOptions $options, string $apiKey): GoogleInteractionsOptions
    {
        $base = self::base($model, $options, $apiKey);

        return $options instanceof GoogleInteractionsOptions
            ? new GoogleInteractionsOptions(...$base, toolChoice: $options->toolChoice, thinkingLevel: $options->thinkingLevel)
            : new GoogleInteractionsOptions(...$base);
    }

    private static function google(Model $model, ?StreamOptions $options, string $apiKey): GoogleOptions
    {
        $base = self::base($model, $options, $apiKey);

        if ($options instanceof GoogleOptions) {
            return new GoogleOptions(
                ...$base,
                thinkingEnabled: $options->thinkingEnabled,
                thinkingBudget: $options->thinkingBudget,
                thinkingLevel: $options->thinkingLevel,
                toolChoice: $options->toolChoice,
            );
        }

        return new GoogleOptions(...$base);
    }

    /**
     * The options' base fields with the key resolved late — and for OpenCode Zen and Go, or a custom
     * provider on `opencode.ai`, their routing header (`OpenCodeHeaders`, upstream's
     * `withOpenCodeSessionHeader()` and `getOpenCodeSessionHeaders()`).
     *
     * `$requestAuth` is what the provider's auth resolved for the request (`headers`, `env`), laid over
     * the caller's fields as upstream's `applyAuth()` hands the API `{...options, apiKey, headers, env}`.
     *
     * @param array<string, mixed> $requestAuth
     * @return array<string, mixed>
     */
    private static function base(Model $model, ?StreamOptions $options, ?string $apiKey, array $requestAuth = []): array
    {
        $base = [...($options ?? new StreamOptions())->baseArgs(), 'apiKey' => $apiKey, ...$requestAuth];

        return [...$base, 'headers' => OpenCodeHeaders::withSessionHeader($model, $base['sessionId'], $base['headers'])];
    }

    /**
     * The same shape as `anthropic()`: the key is resolved late, everything else is kept.
     *
     * @param array<string, mixed> $requestAuth see `base()`
     */
    private static function openAi(Model $model, ?StreamOptions $options, ?string $apiKey, array $requestAuth = []): OpenAiOptions
    {
        $base = self::base($model, $options, $apiKey, $requestAuth);

        if ($options instanceof OpenAiOptions) {
            return new OpenAiOptions(
                ...$base,
                reasoning: $options->reasoning,
                toolChoice: $options->toolChoice,
                serviceTier: $options->serviceTier,
                reasoningSummary: $options->reasoningSummary,
                thinkingBudgets: $options->thinkingBudgets,
            );
        }

        return new OpenAiOptions(...$base);
    }

    /** The key is resolved late; a caller's own Azure options are otherwise kept whole. */
    private static function azure(?StreamOptions $options, ?string $apiKey): AzureOpenAiResponsesOptions
    {
        $base = [...($options ?? new StreamOptions())->baseArgs(), 'apiKey' => $apiKey];

        if ($options instanceof AzureOpenAiResponsesOptions) {
            return new AzureOpenAiResponsesOptions(
                ...$base,
                reasoningEffort: $options->reasoningEffort,
                toolChoice: $options->toolChoice,
                reasoningSummary: $options->reasoningSummary,
                azureApiVersion: $options->azureApiVersion,
                azureResourceName: $options->azureResourceName,
                azureBaseUrl: $options->azureBaseUrl,
                azureDeploymentName: $options->azureDeploymentName,
            );
        }

        return new AzureOpenAiResponsesOptions(...$base);
    }

    /** The key is resolved late; a caller's own Codex options are otherwise kept whole. */
    private static function codex(?StreamOptions $options, ?string $apiKey): OpenAiCodexResponsesOptions
    {
        $base = [...($options ?? new StreamOptions())->baseArgs(), 'apiKey' => $apiKey];

        if ($options instanceof OpenAiCodexResponsesOptions) {
            return new OpenAiCodexResponsesOptions(
                ...$base,
                reasoningEffort: $options->reasoningEffort,
                reasoningSummary: $options->reasoningSummary,
                serviceTier: $options->serviceTier,
                textVerbosity: $options->textVerbosity,
                toolChoice: $options->toolChoice,
            );
        }

        return new OpenAiCodexResponsesOptions(...$base);
    }
}

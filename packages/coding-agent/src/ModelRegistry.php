<?php

declare(strict_types=1);

namespace Pig\CodingAgent;

use Pig\Agent\ThinkingLevel;
use Pig\Ai\AssistantImages;
use Pig\Ai\AssistantMessage;
use Pig\Ai\ClassifierContext;
use Pig\Ai\ClassifierModel;
use Pig\Ai\ClassifierOptions;
use Pig\Ai\Context;
use Pig\Ai\Extension\AuthResult;
use Pig\Ai\Extension\Provider;
use Pig\Ai\Extension\ProviderRegistry;
use Pig\Ai\ImageModel;
use Pig\Ai\ImagesContext;
use Pig\Ai\ImagesOptions;
use Pig\Ai\Model;
use Pig\Ai\Models;
use Pig\Ai\ModelType;
use Pig\Ai\ClassifierResult;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\Stream;
use Pig\Ai\StreamOptions;
use Pig\Ai\Utils\ProviderHeaders;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Utils\AssistantMessageEventStream;
use Pig\Async\AbortSignal;

/**
 * Upstream's `ModelRegistry` (`core/model-registry.ts`): "Synchronous compatibility facade exposed to
 * extensions" — `ctx.modelRegistry` on an extension's context, and the `ctx` a virtual model's router
 * looks its physical model up in.
 *
 * pig's registry is static — `Ai\Models` for the catalogue, `ProviderRegistry` for what extensions
 * brought, `ModelRefresh` for fetched catalogues, `Auth` for credentials — so this holds nothing but
 * the run's `Auth` and asks them. The methods are upstream's, under upstream's names; a request made
 * through `streamSimple()`, `classify()` or `generateImages()` carries the provider's key from `Auth`
 * when the caller gave none, upstream's "request-time authentication".
 */
final class ModelRegistry
{
    /** @var list<string> errors from the last refresh performed through this registry */
    private array $refreshErrors = [];

    public function __construct(private readonly ?Auth $auth = null)
    {
    }

    /**
     * "Reload models.json asynchronously" — upstream's `refresh(options)`: `models.json` read again and
     * installed, then every provider with a fetched catalogue refreshed (`ModelRefresh::refresh()`).
     *
     * @param list<string>|null $providers only these
     */
    public function refresh(?array $providers = null, ?AbortSignal $signal = null, ?bool $allowNetwork = null, ?bool $force = null): ModelsRefreshResult
    {
        CustomModels::discover()->install($this->auth);
        $this->refreshErrors = [];

        if ($this->auth === null) {
            return new ModelsRefreshResult($signal?->aborted() ?? false, []);
        }

        $result = ModelRefresh::refresh($this->auth, $providers, $signal, $allowNetwork ?? ModelRefresh::networkEnabled(), $force);
        foreach ($result->errors as $provider => $error) {
            $this->refreshErrors[] = "Provider \"{$provider}\": {$error->getMessage()}";
        }
        return $result;
    }

    /** Configuration diagnostics plus failures from the last explicit refresh. */
    public function getError(): ?string
    {
        $errors = [...CustomModels::discover()->problems, ...$this->refreshErrors];
        return $errors === [] ? null : implode("\n\n", $errors);
    }

    /** @return list<Model> every chat model — upstream's `getAll()` */
    public function getAll(): array
    {
        return Models::all();
    }

    /** @return list<Model> the chat models whose provider has credentials — upstream's `getAvailable()` */
    public function getAvailable(): array
    {
        return $this->auth?->availableModels() ?? array_values(array_filter(Models::all(), $this->hasConfiguredAuth(...)));
    }

    public function find(string $provider, string $modelId): ?Model
    {
        return Models::find($provider, $modelId);
    }

    /**
     * "Find a model of a non-chat type, e.g. `findOfType("classifier", "typesafe", "jev-latest")`."
     * Upstream's `findOfType()` and `getModelOfType()`, which are the same lookup.
     */
    public function findOfType(ModelType|string $type, string $provider, string $modelId): Model|ImageModel|ClassifierModel|null
    {
        return Models::findOfType(self::type($type), $provider, $modelId);
    }

    public function getModelOfType(ModelType|string $type, string $provider, string $modelId): Model|ImageModel|ClassifierModel|null
    {
        return $this->findOfType($type, $provider, $modelId);
    }

    /**
     * "Every known model of a type (chat, image, classifier), optionally for one provider."
     *
     * @return list<Model|ImageModel|ClassifierModel>
     */
    public function getModelsOfType(ModelType|string $type, ?string $provider = null): array
    {
        return array_values(array_filter(
            Models::allOfType(self::type($type)),
            static fn (Model|ImageModel|ClassifierModel $model): bool => $provider === null || $model->provider === $provider,
        ));
    }

    /**
     * "Models of a type whose provider has working credentials."
     *
     * @return list<Model|ImageModel|ClassifierModel>
     */
    public function getAvailableOfType(ModelType|string $type, ?string $provider = null): array
    {
        return array_values(array_filter(
            $this->getModelsOfType($type, $provider),
            // A Copilot classifier only where the account's catalogue lists it (`Auth::canUseModel()`).
            fn (Model|ImageModel|ClassifierModel $model): bool => $this->auth?->canUseModel($model) ?? $this->hasKey($model->provider),
        ));
    }

    public function hasConfiguredAuth(Model $model): bool
    {
        return $this->hasKey($model->provider);
    }

    /** Upstream's `getProviderAuth(provider)`: the provider's resolved auth, or null when it is not configured. */
    public function getProviderAuth(string $provider): ?AuthResult
    {
        return ($this->auth ?? Auth::inMemory())->providerAuth($provider);
    }

    /** @return array{configured:bool,source?:string,label?:string} no credential values */
    public function getProviderAuthStatus(string $provider): array
    {
        return ($this->auth ?? Auth::inMemory())->providerAuthStatus($provider);
    }

    public function isUsingOAuth(Model $model): bool
    {
        return $this->auth !== null && !$this->auth->hasRuntimeApiKey($model->provider) && $this->auth->kind($model->provider) === 'oauth';
    }

    /** The upstream compatibility wrapper; getProviderAuth() retains the detailed error. */
    public function getApiKeyForProvider(string $provider): ?string
    {
        try {
            $key = $this->getProviderAuth($provider)?->auth->apiKey;
            return $key === Stream::AMBIENT_AUTH_MARKER ? null : $key;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{ok:true,apiKey?:string,headers?:array,baseUrl?:string,env?:array}|array{ok:false,error:string} */
    public function getApiKeyAndHeaders(Model $model): array
    {
        try {
            $resolved = $this->getProviderAuth($model->provider);
            $headers = ProviderHeaders::providerHeadersToRecord($model->headers, $resolved?->auth->headers);
            $key = $resolved?->auth->apiKey;
            return ['ok' => true,
                ...($key === null || $key === Stream::AMBIENT_AUTH_MARKER ? [] : ['apiKey' => $key]),
                ...($headers === null ? [] : ['headers' => $headers]),
                ...($resolved?->auth->baseUrl === null ? [] : ['baseUrl' => $resolved->auth->baseUrl]),
                ...($resolved === null || $resolved->env === [] ? [] : ['env' => $resolved->env]),
            ];
        } catch (\Throwable $error) {
            return ['ok' => false, 'error' => $error->getMessage()];
        }
    }

    /** The effective Provider, including current models of every type and actual sign-in capabilities. */
    public function getProvider(string $provider): ?Provider
    {
        return ProviderRegistry::effective($provider);
    }

    public function getProviderDisplayName(string $provider): string
    {
        return $this->getProvider($provider)?->name ?? $provider;
    }

    /** Full provider-specific options, with request-time auth. Virtual requests use streamSimple. */
    public function stream(Model $model, Context|TranscriptContext $context, ?StreamOptions $options = null): AssistantMessageEventStream
    {
        [$model, $options] = $this->prepareRequestAuth($model, $options ?? new StreamOptions());
        return Stream::start($model, $context, $options);
    }

    public function complete(Model $model, Context|TranscriptContext $context, ?StreamOptions $options = null): AssistantMessage
    {
        return $this->stream($model, $context, $options)->result()->await();
    }

    /**
     * "Stream with provider-neutral options and request-time authentication." A virtual model is routed
     * first, with reason `direct` — "a request made outside the agent loop, such as … an extension
     * calling `ctx.modelRegistry.streamSimple()`" — and its level clamped to the model it went to.
     */
    public function streamSimple(Model $model, Context|TranscriptContext $context, ?SimpleStreamOptions $options = null): AssistantMessageEventStream
    {
        $reasoning = $options?->reasoning;
        $base = ($options ?? new SimpleStreamOptions())->baseArgs();

        if (Models::isVirtual($model)) {
            $provider = $model->provider;
            $route = VirtualModelRegistry::current()->resolve(
                $model,
                $context->messages,
                ModelRouteRequest::DIRECT,
                ThinkingLevel::fromReasoning($reasoning),
                $this->hasConfiguredAuth(...),
                $options?->signal,
            );
            $model = $route->model;
            $reasoning = $route->thinkingLevel->toReasoning();
            if ($provider !== $model->provider) {
                // Upstream: caller credentials belong to the virtual provider, never the vendor
                // it routes to. Resolve the physical provider's own request auth instead.
                $base['apiKey'] = $base['headers'] = $base['env'] = null;
            }
            if ($base['maxTokens'] !== null && $model->maxTokens > 0) {
                $base['maxTokens'] = min($base['maxTokens'], $model->maxTokens);
            }
        }

        [$model, $prepared] = $this->prepareRequestAuth($model, new SimpleStreamOptions(...[
            ...$base,
            'reasoning' => $reasoning,
            'toolChoice' => $options?->toolChoice,
            'thinkingBudgets' => $options?->thinkingBudgets,
            'serviceTier' => $options?->serviceTier,
        ]));
        return Stream::simple($model, $context, $prepared);
    }

    /** Apply provider auth without losing model or dialect-specific option fields. */
    private function prepareRequestAuth(Model|ImageModel|ClassifierModel $model, StreamOptions|ImagesOptions|ClassifierOptions $options): array
    {
        if ($options->apiKey !== null && $options->apiKey !== '') {
            return [$model, $options];
        }
        $resolved = ($this->auth ?? Auth::inMemory())->providerAuth($model->provider, $options->env);
        if ($resolved === null) {
            return [$model, $options];
        }
        if ($resolved->auth->baseUrl !== null) {
            $modelClass = $model::class;
            $model = new $modelClass(...[...get_object_vars($model), 'baseUrl' => $resolved->auth->baseUrl]);
        }
        $class = $options::class;
        return [$model, new $class(...[
            ...get_object_vars($options),
            'apiKey' => $resolved->auth->apiKey,
            'headers' => $resolved->auth->headers === [] ? $options->headers : [...$resolved->auth->headers, ...($options->headers ?? [])],
            'env' => $resolved->env === [] ? $options->env : [...$resolved->env, ...($options->env ?? [])],
        ])];
    }

    /** "Classify structured state with request-time authentication. Never rejects." */
    public function classify(ClassifierModel $model, ClassifierContext $context, ?ClassifierOptions $options = null): ClassifierResult
    {
        try {
            [$model, $prepared] = $this->prepareRequestAuth($model, $options ?? new ClassifierOptions());
        } catch (\Throwable $error) {
            return ClassifierResult::error($model, $error, $options?->signal?->aborted() ?? false);
        }

        return Models::classify($model, $context, $prepared);
    }

    /** "Generate images with request-time authentication. Never rejects." */
    public function generateImages(ImageModel $model, ImagesContext $context, ?ImagesOptions $options = null): AssistantImages
    {
        try {
            [$model, $prepared] = $this->prepareRequestAuth($model, $options ?? new ImagesOptions());
        } catch (\Throwable $error) {
            return AssistantImages::error($model, $error, $options?->signal?->aborted() ?? false);
        }

        return Models::generateImages($model, $context, $prepared);
    }

    private function hasKey(string $provider): bool
    {
        return ($this->auth ?? Auth::inMemory())->hasKeyFor($provider);
    }

    private static function type(ModelType|string $type): ModelType
    {
        return $type instanceof ModelType ? $type : ModelType::from($type);
    }
}

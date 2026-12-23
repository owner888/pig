<?php

declare(strict_types=1);

namespace Pig\Ai\Extension;

use Pig\Ai\BuiltinProviders;
use Pig\Ai\ClassifierModel;
use Pig\Ai\ImageModel;
use Pig\Ai\Model;
use Pig\Ai\Models;
use Pig\Ai\ModelType;
use Pig\Ai\Stream;
use Pig\Ai\Utils\Oauth\OauthProvider;

/**
 * The providers extensions have registered, by id.
 *
 * Static for `Models::register()`'s reason: `--model`, `/model`, restoring a session, the sign-in
 * list and `Stream::start()` all ask by name, and a provider only some of them could see is a
 * provider that works until you save the conversation. `forget()` is for tests, which must not
 * leak providers into each other, and for `/reload`, which loads the extensions again.
 *
 * What registering does: the models go into `Models` through `register()`, so every lookup
 * already written finds them; the protocol is found by `Stream::start()` through `apiFor()` (and
 * image generation and classification by `Models` through `imageApiFor()` / `classifierApiFor()`); the
 * sign-in by `Auth` through `oauthFor()`; the key's variable names by `Stream::envApiKey()`.
 * Unregistering takes all four back.
 */
final class ProviderRegistry
{
    /** @var array<string, Provider> */
    private static array $providers = [];

    public static function register(Provider $provider): void
    {
        if (isset(self::$providers[$provider->id])) {
            self::unregister($provider->id);
        }

        self::$providers[$provider->id] = $provider;

        if ($provider->replacesModels) {
            Models::replaceProvider($provider->id, $provider->models, $provider->classifiers, $provider->images);

            return;
        }

        Models::register($provider->models);
        Models::registerClassifiers($provider->classifiers);
        Models::registerImages($provider->images);
    }

    public static function unregister(string $id): void
    {
        $provider = self::$providers[$id] ?? null;

        if ($provider === null) {
            return;
        }

        unset(self::$providers[$id]);
        Models::forgetProvider($id);
    }

    /** Every provider registered, in registration order. @return list<Provider> */
    public static function all(): array
    {
        return array_values(self::$providers);
    }

    /** Exact extension registration, for ownership and refresh lifecycle. */
    public static function get(string $id): ?Provider
    {
        return self::$providers[$id] ?? null;
    }

    /**
     * The effective Provider read view. Its model lists are the actual current catalogue, not
     * the registration's original rows (remote refresh, replacements and models.json may have
     * changed them). Protocols are on the actual model rows; native sign-ins are the enum that
     * Auth already dispatches. No second provider registration or credential store is created.
     */
    public static function effective(string $id): ?Provider
    {
        $registered = self::get($id);
        $builtin = BuiltinProviders::has($id);
        $models = static fn (ModelType $type): array => array_values(array_filter(
            Models::allOfType($type), static fn (Model|ImageModel|ClassifierModel $model): bool => $model->provider === $id,
        ));
        $chat = $models(ModelType::Chat);
        $images = $models(ModelType::Image);
        $classifiers = $models(ModelType::Classifier);
        if ($registered === null && !$builtin && $chat === [] && $images === [] && $classifiers === []) {
            return null;
        }
        $oauth = self::oauthFor($id);
        $name = $registered?->name ?? BuiltinProviders::name($id);
        // The actual sign-in adapter used by the login UI. Native request auth still uses
        // Auth's request-scoped resolution (stored commands, headers, ambient and custom keys).
        $keyLabel = $registered?->name ?? ucwords(str_replace(['-', '_'], ' ', $id));
        $apiKeyAuth = $registered?->apiKeyAuth ?? BuiltinProviders::apiKeyAuth($id)
            ?? (!$builtin && $oauth === null ? new EnvApiKeyAuth("{$keyLabel} API key", Stream::envApiKeyNames($id)) : null);
        return new Provider(
            id: $id, name: $name, models: $chat, api: $registered?->api, oauth: $oauth,
            envKeys: Stream::envApiKeyNames($id), resold: Models::isResold($id), apiKeyAuth: $apiKeyAuth,
            classifiers: $classifiers, refreshModels: $registered?->refreshModels, images: $images,
            replacesModels: $registered?->replacesModels ?? false, imageApi: $registered?->imageApi,
            classifierApi: $registered?->classifierApi, managedAccounts: $registered?->managedAccounts ?? false,
            contextWindowUsage: $registered?->contextWindowUsage,
        );
    }

    public static function apiFor(Model $model): ?StreamApi
    {
        return self::$providers[$model->provider]->api ?? null;
    }

    /** The image generation `Models::generateImages()` hands an `ImageApi::Extension` model to. */
    public static function imageApiFor(ImageModel $model): ?ProviderImages
    {
        return self::$providers[$model->provider]->imageApi ?? null;
    }

    /** The classification `Models::classify()` hands a `ClassifierApi::Extension` model to. */
    public static function classifierApiFor(ClassifierModel $model): ?ProviderClassifier
    {
        return self::$providers[$model->provider]->classifierApi ?? null;
    }

    public static function oauthFor(string $id): OauthProvider|OauthFlow|null
    {
        return self::$providers[$id]->oauth ?? OauthProvider::tryFrom($id);
    }

    /** @return list<OauthProvider|OauthFlow> actual sign-ins, one per owning provider */
    public static function oauthFlows(): array
    {
        $out = [];
        foreach (OauthProvider::cases() as $flow) {
            // A sign-in pig cannot finish is not offered: the Google AI Ultra plan's without a client.
            if ($flow->available()) {
                $out[$flow->value] = self::oauthFor($flow->value);
            }
        }
        foreach (self::$providers as $provider) {
            if ($provider->oauth !== null) {
                $out[$provider->id] = $provider->oauth;
            }
        }
        return array_values($out);
    }

    public static function apiKeyAuthFor(string $id): ?ApiKeyAuth
    {
        return self::$providers[$id]->apiKeyAuth ?? null;
    }

    /** @return list<Provider> the providers with an api-key sign-in, for a list to offer */
    public static function apiKeyProviders(): array
    {
        return array_values(array_filter(self::$providers, static fn (Provider $provider): bool => $provider->apiKeyAuth !== null));
    }

    /** @return list<string> */
    public static function envKeysFor(string $id): array
    {
        return self::$providers[$id]->envKeys ?? [];
    }

    public static function isResold(string $id): bool
    {
        return self::$providers[$id]->resold ?? false;
    }

    /** Forget everything. For tests and `/reload`. */
    public static function forget(): void
    {
        foreach (array_keys(self::$providers) as $id) {
            Models::forgetProvider($id);
        }

        self::$providers = [];
    }
}

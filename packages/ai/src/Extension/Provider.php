<?php

declare(strict_types=1);

namespace Pig\Ai\Extension;

use Closure;
use Pig\Ai\ClassifierModel;
use Pig\Ai\ImageModel;
use Pig\Ai\Model;
use Pig\Ai\Utils\Oauth\OauthProvider;

/**
 * A provider definition, also the effective read view returned by the model registry.
 *
 * The actual catalogue, protocol dispatch and sign-in capabilities, in one object: the models it sells, the protocol they speak (or null
 * for one pig already has — `Model::$api` names it), the image generation and classification its
 * image and classifier models use when pig has neither (upstream's `generateImages()` / `classify()`),
 * the sign-in (native enum or extension flow), and which environment variables carry that key.
 * Native protocol dispatch remains on each model's API. `refreshModels` is an extension's
 * optional catalogue callback; the host's ModelRefresh handles built-in catalogues.
 *
 * `resold` is `Models::RESOLD`'s dynamic half: a provider that serves other providers' models
 * under their own ids (`claude-sonnet-4-6` through a Google deployment) says so, and a bare id on
 * the command line keeps meaning the direct provider.
 */
final readonly class Provider
{
    /**
     * @param list<Model> $models every model, with `provider` set to `$id` and `api` set to
     *        `Api::Extension` when `$api` is given. **A model's `compat` is the extension's to
     *        write and is used as written**: upstream's `extensionModelFromDefinition()` spreads the
     *        definition (`{ ...definition, api, provider, baseUrl }`), so its `compat` is whatever
     *        the definition said and nothing is worked out from the id. An `anthropic-messages`
     *        model that wants adaptive thinking says `new AnthropicMessagesCompat(forceAdaptiveThinking:
     *        true)`, as a `models.json` entry says `"forceAdaptiveThinking": true`; the id list
     *        `Models` applies (`AnthropicMessagesCompat::isAdaptiveThinkingModel()`) is upstream's
     *        generator, for the built-in rows only
     * @param list<string> $envKeys environment variable names that carry this provider's key,
     *        first one set wins — `Stream::envApiKey()`'s table for one more row
     * @param ApiKeyAuth|null $apiKeyAuth upstream's `auth.apiKey`: a sign-in that stores an
     *        `api_key` credential, and the answer to whether the provider is configured and with
     *        what key — asked by `CodingAgent\Auth` before `$envKeys`
     * @param list<ClassifierModel> $classifiers the classifier half of upstream's `getAllModels()`,
     *        each with `provider` set to `$id`
     * @param (Closure(RefreshModelsContext): void)|null $refreshModels upstream's `refreshModels()`,
     *        for a provider whose catalog is fetched: restore `$context->stored`, fetch a newer one
     *        with the credential, and publish both through `$context->publish` — run by
     *        `CodingAgent\ModelRefresh` at registration, at startup and after a sign-in
     * @param list<ImageModel> $images the image half of upstream's `getAllModels()`, each with
     *        `provider` set to `$id`
     * @param bool $replacesModels upstream's legacy `registerProvider(name, config)`: these lists
     *        **replace** every row the provider has, built-in ones included, until it is unregistered
     *        (`Models::replaceProvider()`), rather than being added where nothing is already
     * @param ProviderImages|null $imageApi upstream's provider `generateImages()` — the `images`
     *        implementation — for the image models in `$images` whose `api` is `ImageApi::Extension`;
     *        an image model on a built-in `ImageApi` keeps going to pig's own
     * @param ProviderClassifier|null $classifierApi upstream's provider `classify()` — the
     *        `classifiers` implementation — for the classifier models whose `api` is
     *        `ClassifierApi::Extension`
     * @param bool $managedAccounts pig's optional core OAuth account management. Sign-ins must
     *        supply and preserve a stable accountId. Explicit login retains a previous account.
     * @param (Closure(string): ?array{used: int, size: int})|null $contextWindowUsage a stateful
     *        provider's last measured window for the host session ID; must not start I/O.
     *        A null reading means unknown, not that turn totals should be used instead.
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $models,
        public ?StreamApi $api = null,
        public OauthProvider|OauthFlow|null $oauth = null,
        public array $envKeys = [],
        public bool $resold = false,
        public ?ApiKeyAuth $apiKeyAuth = null,
        public array $classifiers = [],
        public ?Closure $refreshModels = null,
        public array $images = [],
        public bool $replacesModels = false,
        public ?ProviderImages $imageApi = null,
        public ?ProviderClassifier $classifierApi = null,
        public bool $managedAccounts = false,
        public ?Closure $contextWindowUsage = null,
    ) {
        if ($id === '' || $name === '') {
            throw new \InvalidArgumentException('A provider needs an id and a name.');
        }
        if (($oauth instanceof OauthProvider && $oauth->value !== $id) || ($oauth instanceof OauthFlow && $oauth->id() !== $id)) {
            throw new \InvalidArgumentException('OAuth sign-in must belong to this provider.');
        }
        if ($managedAccounts && !$oauth instanceof OauthFlow) {
            throw new \InvalidArgumentException('Managed accounts require an extension OAuth sign-in with stable account identity.');
        }

        foreach ($models as $model) {
            if ($model->provider !== $id) {
                throw new \InvalidArgumentException("Model '{$model->id}' says provider '{$model->provider}', not '{$id}'.");
            }
        }

        foreach ([...$classifiers, ...$images] as $model) {
            if ($model->provider !== $id) {
                throw new \InvalidArgumentException("Model '{$model->id}' says provider '{$model->provider}', not '{$id}'.");
            }
        }
    }
}

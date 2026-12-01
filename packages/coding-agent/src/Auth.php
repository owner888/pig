<?php

declare(strict_types=1);

namespace Pig\CodingAgent;

use Closure;
use Pig\Ai\ClassifierModel;
use Pig\Ai\ImageModel;
use Pig\Ai\Model;
use Pig\Ai\Models;
use Pig\Ai\Stream;
use Pig\Ai\Extension\ApiKeyAuth;
use Pig\Ai\Extension\ApiKeyCredential;
use Pig\Ai\Extension\AuthResult;
use Pig\Ai\Extension\ModelAuth;
use Pig\Ai\Extension\OauthFlow;
use Pig\Ai\Extension\ProviderRegistry;
use Pig\Ai\Utils\Oauth\Anthropic;
use Pig\Ai\Utils\Oauth\OauthCredentials;
use Pig\Ai\Utils\Oauth\GithubCopilot;
use Pig\Ai\Utils\Oauth\OauthError;
use Pig\Ai\Utils\Oauth\OpenAiChatGpt;
use Pig\Ai\Utils\Oauth\OpenAiCodex;
use Pig\Ai\Utils\Oauth\KimiCoding;
use Pig\Ai\Utils\Oauth\OauthProvider;
use Pig\Async\AbortSignal;
use Throwable;

/**
 * Where the keys and the tokens live.
 *
 * Upstream's `core/auth-storage.ts`, named after `Settings` rather than after upstream's
 * `AuthStorage`: both are one JSON file under the home directory with a typed reader over it,
 * and the developer chose to keep those two matching. One object per provider, under upstream's
 * own shape, so a file either tool wrote is read by both:
 *
 * ```json
 * {
 *   "anthropic":  {"type": "oauth",   "refresh": "…", "access": "sk-ant-oat…", "expires": 0},
 *   "openai":     {"type": "api_key", "key": "sk-…"}
 * }
 * ```
 *
 * **It is pi's file, not a copy of it.** `discover()` opens `~/.pi/agent/auth.json` when that
 * exists and only falls back to `~/.pig/agent/auth.json`, and the reason is not tidiness: Anthropic
 * **rotates** refresh tokens, so the old one is void the moment a new one is issued. Two files
 * holding the same token is two tools taking it in turns to log each other out — whichever
 * refreshes first wins and the other has to sign in again. One file is the only arrangement
 * where signing in once means signing in once.
 *
 * The file is created `0600` inside a `0700` directory, as upstream does. A credential readable
 * by every account on the machine is the kind of thing nobody notices until it matters.
 */
final class Auth
{
    private const string FILE = 'auth.json';

    /** @var array<string, array<string, mixed>> one entry per provider, as written */
    private array $data = [];

    /**
     * Keys given for this run only — `--api-key`, or an extension's — which are never written down.
     * Upstream's `RuntimeCredentials`, the overlay in front of its credential store; here it is a
     * table inside the one class, because `Auth` is the store.
     *
     * @var array<string, string> by provider id
     */
    private array $runtime = [];

    /** @var array<string, string> what a `models.json` provider's `apiKey` said — see `setCustomProviderKeys()` */
    private array $customKeys = [];

    /** @var list<string> what could not be read, for the caller to complain about */
    private array $problems = [];

    /**
     * @var array<string, array{0: Closure(): ?OauthCredentials, 1: Closure(OauthCredentials, OauthCredentials): void}>
     *      a second place a provider's credentials live, by provider id — see `useSecondStore()`
     */
    private array $secondStores = [];

    /**
     * @param Settings|null $settings the settings this run started with, for an extension's flow
     *        to read its own keys out of
     */
    public function __construct(
        private readonly ?string $path,
        private readonly ?Settings $settings = null,
    ) {
        if ($path !== null) {
            FileLock::clearLegacy($path);
        }

        $this->reload();
    }

    /**
     * pi's file if there is one, pig's otherwise.
     *
     * @param string|null $path a file to use instead, which is how a test gets its own
     */
    public static function discover(?string $path = null, ?Settings $settings = null): self
    {
        if ($path !== null) {
            return new self($path, $settings);
        }

        $theirs = Config::piHome() . '/' . self::FILE;

        return new self(is_file($theirs) ? $theirs : Config::home() . '/' . self::FILE, $settings);
    }

    /** OauthCredentials that are never written anywhere, for tests. */
    public static function inMemory(?Settings $settings = null): self
    {
        return new self(null, $settings);
    }

    public function path(): ?string
    {
        return $this->path;
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }

    public function reload(): void
    {
        $this->data = [];

        if ($this->path === null || !is_file($this->path)) {
            return;
        }

        if (!is_readable($this->path)) {
            $this->problems[] = "Could not read {$this->path}";

            return;
        }

        $decoded = json_decode((string) file_get_contents($this->path), true);

        if (!is_array($decoded)) {
            // Named rather than ignored, which is what `Settings` does with the same
            // mistake: a credentials file with a typo in it is otherwise a login that
            // quietly stopped working.
            $this->problems[] = "{$this->path} is not valid JSON, so no stored credentials were read";

            return;
        }

        foreach ($decoded as $provider => $entry) {
            if (is_array($entry)) {
                $this->data[(string) $provider] = $entry;
            }
        }
    }

    /**
     * Which providers have something stored.
     *
     * Upstream calls this `list()`, which is legal as a method name in PHP and reads as though
     * it returns the credentials rather than the names.
     *
     * @return list<string>
     */
    public function providers(): array
    {
        return array_keys($this->data);
    }

    /**
     * Every credential value stored, of either kind — an API key, an OAuth access or refresh token,
     * whatever else an extension's flow keeps — for `/share` to look for before a session leaves the
     * machine. A key written as `$NAME` or `!command` is a reference, not the key, and is left out.
     *
     * @return list<string>
     */
    public function storedSecrets(): array
    {
        $secrets = [];
        $walk = static function (mixed $value, string $field) use (&$walk, &$secrets): void {
            // The scopes a sign-in was granted and the model ids it recorded are words, not secrets.
            if (is_array($value) && $field !== 'scopes' && $field !== 'availableClassifierModelIds') {
                foreach ($value as $key => $inner) {
                    $walk($inner, (string) $key);
                }
            } elseif (is_string($value) && !in_array($field, ['type', 'enterpriseUrl', 'projectId', 'email', 'accountId', 'clientId'], true)
                && !str_starts_with($value, '$') && !str_starts_with($value, '!') && preg_match('/\s/', $value) !== 1) {
                $secrets[] = $value;
            }
        };

        foreach ($this->data as $entry) {
            $walk($entry, '');
        }

        return array_values(array_unique($secrets));
    }

    public function has(string $provider): bool
    {
        return $this->entry($provider) !== null;
    }

    /**
     * Looks up an entry by provider name, falling back to case-insensitive match so
     * "raccoonX", "Raccoonx" and "raccoonx" all resolve seamlessly.
     *
     * @return array<string, mixed>|null
     */
    public function entry(string $provider): ?array
    {
        if (isset($this->data[$provider]) && is_array($this->data[$provider])) {
            return $this->data[$provider];
        }

        $wanted = strtolower($provider);
        foreach ($this->data as $key => $entry) {
            if (strtolower((string) $key) === $wanted && is_array($entry)) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Whether there is a key for this provider *without going and getting one*.
     *
     * `apiKey()` renews an expiring OAuth token on the way past, which is right for a turn and
     * wrong for a list: drawing `/model` would refresh every signed-in provider, and a provider
     * whose refresh fails throws — so one unreachable network would empty a listing that has
     * twenty usable models in it. This asks the cheap question instead, in `apiKey()`'s own
     * order: a key given on the command line, then a stored credential of either kind, then a
     * `models.json` provider's variable, then the environment.
     *
     * A stored OAuth credential counts as a key even when its access token has expired, because
     * that is a refresh away and the refresh happens when a turn needs it. Upstream, which does
     * refresh here, would leave such a provider out of the list until it succeeded.
     */
    public function hasKeyFor(string $provider): bool
    {
        if (isset($this->runtime[$provider])) {
            return true;
        }

        // An extension's api-key sign-in answers for its provider — upstream's `checkProviderAuth()`:
        // `check()` with the stored `api_key` credential, when nothing OAuth is stored.
        $apiKeyAuth = ProviderRegistry::apiKeyAuthFor($provider);

        if ($apiKeyAuth !== null && $this->kind($provider) !== 'oauth') {
            return $apiKeyAuth->check($this->apiKeyCredential($provider)) !== null;
        }

        // A stored `api_key` counts when its key resolves — upstream's `check()` asks `credential.key`
        // after `credentials.read()` has put it through `resolveConfigValue()`, so a `$NAME` whose
        // variable is unset or a `!command` that prints nothing is no credential.
        if ($this->kind($provider) === 'api_key') {
            if ($this->storedKey($provider) !== null) {
                return true;
            }
        } elseif ($this->entry($provider) !== null) {
            return true;
        }

        if (isset($this->customKeys[$provider])) {
            // Upstream's `configuredRequestAuthStatus()`: a command is configured without running it,
            // a value with `$NAME` references when every one of them is set, a literal always.
            return ConfigValue::isConfigured($this->customKeys[$provider]);
        }

        return Stream::envApiKey($provider) !== null || Stream::envAuthHeaders($provider) !== null;
    }

    /**
     * The models there is a key for.
     *
     * Upstream's `ModelRegistry::getAvailable()`, and `Auth` is what pig has instead of a
     * registry: the credentials are here, and the models are a static list in `Pig\Ai`. Every
     * listing goes through this one method — `--list-models`, `/model`, and RPC's
     * `get_available_models` — because the audit's recurring find is a rule that lives in one
     * place and is absent in its sibling, and three lists filtered three ways is that shape
     * waiting to happen.
     *
     * Asked once per provider rather than once per model: twenty-one models share five
     * providers, and the answer cannot change mid-list.
     *
     * @param list<Model>|null $models defaults to every model there is
     * @return list<Model>
     */
    public function availableModels(?array $models = null): array
    {
        $answers = [];
        $available = [];

        foreach ($models ?? Models::all() as $model) {
            $answers[$model->provider] ??= $this->hasKeyFor($model->provider);

            if ($answers[$model->provider]) {
                $available[] = $model;
            }
        }

        return $available;
    }

    /**
     * Whether a model of any type is listed as available — upstream's `getAvailableOfType()`: its
     * provider has a key, and a GitHub Copilot classifier is one the sign-in recorded in the
     * account's catalogue (upstream's Copilot `filterAllModels`, #12395). A Copilot credential with
     * no recorded list — `COPILOT_GITHUB_TOKEN`, or a sign-in from before the list was kept — lists
     * every classifier until its next renewal.
     */
    public function canUseModel(Model|ImageModel|ClassifierModel $model): bool
    {
        if (!$this->hasKeyFor($model->provider)) {
            return false;
        }

        if (!$model instanceof ClassifierModel || $model->provider !== Models::COPILOT) {
            return true;
        }

        $recorded = $this->credentials(OauthProvider::GithubCopilot)?->availableClassifierModelIds;

        return $recorded === null || in_array($model->id, $recorded, true);
    }

    /** `api_key`, `oauth`, or null for a provider nothing is stored for. */
    public function kind(string $provider): ?string
    {
        $type = $this->entry($provider)['type'] ?? null;

        return is_string($type) ? $type : null;
    }

    /**
     * A second place one provider's credentials live, beside this file.
     *
     * `auth.json` holds one entry per provider, and an extension may let somebody sign in with
     * several accounts for one — the Antigravity extension's `antigravity-accounts.json` is the
     * store, and this file's entry is a copy of whichever account is active. So the two normally
     * agree, and what this seam is for is the two cases where they do not: a sign-in the copy-out
     * never reached (`$read`, asked only when this file has nothing), and a renewal pig made that
     * the store has to be told about (`$renewed`, with the old credential and the new), or the
     * extension presents a token as valid hours after it was replaced.
     *
     * @param Closure(): ?OauthCredentials $read
     * @param Closure(OauthCredentials, OauthCredentials): void $renewed old, new
     */
    public function useSecondStore(string $provider, Closure $read, Closure $renewed): void
    {
        $this->secondStores[$provider] = [$read, $renewed];
    }

    /** The settings this run started with, for an extension's flow to read its own keys from. */
    public function settings(): ?Settings
    {
        return $this->settings;
    }

    /**
     * The stored tokens for a provider signed in with OAuth, or null.
     *
     * By name as well as by the built-in enum, because a provider an extension registered is a
     * name and not a case. Only when this file has nothing is a second store asked — a
     * credential that *is* in `auth.json` is the one both tools are using.
     */
    public function credentials(OauthProvider|string $provider): ?OauthCredentials
    {
        $id = $provider instanceof OauthProvider ? $provider->value : $provider;
        $entry = $this->entry($id);

        if ($entry === null || ($entry['type'] ?? null) !== 'oauth') {
            return isset($this->secondStores[$id]) ? ($this->secondStores[$id][0])() : null;
        }

        $refresh = $entry['refresh'] ?? null;
        $access = $entry['access'] ?? null;

        if (!is_string($refresh) || !is_string($access)) {
            return null;
        }

        return new OauthCredentials(
            $refresh,
            $access,
            is_int($entry['expires'] ?? null) ? $entry['expires'] : 0,
            self::text($entry, 'enterpriseUrl'),
            self::text($entry, 'projectId'),
            self::text($entry, 'email'),
            self::text($entry, 'accountId'),
            self::text($entry, 'clientId'),
            is_array($entry['scopes'] ?? null) ? array_values(array_filter($entry['scopes'], is_string(...))) : null,
            // Upstream's `accountModelIds()`: "Stored credentials are read from auth.json", so a list
            // that is not all strings counts as none recorded.
            is_array($entry['availableClassifierModelIds'] ?? null) && array_is_list($entry['availableClassifierModelIds'])
                && array_filter($entry['availableClassifierModelIds'], is_string(...)) === $entry['availableClassifierModelIds']
                ? $entry['availableClassifierModelIds'] : null,
        );
    }

    public function setApiKey(string $provider, string $key): void
    {
        $this->data[$provider] = ['type' => 'api_key', 'key' => $key];
        $this->save();
        // Command results are cached for the process. Saving a `!command` key, even the same one, runs it
        // again, so signing in to a secrets manager and saving the key again recovers from a failure.
        ConfigValue::forget($key);
    }

    /**
     * The stored `api_key` credential with its `env`, or null — upstream's `credentials.read()`
     * narrowed to that type, as its `resolveRefreshCredential()` does.
     */
    public function apiKeyCredential(string $provider): ?ApiKeyCredential
    {
        $entry = $this->entry($provider);

        if ($entry === null || ($entry['type'] ?? null) !== 'api_key') {
            return null;
        }

        $env = [];

        foreach (is_array($entry['env'] ?? null) ? $entry['env'] : [] as $name => $value) {
            if (is_string($value)) {
                $env[(string) $name] = $value;
            }
        }

        // Upstream's `credentials.read()`: the key through `resolveConfigValue(key, credential.env)`.
        return new ApiKeyCredential($this->storedKey($provider), $env);
    }

    /**
     * A stored `api_key` entry's key, resolved — upstream's `FileAuthStorage.read()`, which hands back
     * `{...credential, key: resolveConfigValue(credential.key, credential.env)}`: `$NAME` and `${NAME}`
     * from the entry's own `env` and then the process's, `!command` from its output (cached for the
     * life of the process), anything else as written. Null when it does not resolve.
     */
    private function storedKey(string $provider): ?string
    {
        $entry = $this->entry($provider);
        $key = is_array($entry) ? self::text($entry, 'key') : null;

        if ($key === null) {
            return null;
        }

        $env = [];

        foreach (is_array($entry['env'] ?? null) ? $entry['env'] : [] as $name => $value) {
            if (is_string($value)) {
                $env[(string) $name] = $value;
            }
        }

        return ConfigValue::resolve($key, $env);
    }

    /** Keep an `api_key` credential, `env` and all, in upstream's shape: the key only when there is one. */
    public function setApiKeyCredential(string $provider, ApiKeyCredential $credential): void
    {
        $this->data[$provider] = [
            'type' => 'api_key',
            ...($credential->key !== null ? ['key' => $credential->key] : []),
            ...($credential->env !== [] ? ['env' => $credential->env] : []),
        ];
        $this->save();
        // As `setApiKey()`: a saved `!command` key runs again.
        if ($credential->key !== null) {
            ConfigValue::forget($credential->key);
        }
    }

    /**
     * Upstream's `modelRegistry.getProviderAuth(provider)`: the resolved auth for a provider — its
     * api-key sign-in's `resolve()` with the stored credential, or the key `apiKey()` finds for
     * any other — or null when it is not configured.
     */
    public function providerAuth(string $provider): ?AuthResult
    {
        $apiKeyAuth = ProviderRegistry::apiKeyAuthFor($provider);

        if ($apiKeyAuth !== null && !isset($this->runtime[$provider]) && $this->kind($provider) !== 'oauth') {
            return $apiKeyAuth->resolve($this->apiKeyCredential($provider));
        }

        $key = $this->apiKey($provider);

        if ($key === Stream::AMBIENT_AUTH_MARKER && ($headers = Stream::envAuthHeaders($provider)) !== null) {
            // Upstream's Anthropic `resolve()` for `ANTHROPIC_AUTH_TOKEN`: no key, an `Authorization` header.
            return new AuthResult(new ModelAuth(null, $headers), source: 'ANTHROPIC_AUTH_TOKEN');
        }

        return $key === null ? null : new AuthResult(new ModelAuth($key));
    }

    /**
     * Sign in with an extension provider's api-key flow, and remember it — upstream's
     * `modelRuntime.login(providerId, "api_key", interaction)`. Null means nobody finished.
     *
     * @param Closure(string, string, bool, ?AbortSignal=): ?string $onPrompt
     */
    public function loginApiKey(string $provider, ApiKeyAuth $auth, Closure $onPrompt, ?AbortSignal $signal = null): ?ApiKeyCredential
    {
        $credential = $auth->login($onPrompt, $signal);

        if ($credential !== null) {
            $this->setApiKeyCredential($provider, $credential);
        }

        return $credential;
    }

    public function setCredentials(OauthProvider|string $provider, OauthCredentials $credentials): void
    {
        $this->data[$provider instanceof OauthProvider ? $provider->value : $provider] = array_filter(
            [
                'type' => 'oauth',
                'refresh' => $credentials->refresh,
                'access' => $credentials->access,
                'expires' => $credentials->expires,
                'enterpriseUrl' => $credentials->enterpriseUrl,
                'projectId' => $credentials->projectId,
                'email' => $credentials->email,
                'accountId' => $credentials->accountId,
                'clientId' => $credentials->clientId,
                'scopes' => $credentials->scopes,
                'availableClassifierModelIds' => $credentials->availableClassifierModelIds,
            ],
            static fn (mixed $value): bool => $value !== null,
        );

        $this->save();
    }

    public function remove(string $provider): void
    {
        $wanted = strtolower($provider);
        foreach (array_keys($this->data) as $key) {
            if (strtolower((string) $key) === $wanted) {
                unset($this->data[$key]);
            }
        }
        // Upstream's `RuntimeCredentials.delete()` drops the run-time key with the stored one: a
        // logout that left `--api-key` in place would log nobody out.
        unset($this->runtime[$provider]);
        $this->save();
    }

    /**
     * A key given on the command line, for this run only.
     *
     * Upstream's `setRuntimeApiKey`, and it beats everything else because it is the most
     * recent thing anybody said.
     */
    public function setRuntimeApiKey(string $provider, string $key): void
    {
        $this->runtime[$provider] = $key;
    }

    /** Upstream's `removeRuntimeApiKey`: the run-time key forgotten, whatever is stored left as it is. */
    public function removeRuntimeApiKey(string $provider): void
    {
        unset($this->runtime[$provider]);
    }

    /** Upstream's `hasRuntimeApiKey`: whether a key given for this run is what the provider uses. */
    public function hasRuntimeApiKey(string $provider): bool
    {
        return isset($this->runtime[$provider]);
    }

    /**
     * The key to send for a provider, renewing an expired token on the way.
     *
     * Upstream's order, unchanged: what was typed, then a stored API key, then a stored OAuth
     * token, then the environment. `Stream::envApiKey()` is the last step rather than a second
     * table of variable names — it is upstream's `getEnvApiKey()` and it already knows that
     * `ANTHROPIC_OAUTH_TOKEN` beats `ANTHROPIC_API_KEY`.
     *
     * **A refresh that fails is reported, not cleaned up.** Upstream deletes the stored
     * credential and carries on to the environment, which means one blocked network call
     * throws away a login that was perfectly good — and the person finds out by being asked to
     * sign in again for no reason. Here it throws, naming the provider.
     * @param array<string, string>|null $env request-scoped environment values (`SimpleStreamOptions::$env`)
     */
    public function apiKey(string $provider, ?array $env = null): ?string
    {
        if (isset($this->runtime[$provider])) {
            return $this->runtime[$provider];
        }

        // An extension's api-key sign-in resolves its provider's key, as upstream's
        // `resolveProviderAuth()` asks `auth.apiKey.resolve()` when nothing OAuth is stored.
        $apiKeyAuth = ProviderRegistry::apiKeyAuthFor($provider);

        if ($apiKeyAuth !== null && $this->kind($provider) !== 'oauth') {
            $credential = $this->apiKeyCredential($provider);

            return $apiKeyAuth instanceof Extensions\ConfiguredApiKeyAuth
                ? $apiKeyAuth->resolve($credential, $env)?->auth->apiKey
                : $apiKeyAuth->resolve($credential)?->auth->apiKey;
        }

        if ($this->kind($provider) === 'api_key') {
            $key = $this->storedKey($provider);

            if ($key !== null) {
                return $key;
            }
        }

        // An extension's sign-in first, then the built-in enum: the registry is what knows how
        // to turn a stored credential into a key for a provider that did not ship with pig.
        $flow = ProviderRegistry::oauthFor($provider);
        $named = $flow ?? OauthProvider::tryFrom($provider);
        $credentials = $named === null ? null : $this->credentials($provider);

        if ($named !== null && $credentials !== null) {
            return $named->apiKey($this->fresh($named, $credentials));
        }

        // A provider nothing here has heard of — declared in `models.json` — after the
        // stored answers and before the environment's table, because `Stream::envApiKey()`
        // knows nothing about it and would answer null for every one of them.
        //
        // Upstream's `composeApiKeyAuth()` resolves it with `resolveConfigValueOrThrow()` — uncached, so a
        // `!command` runs for every request, and a value that does not resolve is an error naming why
        // rather than a request without a key.
        //
        // A value whose variables are not set is a provider that is not configured — upstream's
        // `check()` answers undefined for it before `resolve()` is ever asked — and was named when the
        // file was read; a command that answers nothing is the error.
        if (isset($this->customKeys[$provider])) {
            return ConfigValue::isConfigured($this->customKeys[$provider], $env)
                ? ConfigValue::resolveOrThrow($this->customKeys[$provider], "API key for provider \"{$provider}\"", $env)
                : null;
        }

        // `ANTHROPIC_AUTH_TOKEN` is not a key: upstream's Anthropic `resolve()` answers it as an
        // `Authorization: Bearer` header, ahead of `ANTHROPIC_OAUTH_TOKEN` and `ANTHROPIC_API_KEY`. So
        // the answer is `Stream::AMBIENT_AUTH_MARKER` — signed in, no key to send — which `Stream`
        // never sends, putting the header on instead (`Stream::envAuthHeaders()`).
        if (Stream::envAuthHeaders($provider, $env) !== null) {
            return Stream::AMBIENT_AUTH_MARKER;
        }

        return Stream::envApiKey($provider, $env);
    }

    /**
     * What `models.json` said each provider's key is, by provider name — **replacing** what it said
     * before, because the file is read again whenever `/model` opens and a provider taken out of it
     * must lose its key with it.
     *
     * Upstream's `models.json` `apiKey`, which its `composeApiKeyAuth()` resolves per request. The
     * value is a `ConfigValue`: `$NAME` / `${NAME}`, `!command`, or a literal key.
     *
     * @param array<string, string> $keys
     */
    public function setCustomProviderKeys(array $keys): void
    {
        $this->customKeys = $keys;
    }

    /**
     * Sign in, and remember it. Null means nobody finished — a cancellation, not a failure.
     *
     * The three closures are upstream's `{onAuth, onPrompt, onProgress}`, which is the shape
     * both flows need between them rather than the shape either one needs alone: Anthropic
     * shows a URL and then asks for a paste, Copilot asks for a domain and then shows a URL
     * with a code to type at it. Closures rather than an interface because that is what
     * upstream passes and because the only two callers — a terminal and a test — have nothing
     * else in common.
     *
     * @param Closure(string, ?string): void $onAuth where to go, and what to type when there
     * @param Closure(string, string, bool, ?AbortSignal=): ?string $onPrompt message, placeholder,
     *        may be empty, and — from Anthropic's browser flow only — a signal that closes the
     *        box from outside when the browser answers first; null when the person escaped. The
     *        fourth argument is optional at the callee because Copilot's flow passes three.
     * @param Closure(string): void|null $onProgress a line for a step that takes a moment
     * @param Closure(string, list<array{0: string, 1: string}>): ?string|null $onSelect a
     *        choice between named options — upstream's `prompt({type: "select"})`, which
     *        Anthropic's flow asks first (browser, or copy the code) and OpenAI's Codex flow too
     *        (browser, or device code). Null means there is no
     *        screen to ask on and the flow takes its default.
     * @param Closure(): string|null $getDeviceId upstream's `LoginOptions.getDeviceId`: this
     *        installation's stable UUID, asked only by a flow that needs one (Sign in with ChatGPT).
     *        Null asks the settings this run started with (`Settings::getOrCreateDeviceId()`).
     */
    public function login(
        OauthProvider|OauthFlow $provider,
        Closure $onAuth,
        Closure $onPrompt,
        ?Closure $onProgress = null,
        ?AbortSignal $signal = null,
        ?Closure $onSelect = null,
        ?Closure $getDeviceId = null,
    ): ?OauthCredentials {
        if ($provider instanceof OauthFlow) {
            $credentials = $provider->login($onAuth, $onPrompt, $onProgress, $signal, $onSelect);
            $id = $provider->id();
        } else {
            if (!$provider->available()) {
                throw new OauthError("Signing in with {$provider->label()} is not ported yet.");
            }

            $credentials = match ($provider) {
                OauthProvider::Anthropic => $this->anthropic($onAuth, $onPrompt, $onProgress, $signal, $onSelect),
                OauthProvider::GithubCopilot => $this->copilot($onAuth, $onPrompt, $onProgress, $signal),
                OauthProvider::OpenAiCodex => (new OpenAiCodex())->login($onAuth, $onPrompt, $signal, $onSelect),
                OauthProvider::OpenAi => (new OpenAiChatGpt())->login(
                    $onAuth,
                    $onPrompt,
                    $onProgress,
                    $signal,
                    ($getDeviceId ?? ($this->settings === null ? null : $this->settings->getOrCreateDeviceId(...)))?->__invoke(),
                ),
                OauthProvider::KimiCoding => (new KimiCoding())->login($onAuth, $signal),
            };
            $id = $provider->value;
        }

        if ($credentials === null) {
            return null;
        }

        $this->setCredentials($id, $credentials);

        return $credentials;
    }

    /**
     * Every sign-in on offer: the built-in four, then whatever the loaded extensions brought.
     *
     * @return list<OauthProvider|OauthFlow>
     */
    public static function signIns(): array
    {
        return [...OauthProvider::cases(), ...ProviderRegistry::oauthFlows()];
    }

    /** One sign-in by its id — `anthropic`, or an extension's — or null. */
    public static function signIn(string $id): OauthProvider|OauthFlow|null
    {
        return ProviderRegistry::oauthFor($id) ?? OauthProvider::tryFrom($id);
    }

    /**
     * Which way in, then that way. pi 1.0's `anthropicOAuth.login()`: a browser that comes back
     * to a loopback server is the default, and copying the code off Anthropic's page is for a
     * headless machine. Escaping the choice is a cancellation.
     *
     * @param Closure(string, ?string): void $onAuth
     * @param Closure(string, string, bool, ?AbortSignal): ?string $onPrompt
     * @param Closure(string): void|null $onProgress
     * @param Closure(string, list<array{0: string, 1: string}>): ?string|null $onSelect
     */
    private function anthropic(
        Closure $onAuth,
        Closure $onPrompt,
        ?Closure $onProgress,
        ?AbortSignal $signal,
        ?Closure $onSelect,
    ): ?OauthCredentials {
        $method = Anthropic::METHOD_BROWSER;

        if ($onSelect !== null) {
            $method = $onSelect('Select Anthropic login method', [
                [Anthropic::METHOD_BROWSER, 'Browser login (default)'],
                [Anthropic::METHOD_COPY_CODE, 'Copy code login (headless)'],
            ]);

            if ($method === null) {
                return null;
            }
        }

        $flow = new Anthropic();

        return match ($method) {
            Anthropic::METHOD_BROWSER => $flow->loginWithBrowser($onAuth, $onPrompt, $onProgress, $signal),
            Anthropic::METHOD_COPY_CODE => $flow->loginWithCopyCode($onAuth, $onPrompt, $onProgress),
            default => throw new OauthError("Unknown Anthropic login method: {$method}"),
        };
    }

    /**
     * @param Closure(string, ?string): void $onAuth
     * @param Closure(string, string, bool): ?string $onPrompt
     * @param Closure(string): void|null $onProgress
     */
    private function copilot(
        Closure $onAuth,
        Closure $onPrompt,
        ?Closure $onProgress,
        ?AbortSignal $signal,
    ): ?OauthCredentials {
        $flow = new GithubCopilot();
        $credentials = $flow->login($onPrompt, $onAuth, $onProgress, $signal);

        if ($credentials === null) {
            return null;
        }

        // Claude's and Grok's models are off until the account has accepted them, so a
        // sign-in that skipped this leaves a third of the list failing on its first turn.
        // The ids come from the registry rather than from the flow, because which models
        // exist is the registry's question and the flow should not have a second answer.
        $ids = [];

        foreach (Models::all() as $model) {
            if ($model->provider === Models::COPILOT) {
                $ids[] = $model->id;
            }
        }

        if ($onProgress !== null) {
            $onProgress('Switching on the models this account can use…');
        }

        $flow->enableModels($credentials->access, $ids, $credentials->enterpriseUrl);

        return $credentials;
    }

    private function setting(string $key): ?string
    {
        $value = $this->settings?->get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The stored tokens, renewed first if they are due — `credentials()` with the renewal
     * `apiKey()` does on the way past.
     *
     * For a caller that needs the *credential* rather than the api-key string: the Antigravity
     * extension's quota and model calls want the bare access token and the project id apart,
     * where `apiKey()` joins them. Reading `credentials()->access` for that is what it did, and
     * an hour after signing in every one of its commands answered 401 — the stored half had
     * expired and only `apiKey()` knew to renew. One door to a fresh token, not two.
     *
     * @param int $minValidityMs renew a token with less than this left as well as an expired one —
     *        upstream's `minOAuthValidityMs`, which `pig auth print-bearer-token --min-expiry` asks for
     */
    public function freshCredentials(OauthProvider|string $provider, int $minValidityMs = 0): ?OauthCredentials
    {
        $id = $provider instanceof OauthProvider ? $provider->value : $provider;
        $flow = ProviderRegistry::oauthFor($id) ?? OauthProvider::tryFrom($id);
        $credentials = $flow === null ? null : $this->credentials($id);

        return $credentials === null || $flow === null ? null : $this->fresh($flow, $credentials, $minValidityMs);
    }

    /** The token, renewed first if it is due. A renewal is written down, or it happens every turn. */
    private function fresh(OauthProvider|OauthFlow $provider, OauthCredentials $credentials, int $minValidityMs = 0): OauthCredentials
    {
        // "Expired" as of $minValidityMs from now, so a token about to run out counts as run out.
        $by = \Pig\Ai\Timestamp::nowMs() + $minValidityMs;

        if (!$credentials->hasExpired($by)) {
            return $credentials;
        }

        // Outside a coroutine (peeking during startup or a session restore, before the loop
        // runs): the renewal cannot be awaited here, so the stored token is answered as it is and
        // the first turn renews it inside the loop. Decided *before* the refresh is attempted:
        // the refresh connects before it first awaits, so letting it run and catching the
        // "inside a coroutine" error only worked while the connect succeeded — offline, or with no
        // DNS, startup with an expired token died on the socket error instead.
        if (\Fiber::getCurrent() === null) {
            return $credentials;
        }

        $id = $provider instanceof OauthProvider ? $provider->value : $provider->id();

        // Under the file's lock, and double-checked once it is held: another pig may have renewed
        // this token while we waited, and the refresh token we hold is then the one the provider
        // just rotated away. The file is read again and its token used when it is still good —
        // upstream's `refreshStoredOAuthCredential()`. No file means nothing to share.
        $renew = function () use ($provider, $credentials, $id, $by): OauthCredentials {
            if ($this->path !== null) {
                $this->reload();
                $stored = $this->credentials($id);

                if ($stored !== null && !$stored->hasExpired($by)) {
                    return $stored;
                }

                $credentials = $stored ?? $credentials;
            }

            try {
                $renewed = $provider->refresh($credentials);
            } catch (Throwable $problem) {
                throw new OauthError(
                    "Could not renew the {$id} token: {$problem->getMessage()}",
                    0,
                    $problem,
                );
            }

            $this->setCredentials($id, $renewed);

            // And into the second store, if the provider keeps one — see `useSecondStore()`.
            if (isset($this->secondStores[$id])) {
                ($this->secondStores[$id][1])($credentials, $renewed);
            }

            return $renewed;
        };

        if ($this->path === null) {
            return $renew();
        }

        try {
            // The lock beside the file the path leads to, so a pig that reaches it through a link
            // and one that uses its real path take the same lock (upstream #11787).
            return FileLock::hold(FileLock::pathFor(realpath($this->path) ?: $this->path), $renew);
        } catch (OauthError $problem) {
            throw $problem;
        } catch (Throwable $problem) {
            throw new OauthError("Could not renew the {$id} token: {$problem->getMessage()}", 0, $problem);
        }
    }

    /**
     * Write it out, `0600` in a `0700` directory.
     *
     * Unlike `Settings`, a failure here **throws**. A preference that did not stick is a
     * preference somebody sets again; a token that did not stick is a sign-in that said it
     * worked and did not, and the next thing that happens is an authentication error nobody
     * can connect to this.
     */
    private function save(): void
    {
        if ($this->path === null) {
            return;
        }

        $directory = dirname($this->path);

        if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new OauthError("Could not create {$directory} to save credentials in.");
        }

        $json = json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            throw new OauthError('Could not encode the credentials.');
        }

        // Written beside the file and renamed over it, so another process reading it — every
        // `--mode rpc` child reads it again before each prompt — finds the old file or the new one
        // and never the truncated one `file_put_contents()` leaves for a moment. Reading that
        // emptied every credential in the reader, and its next save wrote the emptiness back.
        //
        // Through a symlink to where it points, or the rename would replace the link with a file.
        // `tempnam()` makes the file 0600 before there is anything in it to read; writing first
        // and fixing the mode afterwards — upstream's order — leaves it world-readable for as long
        // as the two calls take, and that is long enough.
        $target = is_link($this->path) ? (realpath($this->path) ?: $this->path) : $this->path;
        $temporary = tempnam(dirname($target), basename($target) . '.');

        // `tempnam()` falls back to the system's directory when it cannot write in this one, and
        // a rename from there is a copy, not the swap this is for.
        if ($temporary === false || realpath(dirname($temporary)) !== realpath(dirname($target))) {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }

            throw new OauthError('Could not create a file in ' . dirname($target) . ' to save credentials in.');
        }

        if (!chmod($temporary, 0o600) || file_put_contents($temporary, $json . "\n") === false || !rename($temporary, $target)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new OauthError("Could not write {$this->path}.");
        }
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function text(array $entry, string $key): ?string
    {
        $value = $entry[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}

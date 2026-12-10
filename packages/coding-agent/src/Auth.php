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
use Pig\Ai\Utils\Oauth\GoogleAiUltra;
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

    private readonly AccountManager $accounts;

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

        $this->accounts = new AccountManager($path === null ? null : (realpath($path) ?: $path) . '.accounts.json');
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
            } elseif (is_string($value) && !in_array($field, ['type', 'enterpriseUrl', 'projectId', 'email', 'accountId', 'clientId', 'kty', 'crv'], true)
                && !str_starts_with($value, '$') && !str_starts_with($value, '!') && preg_match('/\s/', $value) !== 1) {
                $secrets[] = $value;
            }
        };

        foreach ($this->data as $entry) {
            $walk($entry, '');
        }
        foreach ($this->accounts->read() as $entries) {
            foreach ($entries as $entry) {
                $walk($entry, '');
            }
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
        return $this->providerAuthStatus($provider)['configured'];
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

    /** The settings this run started with. Host-only; extensions use getSettings(). */
    public function settings(): ?Settings
    {
        return $this->settings;
    }

    /**
     * The stored tokens for a provider signed in with OAuth, or null.
     *
     * By name as well as by the built-in enum, because a provider an extension registered is a
     * name and not a case. Only the active auth.json credential is used for requests.
     */
    public function credentials(OauthProvider|string $provider): ?OauthCredentials
    {
        $id = $provider instanceof OauthProvider ? $provider->value : $provider;
        $entry = $this->entry($id);

        if ($entry === null || ($entry['type'] ?? null) !== 'oauth') {
            return null;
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
            is_array($entry['dpopKey'] ?? null) ? array_filter($entry['dpopKey'], is_string(...)) : null,
            self::text($entry, 'dpopNonce'),
        );
    }

    public function setApiKey(string $provider, string $key): void
    {
        $this->mutate(function () use ($provider, $key): void {
            $this->data[$provider] = ['type' => 'api_key', 'key' => $key];
        });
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
        $this->mutate(function () use ($provider, $credential): void {
            $this->data[$provider] = [
                'type' => 'api_key',
                ...($credential->key !== null ? ['key' => $credential->key] : []),
                ...($credential->env !== [] ? ['env' => $credential->env] : []),
            ];
        });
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
    public function providerAuth(string $provider, ?array $env = null): ?AuthResult
    {
        $apiKeyAuth = ProviderRegistry::apiKeyAuthFor($provider);

        if ($apiKeyAuth !== null && !isset($this->runtime[$provider]) && $this->kind($provider) !== 'oauth') {
            $credential = $this->apiKeyCredential($provider);
            return $apiKeyAuth instanceof Extensions\ConfiguredApiKeyAuth
                ? $apiKeyAuth->resolve($credential, $env)
                : $apiKeyAuth->resolve($credential);
        }

        $key = $this->apiKey($provider, $env);

        if ($key === Stream::AMBIENT_AUTH_MARKER && ($headers = Stream::envAuthHeaders($provider, $env)) !== null) {
            // Upstream's Anthropic `resolve()` for `ANTHROPIC_AUTH_TOKEN`: no key, an `Authorization` header.
            return new AuthResult(new ModelAuth(null, $headers), source: 'ANTHROPIC_AUTH_TOKEN');
        }

        return $key === null ? null : new AuthResult(new ModelAuth($key));
    }

    /** Upstream's AuthStatus, metadata only; never refresh an OAuth credential for a status read. @internal */
    public function providerAuthStatus(string $provider): array
    {
        if ($this->hasRuntimeApiKey($provider)) {
            return ['configured' => true, 'source' => 'runtime'];
        }
        $kind = $this->kind($provider);
        if ($kind === 'oauth') {
            return ['configured' => $this->credentials($provider) !== null, 'source' => 'stored'];
        }
        $flow = ProviderRegistry::apiKeyAuthFor($provider);
        if ($kind === 'api_key') {
            $configured = $flow === null ? $this->storedKey($provider) !== null : $flow->check($this->apiKeyCredential($provider)) !== null;
            return ['configured' => $configured, 'source' => 'stored'];
        }
        if ($flow !== null) {
            $label = $flow->check(null);
            return $label === null ? ['configured' => false] : ['configured' => true, 'source' => $flow instanceof Extensions\ConfiguredApiKeyAuth ? 'fallback' : 'environment', 'label' => $label];
        }
        if (isset($this->customKeys[$provider])) {
            $config = $this->customKeys[$provider];
            if (ConfigValue::isCommand($config)) {
                return ['configured' => true, 'source' => 'models_json_command'];
            }
            $variables = ConfigValue::variables($config);
            if ($variables !== []) {
                return ConfigValue::isConfigured($config)
                    ? ['configured' => true, 'source' => 'environment', 'label' => implode(', ', $variables)]
                    : ['configured' => false];
            }
            return ['configured' => true, 'source' => 'models_json_key'];
        }
        if (Stream::envAuthHeaders($provider) !== null) {
            return ['configured' => true, 'source' => 'environment', 'label' => 'ANTHROPIC_AUTH_TOKEN'];
        }
        if (Stream::envApiKey($provider) !== null) {
            foreach (Stream::envApiKeyNames($provider) as $name) {
                if (is_string(getenv($name)) && getenv($name) !== '') {
                    return ['configured' => true, 'source' => 'environment', 'label' => $name];
                }
            }
            return ['configured' => true, 'source' => 'environment'];
        }
        return ['configured' => false];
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

    public function setCredentials(OauthProvider|string $provider, OauthCredentials $credentials, bool $keepPreviousAccount = false): void
    {
        $id = $provider instanceof OauthProvider ? $provider->value : $provider;
        $this->mutate(function () use ($id, $credentials, $keepPreviousAccount): void {
            $entry = self::oauthEntry($credentials);
            if ($keepPreviousAccount) {
                $nextId = AccountManager::identity($entry);
                if ($nextId === null) {
                    throw new OauthError('This sign-in did not provide a stable account identity.');
                }
                $this->archiveActiveAccount($id, $nextId);
            }
            $this->replaceEntry($id, $entry);
        });
    }

    /** Host account management; never handed to an extension as an Auth object. @internal */
    public function listAccounts(string $provider): array
    {
        return $this->withCredentialLock(fn (): array => $this->accounts->listing($provider, $this->entry($provider)));
    }

    /** All managed account metadata, including providers with only inactive accounts. @internal */
    public function accountGroups(): array
    {
        return $this->withCredentialLock(function (): array {
            $ids = array_unique(array_map('strtolower', [...array_keys($this->data), ...array_keys($this->accounts->read())]));
            sort($ids);
            $groups = [];
            foreach ($ids as $id) {
                $rows = $this->accounts->listing($id, $this->entry($id));
                if ($rows !== []) {
                    $groups[$id] = $rows;
                }
            }

            return $groups;
        });
    }

    /** Explicit selection only. No network request, automatic successor or retry. @internal */
    public function selectAccount(string $provider, string $accountId): void
    {
        $this->mutate(function () use ($provider, $accountId): void {
            if (AccountManager::identity($this->entry($provider)) === $accountId) {
                return;
            }
            $entry = $this->accounts->read()[strtolower($provider)][$accountId] ?? null;
            if ($entry === null) {
                throw new OauthError('Unknown account for this provider.');
            }
            $this->archiveActiveAccount($provider, $accountId);
            $this->replaceEntry($provider, $entry);
        });
    }

    /** Removing the active account signs out; it never selects an inactive account. @internal */
    public function removeAccount(string $provider, string $accountId): void
    {
        $this->mutate(function () use ($provider, $accountId): void {
            if (AccountManager::identity($this->entry($provider)) === $accountId) {
                $this->replaceEntry($provider, null);
                unset($this->runtime[$provider]);

                return;
            }
            $providers = $this->accounts->read();
            $key = strtolower($provider);
            if (!isset($providers[$key][$accountId])) {
                throw new OauthError('Unknown account for this provider.');
            }
            unset($providers[$key][$accountId]);
            $this->accounts->write($providers);
        });
    }

    /**
     * One-time, provider-scoped import. The legacy file is only read, never selected or rewritten.
     * The caller supplies the provider's decoder, not an arbitrary filesystem path.
     * @param Closure(string): list<OauthCredentials> $decode
     * @param (Closure(?string): ?string)|null $legacyIdentity the provider's established email identity rule
     * @internal
     */
    public function importLegacyAccounts(string $provider, Closure $decode, ?Closure $legacyIdentity = null): int
    {
        if ($this->path === null || preg_match('/\A[a-z0-9][a-z0-9_-]*\z/D', $provider) !== 1) {
            throw new OauthError('Legacy account import requires a persistent provider store.');
        }

        return $this->withCredentialLock(function () use ($provider, $decode, $legacyIdentity): int {
            $alreadyImported = $this->accounts->imported($provider);
            $current = $this->entry($provider);
            $activeId = AccountManager::identity($current);
            $asserted = $current !== null && $activeId === null && ($current['type'] ?? null) === 'oauth'
                ? $legacyIdentity?->__invoke(self::text($current, 'email')) : null;
            if ($alreadyImported && $asserted === null) {
                return 0;
            }
            $source = dirname(realpath($this->path) ?: $this->path) . '/' . $provider . '-accounts.json';
            $hasSource = !$alreadyImported && (file_exists($source) || is_link($source));
            if (!$hasSource && $asserted === null) {
                throw new OauthError('The legacy provider accounts file is not available.');
            }
            $legacy = [];
            if ($hasSource) {
                if (!is_file($source) || !is_readable($source) || is_link($source)) {
                    throw new OauthError('The legacy provider accounts file is not available.');
                }
                $contents = file_get_contents($source);
                if ($contents === false) {
                    throw new OauthError('Could not read the legacy provider accounts file.');
                }
                $legacy = $decode($contents);
            }
            $entries = [];
            foreach ($legacy as $credential) {
                if (!$credential instanceof OauthCredentials) {
                    throw new OauthError('Invalid legacy account credential.');
                }
                $entry = self::oauthEntry($credential);
                $id = AccountManager::identity($entry);
                if ($id === null || isset($entries[$id])) {
                    throw new OauthError('Legacy accounts must have unique stable identities; import stopped.');
                }
                $entries[$id] = $entry;
            }
            if ($current !== null && $activeId === null) {
                // The legacy provider may identify its current account from previously verified
                // email metadata. If that is absent, accept only a unique exact credential copy
                // with the same project, never a guess from the old active marker.
                if ($asserted !== null) {
                    $current['accountId'] = $asserted;
                } else {
                    $matches = [];
                    if (($current['type'] ?? null) === 'oauth') {
                        foreach ($entries as $entry) {
                            if (($current['refresh'] ?? null) === $entry['refresh']
                                && ($current['access'] ?? null) === $entry['access']
                                && ($current['projectId'] ?? null) === ($entry['projectId'] ?? null)) {
                                $matches[] = $entry;
                            }
                        }
                    }
                    if (count($matches) !== 1) {
                        throw new OauthError('The current credential has no confirmed stable account identity; import stopped.');
                    }
                    $match = $matches[0];
                    $current['accountId'] = $match['accountId'];
                    if (!isset($current['email']) && isset($match['email'])) {
                        $current['email'] = $match['email'];
                    }
                }
                $activeId = AccountManager::identity($current);
                if ($activeId === null) {
                    throw new OauthError('Invalid current credential; import stopped.');
                }
                $this->replaceEntry($provider, $current);
                $this->save();
            }
            // Do not let an interrupted earlier switch keep an obsolete copy of the active token.
            $this->discardActiveCopies();

            // A current-file-only sign-in can be upgraded without consuming a future legacy import.
            return $hasSource ? $this->accounts->import($provider, $entries, $activeId) : 0;
        });
    }

    /** Match a known token for provider-scoped reporting, without exposing any credential. @internal */
    public function accountIdentityForAccess(string $provider, string $access): ?string
    {
        $entries = $this->accounts->read()[strtolower($provider)] ?? [];
        $active = $this->entry($provider);
        if ($active !== null) {
            array_unshift($entries, $active);
        }
        foreach ($entries as $entry) {
            if (is_string($entry['access'] ?? null) && hash_equals($entry['access'], $access)) {
                return self::text($entry, 'accountId') ?? self::text($entry, 'email');
            }
        }

        return null;
    }

    /** Save the outgoing account before replacing auth.json. Never archive a key or unknown identity. */
    private function archiveActiveAccount(string $provider, string $nextId): void
    {
        $current = $this->entry($provider);
        if ($current === null) {
            return;
        }
        $currentId = AccountManager::identity($current);
        if ($currentId === null) {
            throw new OauthError('The existing credential does not have a stable OAuth account identity; migrate it before adding or selecting another account.');
        }
        if ($currentId !== $nextId) {
            $providers = $this->accounts->read();
            $providers[strtolower($provider)][$currentId] = $current;
            $this->accounts->write($providers);
        }
    }

    private function replaceEntry(string $provider, ?array $entry): void
    {
        foreach (array_keys($this->data) as $key) {
            if (strcasecmp((string) $key, $provider) === 0) {
                unset($this->data[$key]);
            }
        }
        if ($entry !== null) {
            $this->data[$provider] = $entry;
        }
    }

    /** @return array<string, mixed> */
    private static function oauthEntry(OauthCredentials $credentials): array
    {
        return array_filter(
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
                'dpopKey' => $credentials->dpopKey,
                'dpopNonce' => $credentials->dpopNonce,
            ],
            static fn (mixed $value): bool => $value !== null,
        );
    }

    public function remove(string $provider): void
    {
        $this->mutate(function () use ($provider): void {
            $this->replaceEntry($provider, null);
            $providers = $this->accounts->read();
            $key = strtolower($provider);
            if (isset($providers[$key])) {
                unset($providers[$key]);
                $this->accounts->write($providers);
            }
        });
        // Upstream's `RuntimeCredentials.delete()` drops the run-time key with the stored one: a
        // logout that left `--api-key` in place would log nobody out.
        unset($this->runtime[$provider]);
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

        // Resolve the actual sign-in through the same registry as the Provider read view.
        $named = ProviderRegistry::oauthFor($provider);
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
        bool $keepPreviousAccount = false,
    ): ?OauthCredentials {
        $id = $provider instanceof OauthFlow ? $provider->id() : $provider->value;
        $keepPreviousAccount = $keepPreviousAccount || (ProviderRegistry::get($id)?->managedAccounts === true);
        if ($keepPreviousAccount) {
            $this->withCredentialLock(function () use ($id): void {
                $current = $this->entry($id);
                if ($current !== null && AccountManager::identity($current) === null) {
                    throw new OauthError('The existing credential does not have a stable OAuth account identity; migrate it before adding another account.');
                }
            });
        }
        if ($provider instanceof OauthFlow) {
            $credentials = $provider->login($onAuth, $onPrompt, $onProgress, $signal, $onSelect);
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
                OauthProvider::GoogleAiUltra => (new GoogleAiUltra())->login($onAuth, $onPrompt, $onProgress, $signal),
            };
        }

        if ($credentials === null) {
            return null;
        }

        $this->setCredentials($id, $credentials, $keepPreviousAccount);

        return $credentials;
    }

    /**
     * Every effective sign-in on offer, one per provider. An extension override replaces the native row.
     *
     * @return list<OauthProvider|OauthFlow>
     */
    public static function signIns(): array
    {
        return ProviderRegistry::oauthFlows();
    }

    /** One sign-in by its id — `anthropic`, or an extension's — or null. */
    public static function signIn(string $id): OauthProvider|OauthFlow|null
    {
        return ProviderRegistry::oauthFor($id);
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
        $flow = ProviderRegistry::oauthFor($id);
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

                if ($stored === null) {
                    throw new OauthError("The {$id} credential is no longer stored; sign in again.");
                }
                $before = AccountManager::identity(self::oauthEntry($credentials));
                $after = AccountManager::identity(self::oauthEntry($stored));
                if ($before !== null && $before !== $after) {
                    throw new OauthError("The {$id} account changed while awaiting renewal; retry explicitly.");
                }
                if (!$stored->hasExpired($by)) {
                    return $stored;
                }
                $credentials = $stored;
            }

            $this->discardActiveCopies();
            try {
                $renewed = $provider->refresh($credentials);
            } catch (Throwable $problem) {
                throw new OauthError(
                    "Could not renew the {$id} token: {$problem->getMessage()}",
                    0,
                    $problem,
                );
            }

            $entry = self::oauthEntry($renewed);
            $identity = AccountManager::identity(self::oauthEntry($credentials));
            if ((ProviderRegistry::get($id)?->managedAccounts === true || isset($this->accounts->read()[strtolower($id)]))
                && $identity !== null && AccountManager::identity($entry) !== $identity) {
                throw new OauthError("The {$id} renewal did not preserve its account identity; sign in again.");
            }
            // The renewal already holds the credential file's lock. Write without acquiring
            // it a second time; ordinary stored-credential mutations use mutate().
            $this->replaceEntry($id, $entry);
            $this->save();
            $this->discardActiveCopies();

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

    /** Read, change and write under the same lock as renewal (upstream's auth storage). */
    private function mutate(Closure $change): void
    {
        $this->withCredentialLock(function () use ($change): void {
            // A crash before or after replacing auth.json can leave a temporary duplicate. The
            // active file wins; discard its archived copy before any mutation can hide that fact.
            $this->discardActiveCopies();
            $change();
            $this->save();
            $this->discardActiveCopies();
        });
    }

    private function withCredentialLock(Closure $action): mixed
    {
        if ($this->path === null) {
            return $action();
        }
        return FileLock::hold(FileLock::pathFor(realpath($this->path) ?: $this->path), function () use ($action): mixed {
            $problems = count($this->problems);
            $this->reload();
            if (count($this->problems) !== $problems) {
                throw new OauthError('Could not read the current credential file; no credentials were changed.');
            }

            try {
                return $action();
            } catch (Throwable $error) {
                // If a transition could not be saved, do not leave the unsaved account active
                // in this process. The canonical file also tells us which side of a completed
                // write was reached before a cleanup failure.
                $this->reload();
                throw $error;
            }
        });
    }

    private function discardActiveCopies(): void
    {
        $providers = $this->accounts->read();
        $changed = false;
        foreach ($this->data as $provider => $entry) {
            $key = strtolower((string) $provider);
            $id = AccountManager::identity($entry);
            if ($id !== null && isset($providers[$key][$id])) {
                unset($providers[$key][$id]);
                $changed = true;
            }
        }
        if ($changed) {
            $this->accounts->write($providers);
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

        CredentialFile::write($this->path, $this->data);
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

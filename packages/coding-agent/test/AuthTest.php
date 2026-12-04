<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use Closure;
use PHPUnit\Framework\TestCase;
use Pig\Ai\Extension\OauthFlow;
use Pig\Ai\Extension\Provider as ExtensionProvider;
use Pig\Ai\Extension\ProviderRegistry;
use Pig\Ai\Utils\Oauth\Anthropic;
use Pig\Ai\Utils\Oauth\OauthCredentials;
use Pig\Ai\Utils\Oauth\OauthError;
use Pig\Ai\Utils\Oauth\OauthProvider;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\ConfigValue;
use Pig\CodingAgent\Settings;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\Test\AssertsThrows;
use Pig\Test\WithoutProviderKeys;

/**
 * The keys and the tokens on disk.
 *
 * Nothing here reaches the network. The one path that would — renewing an expired token — is
 * exercised through a credential whose refresh token is empty, which `OauthProvider::refresh()`
 * refuses before it opens a socket, so the interesting half (what happens to the stored
 * credential when a renewal fails) is answerable without one.
 */
final class AuthTest extends TestCase
{
    use AssertsThrows;
    use WithoutProviderKeys;

    private string $home;

    /** Where this class writes, and what would otherwise answer for it. */
    private const array CLEARED = [
        'PIG_CODING_AGENT_DIR', 'PI_HOME', 'PI_CODING_AGENT_DIR',
        // Antigravity's pair as well: with both exported in the shell running the suite, the
        // case asserting that a flow with no client credentials never opens a browser would
        // open one and fail for a reason that has nothing to do with the code.
        'ANTIGRAVITY_CLIENT_ID', 'ANTIGRAVITY_CLIENT_SECRET',
        'KEY_FOR_A_DECLARED_PROVIDER',
    ];

    #[\Override]
    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/pig-auth-' . bin2hex(random_bytes(6));

        // `apiKey()` falls through to the environment, and a real key in the shell running
        // the suite would answer some of these for the wrong reason.
        $this->forgetProviderKeys(self::CLEARED);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->restoreProviderKeys();
        ProviderRegistry::forget();

        self::remove($this->home);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }

            rmdir($path);

            return;
        }

        if (file_exists($path)) {
            unlink($path);
        }
    }

    private function auth(): Auth
    {
        return new Auth($this->home . '/auth.json');
    }

    private function given(string $contents): Auth
    {
        mkdir($this->home, 0o700, true);
        file_put_contents($this->home . '/auth.json', $contents);

        return $this->auth();
    }

    public function testSavingCredentialsPreservesAnotherInstancesNewerProviderEntry(): void
    {
        $first = $this->auth();
        $second = $this->auth();
        $first->setCredentials('openai-codex', new OauthCredentials('refresh-first', 'access-first', PHP_INT_MAX));
        $second->setApiKey('groq', 'test-groq');

        $read = $this->auth();
        $this->assertSame('access-first', $read->credentials('openai-codex')?->access);
        $this->assertSame('test-groq', $read->apiKey('groq'));
    }

    public function testRemovingAProviderDoesNotResurrectAConcurrentDeletion(): void
    {
        $first = $this->auth();
        $first->setApiKey('groq', 'test-groq');
        $first->setApiKey('openai', 'test-openai');
        $second = $this->auth();
        $first->remove('groq');
        $second->remove('openai');

        $this->assertSame([], $this->auth()->providers());
    }

    public function testExplicitAccountAdditionSelectionAndRemovalKeepOneActiveCredential(): void
    {
        $auth = $this->auth();
        $auth->setCredentials('openai-codex', new OauthCredentials('r-one', 'a-one', PHP_INT_MAX, accountId: 'one'));
        $one = $auth->listAccounts('openai-codex')[0]['id'];
        $auth->setCredentials('openai-codex', new OauthCredentials('r-two', 'a-two', PHP_INT_MAX, accountId: 'two'), keepPreviousAccount: true);
        $auth = $this->auth();
        $rows = $auth->listAccounts('openai-codex');
        $this->assertCount(2, $rows);
        $this->assertSame([false, true], array_column($rows, 'active'));
        $this->assertSame(['id', 'label', 'active', 'expires', 'projectId'], array_keys($rows[0]));
        $two = $rows[1]['id'];
        $this->assertSame('a-two', $auth->credentials('openai-codex')?->access);
        $this->assertContains('r-one', $auth->storedSecrets(), 'archived secrets remain covered by transcript redaction');
        $this->assertSame(0o600, fileperms($this->home . '/auth.json.accounts.json') & 0o777);

        $auth->selectAccount('openai-codex', $one);
        $this->assertSame('a-one', $this->auth()->credentials('openai-codex')?->access);
        $archived = json_decode((string) file_get_contents($this->home . '/auth.json.accounts.json'), true)['providers']['openai-codex'];
        $this->assertSame([$two], array_keys($archived), 'the active token lives only in auth.json');
        $auth->removeAccount('openai-codex', $one);
        $this->assertNull($this->auth()->credentials('openai-codex'), 'there is no automatic successor');
        $this->assertSame([false], array_column($this->auth()->listAccounts('openai-codex'), 'active'));
        $auth->selectAccount('openai-codex', $two);
        $this->assertSame('a-two', $this->auth()->credentials('openai-codex')?->access);
        $auth->remove('openai-codex');
        $this->assertSame([], $this->auth()->listAccounts('openai-codex'));
    }

    public function testAccountAdditionRejectsUnknownIdentityWithoutReplacingTheExistingLogin(): void
    {
        $auth = $this->auth();
        $auth->setCredentials('openai-codex', new OauthCredentials('r-one', 'a-one', PHP_INT_MAX, accountId: 'one'));
        $this->assertThrows(OauthError::class, fn () => $auth->setCredentials('openai-codex', new OauthCredentials('r-two', 'a-two', PHP_INT_MAX), keepPreviousAccount: true));
        $this->assertSame('a-one', $this->auth()->credentials('openai-codex')?->access);
        $this->assertCount(1, $this->auth()->listAccounts('openai-codex'));
    }

    public function testAnInterruptedAccountTransitionDoesNotResurrectTheActiveCopyOnRemoval(): void
    {
        $auth = $this->auth();
        $auth->setCredentials('openai-codex', new OauthCredentials('r-one', 'a-one', PHP_INT_MAX, accountId: 'one'));
        $id = $auth->listAccounts('openai-codex')[0]['id'];
        // Crash after archiving but before replacing auth.json: the active entry is canonical.
        $archive = ['version' => 1, 'providers' => ['openai-codex' => [$id => $auth->entry('openai-codex')]]];
        file_put_contents($this->home . '/auth.json.accounts.json', json_encode($archive));
        $this->assertCount(1, $auth->listAccounts('openai-codex'));
        $auth->removeAccount('openai-codex', $id);
        $this->assertSame([], $this->auth()->listAccounts('openai-codex'));
        $this->assertNull($this->auth()->credentials('openai-codex'));
    }

    public function testCorruptAccountStoreDoesNotOverwriteTheActiveCredential(): void
    {
        $auth = $this->auth();
        $auth->setCredentials('openai-codex', new OauthCredentials('r-one', 'a-one', PHP_INT_MAX, accountId: 'one'));
        file_put_contents($this->home . '/auth.json.accounts.json', 'invalid');
        $this->assertThrows(OauthError::class, fn () => $auth->setCredentials('openai-codex', new OauthCredentials('r-two', 'a-two', PHP_INT_MAX, accountId: 'two'), keepPreviousAccount: true));
        $this->assertSame('a-one', $this->auth()->credentials('openai-codex')?->access);
        $this->assertSame('invalid', file_get_contents($this->home . '/auth.json.accounts.json'));
    }

    public function testRenewalCannotResurrectAnAccountRemovedByAnotherProcess(): void
    {
        $refreshed = 0;
        ProviderRegistry::register(new ExtensionProvider('zzp-locked', 'Locked', [], oauth: self::flow('zzp-locked', $refreshed)));
        $auth = $this->auth();
        $auth->setCredentials('zzp-locked', new OauthCredentials('r-one', 'a-one', 1, accountId: 'one'));
        $this->auth()->remove('zzp-locked');
        $this->assertThrows(OauthError::class, fn () => Async::run(fn () => $auth->freshCredentials('zzp-locked')));
        $this->assertSame(0, $refreshed);
        $this->assertNull($this->auth()->credentials('zzp-locked'));
    }

    public function testPendingRenewalDoesNotSilentlyChangeToAnotherIdentity(): void
    {
        $refreshed = 0;
        ProviderRegistry::register(new ExtensionProvider('zzp-locked', 'Locked', [], oauth: self::flow('zzp-locked', $refreshed)));
        $auth = $this->auth();
        $auth->setCredentials('zzp-locked', new OauthCredentials('r-one', 'a-one', PHP_INT_MAX, accountId: 'one'));
        $one = $auth->listAccounts('zzp-locked')[0]['id'];
        $auth->setCredentials('zzp-locked', new OauthCredentials('r-two', 'a-two', 1, accountId: 'two'), keepPreviousAccount: true);
        $this->auth()->selectAccount('zzp-locked', $one);
        $this->assertThrows(OauthError::class, fn () => Async::run(fn () => $auth->freshCredentials('zzp-locked')));
        $this->assertSame(0, $refreshed);
        $this->assertSame('a-one', $this->auth()->credentials('zzp-locked')?->access);
    }

    public function testManagedRenewalMustPreserveTheAccountIdentity(): void
    {
        $refreshed = 0;
        ProviderRegistry::register(new ExtensionProvider('zzp-locked', 'Locked', [], oauth: self::flow('zzp-locked', $refreshed)));
        $auth = $this->auth();
        $auth->setCredentials('zzp-locked', new OauthCredentials('r-one', 'a-one', PHP_INT_MAX, accountId: 'one'));
        $auth->setCredentials('zzp-locked', new OauthCredentials('r-two', 'a-two', 1, accountId: 'two'), keepPreviousAccount: true);
        // The synthetic refresh omits the identity. It cannot replace a managed account.
        $this->assertThrows(OauthError::class, fn () => Async::run(fn () => $auth->freshCredentials('zzp-locked')));
        $this->assertSame(1, $refreshed);
        $this->assertSame('two', $this->auth()->credentials('zzp-locked')?->accountId);
        $this->assertCount(2, $this->auth()->listAccounts('zzp-locked'));
    }

    public function testLegacyAccountImportKeepsTheActiveAndNewerRecordsAndIsConsumedOnce(): void
    {
        $auth = $this->auth();
        $auth->setCredentials('legacy', new OauthCredentials('r-current', 'a-current', PHP_INT_MAX, accountId: 'current'));
        $auth->setCredentials('legacy', new OauthCredentials('r-newer', 'a-newer', PHP_INT_MAX, accountId: 'existing'), keepPreviousAccount: true);
        $auth->selectAccount('legacy', array_values(array_filter($auth->listAccounts('legacy'), static fn (array $row): bool => $row['label'] === 'current'))[0]['id']);
        $source = $this->home . '/legacy-accounts.json';
        file_put_contents($source, 'legacy fixture');
        $decode = static function (string $contents): array {
            self::assertSame('legacy fixture', $contents);

            return [
                new OauthCredentials('r-stale', 'a-stale', 1, accountId: 'current'),
                new OauthCredentials('r-old', 'a-old', 1, accountId: 'existing'),
                new OauthCredentials('r-import', 'a-import', 1, accountId: 'imported'),
            ];
        };
        $this->assertSame(1, $auth->importLegacyAccounts('legacy', $decode));
        $this->assertSame('a-current', $this->auth()->credentials('legacy')?->access);
        $this->assertContains('r-newer', $auth->storedSecrets());
        $this->assertNotContains('r-stale', $auth->storedSecrets());
        $this->assertNotContains('r-old', $auth->storedSecrets());
        $this->assertSame('legacy fixture', file_get_contents($source));
        $auth->remove('legacy');
        $this->assertSame(0, $this->auth()->importLegacyAccounts('legacy', $decode));
        $this->assertSame([], $this->auth()->listAccounts('legacy'));
    }

    public function testInvalidLegacyAccountImportDoesNotWriteAMarkerOrPartialRecords(): void
    {
        $auth = $this->auth();
        $auth->setCredentials('legacy', new OauthCredentials('r-active', 'a-active', PHP_INT_MAX, accountId: 'active'));
        file_put_contents($this->home . '/legacy-accounts.json', 'legacy fixture');
        $this->assertThrows(OauthError::class, fn () => $auth->importLegacyAccounts('legacy', static fn (): array => [
            new OauthCredentials('r-valid', 'a-valid', 1, accountId: 'valid'),
            new OauthCredentials('r-invalid', 'a-invalid', 1),
        ]));
        $this->assertFileDoesNotExist($this->home . '/auth.json.accounts.json');
        $this->assertSame('a-active', $this->auth()->credentials('legacy')?->access);
    }

    public function testOptedInProviderCannotLoseItsOnlyAccountIdentityOnRenewal(): void
    {
        $refreshed = 0;
        ProviderRegistry::register(new ExtensionProvider('zzp-locked', 'Locked', [], oauth: self::flow('zzp-locked', $refreshed), managedAccounts: true));
        $auth = $this->auth();
        $auth->setCredentials('zzp-locked', new OauthCredentials('r-one', 'a-one', 1, accountId: 'one'));
        $this->assertThrows(OauthError::class, fn () => Async::run(fn () => $auth->freshCredentials('zzp-locked')));
        $this->assertSame('one', $this->auth()->credentials('zzp-locked')?->accountId);
    }

    public function testRegistrationReturnsOnlyItsOwnRevocableAccountCapability(): void
    {
        $auth = Auth::inMemory();
        $auth->setCredentials('one', new OauthCredentials('r-one', 'a-one', PHP_INT_MAX, accountId: 'one'));
        $auth->setCredentials('two', new OauthCredentials('r-two', 'a-two', PHP_INT_MAX, accountId: 'two'));
        $calls = 0;
        $api = new \Pig\CodingAgent\Extensions\ExtensionApi(auth: $auth);
        $this->assertFalse(method_exists($api, 'auth'));
        $this->assertNull($api->registerProvider(new ExtensionProvider('plain', 'Plain', [])));
        $capability = $api->registerProvider(new ExtensionProvider('one', 'One', [], oauth: self::flow('one', $calls), managedAccounts: true));
        $this->assertNotNull($capability);
        $this->assertSame(['one'], array_column($capability->list(), 'label'));
        $this->assertSame('one', $capability->identityForAccess('a-one'));
        $this->assertNull($capability->identityForAccess('a-two'));
        $this->assertFalse(method_exists($capability, 'select'));
        $this->assertFalse(method_exists($capability, 'remove'));
        $api->unregisterProvider('one');
        $this->assertThrows(\RuntimeException::class, fn () => $capability->list());
        $this->assertSame('a-two', $auth->credentials('two')?->access);
    }

    public function testAnAccountIdFromAnotherProviderCannotBeSelected(): void
    {
        $auth = Auth::inMemory();
        $auth->setCredentials('one', new OauthCredentials('r-one', 'a-one', PHP_INT_MAX, accountId: 'one'));
        $id = $auth->listAccounts('one')[0]['id'];
        $auth->setCredentials('one', new OauthCredentials('r-two', 'a-two', PHP_INT_MAX, accountId: 'two'), keepPreviousAccount: true);
        $this->assertThrows(OauthError::class, fn () => $auth->selectAccount('other', $id));
        $this->assertNull($auth->credentials('other'));
        $this->assertSame('a-two', $auth->credentials('one')?->access);
    }

    // ---- reading -------------------------------------------------------------------------

    public function testStoredSecretsAreTheValuesNotTheReferencesOrTheLabels(): void
    {
        // What `/share` looks for: keys and tokens, at any depth an extension keeps them; not a
        // `$NAME` or `!command` reference, not the entry's type or an account's address.
        $auth = $this->given((string) json_encode([
            'anthropic' => ['type' => 'oauth', 'access' => 'sk-ant-oat-access-0001', 'refresh' => 'sk-ant-ort-refresh-0001', 'expires' => 1],
            'openai' => ['type' => 'api_key', 'key' => 'sk-proj-key-0001'],
            'groq' => ['type' => 'api_key', 'key' => '$GROQ_API_KEY'],
            'zai' => ['type' => 'api_key', 'key' => '!pass show zai'],
            'house' => ['type' => 'oauth', 'access' => 'house-token-0001', 'email' => 'me@example.test', 'extra' => ['nested' => 'house-nested-0001']],
        ]));

        $this->assertSame(
            ['sk-ant-oat-access-0001', 'sk-ant-ort-refresh-0001', 'sk-proj-key-0001', 'house-token-0001', 'house-nested-0001'],
            $auth->storedSecrets(),
        );
    }

    public function testSignInWithChatGptKeepsItsIssuedClientAndScopesAndNeitherIsASecret(): void
    {
        $auth = $this->auth();
        $auth->setCredentials('openai', new \Pig\Ai\Utils\Oauth\OauthCredentials('rt-0001', 'at-0001', 5, clientId: 'oaiapp_1', scopes: ['openid', 'chatgpt.tokens.use.direct']));

        $read = $this->auth()->credentials(\Pig\Ai\Utils\Oauth\OauthProvider::OpenAi);
        $this->assertSame(['oaiapp_1', ['openid', 'chatgpt.tokens.use.direct']], [$read?->clientId, $read?->scopes]);
        $this->assertSame(['rt-0001', 'at-0001'], $this->auth()->storedSecrets());
        // The access token is the `openai` provider's key, as an API key would be.
        $this->assertSame('oauth', $this->auth()->kind('openai'));
    }

    /**
     * Upstream #12395: a Copilot sign-in records the decision models its account's catalogue lists,
     * and only those Copilot classifiers are available; a credential without the list (an older
     * sign-in) keeps listing every one. The ids are model names, not secrets.
     */
    public function testCopilotClassifiersAreTheOnesTheAccountsCatalogueListed(): void
    {
        $luna = \Pig\Ai\Models::findOfType(\Pig\Ai\ModelType::Classifier, 'github-copilot', 'gpt-6-luna-decisions');
        $decision = \Pig\Ai\Models::findOfType(\Pig\Ai\ModelType::Classifier, 'github-copilot', 'microsoft-decision-1');
        $this->assertNotNull($luna);
        $this->assertNotNull($decision);

        $this->auth()->setCredentials(OauthProvider::GithubCopilot, new OauthCredentials('gho_0001', 'tid=copilot-0001', PHP_INT_MAX, availableClassifierModelIds: ['gpt-6-luna-decisions']));

        $auth = $this->auth();
        $this->assertSame(['gpt-6-luna-decisions'], $auth->credentials(OauthProvider::GithubCopilot)?->availableClassifierModelIds);
        $this->assertTrue($auth->canUseModel($luna));
        $this->assertFalse($auth->canUseModel($decision), 'not in this plan');
        $this->assertSame(['gpt-6-luna-decisions'], array_map(
            static fn ($model): string => $model->id,
            (new \Pig\CodingAgent\ModelRegistry($auth))->getAvailableOfType('classifier', 'github-copilot'),
        ));
        $this->assertTrue($auth->canUseModel(\Pig\Ai\Models::find('github-copilot', 'gpt-6-luna') ?? throw new \RuntimeException('no gpt-6-luna')), 'chat models are not filtered by it');
        $this->assertSame(['gho_0001', 'tid=copilot-0001'], $auth->storedSecrets());

        $this->auth()->setCredentials(OauthProvider::GithubCopilot, new OauthCredentials('gho_0001', 'tid=copilot-0001', PHP_INT_MAX));
        $this->assertTrue($this->auth()->canUseModel($decision), 'nothing recorded lists every classifier');
    }

    public function testSignInWithChatGptNeedsTheInstallationsIdBeforeAnyBrowser(): void
    {
        // No settings and no id handed over: upstream's refusal, before a URL is shown.
        $shown = false;
        $error = null;

        try {
            \Pig\Async\Async::run(fn () => $this->auth()->login(
                \Pig\Ai\Utils\Oauth\OauthProvider::OpenAi,
                static function () use (&$shown): void {
                    $shown = true;
                },
                static fn (): ?string => null,
            ));
        } catch (\Throwable $problem) {
            $error = $problem->getMessage();
        }

        $this->assertSame('Sign in with ChatGPT requires a device ID (UUID) for this installation', $error);
        $this->assertFalse($shown);
    }

    public function testNoFileIsNoCredentialsAndNoComplaint(): void
    {
        $auth = $this->auth();

        $this->assertSame([], $auth->providers());
        $this->assertSame([], $auth->problems());
        $this->assertFalse($auth->has('anthropic'));
    }

    public function testAFileThatIsNotJsonIsNamedRatherThanIgnored(): void
    {
        $auth = $this->given('{oops');

        // The same call `Settings` makes about the same mistake: a credentials file with a
        // typo in it is otherwise a login that quietly stopped working.
        $this->assertSame([], $auth->providers());
        $this->assertCount(1, $auth->problems());
        $this->assertStringContainsString('not valid JSON', $auth->problems()[0]);
    }

    public function testAnApiKeyComesBackAsItself(): void
    {
        $auth = $this->given('{"openai": {"type": "api_key", "key": "sk-abc"}}');

        $this->assertSame(['openai'], $auth->providers());
        $this->assertSame('api_key', $auth->kind('openai'));
        $this->assertSame('sk-abc', $auth->apiKey('openai'));
    }

    public function testStoredTokensComeBackAsACredential(): void
    {
        $auth = $this->given('{"anthropic": {"type": "oauth", "refresh": "r1", "access": "sk-ant-oat-1", "expires": 99}}');

        $credentials = $auth->credentials(OauthProvider::Anthropic);

        $this->assertNotNull($credentials);
        $this->assertSame('r1', $credentials->refresh);
        $this->assertSame('sk-ant-oat-1', $credentials->access);
        $this->assertSame(99, $credentials->expires);
    }

    public function testAnOptionalFieldThatIsThereAndEmptyIsNotSet(): void
    {
        // pig never writes one — `setCredentials()` filters empties out — but this file is pi's
        // as well, so an entry can arrive with a field present and blank. Read as set, `''`
        // reaches `GithubCopilot::baseUrl()` as an enterprise host and Code Assist as a project.
        $auth = $this->given(
            '{"anthropic": {"type": "oauth", "refresh": "r", "access": "a", "expires": 99,'
            . ' "enterpriseUrl": "", "projectId": "", "email": ""}}',
        );

        $credentials = $auth->credentials(OauthProvider::Anthropic);

        $this->assertNotNull($credentials);
        $this->assertNull($credentials->enterpriseUrl);
        $this->assertNull($credentials->projectId);
        $this->assertNull($credentials->email);
    }

    public function testAnApiKeyEntryIsNotReadAsTokens(): void
    {
        // Both live under the same provider name, told apart only by `type`. Reading one as
        // the other would send a key as a bearer token, which fails as an auth error.
        $auth = $this->given('{"anthropic": {"type": "api_key", "key": "sk-ant-plain"}}');

        $this->assertNull($auth->credentials(OauthProvider::Anthropic));
    }

    public function testAProviderNeitherToolKnowsIsKeptRatherThanDropped(): void
    {
        $auth = $this->given('{"something-new": {"type": "api_key", "key": "k"}}');

        // The file is shared with pi, so a name this pig has no enum case for is still an
        // entry that has to survive being read and written back.
        $this->assertSame(['something-new'], $auth->providers());

        $auth->setApiKey('openai', 'sk-new');

        $written = json_decode((string) file_get_contents($this->home . '/auth.json'), true);

        $this->assertArrayHasKey('something-new', $written);
        $this->assertArrayHasKey('openai', $written);
    }

    public function testAnImportedAccountDoesNotBecomeActiveWhenAuthJsonIsEmpty(): void
    {
        $auth = $this->given('{}');
        file_put_contents($this->home . '/legacy-accounts.json', 'fixture');
        $this->assertSame(1, $auth->importLegacyAccounts('legacy', static fn (): array => [new OauthCredentials('r', 'a', PHP_INT_MAX, accountId: 'one')]));
        $this->assertNull($auth->credentials('legacy'));
        $this->assertSame([false], array_column($auth->listAccounts('legacy'), 'active'));
    }

    public function testLegacyCurrentAccountIdentityCanBeRestoredWithoutReplacingItsTokens(): void
    {
        $auth = $this->auth();
        $auth->setCredentials('legacy', new OauthCredentials('current-refresh', 'current-access', PHP_INT_MAX, email: 'First@Example'));
        file_put_contents($this->home . '/legacy-accounts.json', 'fixture');
        $this->assertSame(0, $auth->importLegacyAccounts('legacy', static fn (): array => [new OauthCredentials('old-refresh', 'old-access', 1, email: 'first@example', accountId: 'first@example')], static fn (?string $email): ?string => $email === null ? null : strtolower($email)));
        $current = $this->auth()->credentials('legacy');
        $this->assertSame('first@example', $current?->accountId);
        $this->assertSame('current-access', $current?->access);
        $this->assertSame('current-refresh', $current?->refresh);
    }

    public function testLegacyCurrentWithoutIdentityRequiresAUniqueExactMatch(): void
    {
        $auth = $this->auth();
        $auth->setCredentials('legacy', new OauthCredentials('current-refresh', 'current-access', PHP_INT_MAX, projectId: 'project'));
        file_put_contents($this->home . '/legacy-accounts.json', 'fixture');
        $this->assertThrows(OauthError::class, fn () => $auth->importLegacyAccounts('legacy', static fn (): array => [new OauthCredentials('different-refresh', 'current-access', 1, projectId: 'project', accountId: 'one')]));
        $this->assertNull($this->auth()->credentials('legacy')?->accountId);
        $this->assertSame(0, $auth->importLegacyAccounts('legacy', static fn (): array => [new OauthCredentials('current-refresh', 'current-access', 1, projectId: 'project', accountId: 'one')]));
        $this->assertSame('one', $this->auth()->credentials('legacy')?->accountId);
    }

    // ---- writing -------------------------------------------------------------------------

    public function testAKeyIsStillThereWhenItIsOpenedAgain(): void
    {
        $this->auth()->setApiKey('groq', 'gsk-1');

        $this->assertSame('gsk-1', $this->auth()->apiKey('groq'));
    }

    public function testTokensSurviveBeingWrittenAndReadBack(): void
    {
        $this->auth()->setCredentials(OauthProvider::Anthropic, new OauthCredentials('r2', 'a2', 1_234, email: 'me@example.com'));

        $back = $this->auth()->credentials(OauthProvider::Anthropic);

        $this->assertNotNull($back);
        $this->assertSame('r2', $back->refresh);
        $this->assertSame(1_234, $back->expires);
        $this->assertSame('me@example.com', $back->email);
        // The three optional fields are left out when they are null rather than written as
        // `null`, so the file matches what pi writes.
        $this->assertNull($back->projectId);
    }

    public function testACodexCredentialKeepsItsAccountIdAsPiWritesIt(): void
    {
        // Upstream's `credentialsFromToken()` stores `accountId` beside the tokens, and the file is
        // shared with pi — so a rewrite that dropped it would take it out of pi's credential too.
        $this->auth()->setCredentials(OauthProvider::OpenAiCodex, new OauthCredentials('r3', 'a3', PHP_INT_MAX, accountId: 'acc_1'));

        $this->assertSame('acc_1', $this->auth()->credentials(OauthProvider::OpenAiCodex)?->accountId);
        $this->assertSame('a3', $this->auth()->apiKey('openai-codex'));
        $this->assertStringContainsString('"accountId": "acc_1"', (string) file_get_contents($this->home . '/auth.json'));
    }

    public function testCodexAsksWhichWayInFirstAndEscapingThatIsACancellation(): void
    {
        $asked = null;

        $credentials = $this->auth()->login(
            OauthProvider::OpenAiCodex,
            static function (): void {
            },
            static fn (): ?string => null,
            onSelect: static function (string $title, array $options) use (&$asked): ?string {
                $asked = [$title, array_column($options, 0)];

                return null;
            },
        );

        $this->assertNull($credentials);
        $this->assertSame(['Select OpenAI Codex login method:', ['browser', 'device_code']], $asked);
    }

    public function testTheFileAndItsDirectoryAreReadableOnlyByWhoeverWroteThem(): void
    {
        $this->auth()->setApiKey('groq', 'gsk-1');

        // A credential readable by every account on the machine is the kind of thing nobody
        // notices until it matters.
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->home . '/auth.json')), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->home)), -4));
    }

    public function testASaveReplacesTheFileWholeAndLeavesNoTemporaryFileBeside(): void
    {
        // Every `--mode rpc` child reads the file again before each prompt, so a save must never
        // leave a moment in which the file is empty: it is written beside and renamed over.
        $auth = $this->auth();
        $auth->setApiKey('groq', 'gsk-1');
        $before = fileinode($this->home . '/auth.json');
        $auth->setApiKey('openai', 'sk-1');

        $this->assertNotSame($before, fileinode($this->home . '/auth.json'), 'a new file, renamed into place');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->home . '/auth.json')), -4));
        $this->assertSame(['auth.json', 'auth.json.flock'], array_values(array_diff(scandir($this->home) ?: [], ['.', '..'])));
        $this->assertSame(0o600, fileperms($this->home . '/auth.json.flock') & 0o777);
        $this->assertSame(['groq', 'openai'], (new Auth($this->home . '/auth.json'))->providers());
    }

    public function testASymlinkedFileIsWrittenWhereItPointsAndStaysALink(): void
    {
        // Somebody keeping `auth.json` with their dotfiles: the rename goes to the real file.
        mkdir($this->home . '/dotfiles', 0o700, true);
        $real = $this->home . '/dotfiles/auth.json';
        file_put_contents($real, '{}');
        symlink($real, $this->home . '/auth.json');

        $this->auth()->setApiKey('groq', 'gsk-1');

        $this->assertTrue(is_link($this->home . '/auth.json'));
        $this->assertSame('gsk-1', json_decode((string) file_get_contents($real), true)['groq']['key']);
    }

    public function testForgettingAProviderLeavesTheOthers(): void
    {
        $auth = $this->auth();
        $auth->setApiKey('groq', 'g');
        $auth->setApiKey('openai', 'o');

        $auth->remove('groq');

        $this->assertSame(['openai'], $auth->providers());
        $this->assertSame(['openai'], $this->auth()->providers());
    }

    public function testInMemoryCredentialsAreNotWrittenAnywhere(): void
    {
        $auth = Auth::inMemory();
        $auth->setApiKey('groq', 'g');

        $this->assertSame('g', $auth->apiKey('groq'));
        $this->assertNull($auth->path());
        $this->assertSame([], $this->auth()->providers(), 'nothing landed on disk');
    }

    // ---- which key wins ------------------------------------------------------------------

    public function testATypedKeyBeatsEverythingStored(): void
    {
        $auth = $this->given('{"anthropic": {"type": "api_key", "key": "stored"}}');
        $auth->setRuntimeApiKey('anthropic', 'typed');

        // The most recent thing anybody said. It is also never written down.
        $this->assertSame('typed', $auth->apiKey('anthropic'));
        $this->assertSame('api_key', $auth->kind('anthropic'));
    }

    public function testAStoredKeyBeatsTheEnvironment(): void
    {
        putenv('ANTHROPIC_API_KEY=from-the-shell');
        $auth = $this->given('{"anthropic": {"type": "api_key", "key": "stored"}}');

        $this->assertSame('stored', $auth->apiKey('anthropic'));
    }

    public function testATokenThatHasNotExpiredIsSentAsItIs(): void
    {
        $future = (int) (microtime(true) * 1000) + 3600_000;
        $auth = $this->given('{"anthropic": {"type": "oauth", "refresh": "r", "access": "sk-ant-oat-live", "expires": ' . $future . '}}');

        // No renewal, so no request: an unexpired token is the whole answer.
        $this->assertSame('sk-ant-oat-live', $auth->apiKey('anthropic'));
    }

    public function testTheEnvironmentIsTheLastResortAndKnowsItsOwnNames(): void
    {
        putenv('ANTHROPIC_API_KEY=from-the-shell');

        $this->assertSame('from-the-shell', $this->auth()->apiKey('anthropic'));
    }

    // ---- which models can be talked to -------------------------------------------------------

    public function testAModelIsAvailableWhenItsProviderHasAKeyAnywhere(): void
    {
        putenv('ANTHROPIC_API_KEY=from-the-shell');
        $auth = $this->auth();

        $providers = [];

        foreach ($auth->availableModels() as $model) {
            $providers[$model->provider] = true;
        }

        // Anthropic's models and nobody else's: this container has no other provider key, and the
        // point of the list is that a picker drawn from it cannot offer a model whose every turn
        // would fail.
        $this->assertSame(['anthropic'], array_keys($providers));
        $this->assertTrue($auth->hasKeyFor('anthropic'));
        $this->assertFalse($auth->hasKeyFor('openai'));
    }

    public function testNoKeysAnywhereMeansNoModels(): void
    {
        $this->assertSame([], $this->auth()->availableModels());
    }

    public function testAnExpiredOauthTokenStillCountsAsAKey(): void
    {
        // Expired an hour ago. A refresh away, and the refresh happens when a turn needs one:
        // asking `apiKey()` here would renew every signed-in provider just to draw a list, and a
        // provider whose refresh fails throws — so one unreachable network would empty the list.
        $past = (int) (microtime(true) * 1000) - 3600_000;
        $auth = $this->given('{"anthropic": {"type": "oauth", "refresh": "r", "access": "old", "expires": ' . $past . '}}');

        $this->assertTrue($auth->hasKeyFor('anthropic'));
        $this->assertNotSame([], $auth->availableModels());
    }

    public function testADeclaredProvidersKeyVariableIsEnoughToBeAvailable(): void
    {
        putenv('KEY_FOR_A_DECLARED_PROVIDER=a-key');
        $auth = $this->auth();
        $auth->setCustomProviderKeys(['my-box' => '$KEY_FOR_A_DECLARED_PROVIDER']);

        $this->assertTrue($auth->hasKeyFor('my-box'));
        $this->assertSame('a-key', $auth->apiKey('my-box'));

        putenv('KEY_FOR_A_DECLARED_PROVIDER');
        $this->assertFalse($auth->hasKeyFor('my-box'), 'a reference with nothing behind it is no key');
    }

    /** Upstream's `FileAuthStorage.read()`: a stored key is `resolveConfigValue(key, credential.env)`. */
    public function testAStoredKeyIsAConfigValueResolvedWithTheEntrysOwnEnv(): void
    {
        $auth = $this->given((string) json_encode([
            'my-box' => ['type' => 'api_key', 'key' => 'Bearer-$TOKEN_FROM_THE_ENTRY', 'env' => ['TOKEN_FROM_THE_ENTRY' => 'abc']],
            'cmd-box' => ['type' => 'api_key', 'key' => '!echo from-a-command'],
            'gone-box' => ['type' => 'api_key', 'key' => '$KEY_FOR_A_DECLARED_PROVIDER'],
            'plain-box' => ['type' => 'api_key', 'key' => 'KEY_FOR_A_DECLARED_PROVIDER'],
        ]));

        $this->assertSame('Bearer-abc', $auth->apiKey('my-box'));
        $this->assertSame('Bearer-abc', $auth->apiKeyCredential('my-box')?->key);
        $this->assertSame('from-a-command', $auth->apiKey('cmd-box'));
        $this->assertNull($auth->apiKey('gone-box'));
        $this->assertFalse($auth->hasKeyFor('gone-box'), 'a stored key that does not resolve is no credential');
        $this->assertSame('KEY_FOR_A_DECLARED_PROVIDER', $auth->apiKey('plain-box'), 'a bare name is a literal');
    }

    /**
     * Upstream 71356387: a failing `!command` key stays failed for the process — reads use the cache —
     * and saving the same key again runs it again.
     */
    public function testSavingACommandKeyAgainRunsItAgain(): void
    {
        $variable = 'PIG_AUTH_TEST_COMMAND_KEY_' . bin2hex(random_bytes(4));
        $key = "!printenv {$variable}";
        $auth = $this->given((string) json_encode(['cmd-box' => ['type' => 'api_key', 'key' => $key]]));

        try {
            $this->assertNull($auth->apiKey('cmd-box'));

            putenv("{$variable}=from-the-secret-manager");
            $this->assertNull($auth->apiKey('cmd-box'), 'the failure is cached until the key is saved');

            $auth->setApiKey('cmd-box', $key);
            $this->assertSame('from-the-secret-manager', $auth->apiKey('cmd-box'));
        } finally {
            putenv($variable);
            ConfigValue::forget($key);
        }
    }

    /** Upstream's Anthropic `resolve()`: `ANTHROPIC_AUTH_TOKEN` is a bearer header, not a key. */
    public function testAnAnthropicAuthTokenIsABearerHeaderAndNoKey(): void
    {
        putenv('ANTHROPIC_API_KEY=the-key');
        putenv('ANTHROPIC_AUTH_TOKEN=the-bearer');
        $auth = $this->auth();

        $this->assertTrue($auth->hasKeyFor('anthropic'));
        $this->assertSame(\Pig\Ai\Stream::AMBIENT_AUTH_MARKER, $auth->apiKey('anthropic'), 'signed in with no key: Stream puts the header on');
        $this->assertSame(['Authorization' => 'Bearer the-bearer'], $auth->providerAuth('anthropic')?->auth->headers);

        $auth->setApiKey('anthropic', 'stored');
        $this->assertSame('stored', $auth->apiKey('anthropic'), 'a stored key still wins');
        putenv('ANTHROPIC_AUTH_TOKEN');
        putenv('ANTHROPIC_API_KEY');
    }

    public function testAKeyGivenOnTheCommandLineMakesItsProviderAvailable(): void
    {
        $auth = $this->auth();
        $auth->setRuntimeApiKey('openai', 'for-this-run-only');

        $this->assertTrue($auth->hasKeyFor('openai'));
    }

    public function testARunTimeKeyCanBeTakenBackAndGoesWithALogout(): void
    {
        // Upstream's `RuntimeCredentials`: the overlay is asked about, removed on its own, and
        // dropped with the stored credential on a logout — a logout that left `--api-key` in place
        // would log nobody out.
        $auth = $this->given('{"anthropic": {"type": "api_key", "key": "stored"}}');
        $auth->setRuntimeApiKey('anthropic', 'typed');
        $auth->setRuntimeApiKey('openai', 'typed-too');

        $this->assertTrue($auth->hasRuntimeApiKey('anthropic'));
        $this->assertFalse($auth->hasRuntimeApiKey('google'));

        $auth->removeRuntimeApiKey('anthropic');
        $this->assertFalse($auth->hasRuntimeApiKey('anthropic'));
        $this->assertSame('stored', $auth->apiKey('anthropic'), 'what is stored is left as it is');

        $auth->remove('openai');
        $this->assertFalse($auth->hasRuntimeApiKey('openai'));
        $this->assertFalse($auth->hasKeyFor('openai'));
    }

    public function testAnOauthTokenInTheEnvironmentBeatsAnApiKeyThere(): void
    {
        putenv('ANTHROPIC_API_KEY=the-key');
        putenv('ANTHROPIC_OAUTH_TOKEN=the-token');

        // Not this class's rule — it is `Stream::envApiKey()`'s, which is upstream's
        // `getEnvApiKey()`. Asserted here because this is the only caller that relies on it.
        $this->assertSame('the-token', $this->auth()->apiKey('anthropic'));
    }

    public function testNothingAnywhereIsNull(): void
    {
        $this->assertNull($this->auth()->apiKey('anthropic'));
    }

    // ---- a renewal that fails ------------------------------------------------------------

    public function testARenewalThatFailsIsReportedAndTheCredentialIsKept(): void
    {
        // Expired, and with nothing to renew it with — refused before a socket is opened. Inside
        // a coroutine, as a turn asks: outside one the stored token is answered as it is.
        $auth = $this->given('{"anthropic": {"type": "oauth", "refresh": "", "access": "old", "expires": 1}}');

        $problem = $this->assertThrows(OauthError::class, static fn (): ?string => Async::run(static fn (): ?string => $auth->apiKey('anthropic')));

        $this->assertStringContainsString('Could not renew', $problem->getMessage());
        // Upstream deletes the stored credential here and carries on to the environment, so
        // one blocked network call throws away a login that was fine — and the person finds
        // out by being asked to sign in again for no reason.
        $this->assertTrue($auth->has('anthropic'));
        $this->assertTrue($this->auth()->has('anthropic'), 'and it is still on disk');
    }

    public function testFreshCredentialsRenewsTheWayApiKeyDoesRatherThanHandingBackTheExpiredHalf(): void
    {
        // What `/antigravity.usage` read: `credentials()->access`, which is the stored token as it
        // stands — an hour after signing in, an expired one, and a 401 from the quota endpoint
        // that reads as a broken extension. The renewal is `apiKey()`'s and only `apiKey()`'s;
        // `freshCredentials()` is the same door for a caller that needs the parts apart. Driven
        // through the refuse-before-a-socket case, which is the one that proves the renewal
        // path is entered without a provider to talk to.
        $auth = $this->given('{"anthropic": {"type": "oauth", "refresh": "", "access": "old", "expires": 1}}');

        $this->assertSame('old', $auth->credentials(OauthProvider::Anthropic)?->access, 'the raw read is the stale one');
        $this->assertThrows(OauthError::class, static fn (): mixed => Async::run(static fn (): mixed => $auth->freshCredentials(OauthProvider::Anthropic)), 'Could not renew');
    }

    public function testFreshCredentialsIsTheStoredOnesWhileTheyStillHold(): void
    {
        $future = (int) (microtime(true) * 1000) + 3600_000;
        $auth = $this->given('{"anthropic": {"type": "oauth", "refresh": "r", "access": "sk-ant-oat-live", "expires": ' . $future . '}}');

        $this->assertSame('sk-ant-oat-live', $auth->freshCredentials(OauthProvider::Anthropic)?->access);
        $this->assertNull($auth->freshCredentials(OauthProvider::GithubCopilot));
    }

    // ---- renewing under a lock, against another pig ---------------------------------------------

    public function testARenewalWaitsForAnotherProcessAndUsesTheTokenItWrote(): void
    {
        // Two pigs with one expired token both hold the same refresh token; the provider rotates
        // it on the first refresh and refuses the second, and one pig is signed out. So the renewal
        // takes the file's lock and reads the file again once it holds it — upstream's
        // double-checked locking, `flock()` where it takes `proper-lockfile`. Here the other
        // process holds the lock, writes a fresh token, and lets go: this one must send nothing.
        $refreshed = 0;
        ProviderRegistry::register(new ExtensionProvider('zzp-locked', 'Locked', [], oauth: self::flow('zzp-locked', $refreshed)));
        $auth = $this->given('{"zzp-locked": {"type": "oauth", "refresh": "r-old", "access": "sk-expired", "expires": 1}}');

        $fresh = json_encode(['zzp-locked' => ['type' => 'oauth', 'refresh' => 'r-rotated', 'access' => 'sk-from-the-other-pig', 'expires' => 9_000_000_000_000]]);
        $other = self::otherPigRenewing($this->home . '/auth.json', $fresh, 0.5);

        $key = Async::run(static fn (): ?string => $auth->apiKey('zzp-locked'));

        $this->assertSame('sk-from-the-other-pig', $key);
        $this->assertSame(0, $refreshed, 'the other pig had already renewed it; sending our refresh token would be refused');
        proc_close($other);
    }

    public function testAnOrdinarySaveWaitsForAConcurrentRenewalAndPreservesIt(): void
    {
        $auth = $this->given('{"zzp-locked":{"type":"oauth","refresh":"r-old","access":"old","expires":1}}');
        $fresh = json_encode(['zzp-locked' => ['type' => 'oauth', 'refresh' => 'r-new', 'access' => 'new', 'expires' => PHP_INT_MAX]]);
        $other = self::otherPigRenewing($this->home . '/auth.json', $fresh, 0.5);

        try {
            Async::run(static fn () => $auth->setApiKeyCredential('groq', new \Pig\Ai\Extension\ApiKeyCredential('test-groq')));
            $read = $this->auth();
            $this->assertSame('new', $read->credentials('zzp-locked')?->access);
            $this->assertSame('test-groq', $read->apiKey('groq'));
        } finally {
            proc_close($other);
        }
    }

    public function testTheLockIsSharedWithAPigReachingTheFileThroughALink(): void
    {
        // Upstream #11787: `auth.json` linked into the agent directory from elsewhere, and another
        // pig using it by its real path. Both must take one lock, or both renew with one refresh token.
        $refreshed = 0;
        ProviderRegistry::register(new ExtensionProvider('zzp-locked', 'Locked', [], oauth: self::flow('zzp-locked', $refreshed)));
        $this->given('{}');
        $real = $this->home . '/elsewhere/auth.json';
        mkdir(dirname($real));
        file_put_contents($real, '{"zzp-locked": {"type": "oauth", "refresh": "r-old", "access": "sk-expired", "expires": 1}}');
        unlink($this->home . '/auth.json');
        symlink($real, $this->home . '/auth.json');
        $auth = $this->auth();

        $fresh = json_encode(['zzp-locked' => ['type' => 'oauth', 'refresh' => 'r-rotated', 'access' => 'sk-from-the-other-pig', 'expires' => 9_000_000_000_000]]);
        $other = self::otherPigRenewing($real, $fresh, 0.5);

        $key = Async::run(static fn (): ?string => $auth->apiKey('zzp-locked'));

        $this->assertSame('sk-from-the-other-pig', $key);
        $this->assertSame(0, $refreshed);
        proc_close($other);
    }

    public function testARenewalNobodyElseIsDoingGoesAheadUnderTheLock(): void
    {
        $refreshed = 0;
        ProviderRegistry::register(new ExtensionProvider('zzp-locked', 'Locked', [], oauth: self::flow('zzp-locked', $refreshed)));
        $auth = $this->given('{"zzp-locked": {"type": "oauth", "refresh": "r-old", "access": "sk-expired", "expires": 1}}');

        $key = Async::run(static fn (): ?string => $auth->apiKey('zzp-locked'));

        $this->assertSame('sk-renewed', $key);
        $this->assertSame(1, $refreshed);
        $this->assertFileExists($this->home . '/auth.json.flock');
        $this->assertSame(0o600, fileperms($this->home . '/auth.json.flock') & 0o777);
        // pi's `proper-lockfile` makes `auth.json.lock` a directory; a file there breaks pi.
        $this->assertFileDoesNotExist($this->home . '/auth.json.lock');
        $this->assertStringContainsString('sk-renewed', (string) file_get_contents($this->home . '/auth.json'));
    }

    public function testALockFileAnOlderPigLeftIsRemovedAndPisOwnIsNot(): void
    {
        // An older pig left `auth.json.lock` as a plain file; pi then failed every start with
        // "ENOTDIR: not a directory, rmdir '…/auth.json.lock'".
        $this->given('{}');
        file_put_contents($this->home . '/auth.json.lock', '');
        $this->auth();
        $this->assertFileDoesNotExist($this->home . '/auth.json.lock');

        // A directory there is pi holding its lock right now.
        mkdir($this->home . '/auth.json.lock');
        $this->auth();
        $this->assertDirectoryExists($this->home . '/auth.json.lock');
        rmdir($this->home . '/auth.json.lock');
    }

    /** A flow whose refresh counts itself and answers a token that will last. */
    private static function flow(string $id, int &$refreshed): OauthFlow
    {
        return new class($id, $refreshed) implements OauthFlow {
            public function __construct(private readonly string $id, private int &$refreshed)
            {
            }

            public function id(): string
            {
                return $this->id;
            }

            public function label(): string
            {
                return 'Locked';
            }

            public function isSubscription(): bool
            {
                return false;
            }

            public function login(Closure $onAuth, Closure $onPrompt, ?Closure $onProgress = null, ?AbortSignal $signal = null, ?Closure $onSelect = null): ?OauthCredentials
            {
                return null;
            }

            public function refresh(OauthCredentials $credentials): OauthCredentials
            {
                $this->refreshed++;

                return new OauthCredentials('r-new', 'sk-renewed', 9_000_000_000_000);
            }

            public function apiKey(OauthCredentials $credentials): string
            {
                return $credentials->access;
            }
        };
    }

    /**
     * Another pig mid-renewal: holds `auth.json.flock`, writes $contents into the file after
     * $seconds, and lets go. Ready before this returns.
     *
     * @return resource
     */
    private static function otherPigRenewing(string $file, string $contents, float $seconds)
    {
        $script = sprintf(
            '$h = fopen(%s, "c"); flock($h, LOCK_EX); echo "held\n"; usleep(%d); file_put_contents(%s, %s); flock($h, LOCK_UN);',
            var_export($file . '.flock', true),
            (int) ($seconds * 1_000_000),
            var_export($file, true),
            var_export($contents, true),
        );
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("held\n", fgets($pipes[1]));

        return $process;
    }

    // ---- signing in ----------------------------------------------------------------------

    public function testSigningInShowsAUrlWithTheChallengeInIt(): void
    {
        $seen = null;

        // The copy-code way in, chosen through `$onSelect`. Escaping the paste box: nothing came
        // back, so nothing is exchanged, no request is made, and this is a cancellation rather
        // than a failure — which is why it answers null instead of throwing.
        $credentials = $this->auth()->login(
            OauthProvider::Anthropic,
            static function (string $url, ?string $instructions) use (&$seen): void {
                $seen = $url;
            },
            static fn (string $message, string $placeholder, bool $allowEmpty): ?string => null,
            onSelect: static fn (string $title, array $options): ?string => Anthropic::METHOD_COPY_CODE,
        );

        $this->assertNull($credentials);
        $this->assertIsString($seen);
        $this->assertStringContainsString('code_challenge=', (string) $seen);
        $this->assertStringContainsString('claude.ai/oauth/authorize', (string) $seen);
        $this->assertSame([], $this->auth()->providers(), 'nothing was stored');
    }

    public function testAnEmptyPasteIsACancellationToo(): void
    {
        $credentials = $this->auth()->login(
            OauthProvider::Anthropic,
            static function (string $url, ?string $instructions): void {
            },
            static fn (string $message, string $placeholder, bool $allowEmpty): ?string => '   ',
            onSelect: static fn (string $title, array $options): ?string => Anthropic::METHOD_COPY_CODE,
        );

        $this->assertNull($credentials);
    }

    public function testAnthropicAsksWhichWayInFirstAndEscapingThatIsACancellation(): void
    {
        $asked = null;
        $shown = 0;

        $credentials = $this->auth()->login(
            OauthProvider::Anthropic,
            static function (string $url, ?string $instructions) use (&$shown): void {
                $shown++;
            },
            static fn (string $message, string $placeholder, bool $allowEmpty): ?string => 'c#s',
            onSelect: static function (string $title, array $options) use (&$asked): ?string {
                $asked = $options;

                return null;
            },
        );

        // pi 1.0's two methods, browser first because it is the default; escaping the choice
        // sends nobody anywhere.
        $this->assertNull($credentials);
        $this->assertSame(
            [Anthropic::METHOD_BROWSER, Anthropic::METHOD_COPY_CODE],
            array_column((array) $asked, 0),
        );
        $this->assertSame(0, $shown);
    }

    public function testAnExtensionsFlowIsSignedInThroughTheSameDoorAndStoredUnderItsId(): void
    {
        // `login()` takes an `OauthFlow` as well as the built-in enum: what an extension registers
        // reaches `/login` through `Auth::signIns()` and is stored under the id the flow names.
        $flow = new class implements OauthFlow {
            public function id(): string
            {
                return 'zzp-provider';
            }

            public function label(): string
            {
                return 'Probe';
            }

            public function isSubscription(): bool
            {
                return false;
            }

            public function login(Closure $onAuth, Closure $onPrompt, ?Closure $onProgress = null, ?AbortSignal $signal = null, ?Closure $onSelect = null): ?OauthCredentials
            {
                $onAuth('https://probe.invalid/authorize', null);

                return new OauthCredentials('r', 'sk-probe', 9_000_000_000_000);
            }

            public function refresh(OauthCredentials $credentials): OauthCredentials
            {
                return $credentials;
            }

            public function apiKey(OauthCredentials $credentials): string
            {
                return $credentials->access;
            }
        };

        $shown = null;
        $credentials = $this->auth()->login(
            $flow,
            static function (string $url, ?string $instructions) use (&$shown): void {
                $shown = $url;
            },
            static fn (string $message, string $placeholder, bool $allowEmpty): ?string => null,
        );

        $this->assertSame('sk-probe', $credentials?->access);
        $this->assertSame('https://probe.invalid/authorize', $shown);
        $this->assertSame('oauth', $this->auth()->kind('zzp-provider'));
    }

    public function testCopilotIsAskedWhichGitHubBeforeAnythingElse(): void
    {
        $asked = [];

        // Escaping the domain prompt ends it before a request is made, which is what makes
        // this answerable without reaching github.com.
        $credentials = $this->auth()->login(
            OauthProvider::GithubCopilot,
            static function (string $url, ?string $instructions): void {
            },
            static function (string $message, string $placeholder, bool $allowEmpty) use (&$asked): ?string {
                $asked[] = [$message, $allowEmpty];

                return null;
            },
        );

        $this->assertNull($credentials);
        $this->assertCount(1, $asked);
        $this->assertStringContainsString('Enterprise', $asked[0][0]);
        // Blank means github.com, so the prompt has to say an empty answer is allowed — the
        // flow that asked is what enforces that, not the UI.
        $this->assertTrue($asked[0][1]);
    }

    public function testSomethingThatIsNotADomainIsRefusedRatherThanReadAsGithubCom(): void
    {
        $problem = $this->assertThrows(OauthError::class, function (): void {
            $this->auth()->login(
                OauthProvider::GithubCopilot,
                static function (string $url, ?string $instructions): void {
                },
                static fn (string $message, string $placeholder, bool $allowEmpty): ?string => '???',
            );
        });

        // Carrying on against github.com would sign somebody in to the wrong GitHub and look
        // like it had worked.
        $this->assertStringContainsString('not a GitHub Enterprise domain', $problem->getMessage());
    }

    // ---- where the file is ---------------------------------------------------------------

    public function testPisFileIsUsedWhenThereIsOne(): void
    {
        mkdir($this->home . '/pi', 0o700, true);
        file_put_contents($this->home . '/pi/auth.json', '{}');
        putenv('PI_HOME=' . $this->home . '/pi');
        putenv('PIG_CODING_AGENT_DIR=' . $this->home . '/pig');

        // One file, because Anthropic rotates refresh tokens: two copies of the same token
        // is two tools taking it in turns to log each other out.
        $this->assertSame($this->home . '/pi/auth.json', Auth::discover()->path());
    }

    public function testPigsOwnFileWhenPiHasNone(): void
    {
        putenv('PI_HOME=' . $this->home . '/pi');
        putenv('PIG_CODING_AGENT_DIR=' . $this->home . '/pig');

        $this->assertSame($this->home . '/pig/auth.json', Auth::discover()->path());
    }

    public function testAnExpiredTokenOutsideACoroutineReturnsWithoutCrashingOnFutureAwait(): void
    {
        $auth = $this->auth();
        // A credential expired 1 hour ago
        $expired = new OauthCredentials(
            refresh: 'r_token',
            access: 'old_access',
            expires: (time() - 3600) * 1000,
        );
        $auth->setCredentials(OauthProvider::Anthropic, $expired);

        // Outside a coroutine (e.g. during startup, restoreSettings, or peeking): must not throw
        $this->assertNull(\Fiber::getCurrent());
        $key = $auth->apiKey(OauthProvider::Anthropic->value);
        $this->assertNotNull($key);
        $this->assertStringContainsString('old_access', $key);
    }
}

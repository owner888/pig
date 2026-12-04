<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use Pig\Ai\Extension\Provider;
use Pig\Ai\Extension\ProviderRegistry;
use Pig\Ai\Utils\Oauth\OauthCredentials;
use Pig\CodingAgent\Auth;
use RuntimeException;

/** Provider-scoped account operations. No credential store, paths or raw tokens are exposed. */
final readonly class ProviderAccountAccess
{
    /** @internal Created only by registerProvider() for an opted-in provider. */
    public function __construct(private Auth $auth, private Provider $provider)
    {
    }

    private function id(): string
    {
        if (ProviderRegistry::get($this->provider->id) !== $this->provider) {
            throw new RuntimeException('This provider registration is no longer active.');
        }

        return $this->provider->id;
    }

    /** @return list<array{id: string, label: string, active: bool, expires: int, projectId: ?string}> */
    public function list(): array
    {
        return $this->auth->listAccounts($this->id());
    }

    /** Explicit account selection from a user command or authorized panel action. */
    public function select(string $accountId): void
    {
        $this->auth->selectAccount($this->id(), $accountId);
    }

    /** Explicit removal; never implicitly selects a successor. */
    public function remove(string $accountId): void
    {
        $this->auth->removeAccount($this->id(), $accountId);
    }

    /**
     * Explicit one-time provider migration, leaving the source unchanged.
     * @param Closure(string): list<OauthCredentials> $decode
     * @param (Closure(?string): ?string)|null $legacyIdentity provider's established email identity rule
     */
    public function importLegacy(Closure $decode, ?Closure $legacyIdentity = null): int
    {
        return $this->auth->importLegacyAccounts($this->id(), $decode, $legacyIdentity);
    }

    public function persistent(): bool
    {
        $this->id();

        return $this->auth->path() !== null;
    }

    /** Match an already known access token to its identity for account-scoped reporting. */
    public function identityForAccess(string $access): ?string
    {
        return $this->auth->accountIdentityForAccess($this->id(), $access);
    }
}

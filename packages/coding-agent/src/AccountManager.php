<?php

declare(strict_types=1);

namespace Pig\CodingAgent;

use Pig\Ai\Utils\Oauth\OauthError;

/**
 * Inactive OAuth accounts, scoped by provider. The active credential is always in auth.json.
 * Only Auth uses this store, under its credential-file lock. Inactive credentials are never
 * renewed here, and a record with the active identity is only an interrupted transition copy.
 *
 * @internal
 */
final class AccountManager
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $memory = [];

    /** @var array<string, true> providers whose legacy store has been imported */
    private array $imports = [];

    public function __construct(private readonly ?string $path)
    {
    }

    /** An identity asserted by the provider, never a hash of a rotating secret. */
    public static function identity(?array $entry): ?string
    {
        if (($entry['type'] ?? null) !== 'oauth' || !is_string($entry['access'] ?? null)
            || !is_string($entry['refresh'] ?? null) || !is_int($entry['expires'] ?? null)
            || (isset($entry['enterpriseUrl']) && !is_string($entry['enterpriseUrl']))) {
            return null;
        }

        $id = $entry['accountId'] ?? null;

        if (!is_string($id) || trim($id) === '') {
            return null;
        }

        return hash('sha256', json_encode([$entry['enterpriseUrl'] ?? null, $id], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    public function read(): array
    {
        return $this->state()['providers'];
    }

    /** @return array{providers: array<string, array<string, array<string, mixed>>>, imports: array<string, true>} */
    private function state(): array
    {
        if ($this->path === null) {
            return ['providers' => $this->memory, 'imports' => $this->imports];
        }
        if (!file_exists($this->path)) {
            return ['providers' => [], 'imports' => []];
        }
        if (!is_file($this->path) || !is_readable($this->path)) {
            throw new OauthError('Could not read the provider accounts store.');
        }

        $contents = file_get_contents($this->path);
        if ($contents === false) {
            throw new OauthError('Could not read the provider accounts store.');
        }
        $data = json_decode($contents, true);
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || !is_array($data['providers'] ?? null)) {
            throw new OauthError('Invalid provider accounts store; no credentials were changed.');
        }
        foreach ($data['providers'] as $provider => $entries) {
            if (!is_string($provider) || !is_array($entries)) {
                throw new OauthError('Invalid provider accounts store.');
            }
            foreach ($entries as $id => $entry) {
                if (!is_array($entry) || self::identity($entry) !== $id) {
                    throw new OauthError('Invalid stored account; no credentials were changed.');
                }
            }
        }

        $imports = $data['imports'] ?? [];
        if (!is_array($imports) || array_filter($imports, static fn (mixed $value): bool => $value !== true) !== []) {
            throw new OauthError('Invalid legacy account import state.');
        }

        return ['providers' => $data['providers'], 'imports' => $imports];
    }

    /** @param array<string, array<string, array<string, mixed>>> $providers */
    public function write(array $providers): void
    {
        $this->writeState($providers, $this->state()['imports']);
    }

    private function writeState(array $providers, array $imports): void
    {
        if ($this->path === null) {
            $this->memory = $providers;
            $this->imports = $imports;

            return;
        }

        CredentialFile::write($this->path, ['version' => 1, 'providers' => (object) $providers, 'imports' => (object) $imports]);
    }

    /** A migration is consumed once, even if the user later removes every imported account. */
    public function imported(string $provider): bool
    {
        return isset($this->state()['imports'][strtolower($provider)]);
    }

    /** @param array<string, array<string, mixed>> $entries validated legacy entries by identity */
    public function import(string $provider, array $entries, ?string $activeId): int
    {
        $state = $this->state();
        $key = strtolower($provider);
        if (isset($state['imports'][$key])) {
            return 0;
        }
        $added = 0;
        foreach ($entries as $id => $entry) {
            if ($id !== $activeId && !isset($state['providers'][$key][$id])) {
                $state['providers'][$key][$id] = $entry;
                $added++;
            }
        }
        $state['imports'][$key] = true;
        $this->writeState($state['providers'], $state['imports']);

        return $added;
    }

    /** @return list<array{id: string, label: string, active: bool, expires: int, projectId: ?string}> */
    public function listing(string $provider, ?array $active): array
    {
        $entries = $this->read()[strtolower($provider)] ?? [];
        $activeId = self::identity($active);
        if ($activeId !== null) {
            $entries[$activeId] = $active;
        }

        $result = [];
        foreach ($entries as $id => $entry) {
            $label = $entry['email'] ?? $entry['accountId'];
            $result[] = [
                'id' => $id,
                'label' => is_string($label) ? $label : $id,
                'active' => $id === $activeId,
                'expires' => $entry['expires'],
                'projectId' => is_string($entry['projectId'] ?? null) ? $entry['projectId'] : null,
            ];
        }

        return $result;
    }
}

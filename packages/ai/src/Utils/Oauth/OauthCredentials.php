<?php

declare(strict_types=1);

namespace Pig\Ai\Utils\Oauth;

use Pig\Ai\Timestamp;

/**
 * What a finished sign-in leaves behind.
 *
 * Upstream's `OAuthCredentials`, field for field and under upstream's own names, because this
 * is what gets written to disk beside pi's — a credentials file one tool wrote is read by the
 * other, the same way the session file is.
 *
 * `access` is the token that goes on a request and expires in hours; `refresh` is the one that
 * buys a new `access` and lasts until it is revoked. The rest are each for one provider and are
 * null for the others: a GitHub Enterprise host, a Google Cloud project, the address a token was
 * issued to, the ChatGPT account an OpenAI Codex token belongs to, and — for Sign in with ChatGPT
 * (`OpenAiChatGpt`) — the client id OpenAI issued at sign-in, which every renewal must send, and
 * the scopes it granted. And for GitHub Copilot, the decision models the account's `/models`
 * catalogue lists (upstream's `availableClassifierModelIds`, #12395), recorded at sign-in and at
 * every renewal, so only the classifiers the account's plan includes are listed. And for the
 * Google AI Ultra plan (`GoogleAiUltra`), the DPoP key Google bound the refresh token to, as a
 * private JWK, and the newest `DPoP-Nonce` Google sent (upstream's `dpopKey` and `dpopNonce`).
 */
final readonly class OauthCredentials
{
    /**
     * @param int $expires milliseconds since the epoch, **already** short of the real expiry
     *        by the safety margin the flow subtracted — a token that expires while in flight
     *        fails the request it was attached to, so every flow here hands back a moment it
     *        is certainly still good at
     * @param list<string>|null $scopes
     * @param list<string>|null $availableClassifierModelIds null when nothing was recorded (an older sign-in)
     * @param array<string, string>|null $dpopKey
     */
    public function __construct(
        public string $refresh,
        public string $access,
        public int $expires,
        public ?string $enterpriseUrl = null,
        public ?string $projectId = null,
        public ?string $email = null,
        public ?string $accountId = null,
        public ?string $clientId = null,
        public ?array $scopes = null,
        public ?array $availableClassifierModelIds = null,
        public ?array $dpopKey = null,
        public ?string $dpopNonce = null,
    ) {
    }

    /** Upstream's `Date.now() >= creds.expires`, and the moment is injectable so it can be tested. */
    public function hasExpired(?int $now = null): bool
    {
        return ($now ?? Timestamp::nowMs()) >= $this->expires;
    }
}

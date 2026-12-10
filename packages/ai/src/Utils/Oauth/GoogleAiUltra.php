<?php

declare(strict_types=1);

namespace Pig\Ai\Utils\Oauth;

use Closure;
use Pig\Ai\Http\HttpClient;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Ai\Timestamp;
use Pig\Async\AbortController;
use Pig\Async\AbortSignal;
use Throwable;

/**
 * Google AI Ultra plan sign-in — upstream's `auth/oauth/google-ai-ultra.ts` (pi-ai 1.9.0): "Google
 * OAuth for a `Desktop app` client with a loopback redirect, PKCE, and DPoP (RFC 9449). Google binds
 * the refresh token to a key pair created on this machine; every call to the token endpoint carries
 * a proof signed with that key. Model calls use the access token as a plain Bearer token, without
 * DPoP."
 *
 * **pig ships no client.** "Google approves each app's client separately and does not allow one
 * app to use another's, so pi-ai ships none"; pi's own client is approved for pi only. pig's
 * client, once Google approves one, goes in `PIG_CLIENT`; until then
 * `PIG_GOOGLE_AI_ULTRA_CLIENT_ID` and `PIG_GOOGLE_AI_ULTRA_CLIENT_SECRET` name one, and without a
 * client the sign-in is not offered (`OauthProvider::available()`). "The secret is public by
 * design: an installed app's secret cannot be kept."
 *
 * pig's interaction, as in `OpenAiChatGpt`: `notify({type: "auth_url"})` is `$onAuth`, the paste box
 * is `$onPrompt`, `notify({type: "progress"})` is `$onProgress`.
 */
final class GoogleAiUltra
{
    /**
     * pig's own approved `Desktop app` client, `['clientId' => ..., 'clientSecret' => ...]`, or null
     * while Google has approved none.
     */
    private const ?array PIG_CLIENT = null;

    public const string AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    public const string TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const string QUOTA_SCOPE = 'https://www.googleapis.com/auth/generative-language.peruserquota';

    public const string SCOPES = 'openid email profile ' . self::QUOTA_SCOPE;

    public const string CALLBACK_PATH = '/oauth2callback';

    public const string SIGN_IN_AGAIN = 'Your Google AI Ultra plan sign-in is no longer valid. Run /login to sign in again.';

    public const string UNPAID_SERVICES_TERMS_URL = 'https://ai.google.dev/gemini-api/terms#unpaid-services';

    /** "Long enough to finish a plan upgrade checkout in the browser." */
    private const int CALLBACK_TIMEOUT_MS = 10 * 60 * 1000;

    /** "pi refreshes 5 minutes before that, which is what Google's docs ask for." */
    private const int EXPIRY_MARGIN_MS = 5 * 60 * 1000;

    /**
     * @param array{clientId: string, clientSecret: string}|null $client the client to sign in with; `client()` when null
     * @param CallbackServer|null $server the loopback the browser comes back to, injectable for a test
     */
    public function __construct(
        private readonly HttpTransport $http = new HttpClient(),
        private readonly ?array $client = null,
        private readonly ?CallbackServer $server = null,
        private readonly string $tokenUrl = self::TOKEN_URL,
    ) {
    }

    /**
     * The client to sign in with: `PIG_GOOGLE_AI_ULTRA_CLIENT_ID` and `_SECRET` when both are set,
     * else pig's own, else null.
     *
     * @return array{clientId: string, clientSecret: string}|null
     */
    public static function client(): ?array
    {
        $id = getenv('PIG_GOOGLE_AI_ULTRA_CLIENT_ID');
        $secret = getenv('PIG_GOOGLE_AI_ULTRA_CLIENT_SECRET');

        if (is_string($id) && $id !== '' && is_string($secret) && $secret !== '') {
            return ['clientId' => $id, 'clientSecret' => $secret];
        }

        return self::PIG_CLIENT;
    }

    /** @return array{clientId: string, clientSecret: string} */
    private function requireClient(): array
    {
        return $this->client ?? self::client() ?? throw new OauthError(
            'pig has no Google client approved for the Google AI Ultra plan. Set PIG_GOOGLE_AI_ULTRA_CLIENT_ID and PIG_GOOGLE_AI_ULTRA_CLIENT_SECRET to sign in with your own.',
        );
    }

    /**
     * Upstream's `login()`. Null is the paste box escaped with no callback, pig's "nobody finished".
     *
     * @param Closure(string, ?string): void      $onAuth
     * @param Closure(string, string, bool, ?AbortSignal): ?string $onPrompt
     * @param Closure(string): void|null           $onProgress
     */
    public function login(Closure $onAuth, Closure $onPrompt, ?Closure $onProgress = null, ?AbortSignal $signal = null): ?OauthCredentials
    {
        $client = $this->requireClient();
        $signal ??= (new AbortController())->signal;
        $pkce = Pkce::create();
        $state = self::randomToken(32);
        $nonce = self::randomToken(32);
        $key = self::createDpopKey();
        $redirectUri = null;
        $finish = function (string $code) use ($client, $pkce, $nonce, $key, &$redirectUri, $onProgress, $signal): OauthCredentials {
            if ($onProgress !== null) {
                $onProgress('Finishing sign-in...');
            }

            return $this->finishSignIn($client, $code, $pkce->verifier, $nonce, $key, (string) $redirectUri, $signal);
        };
        // "Loopback only, on a free port: Desktop app clients accept any port, and 0.0.0.0 is not
        // allowed." "Finishing inside the callback lets the browser page show a failed exchange or
        // check instead of 'Signed in'."
        $callback = $this->server ?? new CallbackServer(0, self::CALLBACK_PATH, 'Google AI Ultra plan', $state, '127.0.0.1', redirectHost: '127.0.0.1', complete: $finish, timeoutMs: self::CALLBACK_TIMEOUT_MS);
        $callback->listen();
        $redirectUri = $callback->redirectUri();

        try {
            $url = self::AUTHORIZE_URL . '?' . http_build_query([
                'client_id' => $client['clientId'],
                'redirect_uri' => $redirectUri,
                'response_type' => 'code',
                'scope' => self::SCOPES,
                'code_challenge' => $pkce->challenge,
                'code_challenge_method' => 'S256',
                'state' => $state,
                'nonce' => $nonce,
            ], '', '&', PHP_QUERY_RFC3986);
            $notice = "Requests on the Google AI Ultra plan follow Google's Unpaid Services terms: Google may log and review prompts and responses. Unpaid Services terms: " . self::UNPAID_SERVICES_TERMS_URL;
            $onAuth($url, $onProgress === null ? $notice : null);
            // "Google's branding rules ask for this notice at sign-in. It comes after the link because
            // clients may clear earlier output when they show the link."
            $onProgress?->__invoke($notice);

            $result = CallbackServer::waitForCallbackOrManualInput($callback, $onPrompt, $signal, [
                'message' => 'Continue with Google in your browser. If the browser is on another machine, paste the final URL from its address bar here:',
                'placeholder' => $redirectUri,
            ]);

            if ($result === null) {
                return null;
            }

            if ($result['type'] === 'callback') {
                return $result['value'] instanceof OauthCredentials ? $result['value'] : $finish($result['value']['code']);
            }

            return $finish(self::codeFromPastedUrl($result['input'], $state));
        } catch (Throwable $error) {
            if ($signal->aborted()) {
                throw new OauthError('Login cancelled', 0, $error);
            }

            throw $error;
        } finally {
            $callback->close();
        }
    }

    /**
     * "The URL the browser was sent to after consent (Google's remote-host 'Option B'); a matching
     * `state` proves it belongs to this sign-in."
     */
    public static function codeFromPastedUrl(string $input, string $state): string
    {
        parse_str((string) parse_url(trim($input), PHP_URL_QUERY), $query);

        if (($query['state'] ?? null) !== $state) {
            throw new OauthError('Sign-in state mismatch');
        }

        $error = $query['error'] ?? null;

        if ($error === 'access_denied') {
            throw new OauthError('Sign-in was canceled');
        }

        if (is_string($error) && $error !== '') {
            throw new OauthError("Google sign-in failed: {$error}");
        }

        $code = $query['code'] ?? null;

        return is_string($code) && $code !== '' ? $code : throw new OauthError('Missing authorization code');
    }

    /**
     * Upstream's `finishSignIn()`: "Exchange the authorization code for tokens, check the result,
     * and build the credential."
     *
     * @param array{clientId: string, clientSecret: string} $client
     * @param array{kty: string, crv: string, x: string, y: string, d: string} $key
     */
    private function finishSignIn(array $client, string $code, string $verifier, string $nonce, array $key, string $redirectUri, AbortSignal $signal): OauthCredentials
    {
        // "The code-exchange proof uses the code's hash as jti; a random jti fails and burns the single-use code."
        $jti = self::base64url(hash('sha256', $code, true));
        // "The exchange also returns a `DPoP-Nonce`, but refreshes use a separate nonce, so it is not kept."
        $result = $this->postToken($client, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => $redirectUri,
        ], self::dpopProof($key, $this->tokenUrl, ['jti' => $jti]), $signal);
        $body = $result['body'];

        if ($result['status'] !== 200 || !is_string($body['access_token'] ?? null) || !is_string($body['refresh_token'] ?? null)) {
            throw self::tokenError('Google sign-in failed', $result['status'], $body);
        }

        if (!in_array(self::QUOTA_SCOPE, explode(' ', (string) ($body['scope'] ?? '')), true)) {
            throw new OauthError('Google did not grant access to the Google AI Ultra plan. Try signing in again.');
        }

        self::checkIdToken($body['id_token'] ?? null, $nonce, $client['clientId']);

        return new OauthCredentials($body['refresh_token'], $body['access_token'], self::accessExpiry($body), dpopKey: $key);
    }

    /**
     * Upstream's `refresh()`. "Two rejections are fixed by retrying once each, in either order. A
     * stale nonce (and none at all after sign-in) gets `use_dpop_nonce` with a fresh nonce. A clock
     * more than 10 s ahead of Google's gets `invalid_dpop_proof`; the retry takes the proof time from
     * the response's `Date` header."
     */
    public function refresh(OauthCredentials $credentials, ?AbortSignal $signal = null): OauthCredentials
    {
        $client = $this->requireClient();
        $key = self::readDpopKey($credentials);
        $proof = ($credentials->dpopNonce ?? '') !== '' ? ['nonce' => $credentials->dpopNonce] : [];
        // By reference: each retry signs with the nonce or time the last answer gave.
        $post = function () use ($client, $credentials, $key, &$proof, $signal): array {
            return $this->postToken(
                $client,
                ['grant_type' => 'refresh_token', 'refresh_token' => $credentials->refresh],
                self::dpopProof($key, $this->tokenUrl, ['jti' => self::randomToken(24), ...$proof]),
                $signal,
            );
        };
        $result = $post();

        for ($retry = 0; $retry < 2; $retry++) {
            $error = $result['body']['error'] ?? null;

            if ($error === 'use_dpop_nonce' && $result['nonce'] !== null && ($proof['nonce'] ?? null) !== $result['nonce']) {
                $proof['nonce'] = $result['nonce'];
            } elseif ($error === 'invalid_dpop_proof' && !isset($proof['iat']) && $result['serverTime'] !== null) {
                $proof['iat'] = $result['serverTime'];
            } else {
                break;
            }

            $result = $post();
        }

        $body = $result['body'];

        if ($result['status'] !== 200 || !is_string($body['access_token'] ?? null)) {
            // "Google's docs name these two as final: the grant expired (7 days) or was revoked, or
            // the client is no longer allowed for this token."
            if (in_array($body['error'] ?? null, ['invalid_grant', 'unauthorized_client'], true)) {
                throw new OauthError(self::SIGN_IN_AGAIN);
            }

            throw self::tokenError('Google token refresh failed', $result['status'], $body);
        }

        // "Keep Google's newest nonce, else the one this request just used successfully."
        $nonce = $result['nonce'] ?? $proof['nonce'] ?? null;

        return new OauthCredentials(
            $credentials->refresh,
            $body['access_token'],
            self::accessExpiry($body),
            dpopKey: $key,
            dpopNonce: $nonce,
        );
    }

    /**
     * Upstream's `postToken()`: the form with the client added, and the answer with Google's
     * `DPoP-Nonce` and its clock "from the `Date` header; used when our clock is off".
     *
     * @param array{clientId: string, clientSecret: string} $client
     * @param array<string, string> $params
     * @return array{status: int, body: array<string, mixed>, nonce: ?string, serverTime: ?int}
     */
    private function postToken(array $client, array $params, string $dpop, ?AbortSignal $signal): array
    {
        $response = $this->http->send(new Request(
            'POST',
            $this->tokenUrl,
            ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json', 'DPoP' => $dpop],
            http_build_query([...$params, 'client_id' => $client['clientId'], 'client_secret' => $client['clientSecret']], '', '&', PHP_QUERY_RFC1738),
        ), $signal);
        $text = $response->body->all();
        $body = json_decode($text, true);

        if (!is_array($body)) {
            $body = ['error' => "HTTP {$response->status}", 'error_description' => $text];
        }

        $date = $response->header('date');
        $time = is_string($date) ? strtotime($date) : false;

        return [
            'status' => $response->status,
            'body' => $body,
            'nonce' => $response->header('dpop-nonce'),
            'serverTime' => $time === false ? null : $time,
        ];
    }

    /** @param array<string, mixed> $body */
    private static function tokenError(string $prefix, int $status, array $body): OauthError
    {
        return new OauthError(trim("{$prefix}: {$status} " . ($body['error'] ?? '') . ' ' . ($body['error_description'] ?? '')));
    }

    /**
     * "Check the ID token's issuer, audience, expiry and nonce, as Google's docs require." "The token
     * comes straight from Google's token endpoint over TLS, so the claims are read without verifying
     * the signature (OpenID Connect Core 3.1.3.7)."
     */
    public static function checkIdToken(mixed $idToken, string $nonce, string $clientId): void
    {
        if (!is_string($idToken) || $idToken === '') {
            throw new OauthError('Google sign-in returned no ID token');
        }

        $claims = json_decode((string) base64_decode(strtr(explode('.', $idToken)[1] ?? '', '-_', '+/'), true), true);
        $claims = is_array($claims) ? $claims : [];
        $issuerOk = in_array($claims['iss'] ?? null, ['https://accounts.google.com', 'accounts.google.com'], true);
        $notExpired = (is_int($claims['exp'] ?? null) ? $claims['exp'] : 0) * 1000 > Timestamp::nowMs() - 60_000;

        if (!$issuerOk || ($claims['aud'] ?? null) !== $clientId || ($claims['nonce'] ?? null) !== $nonce || !$notExpired) {
            throw new OauthError('Google sign-in returned an ID token that failed validation');
        }
    }

    /**
     * A P-256 key pair as the private JWK the credential stores — upstream's `createDpopKey()`.
     *
     * @return array{kty: string, crv: string, x: string, y: string, d: string}
     */
    public static function createDpopKey(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if (!is_array($details) || !is_array($details['ec'] ?? null)) {
            throw new OauthError('Failed to create the DPoP key: ' . (openssl_error_string() ?: 'unknown OpenSSL error'));
        }

        $ec = $details['ec'];

        return [
            'kty' => 'EC',
            'crv' => 'P-256',
            'x' => self::base64url(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)),
            'y' => self::base64url(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)),
            'd' => self::base64url(str_pad($ec['d'], 32, "\0", STR_PAD_LEFT)),
        ];
    }

    /**
     * Upstream's `createDpopProof()`: "Sign a DPoP proof for the token endpoint. [...] signatures
     * are raw R||S (64 bytes), the format Google requires; DER signatures are rejected" — OpenSSL
     * signs DER, which is unpacked here. The header carries only the public fields.
     *
     * @param array{kty: string, crv: string, x: string, y: string, d: string} $key
     * @param array{jti: string, nonce?: string, iat?: int} $claims
     */
    public static function dpopProof(array $key, string $tokenUrl, array $claims): string
    {
        $header = ['typ' => 'dpop+jwt', 'alg' => 'ES256', 'jwk' => ['kty' => $key['kty'], 'crv' => $key['crv'], 'x' => $key['x'], 'y' => $key['y']]];
        $iat = $claims['iat'] ?? time();
        unset($claims['iat']);
        $payload = [...$claims, 'htm' => 'POST', 'htu' => $tokenUrl, 'iat' => $iat];
        $input = self::base64url(self::json($header)) . '.' . self::base64url(self::json($payload));
        $private = openssl_pkey_new(['ec' => [
            'curve_name' => 'prime256v1',
            'd' => self::unbase64url($key['d']),
            'x' => self::unbase64url($key['x']),
            'y' => self::unbase64url($key['y']),
        ]]);

        if ($private === false || !openssl_sign($input, $der, $private, OPENSSL_ALGO_SHA256)) {
            throw new OauthError(self::SIGN_IN_AGAIN);
        }

        return $input . '.' . self::base64url(self::rawSignature($der));
    }

    /** An ECDSA `SEQUENCE { INTEGER r, INTEGER s }` as the 64 bytes `r || s`. */
    private static function rawSignature(string $der): string
    {
        $offset = 2 + (ord($der[1]) & 0x80 ? ord($der[1]) & 0x7f : 0);
        $parts = '';

        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $integer = ltrim(substr($der, $offset + 2, $length), "\0");
            $parts .= str_pad($integer, 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $parts;
    }

    /**
     * "The DPoP key from a stored credential. auth.json is read from disk, so its shape is checked here."
     *
     * @return array{kty: string, crv: string, x: string, y: string, d: string}
     */
    private static function readDpopKey(OauthCredentials $credentials): array
    {
        $key = $credentials->dpopKey ?? [];

        foreach (['kty', 'crv', 'x', 'y', 'd'] as $field) {
            if (!is_string($key[$field] ?? null)) {
                throw new OauthError(self::SIGN_IN_AGAIN);
            }
        }

        /** @var array{kty: string, crv: string, x: string, y: string, d: string} $key */
        return $key;
    }

    /** @param array<string, mixed> $body */
    private static function accessExpiry(array $body): int
    {
        $expiresIn = is_int($body['expires_in'] ?? null) ? $body['expires_in'] : 3599;

        return Timestamp::nowMs() + $expiresIn * 1000 - self::EXPIRY_MARGIN_MS;
    }

    private static function randomToken(int $bytes): string
    {
        return self::base64url(random_bytes($bytes));
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function unbase64url(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }

    /** @param array<string, mixed> $value */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}

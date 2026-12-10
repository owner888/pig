<?php

declare(strict_types=1);

namespace Pig\Ai\Test\Utils;

use Generator;
use PHPUnit\Framework\TestCase;
use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Ai\Http\Response;
use Pig\Ai\Http\ResponseBody;
use Pig\Ai\Utils\Oauth\CallbackServer;
use Pig\Ai\Utils\Oauth\GoogleAiUltra;
use Pig\Ai\Utils\Oauth\OauthCredentials;
use Pig\Ai\Utils\Oauth\OauthError;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\Async\Loop;

/** Upstream's `google-ai-ultra-oauth.test.ts` (pi-ai 1.9.0): DPoP proofs, the refresh retries, the ID token. */
final class GoogleAiUltraTest extends TestCase
{
    private const array CLIENT = ['clientId' => 'client.apps.googleusercontent.com', 'clientSecret' => 'secret'];

    /** @param list<array{int, array<string, string>, array<string, mixed>}> $answers */
    private static function transport(array $answers, ?array &$sent = null): HttpTransport
    {
        $sent = [];

        return new class ($answers, $sent) implements HttpTransport {
            public function __construct(private array $answers, private ?array &$sent)
            {
            }

            public function send(Request $request, ?AbortSignal $signal = null): Response
            {
                $this->sent[] = $request;
                [$status, $headers, $body] = array_shift($this->answers);

                return new Response($status, 'Status', $headers, new class ((string) json_encode($body)) extends ResponseBody {
                    public function __construct(private readonly string $body)
                    {
                    }

                    public function getIterator(): Generator
                    {
                        yield $this->body;
                    }

                    public function close(): void
                    {
                    }
                });
            }
        };
    }

    /** @return array<string, mixed> */
    private static function part(string $jwt, int $index): array
    {
        return (array) json_decode((string) base64_decode(strtr(explode('.', $jwt)[$index], '-_', '+/')), true);
    }

    public function testAProofIsAnEs256JwtOverThePublicKeyThatVerifies(): void
    {
        $key = GoogleAiUltra::createDpopKey();
        $proof = GoogleAiUltra::dpopProof($key, GoogleAiUltra::TOKEN_URL, ['jti' => 'j', 'nonce' => 'n', 'iat' => 1000]);
        $header = self::part($proof, 0);

        $this->assertSame(['typ' => 'dpop+jwt', 'alg' => 'ES256', 'jwk' => ['kty' => 'EC', 'crv' => 'P-256', 'x' => $key['x'], 'y' => $key['y']]], $header, 'only the public fields');
        $this->assertSame(['jti' => 'j', 'nonce' => 'n', 'htm' => 'POST', 'htu' => GoogleAiUltra::TOKEN_URL, 'iat' => 1000], self::part($proof, 1));

        // The raw R||S signature, rebuilt as DER, verifies with the public key.
        [$head, $payload, $signature] = explode('.', $proof);
        $raw = (string) base64_decode(strtr($signature, '-_', '+/'));
        $this->assertSame(64, strlen($raw));
        $integer = static function (string $bytes): string {
            $bytes = ltrim($bytes, "\0");
            $bytes = ord($bytes[0]) & 0x80 ? "\0{$bytes}" : $bytes;

            return "\x02" . chr(strlen($bytes)) . $bytes;
        };
        $sequence = $integer(substr($raw, 0, 32)) . $integer(substr($raw, 32));
        $der = "\x30" . chr(strlen($sequence)) . $sequence;
        $public = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', 'x' => base64_decode(strtr($key['x'], '-_', '+/')), 'y' => base64_decode(strtr($key['y'], '-_', '+/'))]]);
        $this->assertNotFalse($public);
        $this->assertSame(1, openssl_verify("{$head}.{$payload}", $der, $public, OPENSSL_ALGO_SHA256));
    }

    public function testARefreshRetriesWithGooglesNonceAndKeepsIt(): void
    {
        $credentials = new OauthCredentials('refresh-1', 'old', 0, dpopKey: GoogleAiUltra::createDpopKey());
        $transport = self::transport([
            [400, ['dpop-nonce' => 'fresh'], ['error' => 'use_dpop_nonce']],
            [200, [], ['access_token' => 'new', 'expires_in' => 3600]],
        ], $sent);

        $renewed = (new GoogleAiUltra($transport, self::CLIENT))->refresh($credentials);

        $this->assertSame(['new', 'refresh-1', 'fresh'], [$renewed->access, $renewed->refresh, $renewed->dpopNonce]);
        $this->assertSame($credentials->dpopKey, $renewed->dpopKey);
        $this->assertArrayNotHasKey('nonce', self::part($sent[0]->headers['DPoP'], 1), 'none at all after sign-in');
        $this->assertSame('fresh', self::part($sent[1]->headers['DPoP'], 1)['nonce']);
        parse_str($sent[1]->body, $form);
        $this->assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'refresh-1', 'client_id' => self::CLIENT['clientId'], 'client_secret' => 'secret'], $form);
    }

    public function testAnExpiredGrantAsksForASignInAgain(): void
    {
        $credentials = new OauthCredentials('r', 'a', 0, dpopKey: GoogleAiUltra::createDpopKey());

        $this->expectExceptionMessage(GoogleAiUltra::SIGN_IN_AGAIN);
        (new GoogleAiUltra(self::transport([[400, [], ['error' => 'invalid_grant']]]), self::CLIENT))->refresh($credentials);
    }

    public function testACredentialWithoutItsKeyAsksForASignInAgain(): void
    {
        $this->expectException(OauthError::class);
        $this->expectExceptionMessage(GoogleAiUltra::SIGN_IN_AGAIN);
        (new GoogleAiUltra(self::transport([]), self::CLIENT))->refresh(new OauthCredentials('r', 'a', 0));
    }

    /**
     * Upstream's `startOAuthCallbackServer()` options the Google AI Ultra plan uses: the redirect
     * names `127.0.0.1`, the sign-in finishes inside the callback so the page tells how it went, and
     * a wait that runs out says so.
     */
    public function testTheCallbackFinishesTheSignInAndThePageSaysHowItWent(): void
    {
        Loop::reset();
        $server = new CallbackServer(0, '/oauth2callback', 'Google AI Ultra plan', 's', '127.0.0.1', redirectHost: '127.0.0.1', complete: static fn (string $code): string => "credentials for {$code}");
        $server->listen();
        $this->assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+/oauth2callback$#', $server->redirectUri());
        $port = (int) parse_url($server->redirectUri(), PHP_URL_PORT);
        $client = null;

        $value = Async::run(static function () use ($server, $port, &$client): mixed {
            Async::spawn(static function () use ($port, &$client): void {
                $client = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
                fwrite($client, "GET /oauth2callback?state=s&code=abc HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
            });

            return $server->await();
        });
        $server->close();

        $this->assertSame('credentials for abc', $value);
        $this->assertStringContainsString('Signed in to Google AI Ultra plan.', (string) stream_get_contents($client));

        $failing = new CallbackServer(0, '/oauth2callback', 'Google AI Ultra plan', 's', '127.0.0.1', complete: static fn (string $code): never => throw new OauthError('exchange refused'));
        $failing->listen();
        $port = (int) parse_url($failing->redirectUri(), PHP_URL_PORT);

        try {
            Async::run(static function () use ($failing, $port, &$client): mixed {
                Async::spawn(static function () use ($port, &$client): void {
                    $client = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
                    fwrite($client, "GET /oauth2callback?state=s&code=abc HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
                });

                return $failing->await();
            });
            $this->fail('the exchange failed');
        } catch (OauthError $error) {
            $this->assertSame('exchange refused', $error->getMessage());
            $this->assertStringContainsString('502 Bad Gateway', (string) stream_get_contents($client));
        } finally {
            $failing->close();
        }

        $waiting = new CallbackServer(0, '/oauth2callback', 'Google AI Ultra plan', 's', '127.0.0.1', timeoutMs: 10);
        $waiting->listen();
        $this->expectExceptionMessage('Google AI Ultra plan sign-in timed out');

        try {
            Async::run(static fn (): mixed => $waiting->await());
        } finally {
            $waiting->close();
        }
    }

    public function testTheIdTokenIsCheckedAndAPastedUrlByItsState(): void
    {
        $token = static fn (array $claims): string => 'h.' . rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=') . '.s';
        $good = ['iss' => 'https://accounts.google.com', 'aud' => 'cid', 'nonce' => 'n', 'exp' => time() + 600];

        GoogleAiUltra::checkIdToken($token($good), 'n', 'cid');
        $this->assertSame('the-code', GoogleAiUltra::codeFromPastedUrl('http://localhost:5555/oauth2callback?state=s&code=the-code', 's'));

        try {
            GoogleAiUltra::checkIdToken($token([...$good, 'nonce' => 'other']), 'n', 'cid');
            $this->fail('a nonce of another sign-in');
        } catch (OauthError $error) {
            $this->assertSame('Google sign-in returned an ID token that failed validation', $error->getMessage());
        }

        $this->expectExceptionMessage('Sign-in state mismatch');
        GoogleAiUltra::codeFromPastedUrl('http://localhost:5555/oauth2callback?state=x&code=c', 's');
    }
}

<?php

declare(strict_types=1);

namespace PigMcp;

use Closure;
use Pig\Async\AbortController;
use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\Async\Loop;
use Pig\CodingAgent\ConfigValue;
use Pig\CodingAgent\Tools\Paths;
use Pig\Mcp\McpClient;
use Pig\Mcp\McpInitializeRejectedError;
use Pig\Mcp\Oauth\McpOauthAuthorizationRequiredError;
use Pig\Mcp\Protocol\JsonRpc;
use Pig\Mcp\Protocol\McpError;
use Pig\Mcp\Protocol\McpTimeoutError;
use Pig\Mcp\Protocol\Protocol;
use Pig\Mcp\Transports\McpAuthRequiredError;
use Pig\Mcp\Transports\McpHttpError;
use Pig\Mcp\Transports\McpSessionExpiredError;
use Pig\Mcp\Transports\StdioTransport;
use Pig\Mcp\Transports\StreamableHttpTransport;
use Pig\Mcp\Transports\McpTransport;
use RuntimeException;
use Throwable;

/**
 * One configured server and its connection — upstream's `McpServerConnection` in `runtime.ts`.
 *
 * Connects on first use and **reconnects lazily** when a call finds the connection gone: a server
 * that dropped shows as `disconnected` with its last words, and the next tool call opens it again.
 * An HTTP server that failed with a transient status (408, 429, 5xx) is retried twice on connect;
 * a stdio server is not, because a child that exited will exit again. A read-only request is
 * retried once after a transient error; a tool call is not, since the server may have run it.
 *
 * What a stdio server wrote to stderr is kept and shown with a failure, because it is the only
 * thing a server that would not start has to say.
 *
 * **An HTTP server with no `Authorization` header of its own uses OAuth.** Its connection gets
 * an auth provider from `McpOauth` that sends the stored token and refreshes it; when neither is
 * possible the state is `needs-auth` and `/mcp login` is the way on. `oauthUrl()` is the URL the
 * credentials are keyed by, null for a server that does not use OAuth.
 *
 * Every connection starts with `initialize`, so servers of earlier revisions work as before. A
 * server that rejects it is spoken to with MCP 2026-07-28 (`McpClient` asks with
 * `server/discover`); a stdio server that exits or refuses `server/discover` after rejecting
 * `initialize` is started once more with that revision, and `protocol: "2026-07-28"` in the entry
 * uses it from the start. Such a server's tool list changes are followed on a
 * `subscriptions/listen` stream, reopened when it ends.
 */
final class ServerConnection
{
    private const int STDERR_TAIL_CHARS = 2000;

    /** Delays between attempts to connect to an HTTP server that failed with a transient error. */
    private const array CONNECT_RETRY_DELAYS = [0.25, 1.0];

    /**
     * Delays before reopening the tool change subscription of a server on MCP 2026-07-28 after it
     * ended, by the number of ends in a row. A subscription open longer than the last delay resets
     * the count; after the last delay, tool changes are not followed until the next connection.
     */
    private const array LISTEN_RETRY_DELAYS = [1.0, 5.0, 30.0];

    /**
     * Bounds `server/discover` of a stdio server started again after it rejected `initialize`. It
     * already answered once; a legacy server that ignores the request must not hold up the error.
     */
    private const float RESTART_CONNECT_TIMEOUT = 10.0;

    /** @var 'connecting'|'connected'|'disconnected'|'failed'|'needs-auth'|'closed' */
    public string $state = 'connecting';

    /**
     * The server's last `WWW-Authenticate`, for the sign-in to use its resource metadata URL
     * and scope.
     *
     * @var array{resourceMetadataUrl: ?string, scope: ?string, error: ?string, errorDescription: ?string}|null
     */
    public ?array $challenge = null;

    public ?string $error = null;

    /** @var list<array<string, mixed>> the server's tools as it listed them */
    public array $tools = [];

    public bool $hasResources = false;

    /** Server instructions from `initialize`, describing its tools as a group. */
    public ?string $instructions = null;

    private ?McpClient $client = null;

    /** The connect in progress, so two callers share one attempt. */
    private ?\Pig\Async\Future $opening = null;

    private bool $closed = false;

    private ?string $stderrTail = null;

    /** Aborted by `close()`: ends a tool change subscription and the wait before reopening one. */
    private readonly AbortController $shutdown;

    /**
     * @param Closure(ServerEntry, string): McpTransport|null $createTransport for tests
     * @param Closure(self): void|null                    $onTools    the tool list changed
     * @param Closure(self): void|null                    $onChange   the state changed
     * @param McpOauth|null                                $credentials where OAuth tokens live; null means no OAuth
     * @param McpServerLog|null                            $log         where the server's `notifications/message` go
     */
    public function __construct(
        public ServerEntry $entry,
        private readonly string $cwd,
        private readonly string $pigVersion,
        private readonly ?Closure $createTransport = null,
        private readonly ?Closure $onTools = null,
        private readonly ?Closure $onChange = null,
        private readonly ?McpOauth $credentials = null,
        private readonly ?McpServerLog $log = null,
    ) {
        $this->shutdown = new AbortController();
    }

    /** The URL OAuth credentials are keyed by — only an HTTP server without its own Authorization header. */
    public function oauthUrl(): ?string
    {
        if (!$this->entry->isHttp()) {
            return null;
        }

        foreach (array_keys($this->entry->config['headers'] ?? []) as $header) {
            if (strtolower((string) $header) === 'authorization') {
                return null;
            }
        }

        return (string) $this->entry->config['url'];
    }

    /**
     * The server's `oauth` block with `clientSecret` resolved — `${VAR}` or `!command` — which is
     * why it is a method asked when needed rather than a value read at construction.
     *
     * @return array<string, mixed>
     */
    public function oauthSettings(): array
    {
        $settings = $this->entry->config['oauth'] ?? [];

        if (isset($settings['clientSecret'])) {
            $settings['clientSecret'] = ConfigValue::resolveOrThrow((string) $settings['clientSecret'], "MCP server \"{$this->entry->name}\" oauth.clientSecret");
        }

        return $settings;
    }

    public function name(): string
    {
        return $this->entry->name;
    }

    public function timeout(): float
    {
        return $this->entry->timeout();
    }

    /** The connected client, connecting first if need be. */
    public function client(): McpClient
    {
        if ($this->closed) {
            throw new RuntimeException("MCP server \"{$this->entry->name}\" is shut down");
        }

        if ($this->client?->connectionState() === 'connected') {
            return $this->client;
        }

        if ($this->opening === null) {
            $this->opening = Async::spawn(function (): McpClient {
                try {
                    return $this->open();
                } finally {
                    $this->opening = null;
                }
            });
        }

        return $this->opening->await();
    }

    /**
     * @param array<string, mixed>|\stdClass|null $arguments
     * @return array<string, mixed>
     */
    public function callTool(string $name, array|\stdClass|null $arguments, array $options = []): array
    {
        return $this->withClient(fn (McpClient $client): array => $client->callTool($name, $arguments, $options));
    }

    /** @return array{contents: list<array<string, mixed>>} */
    public function readResource(string $uri, array $options = []): array
    {
        return $this->withClient(fn (McpClient $client): array => $client->readResource($uri, $options), readOnly: true);
    }

    /** @return array{resources: list<array<string, mixed>>, nextCursor?: string} */
    public function resourcesPage(?string $cursor, array $options = []): array
    {
        return $this->withClient(fn (McpClient $client): array => $client->listResourcesPage($cursor, $options), readOnly: true);
    }

    /** @return list<array<string, mixed>> */
    public function allResources(array $options = []): array
    {
        return $this->withClient(fn (McpClient $client): array => $client->listResources($options), readOnly: true);
    }

    /** @return array{resourceTemplates: list<array<string, mixed>>, nextCursor?: string} */
    public function resourceTemplatesPage(?string $cursor, array $options = []): array
    {
        return $this->withClient(fn (McpClient $client): array => $client->listResourceTemplatesPage($cursor, $options), readOnly: true);
    }

    /** @return list<array<string, mixed>> */
    public function allResourceTemplates(array $options = []): array
    {
        return $this->withClient(fn (McpClient $client): array => $client->listResourceTemplates($options), readOnly: true);
    }

    /**
     * Run a request, reconnecting when needed. `$readOnly` requests are retried once after a
     * transient HTTP error; tool calls are not, since they may have run.
     *
     * @template T
     * @param Closure(McpClient): T $run
     * @return T
     */
    private function withClient(Closure $run, bool $readOnly = false): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            $client = $this->client();

            try {
                return $run($client);
            } catch (McpHttpError $error) {
                if ($readOnly && $attempt === 1 && self::isTransient($error)) {
                    Async::delay(self::CONNECT_RETRY_DELAYS[0]);
                    continue;
                }

                if ($error instanceof McpSessionExpiredError && $attempt === 1) {
                    // The server no longer knows the session (restart, deploy), so it did not run
                    // the request. Retry once on a new session. The old client is detached but not
                    // closed: closing would fail its other in-flight calls, which instead get the
                    // same 404 and retry the same way.
                    if ($this->client === $client) {
                        $this->client = null;
                    }

                    continue;
                }

                throw $error;
            }
        }
    }

    /** Connect again, for example after the config changed. */
    public function reconnect(): void
    {
        if ($this->client !== null) {
            $this->dropClient($this->client);
        }

        $this->client();
    }

    public function close(): void
    {
        $this->closed = true;
        $this->shutdown->abort('MCP server shut down');
        $this->state = 'closed';
        $this->changed();

        $client = $this->client;
        $this->client = null;

        if ($client !== null) {
            try {
                $client->close();
            } catch (Throwable) {
                // Already gone is the state wanted.
            }
        }
    }

    // ---- connecting -----------------------------------------------------------------------------

    private function open(): McpClient
    {
        $this->state = 'connecting';
        $this->changed();

        $retries = $this->entry->isHttp() ? self::CONNECT_RETRY_DELAYS : [];
        $configured = $this->entry->config['protocol'] ?? null;
        $protocol = $configured ?? 'auto';
        // Set once a stdio server was started again with the stateless revision; reported if that fails too.
        $rejected = null;

        for ($attempt = 0; ;) {
            $this->stderrTail = null;

            try {
                return $this->connectOnce($protocol, $rejected !== null ? self::RESTART_CONNECT_TIMEOUT : null);
            } catch (Throwable $error) {
                // A stdio server that only speaks the stateless revision may exit after rejecting
                // `initialize` (rmcp servers do), or refuse it on that process; start it once more
                // with that revision. Not after a timeout: that server ignores requests it does not know.
                $restart = $configured === null
                    && $rejected === null
                    && !$this->entry->isHttp()
                    && $error instanceof McpInitializeRejectedError
                    && !$error->discoverError instanceof McpTimeoutError;

                if ($restart && !$this->closed) {
                    $rejected = $error;
                    $protocol = Protocol::STATELESS_VERSION;

                    continue;
                }

                $reported = $rejected ?? $error;
                $delay = $retries[$attempt++] ?? null;

                if ($this->closed || $delay === null || !self::isTransient($error)) {
                    throw $this->connectFailed($reported);
                }

                Async::delay($delay);

                if ($this->closed) {
                    throw $this->connectFailed($reported);
                }
            }
        }
    }

    /** @param float|null $connectTimeout seconds for `initialize` or `server/discover`, capped at the server's timeout */
    private function connectOnce(string $protocol, ?float $connectTimeout = null): McpClient
    {
        $client = new McpClient(
            'pig',
            $this->pigVersion,
            requestTimeout: $this->timeout(),
            roots: [['uri' => 'file://' . $this->cwd, 'name' => basename($this->cwd)]],
            protocol: $protocol,
            // Servers on the stateless revision send log messages only for requests that ask for them.
            logLevel: $this->log !== null ? 'info' : null,
            connectTimeout: $connectTimeout === null ? null : min($connectTimeout, $this->timeout()),
        );
        $transport = null;

        if ($this->log !== null) {
            $log = $this->log;
            $client->onNotification('notifications/message', fn (mixed $params) => $log->write($this->entry->name, $params));
        }

        try {
            $transport = $this->createTransport !== null
                ? ($this->createTransport)($this->entry, $this->cwd)
                : self::defaultTransport($this->entry, $this->cwd, $this->authProvider());
            $client->connect($transport);

            $client->onNotification('notifications/tools/list_changed', function () use ($client): void {
                Async::spawn(fn () => $this->refreshTools($client));
            });
            $stdio = $transport instanceof StdioTransport ? $transport : null;
            $client->onClose(fn () => $this->handleClientClose($client, $stdio));

            // Servers without the tools capability (prompts or resources only) do not answer tools/list.
            $capabilities = $client->serverCapabilities() ?? [];
            $tools = isset($capabilities['tools']) ? $client->listTools() : [];

            if ($this->closed) {
                throw new RuntimeException('shut down while connecting');
            }

            if ($client->connectionState() !== 'connected') {
                throw new RuntimeException('connection closed during setup');
            }

            $this->client = $client;
            $this->tools = $tools;
            $this->hasResources = isset($capabilities['resources']);
            $instructions = trim((string) ($client->instructions() ?? ''));
            $this->instructions = $instructions !== '' ? $instructions : null;
            $this->state = 'connected';
            $this->error = null;

            if ($this->onTools !== null) {
                ($this->onTools)($this);
            }

            $this->changed();

            if ($client->protocolVersion() === Protocol::STATELESS_VERSION && ($capabilities['tools']['listChanged'] ?? false) === true) {
                Async::spawn(fn () => $this->watchToolChanges($client));
            }

            return $client;
        } catch (Throwable $error) {
            try {
                $client->close();
            } catch (Throwable) {
                // The error to report is the one that got us here.
            }

            if ($transport instanceof StdioTransport) {
                $tail = trim($transport->stderr());
                $this->stderrTail = $tail === '' ? null : substr($tail, -self::STDERR_TAIL_CHARS);
            }

            throw $error;
        }
    }

    private function connectFailed(Throwable $error): RuntimeException
    {
        $needsAuth = $error instanceof McpOauthAuthorizationRequiredError
            || ($error instanceof McpAuthRequiredError && $this->oauthUrl() !== null);
        $this->state = $this->closed ? 'closed' : ($needsAuth ? 'needs-auth' : 'failed');
        $message = $needsAuth
            ? "needs sign-in: run /mcp login {$this->entry->name}"
            : $error->getMessage();

        if ($error instanceof McpAuthRequiredError && !$needsAuth) {
            $message .= ' — check the Authorization header in its mcp.json entry';
        }

        $this->error = $this->stderrTail !== null ? "{$message}\n{$this->stderrTail}" : $message;
        $this->changed();

        return new RuntimeException("MCP server \"{$this->entry->name}\" failed to connect: {$this->error}");
    }

    /** The transport dropped. The next call reconnects; until then the status shows why. */
    private function handleClientClose(McpClient $client, ?StdioTransport $stdio): void
    {
        if ($this->client !== $client || $this->closed) {
            return;
        }

        $this->client = null;
        $this->state = 'disconnected';
        $stderr = $stdio === null ? '' : trim($stdio->stderr());
        $this->error = $stderr !== '' ? "Connection closed\n" . substr($stderr, -self::STDERR_TAIL_CHARS) : 'Connection closed';
        $this->changed();
    }

    /**
     * Servers on MCP 2026-07-28 send tool list changes only on a `subscriptions/listen` stream. Keep
     * one open while `$client` is the connection, reopen it when it ends, and refresh the tools after
     * reopening: changes in between were missed.
     */
    private function watchToolChanges(McpClient $client): void
    {
        $current = fn (): bool => $this->client === $client && !$this->closed && $client->connectionState() === 'connected';
        $lastDelay = self::LISTEN_RETRY_DELAYS[count(self::LISTEN_RETRY_DELAYS) - 1];
        $ends = 0;

        for ($opened = 0; $current(); $opened++) {
            $openedAt = microtime(true);

            try {
                $subscription = $client->listen(['toolsListChanged' => true], $this->shutdown->signal);

                if (($subscription->notifications['toolsListChanged'] ?? false) !== true) {
                    $subscription->close();

                    return;
                }

                if ($opened > 0) {
                    Async::spawn(fn () => $this->refreshTools($client));
                }

                $subscription->closed->await();
            } catch (Throwable) {
                // A failed subscription is reopened below, like one that ended.
            }

            $ends = microtime(true) - $openedAt > $lastDelay ? 1 : $ends + 1;
            $delay = self::LISTEN_RETRY_DELAYS[$ends - 1] ?? null;

            if ($delay === null || !$current()) {
                return;
            }

            $this->sleep($delay);
        }
    }

    /** Wait, or less when the connection is shut down meanwhile. */
    private function sleep(float $seconds): void
    {
        $deferred = new Deferred();
        // Either may come first; the second finds the Deferred complete.
        $wake = static function () use ($deferred): void {
            if (!$deferred->isComplete()) {
                $deferred->complete(null);
            }
        };
        $timer = Loop::get()->delay($seconds, $wake);
        $listener = $this->shutdown->signal->onAbort($wake);

        try {
            $deferred->future->await();
        } finally {
            Loop::get()->cancel($timer);
            $this->shutdown->signal->removeListener($listener);
        }
    }

    private function refreshTools(McpClient $client): void
    {
        try {
            $tools = $client->listTools();

            if ($this->client !== $client || $this->closed) {
                return;
            }

            $this->tools = $tools;

            if ($this->onTools !== null) {
                ($this->onTools)($this);
            }
        } catch (Throwable $error) {
            $this->error = 'Failed to refresh tools: ' . $error->getMessage();
        }

        $this->changed();
    }

    private function dropClient(McpClient $client): void
    {
        if ($this->client === $client) {
            $this->client = null;
        }

        try {
            $client->close();
        } catch (Throwable) {
            // Gone either way.
        }
    }

    private function changed(): void
    {
        if ($this->onChange !== null) {
            ($this->onChange)($this);
        }
    }

    /** Network failures and overloaded or restarting servers, which are worth another attempt. */
    private static function isTransient(Throwable $error): bool
    {
        if ($error instanceof McpHttpError) {
            return $error->status === 408 || $error->status === 429 || ($error->status >= 500 && $error->status !== 501);
        }

        return $error instanceof \Pig\Ai\Http\HttpError || $error instanceof \Pig\Async\SocketError;
    }

    /** The auth provider this server's transport gets: OAuth over the stored credentials, or none. */
    private function authProvider(): ?\Pig\Mcp\Transports\AuthProvider
    {
        $url = $this->oauthUrl();

        if ($url === null || $this->credentials === null) {
            return null;
        }

        return $this->credentials->authProvider(
            $this->entry->name,
            $url,
            fn (): array => $this->oauthSettings(),
            function (array $challenge): void {
                $this->challenge = $challenge;
            },
        );
    }

    /** The transport an entry describes, with `${VAR}` and `!command` resolved and `~` expanded. */
    public static function defaultTransport(ServerEntry $entry, string $cwd, ?\Pig\Mcp\Transports\AuthProvider $auth = null): McpTransport
    {
        $config = $entry->config;
        $name = $entry->name;

        if ($entry->isHttp()) {
            return new StreamableHttpTransport(
                (string) $config['url'],
                ConfigValue::resolveAll($config['headers'] ?? [], "MCP server \"{$name}\" header"),
                $auth,
                timeout: $entry->timeout(),
            );
        }

        $env = [];

        foreach ($config['env'] ?? [] as $key => $value) {
            $env[(string) $key] = ConfigValue::resolveOrThrow((string) $value, "MCP server \"{$name}\" env \"{$key}\"");
        }

        return new StdioTransport(
            Paths::expand((string) $config['command']),
            array_map(static fn (string $arg): string => Paths::expand($arg), $config['args'] ?? []),
            $env,
            Paths::resolve(Paths::expand((string) ($config['cwd'] ?? '.')), $cwd),
        );
    }
}

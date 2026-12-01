<?php

declare(strict_types=1);

namespace Pig\Mcp;

use Closure;
use Pig\Async\AbortController;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\Async\Loop;
use Pig\Mcp\Protocol\HttpHeaders;
use Pig\Mcp\Protocol\JsonRpc;
use Pig\Mcp\Protocol\McpAbortError;
use Pig\Mcp\Protocol\McpConnectionClosedError;
use Pig\Mcp\Protocol\McpError;
use Pig\Mcp\Protocol\McpTimeoutError;
use Pig\Mcp\Protocol\Protocol;
use Pig\Mcp\Protocol\Stateless;
use Pig\Mcp\Transports\McpHttpError;
use Pig\Mcp\Transports\McpTransport;
use Pig\Mcp\Transports\StreamableHttpTransport;
use RuntimeException;
use Throwable;

/**
 * An MCP client over any `McpTransport` — upstream's `client.ts`.
 *
 * `connect()` runs `initialize` and `notifications/initialized`; after that `request()` is a
 * JSON-RPC call that suspends the fiber until the reply, and the list methods page through
 * `nextCursor`. Requests the *server* makes (`ping`, `roots/list`) are answered from a table of
 * handlers, and notifications fan out to listeners by method.
 *
 * MCP 2026-07-28, the stateless revision, has no handshake: every request carries the protocol
 * version and the client's info and capabilities in `_meta`, and `server/discover` tells what the
 * server offers. `initialize` is still sent first, so servers of every earlier revision see what
 * they always saw; only a server that rejects it (a JSON-RPC error, or an HTTP 400) is asked with
 * `server/discover`. Protocol `2026-07-28` skips `initialize`. On that revision a result may ask
 * for input (`resultType: "input_required"`), answered with the request handler of the input
 * request's method (`roots/list`) and sent again; over HTTP, `Mcp-Param-*` headers mirror the
 * arguments a tool's `x-mcp-header` annotations name; `ping` is `server/discover`; and
 * `listen()` opens the `subscriptions/listen` stream such servers send their notifications on.
 *
 * Three things the timing depends on, all upstream's: a request has a timeout that **progress
 * notifications reset**, so a long tool call that keeps reporting stays alive; an abort or a
 * timeout sends `notifications/cancelled` to the server (never for `initialize`, which the spec
 * forbids cancelling); and when the transport closes, every request in flight fails with
 * "connection closed" rather than hanging on a reply that is not coming.
 */
final class McpClient
{
    private const float DEFAULT_REQUEST_TIMEOUT = 30.0;

    private const int MAX_LIST_PAGES = 1000;

    /**
     * Bounds `server/discover` after a rejected `initialize`. The server already answered once, so
     * a stateless server answers quickly; a legacy server that ignores the request must not hold up
     * the error.
     */
    private const float DISCOVER_AFTER_INITIALIZE_TIMEOUT = 10.0;

    /**
     * Rounds of input a server may ask for before one request completes. Servers may ask again
     * until they have what they need; this bounds a server that never does.
     */
    private const int MAX_INPUT_ROUNDS = 16;

    /** Methods whose results may ask for input in MCP 2026-07-28 (multi round-trip requests). */
    private const array INPUT_METHODS = ['tools/call', 'resources/read', 'prompts/get'];

    /** Whether the connection speaks the stateless revision: every request carries `$meta`. */
    private bool $stateless = false;

    /** @var array{clientInfo: array<string, string>, clientCapabilities: array<string, mixed>|\stdClass, logLevel: ?string} */
    private readonly array $meta;

    /** @var array<string, list<array{path: list<string>, header: string}>> `Mcp-Param-*` bindings of the tools last listed, on the stateless revision */
    private array $toolHeaders = [];

    /** @var array<int|string, array{acknowledge: Closure(array<string, mixed>): void, end: Closure(): void}> open `subscriptions/listen` requests by id */
    private array $subscriptions = [];

    /** @var 'idle'|'connecting'|'connected'|'closed' */
    private string $state = 'idle';

    private ?McpTransport $transport = null;

    private int $nextRequestId = 1;

    /** @var array<string, mixed>|null */
    private ?array $serverInfo = null;

    /** @var array<string, mixed>|null */
    private ?array $serverCapabilities = null;

    private ?string $instructions = null;

    private ?string $protocolVersion = null;

    /** @var array<int|string, array{deferred: Deferred, timer: ?string, timeout: float, cancellable: bool, onProgress: ?Closure, progressToken: int|string|null, abortListener: ?string, signal: ?AbortSignal}> */
    private array $pending = [];

    /** @var array<int|string, int|string> progress token => request id */
    private array $progressRequests = [];

    /** @var array<int|string, \Pig\Async\AbortController> requests the server made that are still being served */
    private array $incoming = [];

    /** @var array<string, Closure(mixed, AbortSignal): mixed> */
    private array $requestHandlers = [];

    /** @var array<string, array<int, Closure(mixed): void>> */
    private array $notificationListeners = [];

    /** @var array<int, Closure(Throwable): void> */
    private array $errorListeners = [];

    /** @var array<int, Closure(): void> */
    private array $closeListeners = [];

    /** @var list<Closure> what detaches this client from its transport */
    private array $disposers = [];

    private int $nextListener = 0;

    /**
     * @param array<string, mixed>                          $capabilities what this client offers
     * @param string $requestedProtocolVersion the version the `initialize` handshake asks for
     * @param list<array{uri: string, name?: string}>|Closure|null $roots  answers `roots/list`
     * @param string $protocol how the protocol is picked, one of `Protocol::MODES`
     * @param string|null $logLevel servers on the stateless revision send log messages
     *        (`notifications/message`) only for requests that name a level, so every such request
     *        names this one; without it, they send none
     * @param float|null $connectTimeout seconds for the request that opens the connection
     *        (`initialize` or `server/discover`); default `$requestTimeout`
     */
    public function __construct(
        string $name,
        string $version,
        ?string $title = null,
        array $capabilities = [],
        private readonly string $requestedProtocolVersion = Protocol::LATEST_VERSION,
        private readonly float $requestTimeout = self::DEFAULT_REQUEST_TIMEOUT,
        array|Closure|null $roots = null,
        private readonly string $protocol = 'auto',
        ?string $logLevel = null,
        private readonly ?float $connectTimeout = null,
    ) {
        if (!in_array($protocol, Protocol::MODES, true)) {
            throw new \InvalidArgumentException('MCP protocol must be "auto" or "' . Protocol::STATELESS_VERSION . "\", not \"{$protocol}\"");
        }

        if ($logLevel !== null && !in_array($logLevel, Protocol::LOGGING_LEVELS, true)) {
            throw new \InvalidArgumentException("Unknown MCP log level \"{$logLevel}\"");
        }

        $this->requestHandlers['ping'] = static fn (): array => [];

        if ($roots !== null) {
            $this->requestHandlers['roots/list'] = static fn (): array => [
                'roots' => array_values($roots instanceof Closure ? $roots() : $roots),
            ];

            if (!isset($capabilities['roots'])) {
                $capabilities['roots'] = new \stdClass();
            }
        }

        $this->meta = [
            'clientInfo' => [
                'name' => $name,
                'version' => $version,
                ...($title === null ? [] : ['title' => $title]),
            ],
            'clientCapabilities' => $capabilities === [] ? new \stdClass() : $capabilities,
            'logLevel' => $logLevel,
        ];
    }

    public function connectionState(): string
    {
        return $this->state;
    }

    /** @return array<string, mixed>|null */
    public function serverInfo(): ?array
    {
        return $this->serverInfo;
    }

    /** @return array<string, mixed>|null */
    public function serverCapabilities(): ?array
    {
        return $this->serverCapabilities;
    }

    public function instructions(): ?string
    {
        return $this->instructions;
    }

    public function protocolVersion(): ?string
    {
        return $this->protocolVersion;
    }

    /**
     * Start the transport and run the handshake. For servers on the stateless revision, the result
     * is one in the shape of `initialize` built from `server/discover`.
     *
     * @return array<string, mixed> the `initialize` result
     */
    public function connect(McpTransport $transport): array
    {
        if ($this->state !== 'idle') {
            throw new RuntimeException("Cannot connect MCP client in {$this->state} state");
        }

        $this->state = 'connecting';
        $this->transport = $transport;
        $this->disposers = [
            $transport->onMessage(fn (array $message) => $this->handleMessage($message)),
            // McpTransport errors are reported only. Pending requests fail when the transport closes.
            $transport->onError(fn (Throwable $error) => $this->emitError($error)),
            $transport->onClose(fn () => $this->handleTransportClose()),
        ];

        try {
            $transport->start();

            $result = $this->protocol === Protocol::STATELESS_VERSION
                ? $this->discover($transport, $this->connectTimeout())
                : $this->initializeOrDiscover($transport);
            $this->state = 'connected';

            return $result;
        } catch (Throwable $error) {
            try {
                $this->close();
            } catch (Throwable) {
                // The first error is the one worth reporting.
            }

            throw $error;
        }
    }

    /**
     * `initialize` first, so servers of every earlier revision see what they always saw. Only a
     * server that rejects it is asked with `server/discover`. When that fails too, the error is an
     * `McpInitializeRejectedError` with the rejection's message, or with the message of
     * `server/discover` when the rejection proved a stateless server that is still there. Such a
     * server failing `server/discover` without answering it (sign-in required, say) fails with that
     * error.
     *
     * @return array<string, mixed>
     */
    private function initializeOrDiscover(McpTransport $transport): array
    {
        try {
            $result = $this->initialize($transport);

            if ($result !== null) {
                return $result;
            }

            $rejection = 'stateless';
            $error = new RuntimeException('MCP server answered initialize with the stateless protocol revision');
        } catch (Throwable $error) {
            $rejection = self::initializeRejection($error);

            if ($rejection === null) {
                throw $error;
            }
        }

        $timeout = $rejection === 'stateless'
            ? $this->connectTimeout()
            : min($this->connectTimeout(), self::DISCOVER_AFTER_INITIALIZE_TIMEOUT);

        try {
            return $this->discover($transport, $timeout);
        } catch (Throwable $discoverError) {
            $answered = $discoverError instanceof McpError;

            // The connection closed under the request: the transport closed, or the stdio server
            // was gone when written to.
            if ($rejection === 'stateless' && !$answered && !$discoverError instanceof McpConnectionClosedError) {
                throw $discoverError;
            }

            $message = $rejection === 'stateless' && $answered ? $discoverError->getMessage() : $error->getMessage();

            throw new McpInitializeRejectedError($message, $error, $discoverError);
        }
    }

    /**
     * The handshake of the earlier revisions. Null when the server answered with the stateless
     * revision, which has no handshake.
     *
     * @return array<string, mixed>|null
     */
    private function initialize(McpTransport $transport): ?array
    {
        $result = self::validateInitializeResult($this->requestInternal('initialize', [
            'protocolVersion' => $this->requestedProtocolVersion,
            'capabilities' => $this->meta['clientCapabilities'],
            'clientInfo' => $this->meta['clientInfo'],
        ], ['timeout' => $this->connectTimeout()], true));

        if ($result['protocolVersion'] === Protocol::STATELESS_VERSION) {
            return null;
        }

        if (!in_array($result['protocolVersion'], Protocol::SUPPORTED_VERSIONS, true)) {
            throw new RuntimeException("MCP server selected unsupported protocol version {$result['protocolVersion']}");
        }

        $this->protocolVersion = $result['protocolVersion'];
        $this->serverInfo = $result['serverInfo'];
        $this->serverCapabilities = $result['capabilities'];
        $this->instructions = $result['instructions'] ?? null;
        $transport->setProtocolVersion($result['protocolVersion']);

        $this->notifyInternal('notifications/initialized', null, true);

        return $result;
    }

    /**
     * Speak the stateless revision: no handshake, `server/discover` tells what the server offers.
     *
     * @return array<string, mixed>
     */
    private function discover(McpTransport $transport, float $timeout): array
    {
        $this->stateless = true;
        $transport->setProtocolVersion(Protocol::STATELESS_VERSION);
        ['result' => $result, 'serverInfo' => $serverInfo] = Stateless::validateDiscoverResult(
            $this->requestInternal('server/discover', null, ['timeout' => $timeout], true),
        );

        if (!in_array(Protocol::STATELESS_VERSION, $result['supportedVersions'], true)) {
            throw new RuntimeException("MCP server supports none of this client's protocol versions: " . implode(',', $result['supportedVersions']));
        }

        $this->protocolVersion = Protocol::STATELESS_VERSION;
        $this->serverInfo = $serverInfo;
        $this->serverCapabilities = $result['capabilities'];
        $this->instructions = $result['instructions'] ?? null;

        return [
            'protocolVersion' => Protocol::STATELESS_VERSION,
            'capabilities' => $result['capabilities'],
            'serverInfo' => $serverInfo ?? ['name' => '', 'version' => ''],
            ...(array_key_exists('instructions', $result) ? ['instructions' => $result['instructions']] : []),
        ];
    }

    /**
     * What a failed `initialize` tells about the server. Servers that only speak the stateless
     * revision reject it with a JSON-RPC error, over HTTP with a 400: `stateless` when the error has
     * a code only that revision uses, `unknown` for other such rejections, and null for failures
     * that are no answer (timeouts, closed connections, authorization).
     *
     * @return 'stateless'|'unknown'|null
     */
    private static function initializeRejection(Throwable $error): ?string
    {
        if ($error instanceof McpError) {
            $code = $error->rpcCode;
        } elseif ($error instanceof McpHttpError && $error->status === 400) {
            $code = StreamableHttpTransport::jsonRpcErrorIn($error->body)['code'] ?? null;
        } else {
            return null;
        }

        return $code !== null && in_array($code, Stateless::ERROR_CODES, true) ? 'stateless' : 'unknown';
    }

    /**
     * @param array<string, mixed>|null $params
     * @param array{signal?: ?AbortSignal, timeout?: ?float, onProgress?: ?Closure} $options
     */
    public function request(string $method, ?array $params = null, array $options = []): mixed
    {
        return $this->requestConnected($method, $params, $options);
    }

    /** @param array<string, mixed>|null $params */
    public function notify(string $method, ?array $params = null): void
    {
        $this->notifyInternal($method, $params, false);
    }

    /**
     * Answer a method the server may call: requests a legacy server sends, and the input requests
     * of the same method that results of the stateless revision ask for (`roots/list`, say).
     * Returns what removes the handler again.
     *
     * @param Closure(mixed, AbortSignal): mixed $handler
     */
    public function setRequestHandler(string $method, Closure $handler): Closure
    {
        $this->requestHandlers[$method] = $handler;

        return function () use ($method, $handler): void {
            if (($this->requestHandlers[$method] ?? null) === $handler) {
                unset($this->requestHandlers[$method]);
            }
        };
    }

    /** @param Closure(mixed): void $listener */
    public function onNotification(string $method, Closure $listener): Closure
    {
        $id = $this->nextListener++;
        $this->notificationListeners[$method][$id] = $listener;

        return function () use ($method, $id): void {
            unset($this->notificationListeners[$method][$id]);

            if (($this->notificationListeners[$method] ?? []) === []) {
                unset($this->notificationListeners[$method]);
            }
        };
    }

    /** @param Closure(Throwable): void $listener */
    public function onError(Closure $listener): Closure
    {
        $id = $this->nextListener++;
        $this->errorListeners[$id] = $listener;

        return function () use ($id): void {
            unset($this->errorListeners[$id]);
        };
    }

    /**
     * Called once when the connection closes, whether the transport dropped or `close()` was called.
     *
     * @param Closure(): void $listener
     */
    public function onClose(Closure $listener): Closure
    {
        $id = $this->nextListener++;
        $this->closeListeners[$id] = $listener;

        return function () use ($id): void {
            unset($this->closeListeners[$id]);
        };
    }

    /**
     * Check that the server answers: `ping`, or `server/discover` on the stateless revision, which
     * has no `ping`.
     *
     * @param array{signal?: ?AbortSignal, timeout?: ?float} $options
     */
    public function ping(array $options = []): void
    {
        $this->request($this->stateless ? 'server/discover' : 'ping', null, $options);
    }

    /**
     * Every tool, following `nextCursor` through all pages. On the stateless revision over HTTP,
     * tools whose `x-mcp-header` annotations are invalid are left out and reported through
     * `onError`.
     *
     * @return list<array<string, mixed>>
     */
    public function listTools(array $options = []): array
    {
        $tools = $this->listAll('tools/list', 'tools', static fn (array $tool): bool
            => is_string($tool['name'] ?? null) && JsonRpc::isObject($tool['inputSchema'] ?? null), $options);

        if (!$this->stateless || $this->transport?->sendsHeaders() !== true) {
            return $tools;
        }

        $kept = [];
        $headers = [];

        foreach ($tools as $tool) {
            $bindings = HttpHeaders::toolBindings($tool['inputSchema']);

            if ($bindings['kind'] === 'invalid') {
                $this->emitError(new RuntimeException("Excluded MCP tool \"{$tool['name']}\": {$bindings['reason']}"));

                continue;
            }

            if ($bindings['bindings'] !== []) {
                $headers[$tool['name']] = $bindings['bindings'];
            }

            $kept[] = $tool;
        }

        $this->toolHeaders = $headers;

        return $kept;
    }

    /** @return list<array<string, mixed>> every resource, all pages */
    public function listResources(array $options = []): array
    {
        return array_map(self::toResource(...), $this->listAll('resources/list', 'resources', self::isResource(...), $options));
    }

    /** @return array{resources: list<array<string, mixed>>, nextCursor?: string} one page */
    public function listResourcesPage(?string $cursor = null, array $options = []): array
    {
        $page = $this->listPage('resources/list', 'resources', self::isResource(...), $cursor, $options);

        return ['resources' => array_map(self::toResource(...), $page['items']), ...self::pageCursor($page)];
    }

    /** @return list<array<string, mixed>> */
    public function listResourceTemplates(array $options = []): array
    {
        return array_map(
            self::toResourceTemplate(...),
            $this->listAll('resources/templates/list', 'resourceTemplates', self::isResourceTemplate(...), $options),
        );
    }

    /** @return array{resourceTemplates: list<array<string, mixed>>, nextCursor?: string} */
    public function listResourceTemplatesPage(?string $cursor = null, array $options = []): array
    {
        $page = $this->listPage('resources/templates/list', 'resourceTemplates', self::isResourceTemplate(...), $cursor, $options);

        return ['resourceTemplates' => array_map(self::toResourceTemplate(...), $page['items']), ...self::pageCursor($page)];
    }

    /** @return array{contents: list<array<string, mixed>>} */
    public function readResource(string $uri, array $options = []): array
    {
        return self::validateReadResourceResult($this->request('resources/read', ['uri' => $uri], $options));
    }

    /**
     * Call a tool. On the stateless revision, arguments the tool marks with `x-mcp-header` go into
     * `Mcp-Param-*` headers too; when the server reports that they do not match, the tools are
     * listed again for their current annotations and the call is sent once more.
     *
     * @param array<string, mixed>|\stdClass|null $arguments a `stdClass` is an empty object, as
     *        `JsonSchema::objects()` makes one
     * @return array<string, mixed> the `tools/call` result, `content` always present
     */
    public function callTool(string $name, array|\stdClass|null $arguments = null, array $options = []): array
    {
        $params = ['name' => $name];

        if ($arguments !== null) {
            $params['arguments'] = $arguments === [] ? new \stdClass() : $arguments;
        }

        $call = function () use ($name, $arguments, $params, $options): array {
            $bindings = $this->toolHeaders[$name] ?? null;
            $headers = $bindings !== null ? HttpHeaders::toolParamHeaders($bindings, $arguments) : [];

            return self::validateCallToolResult($this->requestConnected('tools/call', $params, $options, $headers));
        };

        try {
            return $call();
        } catch (McpError $error) {
            if (!$this->stateless || $error->rpcCode !== Stateless::HEADER_MISMATCH_ERROR_CODE) {
                throw $error;
            }

            $this->listTools(isset($options['signal']) ? ['signal' => $options['signal']] : []);

            return $call();
        }
    }

    /**
     * Open a `subscriptions/listen` stream of a server on the stateless revision, which delivers
     * the notifications `$filter` names to `onNotification()` listeners. Returns once the server
     * acknowledged it; servers of earlier revisions send their notifications without one.
     *
     * @param array{toolsListChanged?: bool, promptsListChanged?: bool, resourcesListChanged?: bool, resourceSubscriptions?: list<string>} $filter
     */
    public function listen(array $filter, ?AbortSignal $signal = null): McpSubscription
    {
        if (!$this->stateless) {
            throw new RuntimeException('subscriptions/listen needs a server on the stateless revision');
        }

        $controller = new AbortController();
        $close = static fn () => $controller->abort('MCP subscription closed');
        $outer = $signal?->onAbort($close);
        $id = null;
        $endedByServer = false;
        $acknowledged = new Deferred();
        $closed = new Deferred();

        // The server ends a subscription with a result or `notifications/cancelled`; the client by
        // aborting it. Every error is caught here and handed to `$closed`, which only the caller
        // waits for.
        Async::spawn(function () use ($filter, $controller, $signal, $outer, &$id, &$endedByServer, $acknowledged, $closed): void {
            $failure = null;

            try {
                $this->requestInternal(
                    'subscriptions/listen',
                    ['notifications' => $filter === [] ? new \stdClass() : $filter],
                    ['signal' => $controller->signal, 'timeout' => INF],
                    false,
                    onId: function (int $requestId) use (&$id, &$endedByServer, $acknowledged): void {
                        $id = $requestId;
                        $this->subscriptions[$requestId] = [
                            'acknowledge' => static function (array $notifications) use ($acknowledged): void {
                                if (!$acknowledged->isComplete()) {
                                    $acknowledged->complete($notifications);
                                }
                            },
                            'end' => function () use ($requestId, &$endedByServer): void {
                                $endedByServer = true;
                                $this->cancelPending($requestId, new McpConnectionClosedError('MCP subscription ended'), false);
                            },
                        ];
                    },
                );
            } catch (Throwable $error) {
                if (!$endedByServer && !$controller->signal->aborted()) {
                    $failure = $error;
                }
            }

            if ($id !== null) {
                unset($this->subscriptions[$id]);
            }

            if ($outer !== null) {
                $signal?->removeListener($outer);
            }

            if (!$acknowledged->isComplete()) {
                $acknowledged->error($failure ?? new RuntimeException('MCP subscription ended before the server acknowledged it'));
            }

            $failure === null ? $closed->complete(null) : $closed->error($failure);
        });

        return new McpSubscription($acknowledged->future->await(), $closed->future, $close);
    }

    /** Detach, fail everything in flight, and close the transport. */
    public function close(): void
    {
        $transport = $this->transport;
        $this->transport = null;

        foreach (array_splice($this->disposers, 0) as $dispose) {
            $dispose();
        }

        $this->markClosed(new McpConnectionClosedError());
        $transport?->close();
    }

    // ---- requests ---------------------------------------------------------------------------------

    /**
     * A request on the connection. On the stateless revision, a result that asks for input is
     * answered with the handlers of the input requests' methods, and the request is sent again
     * with the answers until it completes. Every attempt is a new JSON-RPC request.
     *
     * @param array<string, mixed>|null $params
     * @param array{signal?: ?AbortSignal, timeout?: ?float, onProgress?: ?Closure} $options
     * @param array<string, string> $headers
     */
    private function requestConnected(string $method, ?array $params, array $options, array $headers = []): mixed
    {
        if (!$this->stateless) {
            return $this->requestInternal($method, $params, $options, false, $headers);
        }

        $input = [];

        for ($round = 0; ; $round++) {
            $result = Stateless::readResult($method, $this->requestInternal($method, [...($params ?? []), ...$input], $options, false, $headers));

            if ($result['kind'] === 'complete') {
                return $result['result'];
            }

            if (!in_array($method, self::INPUT_METHODS, true)) {
                throw new RuntimeException("MCP {$method} result asks for input, which it may not");
            }

            if ($round + 1 >= self::MAX_INPUT_ROUNDS) {
                throw new RuntimeException("MCP {$method} still asks for input after " . self::MAX_INPUT_ROUNDS . ' rounds');
            }

            $input = [
                'inputResponses' => $this->answerInputRequests($result['inputRequests'], $options['signal'] ?? null),
                ...($result['requestState'] === null ? [] : ['requestState' => $result['requestState']]),
            ];
        }
    }

    /**
     * @param array<string, array{method: string, params?: array<string, mixed>}> $requests
     * @return array<string, mixed>|\stdClass
     */
    private function answerInputRequests(array $requests, ?AbortSignal $signal): array|\stdClass
    {
        $responses = [];

        foreach ($requests as $key => $request) {
            $handler = $this->requestHandlers[$request['method']] ?? null;

            if ($handler === null) {
                throw new RuntimeException("MCP server asked for input this client does not provide: {$request['method']}");
            }

            $responses[$key] = $handler($request['params'] ?? null, $signal ?? AbortSignal::never()) ?? new \stdClass();
        }

        // Keys are the server's names; `[]` or numeric ones would go out as a JSON array.
        return $responses === [] || array_is_list($responses) ? (object) $responses : $responses;
    }

    private function connectTimeout(): float
    {
        return $this->connectTimeout ?? $this->requestTimeout;
    }

    /**
     * @param array<string, mixed>|null $params
     * @param array{signal?: ?AbortSignal, timeout?: ?float, onProgress?: ?Closure} $options
     * @param array<string, string> $headers HTTP headers for this message (`Mcp-Param-*`)
     * @param (Closure(int): void)|null $onId told the request's id before it is sent
     */
    private function requestInternal(string $method, ?array $params, array $options, bool $allowConnecting, array $headers = [], ?Closure $onId = null): mixed
    {
        $transport = $this->requireTransport($allowConnecting);
        $signal = $options['signal'] ?? null;

        if ($signal?->aborted() === true) {
            throw new McpAbortError();
        }

        $id = $this->nextRequestId++;

        if ($onId !== null) {
            $onId($id);
        }

        if ($this->stateless) {
            $params = Stateless::withMeta($params, $this->meta);
        }

        $onProgress = $options['onProgress'] ?? null;
        $progressToken = $onProgress !== null ? $id : null;

        if ($progressToken !== null) {
            $meta = JsonRpc::isObject($params['_meta'] ?? null) ? $params['_meta'] : [];
            $params = [...($params ?? []), '_meta' => [...$meta, 'progressToken' => $progressToken]];
        }

        $message = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];

        if ($params !== null) {
            $message['params'] = $params === [] ? new \stdClass() : $params;
        }

        $deferred = new Deferred();
        $cancellable = $method !== 'initialize';   // The spec forbids cancelling `initialize`.
        $entry = [
            'deferred' => $deferred,
            'timer' => null,
            'timeout' => $options['timeout'] ?? $this->requestTimeout,
            'cancellable' => $cancellable,
            'onProgress' => $onProgress,
            'progressToken' => $progressToken,
            'abortListener' => null,
            'signal' => $signal,
            // "Aborted when the request settles, so the transport does not dispatch (or retry) it afterwards."
            'sendController' => new AbortController(),
        ];

        if ($signal !== null) {
            $entry['abortListener'] = $signal->onAbort(function () use ($id, $cancellable, $signal): void {
                $this->cancelPending($id, new McpAbortError(), $cancellable, $signal->reason());
            });
        }

        $this->pending[$id] = $entry;

        if ($progressToken !== null) {
            $this->progressRequests[$progressToken] = $id;
        }

        $this->armTimeout($id);

        try {
            $transport->send($message, $entry['sendController']->signal, $headers);
        } catch (Throwable $error) {
            $this->cancelPending($id, $error, false);
        }

        return $deferred->future->await();
    }

    /** @param array<string, mixed>|null $params */
    private function notifyInternal(string $method, ?array $params, bool $allowConnecting): void
    {
        $message = ['jsonrpc' => '2.0', 'method' => $method];

        if ($params !== null) {
            $message['params'] = $params === [] ? new \stdClass() : $params;
        }

        $this->requireTransport($allowConnecting)->send($message);
    }

    private function requireTransport(bool $allowConnecting): McpTransport
    {
        if ($this->transport !== null && ($this->state === 'connected' || ($allowConnecting && $this->state === 'connecting'))) {
            return $this->transport;
        }

        throw new McpConnectionClosedError("MCP client is {$this->state}");
    }

    // ---- incoming -------------------------------------------------------------------------------

    /** @param array<string, mixed> $message */
    private function handleMessage(array $message): void
    {
        if (JsonRpc::isResponse($message)) {
            $this->handleResponse($message);

            return;
        }

        if (JsonRpc::isRequest($message)) {
            // Served in a fiber of its own: a handler may suspend (roots from disk, say), and
            // this runs inside the transport's read callback, which must not.
            Async::spawn(fn () => $this->handleRequest($message));

            return;
        }

        if (JsonRpc::isNotification($message)) {
            $this->handleNotification($message['method'], $message['params'] ?? null);

            return;
        }

        $this->emitError(new McpError(JsonRpc::INVALID_REQUEST, 'Received invalid JSON-RPC message'));
    }

    /** @param array<string, mixed> $message */
    private function handleResponse(array $message): void
    {
        $id = $message['id'];
        $entry = $this->pending[$id] ?? null;

        if ($entry === null) {
            $this->emitError(new RuntimeException('Received response for unknown MCP request ' . (string) $id));

            return;
        }

        $this->removePending($id);

        if (array_key_exists('error', $message)) {
            $error = $message['error'];
            $entry['deferred']->error(new McpError((int) $error['code'], (string) $error['message'], $error['data'] ?? null));

            return;
        }

        $entry['deferred']->complete($message['result']);
    }

    /** @param array<string, mixed> $message */
    private function handleRequest(array $message): void
    {
        $transport = $this->transport;

        if ($transport === null) {
            return;
        }

        $id = $message['id'];
        $handler = $this->requestHandlers[$message['method']] ?? null;

        if ($handler === null) {
            $this->sendQuietly($transport, [
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => ['code' => JsonRpc::METHOD_NOT_FOUND, 'message' => "Method not found: {$message['method']}"],
            ]);

            return;
        }

        $controller = new \Pig\Async\AbortController();
        $this->incoming[$id] = $controller;

        try {
            $result = $handler($message['params'] ?? null, $controller->signal);
            $this->sendQuietly($transport, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result ?? new \stdClass()]);
        } catch (Throwable $error) {
            $responseError = $error instanceof McpError
                ? ['code' => $error->rpcCode, 'message' => $error->getMessage(), 'data' => $error->data]
                : ['code' => JsonRpc::INTERNAL_ERROR, 'message' => $error->getMessage()];
            $this->sendQuietly($transport, ['jsonrpc' => '2.0', 'id' => $id, 'error' => $responseError]);
        } finally {
            unset($this->incoming[$id]);
        }
    }

    /** A send whose failure is reported rather than thrown: nobody is awaiting a reply to a reply. */
    private function sendQuietly(McpTransport $transport, array $message): void
    {
        try {
            $transport->send($message);
        } catch (Throwable $error) {
            $this->emitError($error);
        }
    }

    private function handleNotification(string $method, mixed $params): void
    {
        if ($method === 'notifications/progress') {
            $this->handleProgress($params);
        } elseif ($method === 'notifications/cancelled') {
            $this->handleCancelled($params);
        } elseif ($method === 'notifications/subscriptions/acknowledged') {
            $id = Stateless::subscriptionIdOf($params);
            $subscription = JsonRpc::isId($id) ? ($this->subscriptions[$id] ?? null) : null;

            if ($subscription !== null) {
                $subscription['acknowledge'](Stateless::readSubscriptionFilter($params));
            }
        }

        foreach ($this->notificationListeners[$method] ?? [] as $listener) {
            try {
                $listener($params);
            } catch (Throwable $error) {
                $this->emitError($error);
            }
        }
    }

    private function handleProgress(mixed $params): void
    {
        if (!JsonRpc::isObject($params) || !JsonRpc::isId($params['progressToken'] ?? null) || !is_numeric($params['progress'] ?? null)) {
            return;
        }

        $requestId = $this->progressRequests[$params['progressToken']] ?? null;
        $entry = $requestId === null ? null : ($this->pending[$requestId] ?? null);

        if ($requestId === null || $entry === null) {
            return;
        }

        // Progress is a sign of life, so the clock starts again.
        $this->armTimeout($requestId);

        if ($entry['onProgress'] !== null) {
            try {
                ($entry['onProgress'])($params);
            } catch (Throwable $error) {
                $this->emitError($error);
            }
        }
    }

    /** Servers cancel requests they sent, and on the stateless revision end subscriptions this way. */
    private function handleCancelled(mixed $params): void
    {
        if (!JsonRpc::isObject($params) || !JsonRpc::isId($params['requestId'] ?? null)) {
            return;
        }

        ($this->incoming[$params['requestId']] ?? null)?->abort((string) ($params['reason'] ?? 'cancelled'));

        // PHP keys `"1"` as `1`, which is upstream's `normalizeOwnRequestId()` for this lookup.
        $subscription = $this->subscriptions[$params['requestId']] ?? null;

        if ($subscription !== null) {
            $subscription['end']();
        }
    }

    // ---- bookkeeping ----------------------------------------------------------------------------

    private function armTimeout(int|string $id): void
    {
        $entry = &$this->pending[$id];

        if ($entry['timer'] !== null) {
            Loop::get()->cancel($entry['timer']);
            $entry['timer'] = null;
        }

        $timeout = $entry['timeout'];

        if (!is_finite($timeout) || $timeout <= 0) {
            return;
        }

        $cancellable = $entry['cancellable'];
        $entry['timer'] = Loop::get()->delay($timeout, function () use ($id, $timeout, $cancellable): void {
            $this->cancelPending($id, new McpTimeoutError($timeout * 1000), $cancellable, 'Request timed out');
        });
    }

    private function cancelPending(int|string $id, Throwable $error, bool $notifyServer, ?string $reason = null): void
    {
        $entry = $this->pending[$id] ?? null;

        if ($entry === null) {
            return;
        }

        $this->removePending($id);
        $entry['deferred']->error($error);

        if ($notifyServer && $this->transport !== null) {
            $this->sendQuietly($this->transport, [
                'jsonrpc' => '2.0',
                'method' => 'notifications/cancelled',
                'params' => ['requestId' => $id, ...($reason !== null && $reason !== '' ? ['reason' => $reason] : [])],
            ]);
        }
    }

    private function removePending(int|string $id): void
    {
        $entry = $this->pending[$id] ?? null;

        if ($entry === null) {
            return;
        }

        unset($this->pending[$id]);

        if ($entry['timer'] !== null) {
            Loop::get()->cancel($entry['timer']);
        }

        if ($entry['progressToken'] !== null) {
            unset($this->progressRequests[$entry['progressToken']]);
        }

        if ($entry['abortListener'] !== null && $entry['signal'] !== null) {
            $entry['signal']->removeListener($entry['abortListener']);
        }

        $entry['sendController']->abort();
    }

    private function handleTransportClose(): void
    {
        $this->markClosed(new McpConnectionClosedError());
    }

    /** Idempotent: fails in-flight requests, aborts server requests being served, flips the state. */
    private function markClosed(Throwable $error): void
    {
        $wasClosed = $this->state === 'closed';
        $this->state = 'closed';

        foreach (array_keys($this->pending) as $id) {
            $entry = $this->pending[$id];
            $this->removePending($id);
            $entry['deferred']->error($error);
        }

        foreach ($this->incoming as $controller) {
            $controller->abort($error->getMessage());
        }

        $this->incoming = [];

        if ($wasClosed) {
            return;
        }

        foreach ($this->closeListeners as $listener) {
            try {
                $listener();
            } catch (Throwable $listenerError) {
                $this->emitError($listenerError);
            }
        }
    }

    private function emitError(mixed $error): void
    {
        $normalized = JsonRpc::toError($error);

        foreach ($this->errorListeners as $listener) {
            $listener($normalized);
        }
    }

    // ---- lists ----------------------------------------------------------------------------------

    /**
     * @param Closure(array<string, mixed>): bool $isItem
     * @return array{items: list<array<string, mixed>>, nextCursor?: string}
     */
    private function listPage(string $method, string $key, Closure $isItem, ?string $cursor, array $options): array
    {
        $value = $this->request($method, $cursor === null ? null : ['cursor' => $cursor], $options);

        return self::validateListPage($method, $key, $value, $isItem);
    }

    /**
     * @param Closure(array<string, mixed>): bool $isItem
     * @return list<array<string, mixed>>
     */
    private function listAll(string $method, string $key, Closure $isItem, array $options): array
    {
        $items = [];
        $cursors = [];
        $cursor = null;

        for ($page = 0; $page < self::MAX_LIST_PAGES; $page++) {
            $result = $this->listPage($method, $key, $isItem, $cursor, $options);
            $items = [...$items, ...$result['items']];

            if (!isset($result['nextCursor'])) {
                return $items;
            }

            if (isset($cursors[$result['nextCursor']])) {
                throw new RuntimeException("MCP {$method} returned duplicate cursor: {$result['nextCursor']}");
            }

            $cursors[$result['nextCursor']] = true;
            $cursor = $result['nextCursor'];
        }

        throw new RuntimeException('MCP ' . $method . ' exceeded ' . self::MAX_LIST_PAGES . ' pages');
    }

    // ---- validation -----------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function validateInitializeResult(mixed $value): array
    {
        if (!JsonRpc::isObject($value)
            || !is_string($value['protocolVersion'] ?? null)
            || !JsonRpc::isObject($value['capabilities'] ?? null)
            || !JsonRpc::isObject($value['serverInfo'] ?? null)
            || !is_string($value['serverInfo']['name'] ?? null)
            || !is_string($value['serverInfo']['version'] ?? null)
            || (array_key_exists('instructions', $value) && !is_string($value['instructions']))
        ) {
            throw new McpError(JsonRpc::INVALID_REQUEST, 'Invalid MCP initialize result');
        }

        return $value;
    }

    /**
     * @param Closure(array<string, mixed>): bool $isItem
     * @return array{items: list<array<string, mixed>>, nextCursor?: string}
     */
    private static function validateListPage(string $method, string $key, mixed $value, Closure $isItem): array
    {
        $items = JsonRpc::isObject($value) ? ($value[$key] ?? null) : null;

        if (!JsonRpc::isObject($value) || !is_array($items) || ($items !== [] && !array_is_list($items))) {
            throw new McpError(JsonRpc::INVALID_REQUEST, "Invalid MCP {$method} result");
        }

        foreach ($items as $item) {
            if (!JsonRpc::isObject($item) || !$isItem($item)) {
                throw new McpError(JsonRpc::INVALID_REQUEST, "Invalid entry in MCP {$method} result");
            }
        }

        if (array_key_exists('nextCursor', $value) && !is_string($value['nextCursor'])) {
            throw new McpError(JsonRpc::INVALID_REQUEST, "Invalid MCP {$method} cursor");
        }

        return ['items' => array_values($items), ...(isset($value['nextCursor']) ? ['nextCursor' => $value['nextCursor']] : [])];
    }

    /** @param array<string, mixed> $resource */
    private static function isResource(array $resource): bool
    {
        // `name` is required by the spec, but some servers omit it; the URI stands in.
        return is_string($resource['uri'] ?? null) && (!array_key_exists('name', $resource) || is_string($resource['name']));
    }

    /** @param array<string, mixed> $template */
    private static function isResourceTemplate(array $template): bool
    {
        return is_string($template['uriTemplate'] ?? null) && (!array_key_exists('name', $template) || is_string($template['name']));
    }

    /** @param array<string, mixed> $item */
    private static function toResource(array $item): array
    {
        return [...$item, 'name' => $item['name'] ?? $item['uri']];
    }

    /** @param array<string, mixed> $item */
    private static function toResourceTemplate(array $item): array
    {
        return [...$item, 'name' => $item['name'] ?? $item['uriTemplate']];
    }

    /** @param array{items: list<array<string, mixed>>, nextCursor?: string} $page */
    private static function pageCursor(array $page): array
    {
        return isset($page['nextCursor']) ? ['nextCursor' => $page['nextCursor']] : [];
    }

    /** @return array{contents: list<array<string, mixed>>} */
    private static function validateReadResourceResult(mixed $value): array
    {
        if (!JsonRpc::isObject($value) || !is_array($value['contents'] ?? null) || ($value['contents'] !== [] && !array_is_list($value['contents']))) {
            throw new McpError(JsonRpc::INVALID_REQUEST, 'Invalid MCP resources/read result');
        }

        foreach ($value['contents'] as $contents) {
            if (!JsonRpc::isObject($contents)
                || !is_string($contents['uri'] ?? null)
                || (!is_string($contents['text'] ?? null) && !is_string($contents['blob'] ?? null))
            ) {
                throw new McpError(JsonRpc::INVALID_REQUEST, 'Invalid contents in MCP resources/read result');
            }
        }

        return $value;
    }

    /**
     * `content` is required by the spec, but servers that only return `structuredContent` omit it
     * (the SDK defaults it too). `structuredContent` may be any JSON value — an array, `null`, a
     * primitive — as MCP 2026-07-28 allows (#10416).
     *
     * @return array<string, mixed>
     */
    private static function validateCallToolResult(mixed $value): array
    {
        if (!JsonRpc::isObject($value) || (array_key_exists('content', $value) && !is_array($value['content']))) {
            throw new McpError(JsonRpc::INVALID_REQUEST, 'Invalid MCP tools/call result');
        }

        return array_key_exists('content', $value) ? $value : [...$value, 'content' => []];
    }
}

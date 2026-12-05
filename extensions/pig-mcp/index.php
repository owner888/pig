<?php

declare(strict_types=1);

use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\Async\Loop;
use Pig\CodingAgent\Config;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\Events\BeforeAgentStartEvent;
use Pig\CodingAgent\Extensions\Events\McpServersChangeEvent;
use Pig\CodingAgent\Extensions\Events\SessionShutdownEvent;
use Pig\CodingAgent\Extensions\Events\SessionStartEvent;
use Pig\CodingAgent\Extensions\Events\ToolCallEvent;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\Results\BeforeAgentStartEventResult;
use Pig\CodingAgent\McpServers;
use Pig\CodingAgent\ProjectTrust;
use Pig\CodingAgent\Version;
use PigMcp\McpConfig;
use PigMcp\McpManagerView;
use PigMcp\McpOauth;
use PigMcp\McpResources;
use PigMcp\McpServerLog;
use PigMcp\McpServersSection;
use PigMcp\McpSignInCancelledError;
use PigMcp\McpTools;
use PigMcp\ServerConnection;
use PigMcp\ServerEntry;

// Class files beside the entry. Loading them twice, or beside another copy, is the loader's
// business — `DeclaredSymbols` — not this file's.
foreach (['ServerEntry', 'McpConfig', 'ServerConnection', 'McpTools', 'McpResources', 'McpManagerView', 'McpSignInCancelledError', 'McpOauth', 'McpServerLog', 'McpServersSection'] as $class) {
    require_once __DIR__ . "/{$class}.php";
}

/**
 * MCP servers — upstream's built-in `extensions/mcp`, the part that reads `mcp.json`, connects,
 * and turns each server's tools into `mcp__<server>__<tool>` tools the model can call.
 *
 * Connects when a session starts, in the background: the first prompt waits up to ten seconds
 * for the startup connections, and the tools of a server that takes longer arrive when it does.
 * Problems — config errors, servers that failed — are reported once after startup. `/mcp` prints
 * the state of every server; `/mcp reconnect <server>` reconnects one.
 *
 * Every call runs through pig's tool pipeline, so `tool_call` and `tool_result` hooks — the
 * permission gate among them — apply to MCP tools exactly as they apply to `bash`.
 *
 * Each tool is registered with its exposure (upstream's `registerTools()`): `direct` ones are
 * declared; `codemode` and `deferred` ones are registered with the tool exposure `deferred`
 * (`McpTools::toToolExposure()`) — not declared, callable from codemode scripts, and found by
 * `tool_search`, which declares the matches from the next call; `hidden` ones are unreachable.
 * Which of the two discovery tools a server needs is all that tells `codemode` and `deferred`
 * apart: the session start activates codemode for the one and `tool_search` for the other
 * (upstream's `ensureDiscoveryActive()`). A tool a resumed session's transcript declared is active
 * again once its server connects, as upstream's session restores it.
 *
 * Every prompt lists the servers with codemode or deferred tools in the `mcp_servers` prompt
 * section (`McpServersSection`), as they are when it starts.
 *
 * `/mcp` with a terminal opens the manager: a list of servers that redraws as they connect, and
 * per server the tools, reconnect, exposure and enable/disable — the last two written back to the
 * `mcp.json` the server came from. Without a terminal it prints the status.
 *
 * An HTTP server with no `Authorization` header uses OAuth: tokens in `~/.pig/agent/mcp-auth.json`,
 * refreshed by the connection, and `/mcp login [server]` (or the manager's Sign in) runs the browser
 * flow when a server answers 401 with nothing to refresh. `/mcp logout [server]` forgets them.
 *
 * A server that offers resources brings the three resource tools Codex and opencode use —
 * `list_mcp_resources`, `list_mcp_resource_templates`, `read_mcp_resource` — registered with the
 * widest exposure among the servers that have resources (`direct`, then `codemode`, then
 * `deferred`), hidden when none has any.
 *
 * What a server says with `notifications/message` goes to `~/.pig/agent/mcp.log`, rotated at 5MB.
 */
return static function (ExtensionApi $pig): void {
    $startupWait = 10.0;

    /** @var list<ServerEntry> */
    $entries = [];
    /** @var array<string, ServerConnection> by server name */
    $connections = [];
    /** @var list<string> */
    $configErrors = [];
    /** @var list<ServerEntry> the `mcp.json` servers, which take precedence over registered ones of the same name */
    $configuredEntries = [];
    /** @var list<string> registered servers `mcp.json` overrides, shown in `/mcp` */
    $overridden = [];
    /** @var array<string, string> registered server => its config as registered (JSON), to detect re-registrations */
    $registeredConfigs = [];
    /** @var \Pig\Async\Future|null the startup connections, for the first prompt to wait on */
    $pending = null;
    /** @var array<string, Deferred> server => completed once its startup connection settled, either way */
    $serverReady = [];
    $waitedForStartup = false;
    $generation = 0;
    /** The session's sign-ins: session shutdown aborts them, and a fresh one replaces it. */
    $signIns = new \Pig\Async\AbortController();
    $credentials = new McpOauth(McpOauth::defaultPath(Config::home()));
    $log = new McpServerLog(Config::home() . '/mcp.log');
    $openUrl = static function (string $url): void {
        if (getenv('PIG_TESTING') !== false || getenv('PHPUNIT') !== false) {
            return;
        }
        if (PHP_OS_FAMILY === 'Darwin') {
            \Pig\Tui\Process::run(['open', $url]);
        } elseif (PHP_OS_FAMILY === 'Linux') {
            \Pig\Tui\Process::run(['xdg-open', $url]);
        }
    };

    /** @var array<string, string> pig tool name => `<server>\0<tool>` it was assigned to */
    $toolOwners = [];
    /** @var array<string, list<string>> server => the pig tool names it currently offers */
    $serverTools = [];
    /** @var array<string, Closure(string): \Pig\CodingAgent\Extensions\ToolDefinition> last definitions, also for hiding withdrawn tools */
    $definitions = [];
    /** @var 'direct'|'codemode'|'deferred'|'hidden'|null the exposure the resource tools were last registered with */
    $resourceToolsExposure = null;
    /** Whether the user was told that non-direct tools cannot be reached — upstream's `warnedUnreachable`. */
    $warnedUnreachable = false;
    /** `mcp.json`'s `autoEnableCodemode`, read at each session start; upstream's default is true. */
    $autoEnableCodemode = true;
    /** The session's context, for the places that change what is reachable without one of their own. */
    $sessionCtx = null;

    /**
     * Upstream's `ensureDiscoveryActive()`: tools that are not declared are reached through the
     * codemode tool (scripts call them) or the tool_search tool (it declares them). Activate the
     * one the tools' exposure asks for — codemode for `codemode` unless `autoEnableCodemode` is
     * false, tool_search for `deferred` — from the config, so the tool is active before the servers
     * connect. "Only a tool of these names that declares `reachesTools` can reach MCP tools;
     * another extension's tool of the same name without it is never activated."
     */
    $ensureDiscoveryActive = static function () use ($pig, &$entries, &$autoEnableCodemode, &$warnedUnreachable, &$sessionCtx): void {
        if ($sessionCtx === null) {
            return;
        }

        $exposures = [];

        foreach ($entries as $entry) {
            if ($entry->isEnabled()) {
                $exposures += McpServersSection::configuredExposures($entry);
            }
        }

        $needsCodemode = isset($exposures['codemode']);
        $needsToolSearch = isset($exposures['deferred']);

        if (!$needsCodemode && !$needsToolSearch) {
            return;
        }

        $all = $pig->getAllTools();
        $reaching = static fn (string $name): bool => array_filter($all, static fn (array $tool): bool => $tool['name'] === $name && isset($tool['reachesTools'])) !== [];
        $hasCodemode = $reaching('codemode');
        $hasToolSearch = $reaching('tool_search');
        $active = $pig->getActiveTools();
        $activate = [];

        if ($needsCodemode && $hasCodemode && $autoEnableCodemode && !in_array('codemode', $active, true)) {
            $activate[] = 'codemode';
        }

        if ($needsToolSearch && $hasToolSearch && !in_array('tool_search', $active, true)) {
            $activate[] = 'tool_search';
        }

        if ($activate !== []) {
            $pig->setActiveTools([...$active, ...$activate]);
        }

        $reachable = [...$active, ...$activate];

        if (($hasCodemode && in_array('codemode', $reachable, true)) || ($hasToolSearch && in_array('tool_search', $reachable, true)) || $warnedUnreachable) {
            return;
        }

        $warnedUnreachable = true;
        $reason = $needsCodemode && $hasCodemode && !$autoEnableCodemode ? ' (autoEnableCodemode is false)' : '';
        $sessionCtx->ui->notify("MCP tools are only reachable from the codemode or tool_search tool, but neither is active{$reason}; they cannot be called.", 'warning');
    };

    $describeState = static function (ServerEntry $entry, ?ServerConnection $connection, bool $withError = true): string {
        if (!$entry->isEnabled()) {
            return 'disabled';
        }

        if ($connection === null) {
            return 'starting';
        }

        return match ($connection->state) {
            'needs-auth' => 'needs sign-in',
            'failed' => $withError ? 'failed: ' . strtok((string) ($connection->error ?? 'unknown error'), "\n") : 'failed',
            'connected' => sprintf('connected · %d tool%s', count($connection->tools), count($connection->tools) === 1 ? '' : 's')
                . ($connection->hasResources ? ' · resources' : ''),
            'connecting' => 'connecting…',
            default => $connection->state,
        };
    };

    /** Register a server's tools, replacing what it offered before; dropped tools go away. */
    /** Enabled, connected servers with resources whose exposure is not `hidden` — what the resource tools reach. */
    $resourceServers = static function () use (&$entries, &$connections): array {
        $out = [];

        foreach ($entries as $entry) {
            $connection = $connections[$entry->name] ?? null;

            if ($connection !== null && $connection->state === 'connected' && $connection->hasResources && $entry->isEnabled() && McpConfig::here($entry->exposure()) !== 'hidden') {
                $out[] = $connection;
            }
        }

        return $out;
    };

    $syncResourceTools = null;

    /**
     * Register the resource tools with the widest exposure of the servers they reach: `direct` when
     * one of them is direct, and so on; hidden when no server has resources. Upstream's
     * `syncResourceTools()`.
     */
    $syncResourceTools = static function () use ($pig, &$resourceToolsExposure, $resourceServers): void {
        $exposures = [];

        foreach ($resourceServers() as $connection) {
            $exposures[McpConfig::here($connection->entry->exposure())] = true;
        }

        $next = 'hidden';

        foreach (['direct', 'codemode', 'deferred'] as $candidate) {
            if (isset($exposures[$candidate])) {
                $next = $candidate;
                break;
            }
        }

        if ($next === $resourceToolsExposure || ($resourceToolsExposure === null && $next === 'hidden')) {
            return;
        }

        $wasDirect = $resourceToolsExposure === 'direct';
        $resourceToolsExposure = $next;

        foreach (McpResources::define($resourceServers, $next) as $tool) {
            $pig->registerTool($tool);
        }

        // An active tool stays active when its exposure changes, so the ones that were direct come off.
        if ($wasDirect) {
            $pig->setActiveTools(array_values(array_diff($pig->getActiveTools(), McpResources::NAMES)));
        }
    };

    // Upstream's `readableResources`: whether `read_mcp_resource` reaches the server's resources,
    // which a resource link in its results then names.
    $resourcesReadable = static function (string $server) use ($resourceServers): bool {
        foreach ($resourceServers() as $connection) {
            if ($connection->name() === $server) {
                return true;
            }
        }

        return false;
    };

    /**
     * Register a server's tools, replacing what it offered before — upstream's `registerTools()`:
     * each with its configured exposure (`McpTools::toToolExposure()`), so a `codemode` or
     * `deferred` one is registered but not declared, callable from scripts and found by
     * `tool_search`. Tools the server dropped are registered again as hidden, as in pi.
     */
    $registerTools = static function (ServerConnection $connection) use ($pig, &$connections, &$toolOwners, &$serverTools, &$definitions, &$syncResourceTools, $resourcesReadable): void {
        $server = $connection->name();
        if (($connections[$server] ?? null) !== $connection) {
            return; // a replaced connection cannot register tools for the new one
        }
        // Upstream's namespace: `mcp__<server>` with `-` as `_`, the server's own name an alias —
        // `describe_namespace("docs")` finds `mcp__docs`.
        $namespace = ['name' => \Pig\CodingAgent\McpServers::namespace($server), 'aliases' => [$server], 'description' => $connection->instructions];
        $current = [];
        // "Like Codex, all tools whose names sanitize to the same name get the hash suffix, so which
        // one would keep the plain name does not depend on the order of the list."
        $plain = array_count_values(array_map(
            static fn (string $toolName): string => McpTools::name($server, $toolName),
            array_values(array_unique(array_map(static fn (array $tool): string => (string) $tool['name'], $connection->tools))),
        ));

        foreach ($connection->tools as $tool) {
            $toolName = (string) $tool['name'];
            $owner = "{$server}\0{$toolName}";
            $exposure = McpConfig::here(McpConfig::toolExposure($connection->entry->config, $toolName));
            $name = McpTools::name($server, $toolName, static function (string $candidate) use (&$toolOwners, $owner, $current, $plain): bool {
                $existing = $toolOwners[$candidate] ?? null;

                return ($existing !== null && $existing !== $owner) || in_array($candidate, $current, true) || ($plain[$candidate] ?? 0) > 1;
            });
            $toolOwners[$name] = $owner;
            $current[] = $name;
            // A prepared call can outlive the connection that listed it. Resolve the current
            // one, and refuse disabled or withdrawn tools, as upstream's getClient does.
            $getConnection = static function () use (&$connections, $server, $toolName): ServerConnection {
                $current = $connections[$server] ?? null;
                if ($current === null || !$current->entry->isEnabled()) {
                    throw new \RuntimeException("MCP server \"{$server}\" is disabled.");
                }
                if (McpConfig::here(McpConfig::toolExposure($current->entry->config, $toolName)) === 'hidden'
                    || ($current->state === 'connected' && !in_array($toolName, array_column($current->tools, 'name'), true))) {
                    throw new \RuntimeException("MCP tool \"{$server}/{$toolName}\" is no longer available.");
                }

                return $current;
            };
            $definitions[$name] = static fn (string $exposure) => McpTools::define($server, $tool, $name, $getConnection, static fn (): bool => $resourcesReadable($server), $exposure, $namespace);
            $pig->registerTool($definitions[$name]($exposure));
        }

        foreach (array_diff($serverTools[$server] ?? [], $current) as $name) {
            $pig->registerTool($definitions[$name]('hidden'));
        }

        $serverTools[$server] = $current;
        $syncResourceTools();
    };

    $hideTools = static function (string $server) use ($pig, &$serverTools, &$definitions, &$syncResourceTools): void {
        foreach ($serverTools[$server] ?? [] as $name) {
            $pig->registerTool($definitions[$name]('hidden'));
        }

        $serverTools[$server] = [];
        $syncResourceTools();
    };

    /** One message for everything that needs the user after startup. */
    /**
     * Servers extensions registered with `$pig->registerMcpServer()`, except names `mcp.json`
     * defines (by tool namespace, where `-` and `_` read alike), which take precedence.
     *
     * @return array{servers: list<ServerEntry>, overridden: list<string>, configs: array<string, string>}
     */
    $registeredServers = static function () use ($pig, &$configuredEntries): array {
        $registered = [];
        $overriddenNames = [];
        $configs = [];

        foreach ($pig->getMcpServers() as $server) {
            $configured = null;

            foreach ($configuredEntries as $entry) {
                if (McpServers::namespace($entry->name) === McpServers::namespace($server->name)) {
                    $configured = $entry;
                    break;
                }
            }

            if ($configured !== null) {
                $overriddenNames[] = "\"{$server->name}\" registered by {$server->extensionPath} is overridden by \"{$configured->name}\" in {$configured->source}";
                continue;
            }

            $registered[] = new ServerEntry($server->name, $server->config, $server->extensionPath, 'extension');
            $configs[$server->name] = json_encode($server->config, JSON_THROW_ON_ERROR);
        }

        return ['servers' => $registered, 'overridden' => $overriddenNames, 'configs' => $configs];
    };

    $reportProblems = static function (ExtensionContext $ctx, array $only = []) use (&$entries, &$connections, &$configErrors, $describeState): void {
        $lines = $only === [] ? array_map(static fn (string $e): string => "config: {$e}", $configErrors) : [];

        foreach ($only === [] ? $entries : $only as $entry) {
            $connection = $connections[$entry->name] ?? null;

            if ($connection !== null && $connection->state === 'failed') {
                $lines[] = "{$entry->name}: " . $describeState($entry, $connection);
            } elseif ($connection !== null && $connection->state === 'needs-auth') {
                $lines[] = "{$entry->name}: needs sign-in, run /mcp login {$entry->name}";
            }
        }

        if ($lines === []) {
            return;
        }

        $ctx->ui->notify("MCP servers need attention:\n" . implode("\n", array_map(static fn (string $l): string => "  {$l}", $lines)) . "\nRun /mcp to see.", 'warning');
    };

    /** @var array<int, \Closure(): void> who to tell when a server's state changes — the manager's menus */
    $watchers = [];
    $emitChange = static function () use (&$watchers): void {
        foreach ($watchers as $watcher) {
            $watcher();
        }
    };
    /** @return \Closure(): void that stops the watching */
    $subscribe = static function (\Closure $watcher) use (&$watchers): Closure {
        static $next = 0;
        $id = $next++;
        $watchers[$id] = $watcher;

        return static function () use (&$watchers, $id): void {
            unset($watchers[$id]);
        };
    };

    $createConnection = static function (ServerEntry $entry) use (&$connections, &$sessionCtx, $registerTools, $emitChange, $credentials, $log): ServerConnection {
        $connection = new ServerConnection(
            $entry,
            $sessionCtx->cwd,
            Version::current(),
            onTools: $registerTools,
            onChange: static fn () => $emitChange(),
            credentials: $credentials,
            log: $log,
        );
        $connections[$entry->name] = $connection;

        return $connection;
    };

    /**
     * Write a change to the file the server came from, and to the entry in hand. A server an
     * extension registered has no file: the change applies to this session, as upstream has it.
     */
    $saveConfig = static function (ServerEntry $entry, array $patch): ?string {
        try {
            if ($entry->scope !== 'extension') {
                McpConfig::update($entry->source, $entry->name, $patch);
            }
        } catch (\Throwable $error) {
            return "Could not update {$entry->source}: {$error->getMessage()}";
        }

        foreach ($patch as $key => $value) {
            $entry->config[$key] = $value;
        }

        return null;
    };

    $setEnabled = static function (ServerEntry $entry, bool $enabled) use ($saveConfig, &$connections, $hideTools, $createConnection, $emitChange): ?string {
        $failed = $saveConfig($entry, ['enabled' => $enabled]);

        if ($failed !== null) {
            return $failed;
        }

        if (!$enabled) {
            $connection = $connections[$entry->name] ?? null;
            unset($connections[$entry->name]);
            $hideTools($entry->name);
            $emitChange();

            try {
                $connection?->close();
            } catch (\Throwable) {
                // Disabled is disabled, however the connection went.
            }

            return null;
        }

        $connection = $createConnection($entry);

        try {
            $connection->client();
        } catch (\Throwable) {
            // The failure is the connection's state.
        }

        return null;
    };

    $setExposure = static function (ServerEntry $entry, string $exposure) use ($pig, $saveConfig, &$connections, &$serverTools, $registerTools, &$syncResourceTools, $emitChange): ?string {
        $failed = $saveConfig($entry, ['exposure' => $exposure]);

        if ($failed !== null) {
            return $failed;
        }

        $connection = $connections[$entry->name] ?? null;

        if ($connection?->state === 'connected') {
            $registerTools($connection);
        }

        $syncResourceTools();

        // Upstream's: "Tools no longer exposed directly leave the declared set; direct tools are
        // activated on registration."
        $indirect = array_column(array_filter($pig->getAllTools(), static fn (array $tool): bool => $tool['exposure'] !== 'direct'), 'name');
        $tools = $serverTools[$entry->name] ?? [];
        $pig->setActiveTools(array_values(array_filter($pig->getActiveTools(), static fn (string $name): bool => !in_array($name, $tools, true) || !in_array($name, $indirect, true))));
        $emitChange();

        return null;
    };

    $formatStatus = static function () use ($pig, &$entries, &$connections, &$configErrors, &$overridden, &$serverTools, $describeState): string {
        if ($entries === [] && $configErrors === [] && $overridden === []) {
            return 'No MCP servers configured. Add them to ' . Config::home() . '/mcp.json or .pig/mcp.json.';
        }

        $lines = [];

        foreach ($entries as $entry) {
            $connection = $connections[$entry->name] ?? null;
            $exposure = McpConfig::here($entry->exposure());

            if ($connection?->state === 'needs-auth') {
                $lines[] = "{$entry->name}: needs sign-in, run /mcp login {$entry->name} ({$exposure})";
                continue;
            }

            $state = !$entry->isEnabled()
                ? 'disabled'
                : ($connection?->state === 'disconnected' ? 'disconnected, reconnects on next call' : ($connection?->state ?? 'starting'));
            $tools = $connection?->state === 'connected' ? ', ' . count($connection->tools) . ' tools' : '';

            if ($connection?->state === 'connected' && $exposure === 'deferred') {
                $hidden = count(array_diff($serverTools[$entry->name] ?? [], $pig->getActiveTools()));
                $tools .= " ({$hidden} waiting for tool_search)";
            }
            $error = $connection !== null && $connection->error !== null && $connection->state !== 'connected'
                ? "\n    " . str_replace("\n", "\n    ", $connection->error)
                : '';
            $lines[] = "{$entry->name}: {$state}{$tools} ({$exposure}){$error}";
        }

        foreach ($configErrors as $error) {
            $lines[] = "config error: {$error}";
        }

        foreach ($overridden as $note) {
            $lines[] = $note;
        }

        return implode("\n", $lines);
    };

    $pig->on('session_start', static function (SessionStartEvent $event, ExtensionContext $ctx) use (
        $pig,
        &$entries,
        &$connections,
        &$configErrors,
        &$configuredEntries,
        &$overridden,
        &$registeredConfigs,
        &$pending,
        &$serverReady,
        &$waitedForStartup,
        &$generation,
        &$warnedUnreachable,
        &$autoEnableCodemode,
        &$sessionCtx,
        $ensureDiscoveryActive,
        $createConnection,
        $registeredServers,
        $reportProblems,
    ): void {
        $trusted = ProjectTrust::hasResources($ctx->cwd) ? (ProjectTrust::decision($ctx->cwd) ?? false) : true;
        $loaded = McpConfig::load(Config::home(), $ctx->cwd, $trusted);
        $configuredEntries = $loaded->servers;
        $registered = $registeredServers();
        $overridden = $registered['overridden'];
        $registeredConfigs = $registered['configs'];
        $entries = [...$loaded->servers, ...$registered['servers']];
        $configErrors = $loaded->errors;
        $autoEnableCodemode = $loaded->autoEnableCodemode ?? true;
        $warnedUnreachable = false;
        $sessionCtx = $ctx;
        $waitedForStartup = false;
        $current = ++$generation;

        $enabled = array_values(array_filter($entries, static fn (ServerEntry $e): bool => $e->isEnabled()));

        if ($enabled === []) {
            $reportProblems($ctx);

            return;
        }

        // Upstream: "Codemode or tool_search is activated from the config: the first prompt does
        // not wait for servers whose tools are not declared to the model."
        $ensureDiscoveryActive();

        // Upstream's `server.ready`, one per server and made before anything connects, so a call that
        // arrives first still finds something to wait on.
        $serverReady = [];

        foreach ($enabled as $entry) {
            $serverReady[$entry->name] = new Deferred();
        }

        $ready = $serverReady;

        // In the background, so the first frame is drawn before anything connects.
        $pending = Async::spawn(static function () use ($enabled, $createConnection, &$generation, $current, $ctx, $reportProblems, $ready): void {
            if ($current !== $generation) {
                return;
            }
            $started = array_map($createConnection, $enabled);
            $waits = [];

            foreach ($started as $connection) {
                $waits[] = Async::spawn(static function () use ($connection, $ready): void {
                    try {
                        $connection->client();
                    } catch (\Throwable) {
                        // The failure is the connection's state, reported below.
                    } finally {
                        $settled = $ready[$connection->name()] ?? null;

                        if ($settled !== null && !$settled->isComplete()) {
                            $settled->complete(true);
                        }
                    }
                });
            }

            foreach ($waits as $wait) {
                $wait->await();
            }

            if ($current !== $generation) {
                return;
            }

            $reportProblems($ctx);
        });
    });

    // Upstream's `waitForDirectServers()`: the first prompt waits for the servers whose tools are
    // declared to the model, so they are on it, but not indefinitely: a slow or hanging server must
    // not hold up the prompt. A codemode or tool_search server is waited for by the call that reaches
    // it (`tool_call` below).
    $waitForStartup = static function (ExtensionContext $ctx) use (&$pending, &$serverReady, &$entries, &$waitedForStartup, $startupWait): void {
        if ($pending === null || $waitedForStartup) {
            return;
        }

        $waitedForStartup = true;
        $direct = [];

        foreach ($entries as $entry) {
            if ($entry->isEnabled() && McpServersSection::hasDirectTools($entry) && isset($serverReady[$entry->name])) {
                $direct[] = $serverReady[$entry->name];
            }
        }

        $settled = static fn (): bool => array_filter($direct, static fn (Deferred $ready): bool => !$ready->isComplete()) === [];

        if ($direct === [] || $settled()) {
            return;
        }

        $deadline = microtime(true) + $startupWait;

        while (!$settled() && microtime(true) < $deadline) {
            Async::delay(0.05);
        }

        if (!$settled()) {
            $ctx->ui->notify('MCP servers are still connecting; their tools become available once connected.', 'info');
        }
    };

    // "A tool that reaches other tools (`reachesTools`) waits for the servers it may reach, so their
    // tools are registered before it runs: a codemode script for the servers it names, or for every
    // server when it searches or enumerates tools, and tool_search for every server. The resource
    // tools reach every server, so they wait for all of them. Direct MCP calls wait only for their
    // own server."
    $pig->on('tool_call', static function (ToolCallEvent $event, ExtensionContext $ctx) use ($pig, &$serverReady, &$entries, &$toolOwners): mixed {
        $connecting = [];

        foreach ($entries as $entry) {
            $ready = $serverReady[$entry->name] ?? null;

            if ($entry->isEnabled() && $ready !== null && !$ready->isComplete()) {
                $connecting[$entry->name] = $ready;
            }
        }

        if ($connecting === []) {
            return null;
        }

        $tool = null;

        foreach ($pig->getAllTools() as $candidate) {
            if ($candidate['name'] === $event->toolName) {
                $tool = $candidate;

                break;
            }
        }

        if ($tool === null) {
            return null;
        }

        $reach = isset($tool['reachesTools']) ? ($tool['reachesTools'])($event->input) : null;

        if ($reach !== null) {
            $waiting = array_filter($connecting, static fn (string $server): bool => McpServers::reachesServer($reach, $server), ARRAY_FILTER_USE_KEY);
        } elseif (in_array($event->toolName, McpResources::NAMES, true)) {
            $waiting = $connecting;
        } else {
            $owner = explode("\0", $toolOwners[$event->toolName] ?? '', 2)[0];
            $waiting = array_intersect_key($connecting, [$owner => true]);
        }

        while (array_filter($waiting, static fn (Deferred $ready): bool => !$ready->isComplete()) !== [] && $ctx->signal?->aborted() !== true) {
            Async::delay(0.05);
        }

        return null;
    });

    // "Every prompt lists the servers in the `mcp_servers` section as they are when it starts. Pi
    // appends the section to the conversation when it changed, for example after a server connected."
    $pig->on('before_agent_start', static function (BeforeAgentStartEvent $event, ExtensionContext $ctx) use (&$entries, &$connections, $waitForStartup): ?BeforeAgentStartEventResult {
        $waitForStartup($ctx);
        $section = McpServersSection::render(array_map(
            static fn (ServerEntry $entry): array => ['entry' => $entry, 'instructions' => $connections[$entry->name]?->instructions ?? null],
            $entries,
        ));

        if ($section !== null) {
            $event->systemPromptOptions->sections[McpServersSection::NAME] = $section;
        } else {
            unset($event->systemPromptOptions->sections[McpServersSection::NAME]);
        }

        return null;
    });

    // Servers registered or unregistered during the session connect or disconnect right away.
    $pig->on('mcp_servers_change', static function (McpServersChangeEvent $event, ExtensionContext $ctx) use (
        &$entries,
        &$connections,
        &$overridden,
        &$registeredConfigs,
        &$generation,
        &$sessionCtx,
        $registeredServers,
        $createConnection,
        $hideTools,
        $emitChange,
        $reportProblems,
        $ensureDiscoveryActive,
    ): void {
        if ($sessionCtx === null) {
            return; // session_start reads registrations made before it
        }
        $registered = $registeredServers();
        $overridden = $registered['overridden'];
        $next = $registered['configs'];

        // Unregistered servers and re-registered ones with a new config are dropped; the latter
        // come back below.
        $removed = array_values(array_filter(
            $entries,
            static fn (ServerEntry $e): bool => $e->scope === 'extension' && ($next[$e->name] ?? null) !== ($registeredConfigs[$e->name] ?? null),
        ));
        $removedNames = array_map(static fn (ServerEntry $e): string => $e->name, $removed);
        $entries = array_values(array_filter($entries, static fn (ServerEntry $e): bool => !in_array($e->name, $removedNames, true)));
        $registeredConfigs = $next;

        foreach ($removed as $entry) {
            $hideTools($entry->name);
            $connection = $connections[$entry->name] ?? null;
            unset($connections[$entry->name]);

            try {
                $connection?->close();
            } catch (\Throwable) {
                // Gone is gone, however the connection went.
            }
        }

        $have = array_map(static fn (ServerEntry $e): string => $e->name, $entries);
        $added = array_values(array_filter($registered['servers'], static fn (ServerEntry $e): bool => !in_array($e->name, $have, true)));
        $entries = [...$entries, ...$added];
        $emitChange();
        $ensureDiscoveryActive();

        $connecting = array_values(array_filter($added, static fn (ServerEntry $e): bool => $e->isEnabled()));

        if ($connecting === []) {
            return;
        }

        $current = $generation;
        $started = array_map($createConnection, $connecting);
        $waits = [];

        foreach ($started as $connection) {
            $waits[] = Async::spawn(static function () use ($connection): void {
                try {
                    $connection->client();
                } catch (\Throwable) {
                    // The failure is the connection's state, reported below.
                }
            });
        }

        foreach ($waits as $wait) {
            $wait->await();
        }

        if ($current !== $generation) {
            return;
        }

        $reportProblems($ctx, $connecting);
    });

    $pig->on('session_shutdown', static function (SessionShutdownEvent $event, ExtensionContext $ctx) use (&$connections, &$entries, &$configuredEntries, &$overridden, &$registeredConfigs, &$generation, &$serverTools, $hideTools, &$signIns, &$sessionCtx): void {
        $generation++;
        $sessionCtx = null;
        // A sign-in still running belongs to the session that is ending (upstream #10565).
        $signIns->abort('session shutdown');
        $signIns = new \Pig\Async\AbortController();
        $configuredEntries = [];
        $overridden = [];
        $registeredConfigs = [];

        // Every server's tools come off first.
        foreach (array_keys($serverTools) as $server) {
            $hideTools($server);
        }

        $closing = $connections;
        $connections = [];
        $entries = [];

        foreach ($closing as $connection) {
            try {
                $connection->close();
            } catch (\Throwable) {
                // Shutting down; nothing to say it to.
            }
        }
    });

    // ---- signing in -----------------------------------------------------------------------------

    /**
     * Sign in to a server and reconnect. Answers a message when it did not work (null when it did),
     * so a menu can show it beside the server.
     *
     * `$cancel` aborts it from the caller (escape on a status screen); session shutdown aborts every
     * sign-in still running (upstream #10565).
     *
     * @param array{showAuthorizationUrl: \Closure, promptForRedirectUrl: \Closure} $prompt
     */
    $signIn = static function (ServerEntry $entry, array $prompt, ?\Pig\Async\AbortSignal $cancel = null) use (&$connections, $credentials, $emitChange, &$signIns): ?string {
        $connection = $connections[$entry->name] ?? null;
        $url = $connection?->oauthUrl();

        if ($connection === null || $url === null) {
            return "MCP server \"{$entry->name}\" does not use OAuth. Only HTTP servers without an Authorization header do.";
        }

        // One signal for this sign-in, aborted by the session's or by the caller's.
        $controller = new \Pig\Async\AbortController();
        $session = $signIns->signal;
        $listeners = [[$session, $session->onAbort(static fn () => $controller->abort('session shutdown'))]];

        if ($cancel !== null) {
            $listeners[] = [$cancel, $cancel->onAbort(static fn () => $controller->abort('sign-in cancelled'))];
        }

        try {
            $credentials->signIn($entry->name, $url, $connection->oauthSettings(), $connection->challenge, $prompt, signal: $controller->signal);
        } catch (McpSignInCancelledError) {
            return 'Sign-in cancelled.';
        } catch (\Throwable $error) {
            return "Sign-in to MCP server \"{$entry->name}\" failed: {$error->getMessage()}";
        } finally {
            foreach ($listeners as [$signal, $id]) {
                $signal->removeListener($id);
            }
        }

        // The session ended while the sign-in finished: its connection is closed and gone.
        if ($session->aborted()) {
            return 'Sign-in cancelled.';
        }

        $connection->challenge = null;

        try {
            $connection->reconnect();
        } catch (\Throwable $error) {
            return "Signed in, but {$error->getMessage()}";
        }

        $emitChange();

        return null;
    };

    $signOut = static function (ServerEntry $entry) use (&$connections, $credentials, $hideTools, $createConnection, $emitChange): ?string {
        $connection = $connections[$entry->name] ?? null;
        $url = $connection?->oauthUrl();

        if ($connection === null || $url === null) {
            return "MCP server \"{$entry->name}\" does not use OAuth.";
        }

        $removed = $credentials->remove($entry->name, $url);
        // Without its tokens the server is where it was before anybody signed in: reconnecting
        // shows `needs-auth` and takes its tools off the model.
        $hideTools($entry->name);

        try {
            $connection->close();
        } catch (\Throwable) {
            // Gone is what was wanted.
        }

        $fresh = $createConnection($entry);

        try {
            $fresh->client();
        } catch (\Throwable) {
            // The state says what happened.
        }

        $emitChange();

        return $removed ? null : "No stored credentials for MCP server \"{$entry->name}\".";
    };

    /** The sign-in with the plain dialogs — `/mcp login` outside the manager. */
    $loginCommand = static function (ServerEntry $entry, ExtensionContext $ctx) use ($signIn, $openUrl, &$connections, $ensureDiscoveryActive): void {
        $name = $entry->name;

        if (!$ctx->hasUi) {
            $ctx->ui->notify("Signing in to MCP server \"{$name}\" requires interactive mode. Run: pig mcp login {$name}", 'error');

            return;
        }

        $failure = $signIn($entry, [
            'showAuthorizationUrl' => static function (string $url) use ($ctx, $name, $openUrl): void {
                $ctx->ui->notify("Sign in to MCP server \"{$name}\" in your browser:\n{$url}", 'info');
                $openUrl($url);
            },
            'promptForRedirectUrl' => static fn (\Pig\Async\AbortSignal $signal): ?string => $ctx->ui->input(
                "Waiting for sign-in to \"{$name}\". If the browser cannot reach this machine, paste the URL it was redirected to.",
                'http://127.0.0.1:.../callback?code=...',
                ['signal' => $signal],
            ),
        ]);

        if ($failure !== null) {
            $ctx->ui->notify($failure, $failure === 'Sign-in cancelled.' ? 'info' : 'error');

            return;
        }

        $ensureDiscoveryActive();
        $ctx->ui->notify("Signed in to MCP server \"{$name}\" (" . count($connections[$name]?->tools ?? []) . ' tools).', 'info');
    };

    // ---- the manager (`/mcp` in the terminal) ------------------------------------------------

    $exposureDescriptions = [
        'codemode' => 'called from codemode scripts, which find them with search_tools()',
        'deferred' => 'not declared until tool_search loads them, then called directly; no codemode needed',
        'direct' => 'declared to the model like built-in tools',
    ];

    $findEntry = static function (string $name) use (&$entries): ?ServerEntry {
        foreach ($entries as $entry) {
            if ($entry->name === $name) {
                return $entry;
            }
        }

        return null;
    };

    /** Servers that need the user first. */
    $attentionRank = static function (ServerEntry $entry, ?ServerConnection $connection): int {
        if (!$entry->isEnabled()) {
            return 5;
        }

        return match ($connection?->state) {
            'needs-auth' => 0,
            'failed' => 1,
            'disconnected' => 2,
            'connected' => 4,
            default => 3,
        };
    };

    /** @var array<string, string> a message about the last action on a server, shown in its menu */
    $messages = [];

    $serversMenu = static function () use (&$entries, &$connections, &$configErrors, $describeState, $attentionRank): array {
        $sorted = $entries;
        usort($sorted, static fn (ServerEntry $a, ServerEntry $b): int =>
            $attentionRank($a, $connections[$a->name] ?? null) <=> $attentionRank($b, $connections[$b->name] ?? null)
            ?: strcmp($a->name, $b->name));

        $items = [];

        foreach ($sorted as $entry) {
            $items[] = new \Pig\Tui\Components\SelectItem(
                $entry->name,
                $entry->name,
                $describeState($entry, $connections[$entry->name] ?? null) . ' · ' . McpConfig::here($entry->exposure()) . ' · ' . $entry->scope,
            );
        }

        $notices = array_map(static fn (string $e): string => "config: {$e}", $configErrors);

        return [
            'title' => 'MCP servers',
            'error' => $notices === [] ? null : implode("\n", $notices),
            'items' => $items,
            'empty' => 'No MCP servers configured. Add them to ' . Config::home() . '/mcp.json or .pig/mcp.json.',
            'confirmLabel' => 'manage',
            'cancelLabel' => 'close',
        ];
    };

    $serverMenu = static function (string $name) use ($findEntry, &$connections, &$messages, $describeState): array {
        $entry = $findEntry($name);

        if ($entry === null) {
            return ['title' => $name, 'items' => [], 'empty' => 'This server is no longer configured.', 'confirmLabel' => '', 'cancelLabel' => 'back'];
        }

        $connection = $connections[$name] ?? null;
        $saved = $entry->scope === 'extension'
            ? "applies to this session; the server is registered by {$entry->source}"
            : "saved to the {$entry->scope} mcp.json";
        $items = [];
        $item = static fn (string $value, string $label, ?string $description = null) => new \Pig\Tui\Components\SelectItem($value, $label, $description);

        if (!$entry->isEnabled()) {
            $items[] = $item('enable', 'Enable', $saved);
        } else {
            $state = $connection?->state;

            if ($state === 'needs-auth') {
                $items[] = $item('signin', 'Sign in', 'opens the browser');
            }

            if ($state === 'connected' && $connection !== null) {
                $items[] = $item('tools', 'Tools', count($connection->tools) . ' offered');
            }

            if (in_array($state, ['failed', 'disconnected', 'connected', 'needs-auth'], true)) {
                $items[] = $item('reconnect', 'Reconnect');
            }

            if ($state === 'connected' && $connection?->oauthUrl() !== null) {
                $items[] = $item('signout', 'Sign out', 'deletes the stored credentials');
            }

            $items[] = $item('exposure', 'Exposure', McpConfig::here($entry->exposure()));
            $items[] = $item('disable', 'Disable', $saved);
        }

        $details = [$entry->describeTransport(), "{$entry->scope}: {$entry->source}", 'State: ' . $describeState($entry, $connection, false)];
        $error = array_filter([$messages[$name] ?? null, $connection?->state === 'connected' ? null : $connection?->error], static fn (?string $l): bool => $l !== null);

        return [
            'title' => "MCP server {$name}",
            'details' => implode("\n", $details),
            'error' => $error === [] ? null : implode("\n", $error),
            'items' => $items,
            'selected' => $items[0]?->value,
            'confirmLabel' => 'select',
            'cancelLabel' => 'back',
        ];
    };

    $showTools = static function (McpManagerView $ui, ServerEntry $entry) use (&$connections, $exposureDescriptions): void {
        $exposure = McpConfig::here($entry->exposure());
        $overridden = ($entry->config['toolExposure'] ?? []) !== [];
        $ui->menu(static function () use ($entry, &$connections, $exposure, $overridden, $exposureDescriptions): array {
            $items = [];

            foreach ($connections[$entry->name]?->tools ?? [] as $tool) {
                $toolExposure = McpConfig::here(McpConfig::toolExposure($entry->config, (string) $tool['name']));
                $description = trim((string) strtok((string) ($tool['description'] ?? ''), "\n"));
                $items[] = new \Pig\Tui\Components\SelectItem((string) $tool['name'], (string) $tool['name'], $toolExposure === $exposure ? ($description === '' ? null : $description) : "[{$toolExposure}] {$description}");
            }

            return [
                'title' => "Tools of {$entry->name}",
                'details' => "Exposure {$exposure}: " . ($exposure === 'hidden' ? 'unreachable' : $exposureDescriptions[$exposure]) . ($overridden ? "\nSome tools override it with toolExposure." : ''),
                'items' => $items,
                'empty' => 'The server offers no tools.',
                'confirmLabel' => 'back',
                'cancelLabel' => 'back',
            ];
        });
    };

    $chooseExposure = static function (McpManagerView $ui, ServerEntry $entry) use ($exposureDescriptions, $setExposure): ?string {
        $current = $entry->exposure();
        $choice = $ui->menu(static function () use ($entry, $current, $exposureDescriptions): array {
            $items = [];

            foreach ($exposureDescriptions as $exposure => $description) {
                $items[] = new \Pig\Tui\Components\SelectItem($exposure, ($exposure === $current ? '✓ ' : '  ') . $exposure, $description);
            }

            return [
                'title' => "Exposure of {$entry->name}",
                'details' => "Saved to {$entry->source}.",
                'items' => $items,
                'selected' => $current,
                'confirmLabel' => 'save',
                'cancelLabel' => 'back',
            ];
        });

        if ($choice === null || $choice === $current) {
            return null;
        }

        return $setExposure($entry, $choice);
    };

    $runAction = static function (McpManagerView $ui, ServerEntry $entry, string $action) use (&$connections, &$messages, $showTools, $chooseExposure, $setEnabled, $emitChange, $signIn, $signOut, $openUrl, $ensureDiscoveryActive): void {
        $name = $entry->name;
        $message = null;

        switch ($action) {
            case 'signin':
                $title = "Sign in to {$name}";
                $authorizationUrl = '';
                // Escape cancels the sign-in at every step, not only at the redirect URL box.
                $cancel = new \Pig\Async\AbortController();
                $onCancel = static fn () => $cancel->abort('sign-in cancelled');
                $ui->status($title, 'Contacting the authorization server…', $onCancel);
                $message = $signIn($entry, [
                    'showAuthorizationUrl' => static function (string $url) use (&$authorizationUrl, $openUrl): void {
                        $authorizationUrl = $url;
                        $openUrl($url);
                    },
                    'promptForRedirectUrl' => static function (\Pig\Async\AbortSignal $signal) use ($ui, $title, &$authorizationUrl, $onCancel): ?string {
                        $value = $ui->redirectUrl($title, $authorizationUrl, $signal);
                        $ui->status($title, 'Connecting…', $onCancel);

                        return $value;
                    },
                ], $cancel->signal);
                break;
            case 'signout':
                $message = $signOut($entry);
                break;
            case 'reconnect':
                $ui->status("MCP server {$name}", 'Reconnecting…');

                try {
                    $connections[$name]?->reconnect();
                } catch (\Throwable) {
                    // A failure shows as the connection's state and error.
                }

                break;
            case 'tools':
                $showTools($ui, $entry);
                break;
            case 'exposure':
                $message = $chooseExposure($ui, $entry);
                break;
            case 'enable':
            case 'disable':
                $ui->status("MCP server {$name}", $action === 'enable' ? 'Connecting…' : 'Disconnecting…');
                $message = $setEnabled($entry, $action === 'enable');
                break;
        }

        if ($message === null) {
            unset($messages[$name]);
        } else {
            $messages[$name] = $message;
        }

        $ensureDiscoveryActive();
        $emitChange();
    };

    $manage = static function (McpManagerView $ui) use ($serversMenu, $serverMenu, $findEntry, $runAction, $subscribe): void {
        while (true) {
            $name = $ui->menu($serversMenu, $subscribe);

            if ($name === null) {
                return;
            }

            while (true) {
                $action = $ui->menu(static fn (): array => $serverMenu($name), $subscribe);
                $entry = $findEntry($name);

                if ($action === null || $entry === null) {
                    break;
                }

                $runAction($ui, $entry, $action);
            }
        }
    };

    $pig->registerCommand('mcp', ['handler' => static function (string $args, ExtensionContext $ctx) use (&$entries, &$connections, $formatStatus, $describeState, $manage, $loginCommand, $signOut, $ensureDiscoveryActive): void {
            $parts = preg_split('/\s+/', trim($args), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $action = $parts[0] ?? null;
            $name = $parts[1] ?? null;

            if ($action === null) {
                if (!$ctx->hasUi) {
                    $ctx->ui->notify($formatStatus(), 'info');

                    return;
                }

                $ctx->ui->custom(static function (\Pig\Tui\TUI $tui, \Pig\CodingAgent\Theme\Theme $theme, \Pig\Tui\KeybindingsManager $keybindings, \Closure $done) use ($manage, $ctx): McpManagerView {
                    $view = new McpManagerView($tui);

                    Async::spawn(static function () use ($manage, $view, $done, $ctx): void {
                        try {
                            $manage($view);
                        } catch (\Throwable $error) {
                            $ctx->ui->notify($error->getMessage(), 'error');
                        }

                        $done();
                    });

                    return $view;
                });

                return;
            }

            if (!in_array($action, ['reconnect', 'login', 'logout'], true) || count($parts) > 2) {
                $ctx->ui->notify('Usage: /mcp, /mcp login [server], /mcp logout [server], /mcp reconnect [server]', 'warning');

                return;
            }

            $usesOauth = static fn (ServerEntry $e): bool => ($connections[$e->name] ?? null)?->oauthUrl() !== null;
            $eligible = $action === 'reconnect'
                ? static fn (ServerEntry $e): bool => isset($connections[$e->name])
                : $usesOauth;

            if ($action !== 'reconnect') {
                $candidates = array_values(array_filter($entries, static fn (ServerEntry $e): bool => $eligible($e) && ($name === null || $e->name === $name)));

                if ($name !== null && $candidates === []) {
                    $known = in_array($name, array_map(static fn (ServerEntry $e): string => $e->name, $entries), true);
                    $ctx->ui->notify($known
                        ? 'No enabled MCP server uses OAuth. Only HTTP servers without an Authorization header do.'
                        : "No MCP server named \"{$name}\".", 'error');

                    return;
                }

                if ($candidates === []) {
                    $ctx->ui->notify('No enabled MCP server uses OAuth. Only HTTP servers without an Authorization header do.', 'info');

                    return;
                }

                if ($name === null && count($candidates) > 1) {
                    // The one waiting for a sign-in is the one meant, when there is exactly one.
                    $waiting = array_values(array_filter($candidates, static fn (ServerEntry $e): bool => ($connections[$e->name] ?? null)?->state === 'needs-auth'));

                    if (count($waiting) === 1) {
                        $candidates = $waiting;
                    } else {
                        $picked = $ctx->ui->select('MCP server', array_map(static fn (ServerEntry $e): string => $e->name, $candidates));
                        $candidates = array_values(array_filter($candidates, static fn (ServerEntry $e): bool => $e->name === $picked));
                    }
                }

                if ($candidates === []) {
                    return;
                }

                if ($action === 'login') {
                    $loginCommand($candidates[0], $ctx);
                } else {
                    $failure = $signOut($candidates[0]);
                    $ctx->ui->notify($failure ?? "Signed out of MCP server \"{$candidates[0]->name}\".", $failure === null ? 'info' : 'warning');
                }

                return;
            }

            $candidates = array_values(array_filter($entries, static fn (ServerEntry $e): bool => isset($connections[$e->name]) && ($name === null || $e->name === $name)));

            if ($name !== null && $candidates === []) {
                $ctx->ui->notify(isset($connections[$name]) || in_array($name, array_map(static fn (ServerEntry $e): string => $e->name, $entries), true)
                    ? "MCP server \"{$name}\" is disabled."
                    : "No MCP server named \"{$name}\".", 'error');

                return;
            }

            if ($name === null) {
                if (count($candidates) !== 1) {
                    $picked = $ctx->ui->select('MCP server', array_map(static fn (ServerEntry $e): string => $e->name, $candidates));
                    $candidates = array_values(array_filter($candidates, static fn (ServerEntry $e): bool => $e->name === $picked));
                }

                if ($candidates === []) {
                    return;
                }
            }

            $entry = $candidates[0];
            $connection = $connections[$entry->name];

            try {
                $connection->reconnect();
                $ensureDiscoveryActive();
                $ctx->ui->notify("Reconnected to MCP server \"{$entry->name}\" (" . $describeState($entry, $connection) . ').', 'info');
            } catch (\Throwable $error) {
                $ctx->ui->notify($error->getMessage(), 'error');
            }
        }, 'description' => 'Manage MCP servers: sign in, reconnect, enable or disable, and change exposure — /mcp, /mcp login [server], /mcp logout [server], /mcp reconnect [server]']);
};

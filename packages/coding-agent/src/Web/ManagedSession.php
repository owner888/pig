<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web;

use Pig\CodingAgent\Rpc\RpcClient;

/**
 * One child in the `SessionPool`: the `RpcClient` driving it and the bookkeeping the pool keeps
 * about it. pi-web's `managed` object literal, as a class with its fields named.
 *
 * Mutable on purpose — the pool is the only writer, and a readonly record that the pool rebuilt
 * on every change would be a copy per event.
 */
final class ManagedSession
{
    /** @var array<string, true> the pool keys this session answers to */
    public array $keys = [];

    /** @var array<int, array<string, true>> connectionId => [tabId => true] subscribers */
    public array $clients = [];

    /**
     * The accounts whose pages have been bound to it, by id ('' for the one password): who a
     * `systemNotify()` from it is pushed to (`HttpServer::pushAway()`). Kept after they detach — a
     * phone's page iOS froze is closed for its silence, and the turn it left running is still theirs.
     *
     * @var array<string, true>
     */
    public array $watchers = [];

    /** True between `agent_start` and `agent_settled`. */
    public bool $running = false;

    /** A compaction can be running before the first `agent_start`. */
    public bool $compacting = false;

    /** The loop timer that will stop this child for being idle, when one is armed. */
    public ?string $idleTimer = null;

    /** Set once `close()` has begun; a closing session answers no new binds. */
    public bool $closing = false;

    /**
     * The hook dialogs the child has asked and nobody has answered, by request id, as they arrived.
     *
     * A browser that binds after the question went out — a scheduled run nobody was watching, a
     * reload — is handed these, or the turn stays parked on a question nobody can see.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $pendingUi = [];

    /**
     * The latest of each told-not-asked request that stays on screen — a widget, a status, the
     * title — keyed by what it sets, so a browser that binds later (a reload, a second window)
     * draws what the terminal would still be showing. A cleared one is kept too: it is the latest.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $toldUi = [];

    public function __construct(
        public readonly string $cwd,
        public readonly ?string $sessionFile,
        public readonly RpcClient $client,
        /** A private session's child (`--incognito`). */
        public readonly bool $incognito = false,
    ) {
    }
}

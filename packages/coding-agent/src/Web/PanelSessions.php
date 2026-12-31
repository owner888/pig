<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web;

use Closure;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\SqlSessionStore;
use RuntimeException;

/** One interactive panel action, on the local machine, for the account that pressed the button. */
final class PanelSessions
{
    private ?array $target = null;

    public function __construct(
        private readonly SessionPool $pool,
        public readonly ?string $owner,
        private readonly Closure $connected,
    ) {
    }

    /** Persist the name before handing the location to the extension, even before a first prompt. */
    public function create(string $cwd, string $name): string
    {
        if (!($this->connected)() || !is_dir($cwd) || realpath($cwd) !== $cwd) {
            throw new RuntimeException('Cannot create a conversation here.');
        }
        $store = SessionManager::sessionStore();
        $make = static function () use ($cwd, $name): string {
            $session = SessionManager::create($cwd);
            $session->setSessionName($name);
            $session->persist();

            return $session->path;
        };

        return $store instanceof SqlSessionStore ? SessionManager::withSessionStore($store->withOwner($this->owner), $make) : $make();
    }

    /** Only a location returned by create(), not a search term or a path from the browser. */
    public function exists(string $cwd, string $file): bool
    {
        $store = SessionManager::sessionStore();
        if ($store instanceof SqlSessionStore) {
            if ($store->ownerOf($file) !== $this->owner) {
                return false;
            }
        } elseif ($this->owner !== null || dirname($file) !== SessionManager::directory($cwd) || is_link($file)) {
            return false;
        }
        $header = json_decode((string) $store->firstLine($file), true);

        return ($header['type'] ?? null) === 'session' && ($header['cwd'] ?? null) === $cwd
            && is_dir($cwd) && realpath($cwd) === $cwd;
    }

    public function busy(string $cwd, string $file): bool
    {
        $session = $this->pool->find($cwd, $file);

        return $session !== null && $this->exists($cwd, $file)
            && ($session->running || $session->compacting || $session->pendingUi !== []);
    }

    /** Focus even when busy. True only when the child accepted this prompt (including a retry). */
    public function open(string $cwd, string $file, ?string $prompt = null, ?string $requestId = null): bool
    {
        if ($this->target !== null || !($this->connected)() || !$this->exists($cwd, $file)) {
            throw new RuntimeException('Conversation unavailable.');
        }
        $this->target = ['cwd' => $cwd, 'sessionFile' => basename($file)];
        if ($prompt === null || $this->busy($cwd, $file)) {
            return false;
        }
        $session = $this->pool->open($cwd, $file, $this->owner);
        $state = $session->client->getState();
        if (($state['sessionFile'] ?? null) !== $file || !($this->connected)() || !$this->exists($cwd, $file)) {
            throw new RuntimeException('Conversation changed before sending.');
        }
        if ($state['isStreaming'] || !empty($state['isCompacting']) || !empty($state['isBashRunning'])
            || !empty($state['pendingMessageCount']) || $this->busy($cwd, $file)) {
            return false;
        }
        $result = $session->client->prompt($prompt, requestId: $requestId);
        if (!in_array($result, ['started', 'duplicate'], true)) {
            throw new RuntimeException('The prompt did not start a turn.');
        }

        return true;
    }

    /** @return array{cwd: string, sessionFile: string}|null */
    public function target(): ?array
    {
        return $this->target;
    }
}

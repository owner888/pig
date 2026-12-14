<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Session;

use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\Tui\Process;
use Throwable;

/** External cleanup before the user-authorized local session deletion. */
final class SessionDeletion
{
    /**
     * Read only custom entries, not the conversation's large message/tool bodies. No executable
     * instruction is read from the session: only installed extension handlers can act on it.
     *
     * @return array{id:string,groups:array<string,list<CustomEntry>>}|null
     */
    private static function metadata(SessionStore $store, string $path): ?array
    {
        $header = $store->firstLine($path);
        $data = $header === null ? null : json_decode($header, true);
        $id = $data['id'] ?? null;
        if (!is_string($id) || $id === '') {
            return null;
        }
        $groups = [];
        foreach ($store->lines($path) ?? [] as $line) {
            if (!str_contains($line, '"customType"')) {
                continue;
            }
            $entry = json_decode($line, true);
            if (($entry['type'] ?? null) !== 'custom') {
                continue;
            }
            $custom = SessionEntries::decode($entry);
            if ($custom instanceof CustomEntry) {
                $groups[$custom->customType][] = $custom;
            }
        }
        return $groups === [] ? null : ['id' => $id, 'groups' => $groups];
    }

    /**
     * --resume runs before extension loading. For that picker alone, discover installed global
     * handlers in an isolated subprocess, so the main process never runs extension factories twice
     * or trusts a project just because its session is being deleted.
     */
    public static function before(SessionStore $store, string $path, bool $discover = false): ?string
    {
        try {
            if (!$discover && ExtensionApi::sessionDeletionHandlers() === []) {
                return null;
            }
            $target = self::metadata($store, $path);
            if ($target === null) {
                return null;
            }
            $handlers = array_intersect_key(ExtensionApi::sessionDeletionHandlers(), $target['groups']);
            if ($handlers !== []) {
                return self::run($store, $path, $target, $handlers);
            }
            if (!$discover || !$store instanceof JsonlSessionStore) {
                return null;
            }
            $canonical = $store->canonical($path);
            if ($canonical === null) {
                return 'External cleanup cannot identify the local session';
            }
            $script = dirname(__DIR__, 4) . '/bin/session-cleanup.php';
            [$exit, $stdout, , $truncated] = Process::runAsync([PHP_BINARY, $script, $canonical], 60.0, maxBuffer: 1024 * 1024);
            $reply = json_decode($stdout, true);
            if (is_array($reply) && is_string($reply['error'] ?? null)) {
                return $reply['error'];
            }
            if ($exit !== 0 || $truncated || !is_array($reply) || !array_key_exists('error', $reply) || $reply['error'] !== null) {
                return 'Could not run installed session deletion handlers';
            }
            return null;
        } catch (Throwable $error) {
            return $error->getMessage();
        }
    }

    private static function run(SessionStore $store, string $path, array $target, array $handlers): ?string
    {
        // A server process must not use its own CLI credentials to delete another user's
        // external session. Local JSONL sessions belong to the CLI's current user.
        if (!$store instanceof JsonlSessionStore) {
            return 'External session cleanup requires the owning local CLI session';
        }
        $canonical = realpath($path);
        if ($canonical === false) {
            return 'External cleanup cannot identify the local session';
        }
        foreach ($handlers as $type => $handler) {
            $handler($target['id'], $target['groups'][$type], $canonical);
        }
        return null;
    }
}

<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web\Node;

use Pig\Tui\Env;

/** Discover literal aliases only. Even `ssh -G` can run Match exec, so never run it to draw a list. */
final class SshConfig
{
    public const PREFIX = 'ssh-config:';

    /** @return array<string, NodeProfile> Read-only, never written to nodes.json. */
    public static function nodes(): array
    {
        $home = Env::home();
        if ($home === null) {
            return [];
        }
        // A long-lived server can outlive a replacement of a symlinked config.
        clearstatcache(true, $home . '/.ssh/config');
        $aliases = [];
        $seen = [];
        self::scan($home . '/.ssh/config', $home, $aliases, $seen, 0);
        $nodes = [];
        foreach ($aliases as $alias) {
            $id = self::PREFIX . $alias;
            $nodes[$id] = new NodeProfile($id, $alias, '~/.ssh/config', $alias, auth: 'config');
        }
        return $nodes;
    }

    /**
     * Only follow unconditional includes. An Include under Host or Match is not an inventory
     * of independently reachable names. OpenSSH still evaluates it when connecting.
     * @param array<string|int, string> $aliases
     * @param array<string, true> $seen
     */
    private static function scan(string $file, string $home, array &$aliases, array &$seen, int $depth): void
    {
        $path = realpath($file);
        if ($depth > 16 || $path === false || isset($seen[$path]) || !is_file($path) || !is_readable($path)) {
            return;
        }
        $seen[$path] = true;
        $global = true;
        foreach (new \SplFileObject($path) as $line) {
            if ($line === false || !preg_match('/^\s*(Host|Match|Include)(?:\s*=\s*|\s+)(.*)$/i', $line, $parts)) {
                continue;
            }
            $directive = strtolower($parts[1]);
            if ($directive !== 'include') {
                $global = false;
            }
            if ($directive === 'match' || ($directive === 'include' && !$global)) {
                continue;
            }
            preg_match_all('/"([^"]*)"|\'([^\']*)\'|([^\s#]+)|(#.*)/', $parts[2], $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            foreach ($tokens as $token) {
                if ($token[4] !== null) {
                    break;
                }
                $name = $token[1] ?? $token[2] ?? $token[3];
                if ($directive === 'host') {
                    // No patterns, options, user@host overrides or shell syntax in a destination.
                    if (preg_match('/^[\pL\pN_.][\pL\pN_.+-]*$/uD', $name)) {
                        $aliases[strtolower($name)] ??= $name;
                    }
                    continue;
                }
                $pattern = match (true) {
                    str_starts_with($name, '~/') => $home . substr($name, 1),
                    str_starts_with($name, '/') => $name,
                    default => $home . '/.ssh/' . $name,
                };
                foreach (glob($pattern) as $include) {
                    self::scan($include, $home, $aliases, $seen, $depth + 1);
                }
            }
        }
    }
}

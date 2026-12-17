<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web\Node;

use Pig\CodingAgent\Accounts\FileAccounts;
use Pig\CodingAgent\Config;
use Pig\CodingAgent\Sandbox\SshTarget;
use Pig\Tui\Process;
use RuntimeException;

/**
 * NodeManager — Manages SSH Nodes, Host Key Fingerprints, and SFTP File Operations.
 *
 * Implements:
 * - Persistent node inventory in ~/.pig/agent/nodes.json
 * - Private, unencrypted credential storage in ~/.pig/agent/nodes-secrets.json (0600)
 * - SHA-256 host key fingerprint detection and verification
 * - SSH PTY terminal command builder
 * - SFTP remote file listing, reading, and writing (up to 512 KiB)
 * - OpenSSH ~/.ssh/config host discovery
 */
final class NodeManager
{
    public const FILE_CONFLICT = 73;
    public const TARGET_CHANGED = 74;
    public const MAX_FILE_SIZE = 524288; // 512 KiB matching upstream pi-web-ui

    private readonly string $nodesFile;
    private readonly string $secretsFile;

    /** @var array<string, NodeProfile> id => NodeProfile */
    private array $nodes = [];

    /** @var array<string, HostKey> only keys actually offered for confirmation */
    private array $pendingKeys = [];

    /** @var array<string, string> id => secret (password or passphrase) */
    private array $secrets = [];

    public function __construct(?string $dataDir = null)
    {
        $dir = $dataDir ?? Config::home();
        $this->nodesFile = $dir . '/nodes.json';
        $this->secretsFile = $dir . '/nodes-secrets.json';

        $this->load();
    }

    public function load(): void
    {
        $this->nodes = [];
        $this->pendingKeys = [];
        $this->secrets = [];

        if (is_file($this->nodesFile) && is_readable($this->nodesFile)) {
            $raw = file_get_contents($this->nodesFile);
            $json = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($json) && isset($json['nodes']) && is_array($json['nodes'])) {
                foreach ($json['nodes'] as $nodeData) {
                    if (is_array($nodeData) && isset($nodeData['id'])) {
                        $profile = NodeProfile::fromArray($nodeData);
                        $this->nodes[$profile->id] = $profile;
                    }
                }
            }
        }

        if (is_file($this->secretsFile) && is_readable($this->secretsFile)) {
            $raw = file_get_contents($this->secretsFile);
            $json = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($json)) {
                foreach ($json as $k => $v) {
                    if (is_string($k) && is_string($v)) {
                        $this->secrets[$k] = $v;
                    }
                }
            }
        }
    }

    public function save(): void
    {
        $nodesData = [
            'nodes' => array_values(array_map(static fn (NodeProfile $n) => $n->toArray(), $this->nodes)),
        ];

        FileAccounts::writePrivate($this->nodesFile, json_encode($nodesData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        if ($this->secrets !== []) {
            FileAccounts::writePrivate($this->secretsFile, json_encode($this->secrets, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } elseif (is_file($this->secretsFile)) {
            unlink($this->secretsFile);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listNodes(): array
    {
        $nodes = array_values(array_map(function (NodeProfile $n): array {
            $arr = $n->toArray();
            unset($arr['hostKey']);
            $arr['pinned'] = $n->hostKey !== null;
            $arr['hasSecret'] = isset($this->secrets[$n->id]);
            return $arr;
        }, $this->nodes));
        foreach (SshConfig::nodes() as $node) {
            // Do not display invented defaults for settings only OpenSSH can resolve.
            $nodes[] = ['id' => $node->id, 'name' => $node->name, 'group' => $node->group, 'host' => $node->host, 'auth' => 'config'];
        }
        return $nodes;
    }

    public function getNode(string $id): ?NodeProfile
    {
        if (str_starts_with($id, SshConfig::PREFIX)) {
            return SshConfig::nodes()[$id] ?? null;
        }
        return $this->nodes[$id] ?? null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function saveNode(array $data, ?string $secret = null): NodeProfile
    {
        // Trust belongs to the endpoint and is never supplied by the profile editor.
        unset($data['hostKey'], $data['fingerprint']);
        $node = NodeProfile::fromArray($data);
        if (str_starts_with($node->id, SshConfig::PREFIX)) {
            throw new RuntimeException('SSH config entries are read-only');
        }
        $old = $this->getNode($node->id);
        if ($old !== null && $old->host === $node->host && $old->port === $node->port) {
            $node->fingerprint = $old->fingerprint;
            $node->hostKey = $old->hostKey;
        }
        unset($this->pendingKeys[$node->id]);
        $this->nodes[$node->id] = $node;

        if ($secret !== null && $secret !== '') {
            $this->secrets[$node->id] = $secret;
        } elseif ($secret === '') {
            unset($this->secrets[$node->id]);
        }

        $this->save();

        return $node;
    }

    public function deleteNode(string $id): bool
    {
        if (!isset($this->nodes[$id])) {
            return false;
        }

        unset($this->nodes[$id], $this->secrets[$id], $this->pendingKeys[$id]);
        $this->save();

        return true;
    }

    /** A fingerprint to confirm, or null if OpenSSH already has the exact key to require. */
    public function checkHost(NodeProfile $node): ?string
    {
        // Config aliases use the system trust store, including through a ProxyJump.
        if ($node->auth === 'config') {
            return null;
        }
        if ($node->hostKey !== null) {
            $this->pinnedKey($node);
            return null;
        }

        SshTarget::check($node->host, $node->port, $node->username);
        unset($this->pendingKeys[$node->id]);
        [$exit, $output, , $truncated] = Process::runAsync([
            'ssh-keyscan', '-T', '5', '-p', (string) $node->port, '-t', 'ed25519,ecdsa,rsa', $node->host,
        ], timeout: 10.0, maxBuffer: 65536);
        if ($exit !== 0 || $truncated) {
            throw new RuntimeException('Could not verify the SSH host key');
        }
        if ($this->getNode($node->id) !== $node) {
            throw new RuntimeException('SSH node changed during verification');
        }

        $key = HostKey::fromScan($output, $node->fingerprint);
        if ($node->fingerprint === null) {
            $this->pendingKeys[$node->id] = $key;
            return $key->fingerprint;
        }
        $node->hostKey = $key->key;
        $this->save();
        return null;
    }

    public function trustFingerprint(string $id, string $fingerprint): void
    {
        $node = $this->getNode($id);
        $key = $this->pendingKeys[$id] ?? null;
        if ($node === null || $key === null || $key->fingerprint !== $fingerprint) {
            throw new RuntimeException('No matching SSH host key awaiting confirmation');
        }

        unset($this->pendingKeys[$id]);
        $node->fingerprint = $key->fingerprint;
        $node->hostKey = $key->key;
        $this->save();
    }

    public function forgetFingerprint(string $id): void
    {
        unset($this->pendingKeys[$id]);
        $node = $this->getNode($id);
        if ($node !== null) {
            $node->fingerprint = null;
            $node->hostKey = null;
            $this->save();
        }
    }

    private function pinnedKey(NodeProfile $node): HostKey
    {
        if ($node->hostKey === null) {
            throw new RuntimeException('Verify the SSH host key before connecting');
        }
        $key = new HostKey($node->hostKey);
        if ($key->fingerprint !== $node->fingerprint) {
            throw new RuntimeException('SSH host key does not match the trusted fingerprint');
        }
        return $key;
    }

    /**
     * Builds command arguments for launching an SSH session.
     *
     * @return list<string>
     */
    public function buildSshCommand(NodeProfile $node, ?string $remoteCmd = null, bool $interactive = false): array
    {
        if ($node->auth === 'config') {
            // Let OpenSSH resolve the original alias, not a reconstructed user@hostname.
            // A shared master could bypass the host check. File streams must never use a tty.
            $cmd = [
                'ssh', '-S', 'none', '-o', 'ControlMaster=no', '-o', 'StrictHostKeyChecking=yes',
                '-o', 'VerifyHostKeyDNS=no', '-o', 'UpdateHostKeys=no',
            ];
            if ($interactive) {
                $cmd[] = '-tt';
            } else {
                array_push($cmd, '-T', '-o', 'BatchMode=yes', '-o', 'ClearAllForwardings=yes', '-o', 'RemoteCommand=none');
            }
            array_push($cmd, '--', $node->host);
            if ($remoteCmd !== null) {
                $cmd[] = $remoteCmd;
            }
            return $cmd;
        }

        SshTarget::check($node->host, $node->port, $node->username);
        $key = $this->pinnedKey($node);
        // OpenSSH checks the actual handshake, not a prior scan. Supply only the validated
        // public key via KnownHostsCommand; do not reuse another master's authenticated socket.
        $algorithm = explode(' ', $key->key, 2)[0];
        $cmd = [
            'ssh', '-p', (string) $node->port, '-S', 'none',
            '-o', 'HostKeyAlgorithms=' . ($algorithm === 'ssh-rsa' ? 'rsa-sha2-512,rsa-sha2-256' : $algorithm),
            '-o', 'ConnectTimeout=10', '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=3',
            '-o', 'StrictHostKeyChecking=yes', '-o', 'VerifyHostKeyDNS=no', '-o', 'UpdateHostKeys=no',
            '-o', 'UserKnownHostsFile=/dev/null', '-o', 'GlobalKnownHostsFile=/dev/null',
            '-o', 'HostKeyAlias=pig-node', '-o', 'KnownHostsCommand=/bin/echo pig-node ' . $key->key,
        ];

        if ($node->auth === 'key' && $node->keyPath !== null && $node->keyPath !== '') {
            $expanded = $this->expandPath($node->keyPath);
            $cmd[] = '-i';
            $cmd[] = $expanded;
        } elseif ($node->auth === 'password') {
            // Interactive password prompt
            $cmd[] = '-o';
            $cmd[] = 'PreferredAuthentications=password,keyboard-interactive';
        }

        if ($interactive) {
            $cmd[] = '-tt';
        }

        $cmd[] = sprintf('%s@%s', $node->username, $node->host);

        if ($remoteCmd !== null && $remoteCmd !== '') {
            $cmd[] = $remoteCmd;
        }

        return $cmd;
    }

    /**
     * Lists remote directory files via SSH.
     *
     * @return list<array{name: string, type: string, size: int}>
     */
    public function listRemoteDir(NodeProfile $node, string $path): array
    {
        $safePath = escapeshellarg($path);
        $sshCmd = $this->buildSshCommand($node, sprintf('LC_ALL=C ls -lan -- %s', $safePath));

        // Do not expand an unbounded ls into an array of rows and then a WebSocket frame.
        [$exitCode, $stdout, , $truncated] = Process::runAsync($sshCmd, timeout: 15.0, maxBuffer: self::MAX_FILE_SIZE);
        if ($truncated) {
            throw new RuntimeException('SSH directory listing exceeds 512 KiB');
        }

        if ($exitCode !== 0) {
            throw new RuntimeException("SSH command failed with exit code {$exitCode}");
        }

        $entries = [];
        $lines = explode("\n", trim($stdout));

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, 'total ')) {
                continue;
            }

            // macOS marks extended attributes with @; ACLs and security contexts add + or .
            if (preg_match('/^([dl-][rwxstST-]{9})[@+.]?\s+\d+\s+\S+\s+\S+\s+(\d+)\s+\S+\s+\d+\s+[\d:]+\s+(.+)$/', $trimmed, $m)) {
                $rawName = $m[3];
                $name = explode(' -> ', $rawName)[0];
                if ($name === '.' || $name === '..') {
                    continue;
                }

                $entries[] = [
                    'name' => $name,
                    'type' => str_starts_with($m[1], 'd') ? 'dir' : 'file',
                    'size' => (int) $m[2],
                ];
            }
        }

        return $entries;
    }

    /**
     * Reads remote text file via SSH (capped at 512 KiB).
     */
    public function readRemoteFile(NodeProfile $node, string $path): string
    {
        $safePath = escapeshellarg($path);
        $sshCmd = $this->buildSshCommand($node, sprintf('head -c %d < %s', self::MAX_FILE_SIZE + 1, $safePath));

        [$exitCode, $stdout, , $truncated] = Process::runAsync($sshCmd, timeout: 15.0, maxBuffer: self::MAX_FILE_SIZE + 1);

        if ($exitCode !== 0) {
            throw new RuntimeException("SSH read failed with exit code {$exitCode}");
        }

        if ($truncated || strlen($stdout) > self::MAX_FILE_SIZE) {
            throw new RuntimeException('文件超过 512 KiB 限制');
        }

        if (str_contains($stdout, "\0") || preg_match('//u', $stdout) !== 1) {
            throw new RuntimeException('Only UTF-8 text files can be edited.');
        }

        return $stdout;
    }

    /**
     * Writes remote text file via SSH (capped at 512 KiB).
     */
    public function writeRemoteFile(NodeProfile $node, string $path, string $text, mixed $target, string $revision): void
    {
        if (strlen($text) > self::MAX_FILE_SIZE) {
            throw new RuntimeException('文件超过 512 KiB 限制');
        }

        if (!str_starts_with($path, '/')) {
            throw new RuntimeException('An absolute remote file path is required');
        }
        if (!preg_match('/^[0-9a-f]{64}$/D', $revision)) {
            throw new RuntimeException('Reopen the file before saving.');
        }
        $safePath = escapeshellarg($path);
        if ($target !== $this->fileTarget($node)) {
            throw new RuntimeException('SSH target changed. Reopen the file.', self::TARGET_CHANGED);
        }
        // A broken SSH stream can look like a clean EOF to cat. Stage next to the target,
        // check the complete byte count and metadata, then rename on the same filesystem.
        $script = <<<'SH'
            set -eu
            file=$1
            [ -f "$file" ] && [ ! -L "$file" ] && [ -w "$file" ] || exit 1
            meta() { stat -c '%u:%g:%a:%h' "$1" 2>/dev/null || stat -f '%u:%g:%Lp:%l' "$1"; }
            original=$(meta "$file")
            [ "${original##*:}" = 1 ] || exit 1
            parent=$(dirname "$file")
            dir=$(mktemp -d "$parent/.pig-save.XXXXXXXX")
            locked=
            trap 'if [ -n "$locked" ]; then rmdir "$locked"; fi; rm -f "$dir/data"; rmdir "$dir"' EXIT
            trap 'exit 1' HUP INT TERM
            cp -p "$file" "$dir/data"
            cat > "$dir/data"
            [ "$(wc -c < "$dir/data")" -eq "$2" ]
            [ "$(meta "$dir/data")" = "$original" ]
            # Serialize the compare/rename of competing workbench saves, not their uploads.
            mkdir "$parent/$4" || exit 73
            locked=$parent/$4
            [ -f "$file" ] && [ ! -L "$file" ] && [ "$(meta "$file")" = "$original" ] || exit 73
            if command -v sha256sum >/dev/null 2>&1; then
                current=$(sha256sum < "$file")
            else
                current=$(shasum -a 256 < "$file")
            fi
            [ "${current%% *}" = "$3" ] || exit 73
            mv -f "$dir/data" "$file"
            SH;
        $lock = '.pig-lock-' . hash('sha256', basename($path));
        $sshCmd = $this->buildSshCommand($node, 'sh -c ' . escapeshellarg($script) . ' pig ' . $safePath . ' ' . strlen($text) . " $revision $lock");

        if (!Process::feedAsync($sshCmd, $text, timeout: 15.0, exitCode: $exitCode)) {
            if ($exitCode === self::FILE_CONFLICT) {
                throw new RuntimeException('Remote file changed or busy. Reopen before saving.', self::FILE_CONFLICT);
            }
            throw new RuntimeException('SSH write failed');
        }
    }

    /**
     * The workbench must not follow an alias to another server after a config edit.
     * Read keepalives from the same lookup: a second ssh -G could run Match exec again.
     * @param-out array{interval: int, countMax: int}|null $keepAlive
     */
    public function fileTarget(NodeProfile $node, ?array &$keepAlive = null): array|string
    {
        $keepAlive = null;
        if ($node->auth !== 'config') {
            return [$node->username, $node->host, $node->port];
        }

        $cmd = $this->buildSshCommand($node);
        array_splice($cmd, 1, 0, ['-G']);
        [$exit, $config, , $truncated] = Process::runAsync($cmd, timeout: 10.0, maxBuffer: 262144);
        if ($exit !== 0 || $truncated || $config === '') {
            throw new RuntimeException('Could not resolve the SSH configuration');
        }
        if (preg_match('/^serveraliveinterval (\d+)$/mi', $config, $interval)
            && preg_match('/^serveralivecountmax (\d+)$/mi', $config, $count)) {
            $keepAlive = ['interval' => (int) $interval[1], 'countMax' => (int) $count[1]];
        }
        // Do not send identity paths, proxy commands or environment settings to the browser.
        return hash('sha256', $config);
    }

    private function expandPath(string $path): string
    {
        if (str_starts_with($path, '~/')) {
            return (getenv('HOME') ?: '/') . '/' . substr($path, 2);
        }

        return $path;
    }
}

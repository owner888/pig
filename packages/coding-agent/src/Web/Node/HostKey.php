<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web\Node;

use RuntimeException;

/** One OpenSSH public host key, not the host name or comment from ssh-keyscan. */
final readonly class HostKey
{
    public string $fingerprint;

    public function __construct(public string $key)
    {
        if (!preg_match('~^(ssh-ed25519|ecdsa-sha2-nistp(?:256|384|521)|ssh-rsa) ([A-Za-z0-9+/]+={0,2})$~D', $key, $parts)) {
            throw new RuntimeException('Invalid SSH host key');
        }
        $blob = base64_decode($parts[2], true);
        if ($blob === false || !str_starts_with($blob, pack('N', strlen($parts[1])) . $parts[1])) {
            throw new RuntimeException('Invalid SSH host key encoding');
        }
        $this->fingerprint = 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    public static function fromScan(string $output, ?string $trusted): self
    {
        $keys = [];
        foreach (explode("\n", $output) as $line) {
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) < 3) {
                throw new RuntimeException('Invalid SSH host key response');
            }
            $key = new self($parts[1] . ' ' . $parts[2]);
            // Old profiles stored only the fingerprint. Match it regardless of scan order.
            if ($trusted === $key->fingerprint) {
                return $key;
            }
            $keys[$parts[1]] = $key;
        }
        if (!$keys) {
            throw new RuntimeException('Could not verify the SSH host key');
        }
        if ($trusted !== null) {
            throw new RuntimeException('SSH host key changed. Verify the new key before connecting.');
        }
        return $keys['ssh-ed25519'] ?? reset($keys);
    }
}

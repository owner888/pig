<?php

declare(strict_types=1);

namespace Pig\CodingAgent;

use Pig\Ai\Utils\Oauth\OauthError;

/** Atomic private credential files. Callers hold the credential lock across read and write. @internal */
final class CredentialFile
{
    /** @param array<string, mixed> $data */
    public static function write(string $path, array $data): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new OauthError("Could not create {$directory} to save credentials in.");
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new OauthError('Could not encode the credentials.');
        }

        // Readers see the old file or the new one, never a partial write. tempnam creates the
        // temporary file privately, and a symlink must survive replacement of its target.
        $target = is_link($path) ? (realpath($path) ?: $path) : $path;
        $temporary = tempnam(dirname($target), basename($target) . '.');
        if ($temporary === false || realpath(dirname($temporary)) !== realpath(dirname($target))) {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }

            throw new OauthError('Could not create a file in ' . dirname($target) . ' to save credentials in.');
        }

        if (!chmod($temporary, 0o600) || file_put_contents($temporary, $json . "\n") === false || !rename($temporary, $target)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new OauthError("Could not write {$path}.");
        }
    }
}

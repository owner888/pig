<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Accounts;

use Fiber;
use Pig\Tui\Process;
use RuntimeException;

/** Keep PHP's password policy, but never spend a bcrypt round on the Web loop. */
final class Passwords
{
    public static function hash(#[\SensitiveParameter] string $password): string
    {
        return Fiber::getCurrent() === null
            ? password_hash($password, PASSWORD_DEFAULT)
            : self::compute($password, null);
    }

    public static function verify(#[\SensitiveParameter] string $password, string $hash): bool
    {
        return Fiber::getCurrent() === null
            ? password_verify($password, $hash)
            : self::compute($password, $hash) === '1';
    }

    /** Neither the password nor its hash belongs on a command line, in the environment or in a log. */
    private static function compute(#[\SensitiveParameter] string $password, ?string $hash): string
    {
        $code = <<<'PHP'
            [$password, $hash] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            echo $hash === null ? password_hash($password, PASSWORD_DEFAULT) : (int) password_verify($password, $hash);
            PHP;
        $result = Process::captureResult(
            [PHP_BINARY, '-r', $code],
            10.0,
            null,
            null,
            4096,
            json_encode([$password, $hash], JSON_THROW_ON_ERROR),
        );
        $valid = $hash === null
            ? password_get_info($result['stdout'])['algo'] !== null
            : in_array($result['stdout'], ['0', '1'], true);
        if ($result['code'] !== 0 || $result['killed'] || !$valid) {
            throw new RuntimeException('Could not process password.');
        }

        return $result['stdout'];
    }
}

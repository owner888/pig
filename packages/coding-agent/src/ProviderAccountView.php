<?php

declare(strict_types=1);

namespace Pig\CodingAgent;

use Pig\Ai\BuiltinProviders;
use Pig\Ai\Extension\ProviderRegistry;

/** The same provider and expiry labels in terminal and Web account management. @internal */
final class ProviderAccountView
{
    public static function name(string $provider): string
    {
        return ProviderRegistry::get($provider)?->name ?? (BuiltinProviders::has($provider) ? BuiltinProviders::name($provider) : $provider);
    }

    public static function expiry(int $expires, int $now, bool $zh = false): string
    {
        if ($expires <= $now) {
            return $zh ? '令牌已过期' : 'token expired';
        }
        $minutes = (int) ceil(($expires - $now) / 60_000);
        if ($minutes < 60) {
            return $zh ? "令牌剩余 {$minutes} 分钟" : "token {$minutes}m left";
        }
        $hours = (int) ceil($minutes / 60);

        return $zh ? "令牌剩余 {$hours} 小时" : "token {$hours}h left";
    }
}

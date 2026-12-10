<?php

declare(strict_types=1);

namespace Pig\Ai\Providers;

use Pig\Ai\StreamOptions;
use Pig\Async\AbortSignal;

/** The Interactions API's own knobs on top of the shared ones — upstream's `GoogleInteractionsOptions`. */
final readonly class GoogleInteractionsOptions extends StreamOptions
{
    /**
     * @param string|null $toolChoice    `auto`, `none` or `any`, sent as `generation_config.tool_choice`
     * @param string|null $thinkingLevel sent as `generation_config.thinking_level`; null is the model's default
     */
    public function __construct(
        ?float $temperature = null,
        ?int $maxTokens = null,
        ?AbortSignal $signal = null,
        ?string $apiKey = null,
        public ?string $toolChoice = null,
        public ?string $thinkingLevel = null,
        ?string $cacheRetention = null,
        ?string $sessionId = null,
        ?array $metadata = null,
        ?int $timeoutMs = null,
        ?array $headers = null,
        ?int $maxRetries = null,
        ?int $maxRetryDelayMs = null,
        ?\Closure $onPayload = null,
        ?\Closure $onResponse = null,
        ?\Closure $onProviderStreamEvent = null,
        ?array $env = null,
        ?string $transport = null,
        ?int $websocketConnectTimeoutMs = null,
        ?\Pig\Ai\ClientIdentity $identity = null,
        bool $disableContinuation = false,
    ) {
        parent::__construct($temperature, $maxTokens, $signal, $apiKey, $cacheRetention, $sessionId, $metadata, $headers, $timeoutMs, $maxRetries, $maxRetryDelayMs, $onPayload, $onResponse, $onProviderStreamEvent, $env, $transport, $websocketConnectTimeoutMs, $identity, $disableContinuation);
    }
}

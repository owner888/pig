<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions\Events;

use Pig\CodingAgent\Extensions\ExtensionEvent;

/**
 * Upstream's `after_provider_response`: "Fired for each provider HTTP response, including error
 * responses and retried attempts. Successful responses fire before the response stream is consumed.
 * Coverage depends on provider and transport." Wired through the request's `onResponse`, so it is
 * heard for what each provider reports there — Gemini, whose SDK exposes no successful response,
 * reports only refusals, with empty headers.
 */
final readonly class AfterProviderResponseEvent implements ExtensionEvent
{
    /** @param array<string, string> $headers lowercased names */
    public function __construct(
        public int $status,
        public array $headers,
    ) {
    }

    public function type(): string
    {
        return 'after_provider_response';
    }
}

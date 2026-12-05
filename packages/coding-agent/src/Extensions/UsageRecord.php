<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Pig\Ai\Usage;

/** Upstream's UsageRecord: model usage not carried by a conversation message. */
final readonly class UsageRecord
{
    public function __construct(
        public string $kind,
        public string $provider,
        public string $model,
        public Usage $usage,
        public ?string $note = null,
    ) {
    }
}

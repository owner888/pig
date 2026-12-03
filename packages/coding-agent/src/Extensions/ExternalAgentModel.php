<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use InvalidArgumentException;

/** One model an external Agent offers, as its own picker lists it. */
final readonly class ExternalAgentModel
{
    public function __construct(public string $id, public string $label, public string $description = '')
    {
        if (preg_match('/\A[a-z0-9][a-z0-9._:\/-]*\z/i', $id) !== 1 || $label === '') {
            throw new InvalidArgumentException('Invalid external agent model');
        }
    }
}

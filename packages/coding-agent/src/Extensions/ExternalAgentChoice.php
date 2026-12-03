<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use InvalidArgumentException;

/** A model-picker action for an external Agent, not a Model or inference Provider. */
final readonly class ExternalAgentChoice
{
    /**
     * @param Closure(ExtensionContext, ?string): void $select opens/selects an agent model
     * @param Closure(ExtensionContext): (?array{label:string,context?:?string}) $state local display state, null when inactive; no I/O
     */
    public function __construct(public string $id, public string $label, public string $description, public Closure $select, public Closure $state)
    {
        if (preg_match('/\A[a-z0-9][a-z0-9._-]*\z/', $id) !== 1 || $label === '') {
            throw new InvalidArgumentException('Invalid external agent choice');
        }
    }
}

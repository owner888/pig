<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;
use InvalidArgumentException;

/**
 * A model-picker action for an external Agent, not a Model or inference Provider.
 *
 * `models` is the Agent's own catalogue, in the same shape as any other picker entry: when it
 * answers, `/model` lists those models directly (one row each) instead of one row that opens a
 * second dialog. It must be cheap and never await the network or a subprocess — warm it before
 * the picker opens — and an empty answer keeps the single agent row.
 */
final readonly class ExternalAgentChoice
{
    /**
     * @param Closure(ExtensionContext, ?string): void $select opens/selects an agent model
     * @param Closure(ExtensionContext): (?array{label:string,context?:?string,model?:?string,busy?:?bool,thinkingLevel?:?string,thinkingLevels?:list<string>}) $state local display state, null when inactive; no I/O
     * @param Closure(): list<ExternalAgentModel>|null $models the Agent's own cached models, no network or subprocess
     * @param Closure(ExtensionContext): bool|null $cancel stops what the Agent is doing
     * @param Closure(ExtensionContext, string): void|null $setThinking selects an advertised Agent level, not a pig level
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $description,
        public Closure $select,
        public Closure $state,
        public ?Closure $models = null,
        public ?Closure $cancel = null,
        public ?Closure $setThinking = null,
    ) {
        if (preg_match('/\A[a-z0-9][a-z0-9._-]*\z/', $id) !== 1 || $label === '') {
            throw new InvalidArgumentException('Invalid external agent choice');
        }
    }
}

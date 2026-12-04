<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use InvalidArgumentException;

/** One model an external Agent offers, as its own picker lists it. */
final readonly class ExternalAgentModel
{
    /** @param list<string> $thinkingLevels the Agent's catalogue levels, not pig's inference settings */
    public function __construct(public string $id, public string $label, public string $description = '', public array $thinkingLevels = [])
    {
        if (preg_match('/\A[a-z0-9][a-z0-9._:\/-]*\z/i', $id) !== 1 || $label === '') {
            throw new InvalidArgumentException('Invalid external agent model');
        }
        if (!array_is_list($thinkingLevels) || array_filter($thinkingLevels, static fn (mixed $level): bool => !is_string($level) || $level === '' || preg_match('/[\x00-\x1f\x7f]/', $level) === 1) !== []
            || count(array_unique($thinkingLevels)) !== count($thinkingLevels)) {
            throw new InvalidArgumentException('Invalid external agent thinking levels');
        }
    }
}

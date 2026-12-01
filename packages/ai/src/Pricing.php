<?php

declare(strict_types=1);

namespace Pig\Ai;

use JsonSerializable;

/**
 * What a model charges, in dollars per million tokens.
 *
 * Kept apart from Cost, which is dollars actually spent. Upstream gives both the same
 * inline shape and tells them apart by where they sit; two names is cheaper than that.
 */
final readonly class Pricing implements JsonSerializable
{
    /**
     * @param list<ModelCostTier> $tiers upstream's `ModelCost.tiers`: "Request-wide pricing tiers. The
     *        highest matching input threshold applies to the full request." Empty for a flat price.
     * @param float|null $imageOutput upstream's `ModelCost.imageOutput`: "Image output cost in USD per
     *        million tokens, for models that generate images. Image output tokens use this rate and the
     *        rest of output (text and reasoning) uses `output`. Unset means image tokens cost `output`."
     *        Not tiered: a tier prices the four rates. Last, so the positional calls keep working.
     */
    public function __construct(
        public float $input = 0.0,
        public float $output = 0.0,
        public float $cacheRead = 0.0,
        public float $cacheWrite = 0.0,
        public array $tiers = [],
        public ?float $imageOutput = null,
    ) {
    }

    /**
     * Its fields, as upstream's `ModelCost` — `imageOutput` left out when unset, as upstream leaves it
     * out, so a catalogue entry a script or client reads has no `imageOutput: null`.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        $fields = get_object_vars($this);

        if ($this->imageOutput === null) {
            unset($fields['imageOutput']);
        }

        return $fields;
    }

    /**
     * The rates one request is billed at — the first half of upstream's `calculateCost()`.
     *
     * The input is everything the request read (`input + cacheRead + cacheWrite`), and the tier
     * whose `inputTokensAbove` is the highest one that input **exceeds** prices the whole request;
     * at or below every threshold, the base rates do. A tier is a `ModelCostTier`, the base is this,
     * and both carry the same four rates.
     */
    public function ratesFor(int $inputTokens): self|ModelCostTier
    {
        $rates = $this;
        $matchedThreshold = -1;

        foreach ($this->tiers as $tier) {
            if ($inputTokens > $tier->inputTokensAbove && $tier->inputTokensAbove > $matchedThreshold) {
                $rates = $tier;
                $matchedThreshold = $tier->inputTokensAbove;
            }
        }

        return $rates;
    }
}

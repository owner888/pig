<?php

declare(strict_types=1);

namespace Pig\Ai;

/** Token counts for one request, and what they cost. */
final readonly class Usage
{
    /**
     * @param int|null $reasoning reasoning tokens, **a subset of `output`** rather than an addition
     *        to it. Set — possibly to 0 — by a provider that reports the split, null by one that
     *        does not, as upstream leaves the field out.
     * @param int|null $cacheWrite1h the part of `cacheWrite` written with a one-hour lifetime. Only
     *        Anthropic reports it; it is priced differently, see `withCost()`.
     * @param int|null $imageOutput image output tokens, **a subset of `output`** like `reasoning`; the
     *        rest of `output` is text and reasoning. Null when the provider does not report the split,
     *        because 0 would claim there were no image tokens.
     *
     * Last, after `cost`, so the positional calls that predate them keep working.
     */
    public function __construct(
        public int $input = 0,
        public int $output = 0,
        public int $cacheRead = 0,
        public int $cacheWrite = 0,
        public int $totalTokens = 0,
        public Cost $cost = new Cost(),
        public ?int $reasoning = null,
        public ?int $cacheWrite1h = null,
        public ?int $imageOutput = null,
    ) {
    }

    /**
     * This and another added — upstream's `combineUsage()` (`usage-totals.ts`): the counts and the
     * money summed, the optional splits (`reasoning`, `cacheWrite1h`, `imageOutput`) kept when either has them.
     */
    public function plus(self $other): self
    {
        return new self(
            $this->input + $other->input,
            $this->output + $other->output,
            $this->cacheRead + $other->cacheRead,
            $this->cacheWrite + $other->cacheWrite,
            $this->totalTokens + $other->totalTokens,
            new Cost(
                $this->cost->input + $other->cost->input,
                $this->cost->output + $other->cost->output,
                $this->cost->cacheRead + $other->cost->cacheRead,
                $this->cost->cacheWrite + $other->cost->cacheWrite,
                $this->cost->total + $other->cost->total,
            ),
            $this->reasoning === null && $other->reasoning === null ? null : ($this->reasoning ?? 0) + ($other->reasoning ?? 0),
            $this->cacheWrite1h === null && $other->cacheWrite1h === null ? null : ($this->cacheWrite1h ?? 0) + ($other->cacheWrite1h ?? 0),
            $this->imageOutput === null && $other->imageOutput === null ? null : ($this->imageOutput ?? 0) + ($other->imageOutput ?? 0),
        );
    }

    /**
     * The same counts, priced.
     *
     * Upstream's calculateCost() writes into the usage it is given; this returns a new one,
     * since Usage is immutable here. Any model type, as upstream's takes `AnyModel`: a classifier's
     * usage is priced from its catalogue row like a chat turn's.
     *
     * **A one-hour cache write is not priced at the cache-write rate.** That rate is the
     * five-minute one; Anthropic charges twice the base input price for the one-hour kind, and
     * upstream prices it that way from the input rate rather than from a separate price-list
     * column — so `Pricing` needs none either.
     */
    public function withCost(Model|ClassifierModel|ImageModel $model): self
    {
        // Upstream's tier rule (`Pricing::ratesFor()`): the input the whole request read picks the
        // rates, and every line below is billed at them — not only the tokens past the threshold.
        $rates = $model->pricing->ratesFor($this->input + $this->cacheRead + $this->cacheWrite);
        $longWrite = $this->cacheWrite1h ?? 0;
        $shortWrite = $this->cacheWrite - $longWrite;

        $input = $rates->input / 1_000_000 * $this->input;
        // "Image models price image tokens at `imageOutput` and the rest of output at `output`. Without the
        // provider's split, all output counts as image tokens: the image price never undercharges."
        $imageRate = $model->pricing->imageOutput;
        $imageTokens = $imageRate === null ? 0 : min($this->output, $this->imageOutput ?? $this->output);
        $output = ($rates->output * ($this->output - $imageTokens) + ($imageRate ?? 0.0) * $imageTokens) / 1_000_000;
        $cacheRead = $rates->cacheRead / 1_000_000 * $this->cacheRead;
        $cacheWrite = ($rates->cacheWrite * $shortWrite + $rates->input * 2 * $longWrite) / 1_000_000;

        return new self(
            $this->input,
            $this->output,
            $this->cacheRead,
            $this->cacheWrite,
            $this->totalTokens,
            new Cost($input, $output, $cacheRead, $cacheWrite, $input + $output + $cacheRead + $cacheWrite),
            $this->reasoning,
            $this->cacheWrite1h,
            $this->imageOutput,
        );
    }

    /** The same counts with the provider's billed total cost — see `Cost::$totalFromProvider`. */
    public function withProviderTotal(float $total): self
    {
        return new self(
            $this->input,
            $this->output,
            $this->cacheRead,
            $this->cacheWrite,
            $this->totalTokens,
            $this->cost->withProviderTotal($total),
            $this->reasoning,
            $this->cacheWrite1h,
            $this->imageOutput,
        );
    }

    /** Anthropic reports the components and leaves the total to the caller. */
    public function withTotalTokens(): self
    {
        return new self(
            $this->input,
            $this->output,
            $this->cacheRead,
            $this->cacheWrite,
            $this->input + $this->output + $this->cacheRead + $this->cacheWrite,
            $this->cost,
            $this->reasoning,
            $this->cacheWrite1h,
            $this->imageOutput,
        );
    }
}

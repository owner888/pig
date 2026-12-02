<?php

declare(strict_types=1);

namespace Pig\Tui;

/**
 * A fraction done as a row of cells, `███░░░░░░░` for 0.3 — pi-web-access's progress bar, which
 * pig draws for any running tool whose update carries `details.progress`.
 */
final class ProgressBar
{
    /** @param float $fraction 0 to 1; whole cells only, so 0.99 is still one short of full */
    public static function cells(float $fraction, int $width = 10): string
    {
        if ($fraction < 0 || $fraction > 1) {
            throw new \InvalidArgumentException("A progress is 0 to 1, not {$fraction}");
        }

        $filled = (int) floor($fraction * $width);

        return str_repeat('█', $filled) . str_repeat('░', $width - $filled);
    }
}

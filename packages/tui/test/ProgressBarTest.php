<?php

declare(strict_types=1);

namespace Pig\Tui\Test;

use PHPUnit\Framework\TestCase;
use Pig\Tui\ProgressBar;

/** pi-web-access's bar: whole cells, full only when done. */
final class ProgressBarTest extends TestCase
{
    public function testAFractionIsWholeCells(): void
    {
        $this->assertSame('░░░░░░░░░░', ProgressBar::cells(0));
        $this->assertSame('███░░░░░░░', ProgressBar::cells(0.3));
        $this->assertSame('█████████░', ProgressBar::cells(0.99));
        $this->assertSame('██████████', ProgressBar::cells(1));
        $this->assertSame('██░░', ProgressBar::cells(0.5, 4));
    }

    public function testOutsideZeroToOneIsAMistake(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ProgressBar::cells(1.5);
    }
}

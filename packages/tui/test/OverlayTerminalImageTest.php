<?php

declare(strict_types=1);

namespace Pig\Tui\Test;

use PHPUnit\Framework\TestCase;
use Pig\Async\Loop;
use Pig\Tui\Component;
use Pig\Tui\Images\ImageProtocol;
use Pig\Tui\Images\KittyImageMetadata;
use Pig\Tui\Images\TerminalCapabilities;
use Pig\Tui\Images\TerminalImage;
use Pig\Tui\OverlayOptions;
use Pig\Tui\TuiAltScreen;
use Pig\Tui\TuiBase;
use Pig\Tui\TuiMainScreen;

/**
 * Upstream's `overlay-terminal-image.test.ts` (#11584): an overlay left a hole where it crossed a
 * terminal image, and the image covered the overlay's text on the rows below its image line.
 */
final class OverlayTerminalImageTest extends TestCase
{
    private ?TuiBase $tui = null;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        TerminalImage::setCapabilities(new TerminalCapabilities(ImageProtocol::Kitty, true, true));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->tui?->stop();
        $this->tui = null;
        TerminalImage::resetCapabilitiesCache();
    }

    /** @param list<string> $lines */
    private static function component(array $lines): Component
    {
        return new class ($lines) implements Component {
            /** @param list<string> $lines */
            public function __construct(private readonly array $lines)
            {
            }

            #[\Override]
            public function render(int $width): array
            {
                return $this->lines;
            }

            #[\Override]
            public function invalidate(): void
            {
            }
        };
    }

    private static function panel(): Component
    {
        return self::component(['PANEL']);
    }

    /** @param list<string> $lines */
    private function mainScreen(VirtualTerminal $terminal, array $lines): TuiMainScreen
    {
        $tui = new TuiMainScreen($terminal);
        $this->tui = $tui;
        $tui->addChild(self::component($lines));
        $tui->start();
        $terminal->waitForRender();

        return $tui;
    }

    /** @param list<string> $lines */
    private function altScreen(VirtualTerminal $terminal, array $lines): TuiAltScreen
    {
        $tui = new TuiAltScreen($terminal);
        $this->tui = $tui;
        $tui->setLayoutRoot(self::component($lines));
        $tui->start();
        $terminal->waitForRender();

        return $tui;
    }

    public function testDeletesAKittyImageUnderAnOverlayAndRedrawsItAfterTheOverlayCloses(): void
    {
        $terminal = new VirtualTerminal(20, 6);
        $image = TerminalImage::encodeKitty('AAAA', columns: 4, rows: 4, imageId: 11584, moveCursor: false);
        $tui = $this->mainScreen($terminal, ['top', $image, '', '', '', 'bottom']);

        $terminal->clearWrites();
        // Row 3 is the third image row, below the image line itself.
        $overlay = $tui->showOverlay(self::panel(), new OverlayOptions(width: 8, row: 3, col: 2));
        $terminal->waitForRender();
        $this->assertStringContainsString(TerminalImage::deleteKittyImage(11584), $terminal->output(), 'the covered image is deleted');
        $this->assertStringNotContainsString("\x1b_Ga=T", $terminal->output(), 'the covered image is not drawn again');
        $this->assertSame('  PANEL', rtrim($terminal->getViewport()[3]));

        $terminal->clearWrites();
        $overlay->hide();
        $terminal->waitForRender();
        $this->assertStringContainsString($image, $terminal->output(), 'the image is drawn again once uncovered');
    }

    public function testKeepsImagesWhoseRowsTheOverlayDoesNotTouch(): void
    {
        $terminal = new VirtualTerminal(20, 6);
        $image = TerminalImage::encodeKitty('AAAA', columns: 4, rows: 2, imageId: 11585, moveCursor: false);
        $tui = $this->mainScreen($terminal, [$image, '', 'text', '', '', '']);

        $terminal->clearWrites();
        $tui->showOverlay(self::panel(), new OverlayOptions(width: 8, row: 4, col: 0));
        $terminal->waitForRender();
        $this->assertStringNotContainsString(TerminalImage::deleteKittyImage(11585), $terminal->output());
        $this->assertSame('PANEL', rtrim($terminal->getViewport()[4]));
    }

    public function testKeepsAnImageBesideAnOverlayThatSharesItsRows(): void
    {
        $terminal = new VirtualTerminal(20, 6);
        $image = TerminalImage::encodeKitty('AAAA', columns: 4, rows: 4, imageId: 11588, moveCursor: false);
        $tui = $this->mainScreen($terminal, ['top', $image, '', '', '', 'bottom']);

        $terminal->clearWrites();
        // A sidebar at columns 10-17 next to the image at columns 0-3.
        $tui->showOverlay(self::component(array_fill(0, 6, 'SIDE')), new OverlayOptions(width: 8, row: 0, col: 10));
        $terminal->waitForRender();
        // The main screen redraws an image whenever a row it covers changes, so it may delete it first.
        $output = $terminal->output();
        $this->assertGreaterThan(
            (int) strrpos($output, TerminalImage::deleteKittyImage(11588)),
            (int) strrpos($output, $image),
            'the image beside the sidebar is drawn',
        );
        $this->assertSame('SIDE', rtrim(substr($terminal->getViewport()[2], 10)), 'rows below the image line show the sidebar');
        // The image line itself passes through, so the sidebar skips that row.
        $this->assertSame('', trim($terminal->getViewport()[1]));
    }

    public function testKeepsAFullscreenImageBesideAnOverlayThatSharesItsRows(): void
    {
        $terminal = new VirtualTerminal(20, 6);
        $imageId = 11591;
        $image = TerminalImage::encodeKitty('AAAA', columns: 4, rows: 3, imageId: $imageId, moveCursor: false);
        TerminalImage::registerKittyImageMetadata(new KittyImageMetadata($imageId, 4, 3, 100, 100));
        $tui = $this->altScreen($terminal, ['top', $image, '', '', 'after', '']);

        $terminal->clearWrites();
        $tui->showOverlay(self::component(array_fill(0, 4, 'SIDE')), new OverlayOptions(width: 8, row: 1, col: 10));
        $terminal->waitForRender();
        $this->assertStringContainsString("\x1b_Ga=p,q=2", $terminal->output(), 'the image is placed again after the redraw');
        $this->assertStringContainsString("i={$imageId}", $terminal->output());
        $this->assertSame('SIDE', rtrim(substr($terminal->getViewport()[2], 10)));
    }

    public function testHidesAnImageOfUnknownWidthUnderAnyOverlaySharingItsRows(): void
    {
        $terminal = new VirtualTerminal(20, 6);
        // No `c=` and no registered metadata: the width cannot be read.
        $image = TerminalImage::encodeKitty('AAAA', rows: 2, imageId: 11589, moveCursor: false);
        $tui = $this->mainScreen($terminal, ['top', $image, '', '', '', '']);

        $terminal->clearWrites();
        $tui->showOverlay(self::panel(), new OverlayOptions(width: 5, row: 2, col: 15));
        $terminal->waitForRender();
        $this->assertStringContainsString(TerminalImage::deleteKittyImage(11589), $terminal->output());
    }

    public function testReadsTheCellsAnImageLineCovers(): void
    {
        $kitty = '  ' . TerminalImage::encodeKitty('AAAA', columns: 6, rows: 3, imageId: 11590, moveCursor: false);
        $this->assertSame(['firstRow' => 0, 'lastRow' => 2, 'startCol' => 2, 'endCol' => 8], TerminalImage::getImageLineExtent($kitty));
        $iterm2 = "\x1b[2A" . TerminalImage::encodeITerm2('AAAA', width: 5, height: 'auto');
        $this->assertSame(['firstRow' => -2, 'lastRow' => 0, 'startCol' => 0, 'endCol' => 5], TerminalImage::getImageLineExtent($iterm2));
        $autoWidth = TerminalImage::encodeITerm2('AAAA', width: '50%', height: 'auto');
        $this->assertSame(PHP_INT_MAX, TerminalImage::getImageLineExtent($autoWidth)['endCol'] ?? null);
        $this->assertNull(TerminalImage::getImageLineExtent('plain text'));
    }

    public function testStripsImageSequencesAndKeepsTheText(): void
    {
        $kitty = 'a' . TerminalImage::encodeKitty('AAAA', columns: 2, rows: 1, moveCursor: false) . 'b';
        $iterm2 = "c\x1b[2A" . TerminalImage::encodeITerm2('AAAA', width: 2) . 'd';

        $this->assertSame('ab', TerminalImage::stripImageSequences($kitty));
        $this->assertSame('cd', TerminalImage::stripImageSequences($iterm2));
    }

    public function testHidesAnImageInsideAnOverlayWhenALaterOverlayCoversIt(): void
    {
        $terminal = new VirtualTerminal(20, 6);
        $image = TerminalImage::encodeKitty('AAAA', columns: 4, rows: 3, imageId: 11587, moveCursor: false);
        $tui = new TuiMainScreen($terminal);
        $this->tui = $tui;
        $tui->addChild(self::component(['', '', '', '', '', '']));
        $tui->start();
        $tui->showOverlay(self::component([$image, '', '']), new OverlayOptions(width: 10, row: 0, col: 0));
        $terminal->waitForRender();
        $this->assertStringContainsString($image, $terminal->output(), "the overlay's own image is drawn");

        $terminal->clearWrites();
        $tui->showOverlay(self::panel(), new OverlayOptions(width: 8, row: 2, col: 0));
        $terminal->waitForRender();
        $this->assertStringContainsString(TerminalImage::deleteKittyImage(11587), $terminal->output(), 'the image under the top overlay is deleted');
        $this->assertSame('PANEL', rtrim($terminal->getViewport()[2]));
    }

    public function testHidesAnITerm2ImageWhenAnOverlayCoversRowsAboveItsImageLine(): void
    {
        TerminalImage::setCapabilities(new TerminalCapabilities(ImageProtocol::ITerm2, true, true));
        $terminal = new VirtualTerminal(20, 6);
        $image = "\x1b[2A" . TerminalImage::encodeITerm2('AAAA', width: 4, height: 'auto');
        $tui = $this->mainScreen($terminal, ['top', '', '', $image, '', 'bottom']);

        $terminal->clearWrites();
        $overlay = $tui->showOverlay(self::panel(), new OverlayOptions(width: 8, row: 1, col: 0));
        $terminal->waitForRender();
        $this->assertStringNotContainsString("\x1b]1337;File=", $terminal->output(), 'the covered image is not drawn again');
        $this->assertStringContainsString('PANEL', $terminal->output());

        $terminal->clearWrites();
        $overlay->hide();
        $terminal->waitForRender();
        $this->assertStringContainsString($image, $terminal->output(), 'the image is drawn again once uncovered');
    }

    public function testRemovesKittyPlacementsInFullscreenWhileAnOverlayCoversThem(): void
    {
        $terminal = new VirtualTerminal(20, 6);
        $imageId = 11586;
        $image = TerminalImage::encodeKitty('AAAA', columns: 4, rows: 3, imageId: $imageId, moveCursor: false);
        TerminalImage::registerKittyImageMetadata(new KittyImageMetadata($imageId, 4, 3, 100, 100));
        $tui = $this->altScreen($terminal, ['top', $image, '', '', 'after', '']);

        $terminal->clearWrites();
        $overlay = $tui->showOverlay(self::panel(), new OverlayOptions(width: 8, row: 2, col: 1));
        $terminal->waitForRender();
        $this->assertStringContainsString("\x1b_Ga=d,d=a,q=2\x1b\\", $terminal->output(), 'visible placements are deleted');
        $this->assertStringNotContainsString("i={$imageId}", $terminal->output(), 'the covered image is not placed again');
        $this->assertSame(' PANEL', rtrim($terminal->getViewport()[2]));

        $terminal->clearWrites();
        $overlay->hide();
        $terminal->waitForRender();
        $this->assertStringContainsString("\x1b_Ga=p,q=2", $terminal->output(), 'the uploaded image is placed again');
        $this->assertStringNotContainsString("\x1b_Ga=T", $terminal->output(), 'the image data is not uploaded again');
    }
}

<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Utils;

use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\TestCase;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\CodingAgent\Test\TinyImages;
use Pig\CodingAgent\Utils\ExifOrientation;
use Pig\CodingAgent\Utils\ImageProcess;
use Pig\Tui\Images\TerminalImage;

/** Upstream's `image-process.ts`, `image-resize-core.ts`, `tool-result-images.ts` and `exif-orientation.ts`. */
final class ImageProcessTest extends TestCase
{
    protected function tearDown(): void
    {
        ImageProcess::$codec = null;
        ImageProcess::$magick = null;
    }

    #[RequiresFunction('imagecreatetruecolor')]
    public function testWebThumbnailFitsWithoutUpscalingOrRunningAnExternalCodec(): void
    {
        $src = self::png(540, 1080);
        $thumb = ImageProcess::thumbnail($src, 'image/png');
        $size = TerminalImage::getImageDimensions($thumb['data'], $thumb['mimeType']);
        $this->assertSame([128, 256], [$size->widthPx, $size->heightPx]);
        $this->assertNull(ImageProcess::thumbnail(TinyImages::png(), 'image/png'));
        $this->assertNull(ImageProcess::thumbnail('not a png', 'image/png'));
        $this->assertNull(ImageProcess::thumbnail($src, 'image/svg+xml'));
        ImageProcess::$codec = false;
        $this->assertNull(ImageProcess::thumbnail($src, 'image/png'));
    }

    public function testAnImageInsideTheLimitsGoesThroughAsItIs(): void
    {
        $result = ImageProcess::process(TinyImages::png(), 'image/png');

        $this->assertTrue($result['ok']);
        $this->assertSame(TinyImages::PNG_BASE64, $result['data']);
        $this->assertSame('image/png', $result['mimeType']);
        $this->assertSame([], $result['hints']);
    }

    #[RequiresFunction('imagecreatetruecolor')]
    public function testAnOversizedImageIsFittedAndSaysHowToMapCoordinatesBack(): void
    {
        $result = ImageProcess::process(self::png(3000, 1000), 'image/png');

        $this->assertTrue($result['ok']);
        $size = TerminalImage::getImageDimensions($result['data'], $result['mimeType']);
        $this->assertSame([2000, 667], [$size?->widthPx, $size?->heightPx]);
        $this->assertSame(['[Image: original 3000x1000, displayed at 2000x667. Multiply coordinates by 1.50 to map to original image.]'], $result['hints']);
    }

    #[RequiresFunction('imagecreatetruecolor')]
    public function testAPhotoIsResizedToTheSmallerJpegEvenWhenThePngWouldFit(): void
    {
        // Upstream #11551: PNG went first whenever it fit, so photos went out as PNGs many times
        // the size. Noise fits under the limit as either at this size, and is far smaller as JPEG.
        $photo = self::png(600, 400, noise: true);

        foreach (['gd' => null, 'magick' => $this->withoutGd(...)] as $codec => $setUp) {
            if ($setUp !== null) {
                $setUp();
            }

            $result = ImageProcess::process($photo, 'image/png', resize: ['maxWidth' => 500]);

            $this->assertTrue($result['ok'], $codec);
            $this->assertSame('image/jpeg', $result['mimeType'], $codec);
            $size = TerminalImage::getImageDimensions($result['data'], $result['mimeType']);
            $this->assertSame([500, 333], [$size?->widthPx, $size?->heightPx], $codec);
        }

        // A picture PNG keeps smaller — a black screenshot — still goes out as PNG.
        $this->assertSame('image/png', ImageProcess::process(self::png(600, 400), 'image/png', resize: ['maxWidth' => 500])['mimeType']);
    }

    #[RequiresFunction('imagecreatetruecolor')]
    public function testTheModelsResizeProfileIsTheLimit(): void
    {
        $result = ImageProcess::process(self::png(300, 100), 'image/png', resize: ['maxWidth' => 150]);

        $size = TerminalImage::getImageDimensions($result['data'], $result['mimeType']);
        $this->assertSame([150, 50], [$size?->widthPx, $size?->heightPx]);
    }

    public function testWithAutoResizeOffAnOversizedImageIsLeftAlone(): void
    {
        $big = self::header(3000, 1000);

        $result = ImageProcess::process($big, 'image/png', autoResize: false);

        $this->assertTrue($result['ok']);
        $this->assertSame(base64_encode($big), $result['data']);
    }

    public function testWithNoCodecAnImageInsideTheLimitsStillGoesThrough(): void
    {
        ImageProcess::$codec = false;
        ImageProcess::$magick = false;

        $this->assertSame(TinyImages::PNG_BASE64, ImageProcess::process(TinyImages::png(), 'image/png')['data']);
    }

    public function testWithNoCodecAnImageThatMustBeFittedIsOmittedSayingWhatIsMissing(): void
    {
        ImageProcess::$codec = false;
        ImageProcess::$magick = false;

        $this->assertSame(['ok' => false, 'message' => ImageProcess::NO_CODEC], ImageProcess::process(self::header(3000, 1000), 'image/png'));
        $this->assertNull(ImageProcess::codecName());
    }

    public function testACodecThatCannotFitItIsOmittedInUpstreamsWords(): void
    {
        // A header and nothing else: there is a codec, and it cannot read this.
        ImageProcess::$codec = false;
        ImageProcess::$magick = '/nonexistent/magick';

        $this->assertSame(
            ['ok' => false, 'message' => '[Image omitted: could not be resized below the inline image size limit.]'],
            ImageProcess::process(self::header(3000, 1000), 'image/png'),
        );
    }

    // ---- without GD: ImageMagick --------------------------------------------------------------
    //
    // What the installer puts on a machine whose PHP has no GD (Termux's), so the read tool and a
    // pasted picture are fitted there too and the model is not handed an omitted photo to shrink
    // by itself. GD still draws the test pictures; `$codec = false` keeps it out of the resizing.

    #[RequiresFunction('imagecreatetruecolor')]
    public function testWithoutGdAnOversizedPictureIsFittedThroughImageMagick(): void
    {
        $this->withoutGd();

        $result = ImageProcess::process(self::png(3000, 1000), 'image/png');

        $this->assertTrue($result['ok']);
        $this->assertSame('image/png', $result['mimeType']);
        $size = TerminalImage::getImageDimensions($result['data'], $result['mimeType']);
        $this->assertSame([2000, 667], [$size?->widthPx, $size?->heightPx]);
        $this->assertSame(['[Image: original 3000x1000, displayed at 2000x667. Multiply coordinates by 1.50 to map to original image.]'], $result['hints']);
    }

    #[RequiresFunction('imagecreatetruecolor')]
    public function testWithoutGdAPictureTooBigAsPngComesBackAsJpeg(): void
    {
        $this->withoutGd();

        // Noise does not compress: as a PNG it is over 4.5MB, as a JPEG well under.
        $result = ImageProcess::process(self::png(2100, 1200, noise: true), 'image/png');

        $this->assertTrue($result['ok']);
        $this->assertSame('image/jpeg', $result['mimeType']);
        $this->assertLessThan(ImageProcess::DEFAULT_MAX_BYTES, strlen($result['data']));
        $size = TerminalImage::getImageDimensions($result['data'], $result['mimeType']);
        $this->assertSame([2000, 1143], [$size?->widthPx, $size?->heightPx]);
    }

    #[RequiresFunction('imagecreatetruecolor')]
    public function testWithoutGdAPhotoOnItsSideIsResizedStandingUp(): void
    {
        $this->withoutGd();
        $image = imagecreatetruecolor(40, 10);
        ob_start();
        imagejpeg($image);
        $jpeg = self::withOrientation((string) ob_get_clean(), 6);

        $turned = ImageProcess::process($jpeg, 'image/jpeg', resize: ['maxWidth' => 5, 'maxHeight' => 50]);

        $size = TerminalImage::getImageDimensions($turned['data'], $turned['mimeType']);
        $this->assertSame([5, 20], [$size?->widthPx, $size?->heightPx]);
    }

    public function testWithoutGdAFormatNoProviderTakesIsConvertedThroughImageMagick(): void
    {
        $this->withoutGd();
        // A TIFF, which GD cannot write: ImageMagick makes it.
        $tiff = (string) \Pig\Tui\Process::capture([(string) ImageProcess::codecName(), '-size', '10x10', 'xc:red', 'tiff:-']);
        $this->assertNotSame('', $tiff);

        $result = ImageProcess::process($tiff, 'image/tiff');

        $this->assertTrue($result['ok']);
        $this->assertSame('image/png', $result['mimeType']);
        $this->assertSame(['[Image converted from image/tiff to image/png.]'], $result['hints']);
    }

    public function testAPictureInsideTheLimitsNeverStartsImageMagick(): void
    {
        ImageProcess::$codec = false;
        // A path that cannot run: reaching it would fail the picture.
        ImageProcess::$magick = '/nonexistent/magick';

        $this->assertSame(TinyImages::PNG_BASE64, ImageProcess::process(TinyImages::png(), 'image/png')['data']);
    }

    public function testDoctorIsToldWhatResizes(): void
    {
        ImageProcess::$codec = true;
        $this->assertSame('GD', ImageProcess::codecName());

        ImageProcess::$codec = false;
        ImageProcess::$magick = '/usr/bin/magick';
        $this->assertSame('/usr/bin/magick', ImageProcess::codecName());
    }

    #[RequiresFunction('imagebmp')]
    public function testAFormatNoProviderTakesIsConvertedToPngAndSaysSo(): void
    {
        $image = imagecreatetruecolor(4, 3);
        ob_start();
        imagebmp($image);
        $bmp = (string) ob_get_clean();

        $result = ImageProcess::process($bmp, 'image/bmp');

        $this->assertTrue($result['ok']);
        $this->assertSame('image/png', $result['mimeType']);
        $this->assertSame(['[Image converted from image/bmp to image/png.]'], $result['hints']);
    }

    public function testBytesThatAreNoPictureInAFormatNoProviderTakesAreOmitted(): void
    {
        $this->assertSame(
            ['ok' => false, 'message' => '[Image omitted: could not be converted to a supported inline image format.]'],
            ImageProcess::process('not a picture', 'image/tiff'),
        );
    }

    public function testTheExifOrientationIsReadOffAJpeg(): void
    {
        $this->assertSame(6, ExifOrientation::of(self::withOrientation(TinyImages::jpeg(), 6)));
        $this->assertSame(1, ExifOrientation::of(TinyImages::jpeg()));
        $this->assertSame(1, ExifOrientation::of('nothing'));
    }

    #[RequiresFunction('imagecreatetruecolor')]
    public function testAPhotoOnItsSideIsMeasuredTheWayItIsSeen(): void
    {
        // 40 wide and 10 high as stored, 10 by 40 as seen: inside 20 by 50 only once it is turned.
        $image = imagecreatetruecolor(40, 10);
        ob_start();
        imagejpeg($image);
        $jpeg = self::withOrientation((string) ob_get_clean(), 6);

        $result = ImageProcess::process($jpeg, 'image/jpeg', resize: ['maxWidth' => 20, 'maxHeight' => 50]);

        $this->assertSame(base64_encode($jpeg), $result['data'], 'already inside the limits, so not touched');

        ImageProcess::$codec = false;
        $this->assertSame(base64_encode($jpeg), ImageProcess::process($jpeg, 'image/jpeg', resize: ['maxWidth' => 20, 'maxHeight' => 50])['data'], 'and with no codec, measured turned too');
        ImageProcess::$codec = null;

        $turned = ImageProcess::process($jpeg, 'image/jpeg', resize: ['maxWidth' => 5, 'maxHeight' => 50]);
        $size = TerminalImage::getImageDimensions($turned['data'], $turned['mimeType']);
        $this->assertSame([5, 20], [$size?->widthPx, $size?->heightPx], 'resized standing up');
    }

    #[RequiresFunction('imagecreatetruecolor')]
    public function testAToolsOversizedPictureIsFittedAndTheNoteFollowsIt(): void
    {
        $content = [new TextContent('screenshot'), new ImageContent(base64_encode(self::png(3000, 1000)), 'image/png')];

        $normalized = ImageProcess::normalizeToolResult($content);

        $this->assertCount(3, $normalized);
        $this->assertInstanceOf(ImageContent::class, $normalized[1]);
        $this->assertNotSame($content[1]->data, $normalized[1]->data);
        $this->assertInstanceOf(TextContent::class, $normalized[2]);
        $this->assertStringContainsString('original 3000x1000', $normalized[2]->text);
    }

    public function testAToolsPictureThatCannotBeProcessedIsKeptAsTheToolMadeIt(): void
    {
        ImageProcess::$codec = false;
        ImageProcess::$magick = false;
        $content = [new ImageContent(base64_encode(self::header(3000, 1000)), 'image/png')];

        $this->assertSame($content, ImageProcess::normalizeToolResult($content));
        $text = [new TextContent('x')];
        $this->assertSame($text, ImageProcess::normalizeToolResult($text));
    }

    private function withoutGd(): void
    {
        ImageProcess::$codec = false;

        if (ImageProcess::codecName() === null) {
            $this->markTestSkipped('ImageMagick is not installed');
        }
    }

    private static function png(int $width, int $height, bool $noise = false): string
    {
        $image = imagecreatetruecolor($width, $height);

        if ($noise) {
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    imagesetpixel($image, $x, $y, random_int(0, 0xFFFFFF));
                }
            }
        }

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** A PNG whose header says $width by $height and nothing else — no codec reads it. */
    private static function header(int $width, int $height): string
    {
        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', $width, $height) . "\x08\x06\x00\x00\x00";
    }

    /** $jpeg with an APP1 EXIF segment holding only an orientation, put after the SOI marker. */
    private static function withOrientation(string $jpeg, int $orientation): string
    {
        $tiff = 'MM' . pack('n', 42) . pack('N', 8) . pack('n', 1)
            . pack('n', 0x0112) . pack('n', 3) . pack('N', 1) . pack('n', $orientation) . "\0\0" . pack('N', 0);
        $exif = "Exif\0\0" . $tiff;

        return "\xff\xd8\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    }
}

<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Utils;

use GdImage;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\Tui\Images\TerminalImage;

/**
 * Upstream's `utils/image-process.ts`, `image-resize-core.ts` and `tool-result-images.ts`: an
 * image on its way into the conversation is put in a format every provider takes and, unless
 * `images.autoResize` is off, fitted inside the provider's limits — 2000 by 2000 pixels and 4.5MB
 * of base64 by default, or the model's `inputLimits.images.resize`. One oversized picture makes a
 * provider refuse the whole conversation, not just the turn it arrived in.
 *
 * The strategy is upstream's to the step: fit the dimensions, try the smaller of PNG and JPEG,
 * then the other, then JPEG at falling qualities, and shrink by a quarter until something fits or
 * the picture is one pixel. A resized image comes with upstream's note on how to map coordinates back.
 *
 * **GD is the codec, ImageMagick the other one, and neither is required.** Upstream bundles Photon
 * (Rust compiled to WASM), so it can always resize; PHP has nothing it can bundle, and its equivalent
 * is `ext-gd`, which most builds have and some do not — Termux's PHP among them. Without GD the same
 * steps run through ImageMagick (`magick`, or IM6's `convert`), which the installer puts on such a
 * machine: the read tool and a pasted picture are fitted all the same, so the model is never handed
 * an omitted picture to go and shrink with a command of its own. With neither, an image already
 * inside the limits — measured from its header, which needs no codec — goes through as it is, and
 * one that is not is omitted with a sentence that says what is missing. Upstream with no Photon
 * omits every image, in-limits ones too; passing those through is the one deviation.
 */
final class ImageProcess
{
    public const int DEFAULT_MAX_WIDTH = 2000;
    public const int DEFAULT_MAX_HEIGHT = 2000;
    public const int DEFAULT_MAX_BYTES = 4_718_592; // 4.5MB of base64, below Anthropic's 5MB
    public const int DEFAULT_JPEG_QUALITY = 80;

    public const string CONVERT_FAILED = '[Image omitted: could not be converted to a supported inline image format.]';
    public const string RESIZE_FAILED = '[Image omitted: could not be resized below the inline image size limit.]';

    /** pig's own: the same omission with no codec at all, saying what would fix it. */
    public const string NO_CODEC = '[Image omitted: it is over the inline image size limit, and this machine has neither PHP\'s GD extension nor ImageMagick to resize it. Ask the user to install ImageMagick (or GD) and restart pig.]';

    /** How long one ImageMagick run may take, in seconds: a phone's photo takes well under one. */
    private const float MAGICK_TIMEOUT = 30.0;

    private const array SUPPORTED = [
        'image/png' => 'image/png',
        'image/jpeg' => 'image/jpeg',
        'image/jpg' => 'image/jpeg',
        'image/gif' => 'image/gif',
        'image/webp' => 'image/webp',
    ];

    /** Whether this PHP can decode and encode pictures. A seam for tests. */
    public static ?bool $codec = null;

    /** ImageMagick's binary — a path, or false for none. Looked up once; a seam for tests. */
    public static string|false|null $magick = null;

    /**
     * What resizes pictures here, for `/doctor`: `GD`, ImageMagick's path, or null for nothing.
     */
    public static function codecName(): ?string
    {
        return self::hasCodec() ? 'GD' : (self::magick() ?: null);
    }

    /**
     * Upstream's `processImage()`.
     *
     * @param array{maxWidth?: int, maxHeight?: int, maxBytes?: int, jpegQuality?: int}|null $resize
     * @return array{ok: true, data: string, mimeType: string, hints: list<string>}|array{ok: false, message: string}
     */
    public static function process(string $bytes, string $mimeType, bool $autoResize = true, ?array $resize = null): array
    {
        $normalized = self::normalize($bytes, $mimeType);

        if ($normalized === null) {
            return ['ok' => false, 'message' => self::CONVERT_FAILED];
        }

        [$bytes, $mimeType, $convertedFrom] = $normalized;
        $hints = [];

        if ($convertedFrom !== null && $convertedFrom !== $mimeType) {
            $hints[] = "[Image converted from {$convertedFrom} to {$mimeType}.]";
        }

        if (!$autoResize) {
            return ['ok' => true, 'data' => base64_encode($bytes), 'mimeType' => $mimeType, 'hints' => $hints];
        }

        $resized = self::resize($bytes, $mimeType, $resize);

        if ($resized === null) {
            return ['ok' => false, 'message' => self::codecName() === null ? self::NO_CODEC : self::RESIZE_FAILED];
        }

        if ($resized['wasResized']) {
            $scale = number_format($resized['originalWidth'] / $resized['width'], 2, '.', '');
            $hints[] = "[Image: original {$resized['originalWidth']}x{$resized['originalHeight']}, displayed at "
                . "{$resized['width']}x{$resized['height']}. Multiply coordinates by {$scale} to map to original image.]";
        }

        return ['ok' => true, 'data' => $resized['data'], 'mimeType' => $resized['mimeType'], 'hints' => $hints];
    }

    /**
     * Upstream's `normalizeToolResultImages()`: the images a tool handed back, processed once as
     * they enter the conversation. A picture that cannot be processed is kept as it was — the tool
     * made it, and the failure may only be a missing codec. The list comes back unchanged (the same
     * array) when nothing changed.
     *
     * @param list<TextContent|ImageContent> $content
     * @param array{maxWidth?: int, maxHeight?: int, maxBytes?: int, jpegQuality?: int}|null $resize
     * @return list<TextContent|ImageContent>
     */
    public static function normalizeToolResult(array $content, bool $autoResize = true, ?array $resize = null): array
    {
        $normalized = [];
        $changed = false;

        foreach ($content as $block) {
            if (!$block instanceof ImageContent) {
                $normalized[] = $block;

                continue;
            }

            $decoded = base64_decode($block->data, true);
            $processed = $decoded === false ? null : self::process($decoded, $block->mimeType, $autoResize, $resize);

            if ($processed === null || !$processed['ok']
                || ($processed['data'] === $block->data && $processed['mimeType'] === $block->mimeType && $processed['hints'] === [])) {
                $normalized[] = $block;

                continue;
            }

            $normalized[] = new ImageContent($processed['data'], $processed['mimeType']);

            if ($processed['hints'] !== []) {
                $normalized[] = new TextContent(implode("\n", $processed['hints']));
            }

            $changed = true;
        }

        return $changed ? $normalized : $content;
    }

    /** @return array{0: string, 1: string, 2: ?string}|null the bytes, their type, and what they were converted from */
    private static function normalize(string $bytes, string $mimeType): ?array
    {
        $base = strtolower(trim(explode(';', $mimeType)[0]));

        if (isset(self::SUPPORTED[$base])) {
            return [$bytes, self::SUPPORTED[$base], null];
        }

        if (!self::hasCodec() && ($magick = self::magick()) !== false) {
            $png = self::withInputFile($bytes, static fn (string $input): ?string => self::runMagick([$magick, "{$input}[0]", '-auto-orient', '-strip', 'png:-']));

            return $png === null ? null : [$png, 'image/png', $base];
        }

        $image = self::decode($bytes);

        if ($image === null) {
            return null;
        }

        $png = self::encode($image, 'image/png');

        return $png === null ? null : [$png, 'image/png', $base];
    }

    /**
     * Upstream's `resizeImageInProcess()`.
     *
     * @param array{maxWidth?: int, maxHeight?: int, maxBytes?: int, jpegQuality?: int}|null $options
     * @return array{data: string, mimeType: string, originalWidth: int, originalHeight: int, width: int, height: int, wasResized: bool}|null
     */
    private static function resize(string $bytes, string $mimeType, ?array $options): ?array
    {
        $maxWidth = $options['maxWidth'] ?? self::DEFAULT_MAX_WIDTH;
        $maxHeight = $options['maxHeight'] ?? self::DEFAULT_MAX_HEIGHT;
        $maxBytes = $options['maxBytes'] ?? self::DEFAULT_MAX_BYTES;
        $quality = $options['jpegQuality'] ?? self::DEFAULT_JPEG_QUALITY;
        $base64 = base64_encode($bytes);
        $orientation = ExifOrientation::of($bytes);

        // The size as it will be seen. Upstream decodes and turns it first; the header and the
        // orientation give the same two numbers without a codec.
        $header = TerminalImage::getImageDimensions($base64, $mimeType);
        [$width, $height] = $header === null ? [null, null] : [$header->widthPx, $header->heightPx];

        if ($width !== null && ExifOrientation::swapsAxes($orientation)) {
            [$width, $height] = [$height, $width];
        }

        if ($width !== null && $width <= $maxWidth && $height <= $maxHeight && strlen($base64) < $maxBytes) {
            return [
                'data' => $base64,
                'mimeType' => $mimeType,
                'originalWidth' => $width,
                'originalHeight' => $height,
                'width' => $width,
                'height' => $height,
                'wasResized' => false,
            ];
        }

        if (!self::hasCodec()) {
            $magick = self::magick();

            return $magick === false ? null : self::withInputFile(
                $bytes,
                static fn (string $input): ?array => self::resizeWithMagick($magick, $input, $base64, $mimeType, $width, $height, $maxWidth, $maxHeight, $maxBytes, $quality),
            );
        }

        $decoded = self::decode($bytes);

        if ($decoded === null) {
            return null;
        }

        $image = ExifOrientation::apply($decoded, $orientation);
        $originalWidth = imagesx($image);
        $originalHeight = imagesy($image);

        // Upstream's own check, on what was decoded — reached when the header could not be read.
        if ($originalWidth <= $maxWidth && $originalHeight <= $maxHeight && strlen($base64) < $maxBytes) {
            return [
                'data' => $base64,
                'mimeType' => $mimeType,
                'originalWidth' => $originalWidth,
                'originalHeight' => $originalHeight,
                'width' => $originalWidth,
                'height' => $originalHeight,
                'wasResized' => false,
            ];
        }

        $targetWidth = $originalWidth;
        $targetHeight = $originalHeight;

        if ($targetWidth > $maxWidth) {
            $targetHeight = (int) round($targetHeight * $maxWidth / $targetWidth);
            $targetWidth = $maxWidth;
        }

        if ($targetHeight > $maxHeight) {
            $targetWidth = (int) round($targetWidth * $maxHeight / $targetHeight);
            $targetHeight = $maxHeight;
        }

        $qualities = array_values(array_unique([$quality, 85, 70, 55, 40]));

        while (true) {
            $scaled = self::scaled($image, max(1, $targetWidth), max(1, $targetHeight));

            if ($scaled === null) {
                return null;
            }

            // Upstream's order (#11551): the smaller of PNG and JPEG at the configured quality, then
            // the other, and the lower JPEG qualities only if neither fits — PNG first whenever it
            // fit sent photos as PNGs many times the JPEG's size.
            $encoded = static function (string $type, ?int $q) use ($scaled): ?array {
                $bytes = self::encode($scaled, $type, $q);

                return $bytes === null ? null : [$type, base64_encode($bytes)];
            };
            $png = $encoded('image/png', null);
            $jpeg = $encoded('image/jpeg', $qualities[0]);
            $preferred = $jpeg !== null && ($png === null || strlen($jpeg[1]) < strlen($png[1])) ? [$jpeg, $png] : [$png, $jpeg];
            $fitted = static fn (array $candidate): array => [
                'data' => $candidate[1],
                'mimeType' => $candidate[0],
                'originalWidth' => $originalWidth,
                'originalHeight' => $originalHeight,
                'width' => $targetWidth,
                'height' => $targetHeight,
                'wasResized' => true,
            ];

            foreach ($preferred as $candidate) {
                if ($candidate !== null && strlen($candidate[1]) < $maxBytes) {
                    return $fitted($candidate);
                }
            }

            foreach (array_slice($qualities, 1) as $q) {
                $candidate = $encoded('image/jpeg', $q);

                if ($candidate !== null && strlen($candidate[1]) < $maxBytes) {
                    return $fitted($candidate);
                }
            }

            if ($targetWidth === 1 && $targetHeight === 1) {
                return null;
            }

            $nextWidth = $targetWidth === 1 ? 1 : max(1, (int) floor($targetWidth * 0.75));
            $nextHeight = $targetHeight === 1 ? 1 : max(1, (int) floor($targetHeight * 0.75));

            if ($nextWidth === $targetWidth && $nextHeight === $targetHeight) {
                return null;
            }

            $targetWidth = $nextWidth;
            $targetHeight = $nextHeight;
        }
    }

    /**
     * `resize()`'s steps through ImageMagick: the same fit, the smaller of PNG and JPEG first, then
     * JPEG at the same falling qualities, and the same shrinking by a quarter. Each size is scaled once from the original
     * (`-auto-orient` turning it as `ExifOrientation` would) into a PNG, and the JPEG attempts are
     * encoded from that small file rather than by decoding the photo again.
     *
     * @return array{data: string, mimeType: string, originalWidth: int, originalHeight: int, width: int, height: int, wasResized: bool}|null
     */
    private static function resizeWithMagick(
        string $magick,
        string $input,
        string $base64,
        string $mimeType,
        ?int $width,
        ?int $height,
        int $maxWidth,
        int $maxHeight,
        int $maxBytes,
        int $quality,
    ): ?array {
        // The header could not be read: ask ImageMagick, as GD's path asks what it decoded.
        if ($width === null || $height === null) {
            $size = self::runMagick([$magick, "{$input}[0]", '-auto-orient', '-format', '%w %h', 'info:']);

            if ($size === null || preg_match('/^(\d+) (\d+)$/', trim($size), $m) !== 1) {
                return null;
            }

            [$width, $height] = [(int) $m[1], (int) $m[2]];

            if ($width <= $maxWidth && $height <= $maxHeight && strlen($base64) < $maxBytes) {
                return [
                    'data' => $base64,
                    'mimeType' => $mimeType,
                    'originalWidth' => $width,
                    'originalHeight' => $height,
                    'width' => $width,
                    'height' => $height,
                    'wasResized' => false,
                ];
            }
        }

        $targetWidth = $width;
        $targetHeight = $height;

        if ($targetWidth > $maxWidth) {
            $targetHeight = (int) round($targetHeight * $maxWidth / $targetWidth);
            $targetWidth = $maxWidth;
        }

        if ($targetHeight > $maxHeight) {
            $targetWidth = (int) round($targetWidth * $maxHeight / $targetHeight);
            $targetHeight = $maxHeight;
        }

        $qualities = array_values(array_unique([$quality, 85, 70, 55, 40]));
        $scaledPath = $input . '-scaled.png';

        try {
            while (true) {
                $targetWidth = max(1, $targetWidth);
                $targetHeight = max(1, $targetHeight);
                $png = self::runMagick([$magick, "{$input}[0]", '-auto-orient', '-resize', "{$targetWidth}x{$targetHeight}!", '-strip', 'png:-']);

                if ($png === null || file_put_contents($scaledPath, $png) === false) {
                    return null;
                }

                // Over white, as a picture with transparency has to be for JPEG.
                $jpegAt = static function (int $q) use ($magick, $scaledPath): ?array {
                    $jpeg = self::runMagick([$magick, $scaledPath, '-background', 'white', '-alpha', 'remove', '-quality', (string) $q, 'jpeg:-']);

                    return $jpeg === null ? null : ['image/jpeg', base64_encode($jpeg)];
                };
                $pngCandidate = ['image/png', base64_encode($png)];
                $jpegCandidate = $jpegAt($qualities[0]);
                // The smaller of the two first, as on GD's path.
                $preferred = $jpegCandidate !== null && strlen($jpegCandidate[1]) < strlen($pngCandidate[1])
                    ? [$jpegCandidate, $pngCandidate]
                    : [$pngCandidate, $jpegCandidate];

                foreach ($preferred as $candidate) {
                    if ($candidate !== null && strlen($candidate[1]) < $maxBytes) {
                        return self::fitted($candidate[1], $candidate[0], $width, $height, $targetWidth, $targetHeight);
                    }
                }

                foreach (array_slice($qualities, 1) as $q) {
                    $candidate = $jpegAt($q);

                    if ($candidate !== null && strlen($candidate[1]) < $maxBytes) {
                        return self::fitted($candidate[1], 'image/jpeg', $width, $height, $targetWidth, $targetHeight);
                    }
                }

                if ($targetWidth === 1 && $targetHeight === 1) {
                    return null;
                }

                $nextWidth = $targetWidth === 1 ? 1 : max(1, (int) floor($targetWidth * 0.75));
                $nextHeight = $targetHeight === 1 ? 1 : max(1, (int) floor($targetHeight * 0.75));

                if ($nextWidth === $targetWidth && $nextHeight === $targetHeight) {
                    return null;
                }

                $targetWidth = $nextWidth;
                $targetHeight = $nextHeight;
            }
        } finally {
            if (is_file($scaledPath)) {
                unlink($scaledPath);
            }
        }
    }

    /** @return array{data: string, mimeType: string, originalWidth: int, originalHeight: int, width: int, height: int, wasResized: true} */
    private static function fitted(string $data, string $mimeType, int $originalWidth, int $originalHeight, int $width, int $height): array
    {
        return [
            'data' => $data,
            'mimeType' => $mimeType,
            'originalWidth' => $originalWidth,
            'originalHeight' => $originalHeight,
            'width' => $width,
            'height' => $height,
            'wasResized' => true,
        ];
    }

    /**
     * The picture in a file of its own for ImageMagick to read, readable by this user alone and
     * removed as soon as $use is done with it.
     *
     * @template T
     * @param \Closure(string): T $use
     * @return T|null
     */
    private static function withInputFile(string $bytes, \Closure $use): mixed
    {
        $input = sys_get_temp_dir() . '/pig-image-' . bin2hex(random_bytes(8));

        if (file_put_contents($input, '') === false || !chmod($input, 0o600) || file_put_contents($input, $bytes) === false) {
            if (is_file($input)) {
                unlink($input);
            }

            return null;
        }

        try {
            return $use($input);
        } finally {
            unlink($input);
        }
    }

    /**
     * What ImageMagick wrote to standard output, or null when it failed. On the loop when there is
     * a fiber (`Process::runAsync()`), so a photo being shrunk does not stop the keyboard.
     *
     * @param list<string> $command
     */
    private static function runMagick(array $command): ?string
    {
        [$exit, $output] = \Pig\Tui\Process::runAsync($command, self::MAGICK_TIMEOUT);

        return $exit === 0 && $output !== '' ? $output : null;
    }

    /**
     * ImageMagick's binary: `magick` (7), or `convert` (6) — not on Windows, where `convert.exe`
     * is the system's disk converter.
     */
    private static function magick(): string|false
    {
        if (self::$magick !== null) {
            return self::$magick;
        }

        $names = PHP_OS_FAMILY === 'Windows' ? ['magick.exe'] : ['magick', 'convert'];

        foreach ($names as $name) {
            foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
                $candidate = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name;

                if ($directory !== '' && is_file($candidate) && is_executable($candidate)) {
                    return self::$magick = $candidate;
                }
            }
        }

        return self::$magick = false;
    }

    /**
     * A two-density Workspace tile. Never launch a transcoder from the Web event loop or
     * decode an unbounded raster there. Unsupported inputs keep their existing lazy URL.
     * @return array{mimeType:string,data:string}|null
     */
    public static function thumbnail(string $bytes, string $mime): ?array
    {
        if (!self::hasCodec() || !in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            return null;
        }
        set_error_handler(static fn (): bool => true);
        try {
            $size = getimagesizefromstring($bytes);
        } finally {
            restore_error_handler();
        }
        if (!$size || $size['mime'] !== $mime || $size[0] * $size[1] > 12_000_000 || max($size[0], $size[1]) <= 256) {
            return null;
        }
        $small = self::resize($bytes, $mime, ['maxWidth' => 256, 'maxHeight' => 256]);
        return $small === null ? null : ['mimeType' => $small['mimeType'], 'data' => $small['data']];
    }

    private static function hasCodec(): bool
    {
        return self::$codec ?? (function_exists('imagecreatefromstring') && function_exists('imagepng'));
    }

    private static function decode(string $bytes): ?GdImage
    {
        if (!self::hasCodec()) {
            return null;
        }

        // `imagecreatefromstring()` warns as well as answering false on bytes it cannot read; the
        // false is the answer, and the warning has nowhere useful to go.
        set_error_handler(static fn (): bool => true);

        try {
            $image = imagecreatefromstring($bytes);
        } finally {
            restore_error_handler();
        }

        return $image instanceof GdImage ? $image : null;
    }

    private static function scaled(GdImage $image, int $width, int $height): ?GdImage
    {
        $scaled = imagecreatetruecolor($width, $height);

        if ($scaled === false) {
            return null;
        }

        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);
        imagefill($scaled, 0, 0, imagecolorallocatealpha($scaled, 0, 0, 0, 127));
        imagecopyresampled($scaled, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $scaled;
    }

    private static function encode(GdImage $image, string $type, ?int $quality = null): ?string
    {
        ob_start();

        try {
            $ok = $type === 'image/png' ? imagepng($image) : imagejpeg($image, null, $quality ?? self::DEFAULT_JPEG_QUALITY);
        } finally {
            $bytes = (string) ob_get_clean();
        }

        return $ok && $bytes !== '' ? $bytes : null;
    }
}

<?php

declare(strict_types=1);

namespace Contenir\Storage\Image;

use Contenir\Storage\Exception\WriteException;
use Contenir\Storage\Internal\Warnings;
use Contenir\Storage\VariantFit;
use Imagick;
use ImagickException;
use InvalidArgumentException;
use Override;

use function dirname;
use function escapeshellarg;
use function escapeshellcmd;
use function exec;
use function extension_loaded;
use function file_exists;
use function in_array;
use function is_dir;
use function is_executable;
use function is_readable;
use function is_writable;
use function mkdir;
use function pathinfo;
use function sprintf;
use function strtoupper;

use const PATHINFO_EXTENSION;

/**
 * Single-purpose ImageMagick-backed resizer used by storage backends.
 *
 * Prefers the native `imagick` PHP extension when it's loaded AND its
 * underlying ImageMagick build actually supports the destination format —
 * `extension_loaded('imagick')` alone doesn't guarantee that, since coders
 * like AVIF/WEBP (and delegates like SVG) vary by build. Verified per call
 * via {@see Imagick::queryFormats()} against the real installed formats,
 * not assumed from extension presence. Falls back to shelling out to a
 * `magick`/`convert` CLI binary when the extension can't handle the format,
 * e.g. some local dev setups without the extension at all.
 *
 * Resize semantics map to VariantFit:
 *  - Cover   → resize to cover, then crop centered to exact dimensions
 *  - Contain → fit inside the box, preserve aspect; never enlarges, so a
 *              source already inside the box keeps its size
 *  - Fill    → stretch to exact dimensions, ignore aspect
 *
 * @mago-expect lint:cyclomatic-complexity Holds both the imagick and CLI backends; splitting them is a follow-up.
 * @mago-expect lint:kan-defect Holds both the imagick and CLI backends; splitting them is a follow-up.
 * @mago-expect lint:too-many-methods Holds both the imagick and CLI backends; splitting them is a follow-up.
 */
final class ImageResizer implements ImageResizerInterface
{
    /**
     * Install locations probed, in order, when neither `magick` nor `convert`
     * is on the PATH.
     *
     * @var list<non-empty-string>
     */
    public const array DEFAULT_BINARY_CANDIDATES = [
        '/usr/local/bin/magick',
        '/usr/bin/magick',
        '/opt/homebrew/bin/magick',
        '/usr/local/bin/convert',
        '/usr/bin/convert',
    ];

    private ?string $binaryPath = null;

    private bool $binaryResolved;

    /** @var list<non-empty-string> */
    private readonly array $binaryCandidates;

    /** @var bool|null Explicit backend override for callers/tests; null defers to per-call format support. */
    private readonly ?bool $forcedUseExtension;

    /**
     * @param string|null $binaryPath   Absolute path to magick/convert, used as
     *                                  the fallback when the imagick extension
     *                                  can't handle a given format. When null,
     *                                  discovered from PATH the first time it
     *                                  is needed, never at construction (never
     *                                  throws). An empty string disables the CLI.
     * @param bool|null   $useExtension Force the native-extension path (true) or
     *                                  the CLI-binary path (false) for every
     *                                  call. When null (the default), decided
     *                                  per call from real format support.
     * @param list<non-empty-string>|null $binaryCandidates Install locations
     *                                  probed, in order, when discovery finds
     *                                  nothing on the PATH. Defaults to
     *                                  {@see self::DEFAULT_BINARY_CANDIDATES}.
     */
    public function __construct(
        ?string $binaryPath = null,
        ?bool $useExtension = null,
        ?array $binaryCandidates = null,
    ) {
        $this->forcedUseExtension = $useExtension;
        $this->binaryCandidates   = $binaryCandidates ?? self::DEFAULT_BINARY_CANDIDATES;
        $this->binaryResolved     = null !== $binaryPath;
        if ('' !== $binaryPath) {
            $this->binaryPath = $binaryPath;
        }
    }

    private static function extensionSupportsFormat(string $format): bool
    {
        return '' !== $format && in_array($format, (new Imagick())->queryFormats($format), strict: true);
    }

    /**
     * ImageMagick's read specifier for the first frame of $sourcePath. Given an
     * animation, the CLI otherwise writes one numbered file per frame and never
     * $destPath itself, and the extension keeps whichever frame it read last.
     */
    private static function firstFrame(string $sourcePath): string
    {
        return "{$sourcePath}[0]";
    }

    /**
     * @param list<non-empty-string> $candidates
     */
    private static function tryDiscoverBinary(array $candidates): ?string
    {
        foreach (['magick', 'convert'] as $binary) {
            $found = exec("which {$binary}");
            if (false !== $found && '' !== $found) {
                return $found;
            }
        }

        foreach ($candidates as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The ImageMagick CLI used when the extension cannot handle a format:
     * the configured path, the one discovered on first use, or null.
     */
    public function binaryPath(): ?string
    {
        if (! $this->binaryResolved) {
            $this->binaryPath     = self::tryDiscoverBinary($this->binaryCandidates);
            $this->binaryResolved = true;
        }

        return $this->binaryPath;
    }

    /**
     * Resize $sourcePath to $destPath at $width × $height honouring $fit.
     *
     * The destination directory is created if missing. Any existing file at
     * $destPath is overwritten.
     *
     * @throws WriteException If the source is unreadable, the destination
     *                             directory cannot be created/written, no
     *                             backend supports the destination format, or
     *                             ImageMagick fails.
     * @throws InvalidArgumentException If the dimensions do not suit $fit.
     *
     * @mago-expect lint:excessive-parameter-list Implements ImageResizerInterface::resize().
     */
    #[Override]
    public function resize(
        string $sourcePath,
        string $destPath,
        int $width,
        int $height,
        VariantFit $fit = VariantFit::Cover,
        ?int $quality = null,
    ): void {
        if (! is_readable($sourcePath)) {
            throw new WriteException(sprintf('Source image "%s" is not readable.', $sourcePath));
        }
        $this->assertValidDimensions($width, $height, $fit);

        $destDir = dirname($destPath);
        if (
            ! is_dir($destDir)
            && ! Warnings::suppress(mkdir(...), $destDir, permissions: 0o777, recursive: true)
            && ! is_dir($destDir)
        ) {
            throw new WriteException(sprintf('Cannot create destination directory "%s".', $destDir));
        }
        if (! is_writable($destDir)) {
            throw new WriteException(sprintf('Destination directory "%s" is not writable.', $destDir));
        }

        $qualityValue = $quality ?? 85;
        $format       = strtoupper(pathinfo($destPath, PATHINFO_EXTENSION));
        $useExtension = $this->forcedUseExtension
            ?? extension_loaded('imagick') && self::extensionSupportsFormat($format);

        if ($useExtension) {
            $this->resizeWithExtension($sourcePath, $destPath, $width, $height, $fit, $qualityValue);
            return;
        }

        $binaryPath = $this->binaryPath();
        if (null === $binaryPath) {
            throw new WriteException(sprintf(
                'No ImageMagick backend available for "%s" output: the imagick extension doesn\'t support it '
                    . 'and no magick/convert CLI binary was found.',
                $format,
            ));
        }

        $this->resizeWithBinary($binaryPath, $sourcePath, $destPath, $width, $height, $fit, $qualityValue);
    }

    /**
     * @throws InvalidArgumentException If the dimensions do not suit $fit.
     */
    private function assertValidDimensions(int $width, int $height, VariantFit $fit): void
    {
        if ($width <= 0 && $height <= 0) {
            throw new InvalidArgumentException('At least one of width or height must be > 0.');
        }

        if (VariantFit::Contain !== $fit && ($width <= 0 || $height <= 0)) {
            throw new InvalidArgumentException(sprintf(
                'VariantFit::%s requires both width and height to be > 0.',
                $fit->name,
            ));
        }
    }

    private function geometryArgs(int $width, int $height, VariantFit $fit): string
    {
        $geom = match (true) {
            $width > 0 && $height > 0 => sprintf('%dx%d', $width, $height),
            $width > 0 => sprintf('%dx', $width),
            default => sprintf('x%d', $height),
        };

        return match ($fit) {
            VariantFit::Cover => sprintf(
                '-resize %s -gravity center -extent %s',
                escapeshellarg("{$geom}^"),
                escapeshellarg($geom),
            ),
            VariantFit::Contain => sprintf('-resize %s', escapeshellarg("{$geom}>")),
            VariantFit::Fill    => sprintf('-resize %s', escapeshellarg("{$geom}!")),
        };
    }

    /**
     * With both sides given, fit inside the box. With one side 0 (the CLI's
     * "Wx"/"xH"), let Imagick derive the other from the source's aspect ratio:
     * bestfit has to be off for that, as it rejects 0 — and deriving the side
     * ourselves under bestfit re-derives the given side from the rounded one,
     * which can land a pixel short of it. A source already within every side
     * the box sets is left at its size.
     */
    private function resizeContain(Imagick $image, int $width, int $height): void
    {
        if (
            (
                $width <= 0
                || $image->getImageWidth() <= $width
            )
            && (
                $height <= 0
                || $image->getImageHeight() <= $height
            )
        ) {
            return;
        }

        $image->resizeImage($width, $height, Imagick::FILTER_LANCZOS, blur: 1, bestfit: $width > 0 && $height > 0);
    }

    /**
     * @throws WriteException
     *
     * @mago-expect lint:excessive-parameter-list Carries resize()'s arguments plus the resolved binary.
     */
    private function resizeWithBinary(
        string $binaryPath,
        string $sourcePath,
        string $destPath,
        int $width,
        int $height,
        VariantFit $fit,
        int $quality,
    ): void {
        // `-background none` preserves alpha for source PNGs/AVIFs; `$quality`
        // is consumed by the encoder driven by $destPath's extension.
        $command = sprintf(
            '%s %s -background none -colorspace sRGB -strip %s -unsharp 0x0.75 -quality %d %s 2>/dev/null',
            escapeshellcmd($binaryPath),
            escapeshellarg(self::firstFrame($sourcePath)),
            $this->geometryArgs($width, $height, $fit),
            $quality,
            escapeshellarg($destPath),
        );

        $exit   = 0;
        $output = [];
        exec($command, $output, $exit);

        if (0 !== $exit || ! file_exists($destPath)) {
            throw new WriteException(sprintf(
                'ImageMagick failed resizing "%s" → "%s" (exit %d).',
                $sourcePath,
                $destPath,
                $exit,
            ));
        }
    }

    /**
     * @throws WriteException
     *
     * @mago-expect lint:excessive-parameter-list Carries resize()'s arguments unchanged.
     */
    private function resizeWithExtension(
        string $sourcePath,
        string $destPath,
        int $width,
        int $height,
        VariantFit $fit,
        int $quality,
    ): void {
        try {
            $image = new Imagick(self::firstFrame($sourcePath));
            $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
            $image->stripImage();

            match ($fit) {
                VariantFit::Cover   => $image->cropThumbnailImage($width, $height),
                VariantFit::Contain => $this->resizeContain($image, $width, $height),
                VariantFit::Fill => $image->resizeImage(
                    $width,
                    $height,
                    Imagick::FILTER_LANCZOS,
                    blur: 1,
                    bestfit: false,
                ),
            };

            $image->unsharpMaskImage(
                radius: 0,
                sigma: 0.75,
                amount: 1,
                threshold: 0.05,
            );
            $image->setImageCompressionQuality($quality);
            $image->writeImage($destPath);
            $image->clear();
        } catch (ImagickException $e) {
            throw new WriteException(
                sprintf('ImageMagick failed resizing "%s" → "%s": %s', $sourcePath, $destPath, $e->getMessage()),
                previous: $e,
            );
        }
    }
}

<?php

namespace Z77\Module\Dms\Images;

use Z77\Core\DI;

/**
 * GD-backed {@see ImageProcessor} (OPEN-8). Chosen over Imagick because GD ships as a
 * PHP extension (no Composer dependency). Quality is pushed well past GD defaults to
 * narrow the visible gap to professional tools — `imagecopyresampled`, quality 90 unless
 * the installation or the variant names another ({@see VariantSpec::$quality}), and a mild
 * unsharp-mask after each downscale (a profile can switch it off); the per-image `showOriginal` /
 * per-profile `preserveOriginal` escape hatch (handled by the caller) covers the cases
 * where even that is not sharp enough.
 *
 * Downscale only: a spec wider than the source produces a variant at the source size,
 * never an upscaled (blurry) one. Source format is preserved (v1).
 *
 * A JPEG is written progressive: the same pixels, usually a few percent fewer bytes, and
 * the browser paints a first full-size pass early instead of top to bottom.
 *
 * EXIF orientation is applied (ADR-016 addendum 2026-12-26): the caller reads the Orientation
 * tag of the stored original and passes it; the decoded pixels are turned and mirrored to
 * display orientation before anything is cut, so a portrait photo whose camera stored it
 * landscape gives portrait variants. GD writes no EXIF, so a variant has no tag a browser could
 * apply a second time.
 */
final class GdImageProcessor implements ImageProcessor
{
    /** Quality of the lossy formats (JPEG, WebP) when neither installation nor variant names one. */
    public const DEFAULT_QUALITY = 90;

    private const PNG_COMPRESSION = 6;

    /** Raster formats GD can round-trip; anything else yields no derivatives. */
    private const SUPPORTED = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /**
     * The lowest quality of a full-size re-encode that applies the orientation to a public
     * original ({@see orient()}): that picture IS the original for the web, so it is not encoded
     * below 92 even when the installation's variant quality is lower (owner decision 2026-12-26).
     */
    public const ORIENT_MIN_QUALITY = 92;

    /**
     * @param int $defaultQuality the installation's quality for JPEG and WebP variants
     *                            (`dmsConfig['imageVariantQuality']`); a variant's own `q` wins
     *
     * @throws \InvalidArgumentException when the quality is not an integer from 1 to 100
     */
    public function __construct(private int $defaultQuality = self::DEFAULT_QUALITY)
    {
        if (!VariantSpec::isQuality($defaultQuality)) {
            throw new \InvalidArgumentException(
                "GdImageProcessor: dmsConfig['imageVariantQuality'] must be an integer from 1 to 100, got {$defaultQuality}."
            );
        }
    }

    /**
     * The processor with the installation's quality. A value that is no integer from 1 to 100
     * throws: a typo must not silently encode every image at another quality.
     */
    public static function fromConfig(): self
    {
        $quality = DI::getConfigManager()
            ->getArrayConfig('App/Config/dmsConfig', 'Z77\\Module\\Dms')
            ->get('imageVariantQuality', self::DEFAULT_QUALITY);
        if (!VariantSpec::isQuality($quality)) {
            throw new \InvalidArgumentException(
                "GdImageProcessor: dmsConfig['imageVariantQuality'] must be an integer from 1 to 100, got " . var_export($quality, true) . '.'
            );
        }

        return new self($quality);
    }

    /**
     * The installation's quality of the `admin` previews — what `z77/imaging` is handed when it
     * computes `s` and `m` because this processor's memory guard refused (plan §15 Q6).
     */
    public function quality(): int
    {
        return $this->defaultQuality;
    }

    public function generate(string $bytes, string $sourceExt, array $specs, int $orientation = 1): array
    {
        $ext = strtolower(ltrim($sourceExt, '.'));
        if (!in_array($ext, self::SUPPORTED, true)) {
            return [];
        }
        $orientation = self::validOrientation($orientation);

        // Memory guard BEFORE decoding: the decoded bitmap scales with pixels, not file
        // size (a 24-MP photo alone is ~120 MB). If it cannot fit, produce no derivatives
        // instead of fataling mid-save — the document still stores and serves its
        // original, the same graceful path as an unsupported format. A quarter turn needs a
        // second full-size bitmap while it runs (`imagerotate()` returns a new image).
        $dims = @getimagesizefromstring($bytes); // header read, cheap
        if ($dims === false) {
            return [];
        }
        [$ow, $oh] = self::orientedSize((int) $dims[0], (int) $dims[1], $orientation);
        if (!$this->fitsMemory($ow, $oh, $specs, $orientation >= 5)) {
            return [];
        }

        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return [];
        }
        $src = $this->applyOrientation($src, $orientation);
        if ($src === null) {
            return [];
        }

        $sw = imagesx($src);
        $sh = imagesy($src);

        $out = [];
        try {
            foreach ($specs as $spec) {
                [$destW, $destH, $cropW, $cropH, $cropX, $cropY] = $this->geometry($sw, $sh, $spec);

                $dst = imagecreatetruecolor($destW, $destH);
                $this->preserveAlpha($dst, $ext);
                imagecopyresampled($dst, $src, 0, 0, $cropX, $cropY, $destW, $destH, $cropW, $cropH);

                // Sharpen only when the image was actually scaled down, and the profile wants it.
                if ($spec->sharpen && ($destW < $cropW || $destH < $cropH)) {
                    $this->unsharp($dst);
                }

                $out[$spec->name] = new ProcessedVariant(
                    name: $spec->name,
                    bytes: $this->encode($dst, $ext, $spec->quality ?? $this->defaultQuality),
                    width: $destW,
                    height: $destH,
                    ext: $ext,
                );
                // Free each variant's pixels before the next one. A GdImage is an object since
                // PHP 8.0 and is freed when its last reference goes; `imagedestroy()` has no
                // effect and is DEPRECATED in 8.5 — in dev mode its notice printed HTML before
                // the upload's JSON and every upload looked failed (DMS-GD-DEPRECATION-001).
                unset($dst);
            }
        } finally {
            unset($src);
        }

        return $out;
    }

    /**
     * The original at full size with its EXIF orientation applied to the pixels, re-encoded in its
     * own format: the public copy of an original whose Orientation is not 1 (ADR-016 addendum
     * 2026-12-26). JPEG and WebP at the installation quality, never below
     * {@see ORIENT_MIN_QUALITY}; PNG and GIF lossless. No sharpening, no scaling. GD writes no
     * EXIF, so the copy carries no metadata and no tag a browser could apply again.
     *
     * Null when the format is not one GD round-trips, the picture cannot be decoded, or the
     * decoded bitmap and its turned copy do not fit the memory guard — the caller then keeps the
     * pixels and only the Orientation tag (a browser turns the picture itself).
     */
    public function orient(string $bytes, string $sourceExt, int $orientation): ?string
    {
        $ext         = strtolower(ltrim($sourceExt, '.'));
        $orientation = self::validOrientation($orientation);
        if (!in_array($ext, self::SUPPORTED, true)) {
            return null;
        }
        $dims = @getimagesizefromstring($bytes);
        if ($dims === false || !$this->fitsBitmaps((int) $dims[0] * (int) $dims[1] * ($orientation >= 5 ? 2 : 1))) {
            return null;
        }
        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            return null;
        }
        $img = $this->applyOrientation($img, $orientation);
        if ($img === null) {
            return null;
        }
        if (in_array($ext, ['png', 'webp', 'gif'], true)) {
            imagealphablending($img, false);
            imagesavealpha($img, true);
        }
        $out = $this->encode($img, $ext, max($this->defaultQuality, self::ORIENT_MIN_QUALITY));
        unset($img);

        return $out !== '' ? $out : null;
    }

    /**
     * Display dimensions of a stored picture: Orientation 5 to 8 turn it by a quarter, so width
     * and height swap; 1 to 4 keep them (mirror, half turn).
     *
     * @return array{0: int, 1: int}
     */
    public static function orientedSize(int $width, int $height, int $orientation): array
    {
        return self::validOrientation($orientation) >= 5 ? [$height, $width] : [$width, $height];
    }

    /** An EXIF Orientation from 1 to 8; anything else reads as 1 (as stored). */
    private static function validOrientation(int $orientation): int
    {
        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /**
     * Turns and mirrors the decoded pixels from stored to display orientation (EXIF 2.3, tag
     * 0x0112). `imagerotate()` turns counter-clockwise: 270 is a quarter turn clockwise. Mirrors
     * and the half turn work in place; a quarter turn returns a new image, the stored one is
     * freed. Null only when GD fails to turn.
     */
    private function applyOrientation(\GdImage $img, int $orientation): ?\GdImage
    {
        switch ($orientation) {
            case 2: imageflip($img, IMG_FLIP_HORIZONTAL); return $img;
            case 3: imageflip($img, IMG_FLIP_BOTH);       return $img;
            case 4: imageflip($img, IMG_FLIP_VERTICAL);   return $img;
            case 5: imageflip($img, IMG_FLIP_HORIZONTAL); $angle = 90;  break; // transpose
            case 6:                                        $angle = 270; break; // a quarter clockwise
            case 7: imageflip($img, IMG_FLIP_HORIZONTAL); $angle = 270; break; // transverse
            case 8:                                        $angle = 90;  break; // a quarter counter-clockwise
            default: return $img;
        }
        $turned = imagerotate($img, $angle, 0);
        unset($img);

        return $turned === false ? null : $turned;
    }

    /**
     * Compute destination size and the source crop rectangle for one spec.
     * `contain` fits within the box (downscale-only); `cover` (needs height)
     * centre-crops to the box aspect, then scales down to the box.
     *
     * @return array{0:int,1:int,2:int,3:int,4:int,5:int} [destW, destH, cropW, cropH, cropX, cropY]
     */
    private function geometry(int $sw, int $sh, VariantSpec $spec): array
    {
        if ($spec->fit === VariantSpec::FIT_COVER && $spec->height !== null) {
            $boxAspect = $spec->width / $spec->height;

            $cropW = $sw;
            $cropH = (int) round($sw / $boxAspect);
            if ($cropH > $sh) {
                $cropH = $sh;
                $cropW = (int) round($sh * $boxAspect);
            }
            $cropX = (int) (($sw - $cropW) / 2);
            $cropY = (int) (($sh - $cropH) / 2);

            $destW = min($spec->width, $cropW);
            $destH = min($spec->height, $cropH);

            return [max(1, $destW), max(1, $destH), $cropW, $cropH, $cropX, $cropY];
        }

        // contain
        $maxW  = $spec->width;
        $maxH  = $spec->height ?? PHP_INT_MAX;
        $scale = min($maxW / $sw, $maxH / $sh, 1.0);

        $destW = max(1, (int) round($sw * $scale));
        $destH = max(1, (int) round($sh * $scale));

        return [$destW, $destH, $sw, $sh, 0, 0];
    }

    /**
     * Whether decoding + processing fits the remaining memory budget: GD holds the
     * decoded source (~5 bytes/px incl. overhead) plus, per variant, the destination
     * bitmap AND `imageconvolution`'s internal working copy (the unsharp step clones
     * the image). Compared against the remaining `memory_limit` with a 20% safety
     * margin; an unlimited limit (-1) always fits.
     *
     * The budget is measured from USED bytes (`memory_get_usage(false)`), not reserved:
     * `(true)` includes ZendMM's freed-but-cached chunks, which stay elevated after a
     * prior variant generation in the same worker (php -S dev, LSAPI on cyon) although
     * the allocator reuses them — a `(true)`-based check refuses images that process
     * fine (DMS-MEM-001, review 2026-07-16).
     *
     * `$sw`/`$sh` are the DISPLAY dimensions; `$turns` adds the second full-size bitmap a quarter
     * turn holds while it runs (ADR-016 addendum 2026-12-26).
     *
     * @param list<VariantSpec> $specs
     */
    private function fitsMemory(int $sw, int $sh, array $specs, bool $turns = false): bool
    {
        $largestDest = 0;
        foreach ($specs as $spec) {
            [$destW, $destH] = $this->geometry($sw, $sh, $spec);
            $largestDest = max($largestDest, $destW * $destH);
        }

        return $this->fitsBitmaps($sw * $sh * ($turns ? 2 : 1) + 2 * $largestDest);
    }

    /**
     * Whether bitmaps of `$pixels` pixels in all (~5 bytes each incl. overhead) fit the remaining
     * `memory_limit` with a 20% margin; an unlimited limit (-1) always fits.
     */
    private function fitsBitmaps(int $pixels): bool
    {
        $limit = $this->memoryLimitBytes();
        if ($limit <= 0) {
            return true; // -1 = unlimited
        }
        $available = $limit - memory_get_usage(false);

        return $pixels * 5 <= (int) ($available * 0.8);
    }

    /** `memory_limit` in bytes; 0 = unlimited. Parses the K/M/G shorthand. */
    private function memoryLimitBytes(): int
    {
        $raw = ini_get('memory_limit');
        if ($raw === false || $raw === '' || $raw === '-1') {
            return 0;
        }
        $value = (int) $raw;

        return match (strtoupper(substr(trim($raw), -1))) {
            'G'     => $value * 1024 ** 3,
            'M'     => $value * 1024 ** 2,
            'K'     => $value * 1024,
            default => $value,
        };
    }

    private function preserveAlpha(\GdImage $img, string $ext): void
    {
        if (!in_array($ext, ['png', 'webp', 'gif'], true)) {
            return;
        }
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $transparent);
    }

    /**
     * Mild unsharp mask (centre 3, edges -0.5, divisor 1) — sharpens downscaled
     * detail without the haloing a stronger kernel produces.
     */
    private function unsharp(\GdImage $img): void
    {
        $kernel = [
            [0.0, -0.5, 0.0],
            [-0.5, 3.0, -0.5],
            [0.0, -0.5, 0.0],
        ];
        @imageconvolution($img, $kernel, 1.0, 0.0);
    }

    /**
     * `$quality` reaches the lossy encoders only; PNG and GIF are lossless. Interlacing is
     * switched on for JPEG alone (= progressive): an interlaced PNG or GIF is larger.
     */
    private function encode(\GdImage $img, string $ext, int $quality): string
    {
        if ($ext === 'jpg' || $ext === 'jpeg') {
            imageinterlace($img, true);
        }

        ob_start();
        match ($ext) {
            'png'  => imagepng($img, null, self::PNG_COMPRESSION),
            'webp' => imagewebp($img, null, $quality),
            'gif'  => imagegif($img),
            default => imagejpeg($img, null, $quality), // jpg / jpeg
        };

        return (string) ob_get_clean();
    }
}

<?php

namespace Z77\Module\Dms\Images;

/**
 * One named image size within an {@see ImageProfile} (OPEN-8). Immutable value object,
 * built from a module's `imageProfilesConfig.inc.php`. The {@see $name} doubles as the
 * blob variant name, so it is constrained to the same charset the blob store accepts
 * ({@see \Z77\Module\Dms\Blob\BlobStorage}) — a profile typo can never produce an
 * unstorable variant. `orig` and `orig-…` are reserved for the original and its public copy.
 *
 * `width` is mandatory (the responsive `srcset` width). `height` is optional: with only
 * a width the image is scaled proportionally; with both, {@see $fit} decides between
 * letterbox-fit (`contain`) and crop-to-fill (`cover`). `format` on a size is read and
 * ignored (the source format is kept); an output format is set per PROFILE — an image type,
 * {@see ImageProfile::isImageType()} — whose sizes must not carry `format` or `q`.
 *
 * `quality` (config key `q`, 1–100) is this variant's deviation from the installation's
 * `dmsConfig['imageVariantQuality']`; null = that default. It applies to the lossy
 * formats (JPEG, WebP) only — PNG and GIF are lossless and ignore it.
 *
 * `sharpen` is NOT a variant setting: it is the profile's switch ({@see ImageProfile::$sharpen}),
 * handed to each of its variants so the processor, which sees specs only, can follow it.
 */
final class VariantSpec
{
    public const FIT_CONTAIN = 'contain';
    public const FIT_COVER   = 'cover';

    public function __construct(
        public readonly string $name,
        public readonly int $width,
        public readonly ?int $height = null,
        public readonly string $fit = self::FIT_CONTAIN,
        public readonly ?string $format = null,
        public readonly ?int $quality = null,
        public readonly bool $sharpen = true,
    ) {
        if (!preg_match('/^[a-z0-9_-]+$/i', $name)) {
            throw new \InvalidArgumentException("VariantSpec: invalid variant name '{$name}'.");
        }
        // `orig` and `orig-…` are the store's own blobs: the original and its public copy
        // (DocumentService::publicOriginalPath(), ADR-016 addendum 2026-12-26). A variant of that
        // name would overwrite them.
        if (preg_match('/^orig(-|$)/i', $name)) {
            throw new \InvalidArgumentException("VariantSpec: the variant name '{$name}' is reserved (orig, orig-…).");
        }
        if ($width <= 0) {
            throw new \InvalidArgumentException("VariantSpec '{$name}': width must be positive, got {$width}.");
        }
        if ($height !== null && $height <= 0) {
            throw new \InvalidArgumentException("VariantSpec '{$name}': height must be positive or absent, got {$height}.");
        }
        if ($fit !== self::FIT_CONTAIN && $fit !== self::FIT_COVER) {
            throw new \InvalidArgumentException("VariantSpec '{$name}': fit must be 'contain' or 'cover', got '{$fit}'.");
        }
        if ($quality !== null && !self::isQuality($quality)) {
            throw new \InvalidArgumentException("VariantSpec '{$name}': quality 'q' must be an integer from 1 to 100, got {$quality}.");
        }
    }

    /**
     * Build a spec from one config entry, e.g. `fromConfig('thumb', ['w' => 200, 'h' => 200, 'fit' => 'cover'])`.
     * `$sharpen` comes from the profile the entry belongs to, never from the entry itself.
     */
    public static function fromConfig(string $name, array $cfg, bool $sharpen = true): self
    {
        if (array_key_exists('sharpen', $cfg)) {
            throw new \InvalidArgumentException("VariantSpec '{$name}': 'sharpen' is a switch of the profile, not of a variant.");
        }
        if (!isset($cfg['w'])) {
            throw new \InvalidArgumentException("VariantSpec '{$name}': config is missing required width 'w'.");
        }

        return new self(
            name: $name,
            width: (int) $cfg['w'],
            height: isset($cfg['h']) ? (int) $cfg['h'] : null,
            fit: (string) ($cfg['fit'] ?? self::FIT_CONTAIN),
            format: isset($cfg['format']) ? (string) $cfg['format'] : null,
            quality: self::qualityFromConfig($name, $cfg['q'] ?? null),
            sharpen: $sharpen,
        );
    }

    /** Whether $value is a usable lossy-encoder quality (shared with the installation default). */
    public static function isQuality(mixed $value): bool
    {
        return is_int($value) && $value >= 1 && $value <= 100;
    }

    /**
     * A config `q` is taken strictly: an integer from 1 to 100, nothing cast. A typo
     * (`'78'`, `0.78`, `780`) must fail loudly instead of silently encoding at another quality.
     */
    private static function qualityFromConfig(string $name, mixed $q): ?int
    {
        if ($q === null) {
            return null;
        }
        if (!self::isQuality($q)) {
            throw new \InvalidArgumentException(
                "VariantSpec '{$name}': quality 'q' must be an integer from 1 to 100, got " . var_export($q, true) . '.'
            );
        }

        return $q;
    }
}

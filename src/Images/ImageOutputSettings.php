<?php

namespace Z77\Module\Dms\Images;

/**
 * The output settings of ONE image of an image type, resolved from three levels — the lower
 * wins (DMS-IMAGE-OUT-001, image-tool-bauplan §6):
 *
 *   1. the installation's base per output format and its sharpening step ({@see ImageTypeDefaults});
 *   2. the image type's deviation (a profile with `format`, {@see ImageProfile});
 *   3. the deviation a person chose for this one image ({@see ImageChoice}).
 *
 * Also the vocabulary of the image-type config: the output formats and the four sharpening
 * steps, as plain strings. The image library `z77/imaging` has its own enums for them
 * (`Format`, `Sharpen`); the mapping from these strings belongs to the module-dms adapter that
 * builds the library's job, never into the config layer — the config stays readable without
 * the library installed.
 *
 * There is no automatic, size-dependent quality: the value is exactly what the three levels
 * say (owner 2026-12-27). Whether a size is sharpened at all (only when it is really
 * downscaled) is decided per output by the adapter, not here.
 */
final class ImageOutputSettings
{
    /** The output formats an image type may name, as written in the config and as variant `ext`. */
    public const FORMATS = ['jpg', 'webp', 'png'];

    /** The formats that take a quality. PNG is lossless. */
    public const LOSSY_FORMATS = ['jpg', 'webp'];

    /** The four sharpening steps, weakest first. */
    public const SHARPEN_STEPS = ['none', 'light', 'medium', 'strong'];

    /**
     * @param string   $format  one of {@see FORMATS}
     * @param int|null $quality 1–100 for a lossy format, null for PNG
     * @param string   $sharpen one of {@see SHARPEN_STEPS}
     */
    public function __construct(
        public readonly string $format,
        public readonly ?int $quality,
        public readonly string $sharpen,
    ) {
        if (!self::isFormat($format)) {
            throw new \InvalidArgumentException('ImageOutputSettings: ' . self::formatError($format));
        }
        if (!self::isSharpenStep($sharpen)) {
            throw new \InvalidArgumentException('ImageOutputSettings: ' . self::sharpenError($sharpen));
        }
        if (self::isLossy($format) && !VariantSpec::isQuality($quality)) {
            throw new \InvalidArgumentException(
                "ImageOutputSettings: '{$format}' needs a quality from 1 to 100, got " . var_export($quality, true) . '.'
            );
        }
        if (!self::isLossy($format) && $quality !== null) {
            throw new \InvalidArgumentException("ImageOutputSettings: '{$format}' is lossless and takes no quality.");
        }
    }

    /**
     * The lower level wins, per value: format = image ?? type; quality = image ?? the type's
     * value for THAT format ?? the installation's value for that format (a type's quality for
     * another format applies once a person switches the image to it); PNG takes none, a
     * quality chosen for it is ignored; sharpening = image ?? type ?? installation.
     */
    public static function resolve(ImageTypeDefaults $installation, ImageProfile $type, ?ImageChoice $image = null): self
    {
        if (!$type->isImageType()) {
            throw new \LogicException(
                "ImageOutputSettings: profile '{$type->name}' is no image type (no 'format') — its variants follow the legacy rules."
            );
        }

        $format  = $image?->format ?? $type->format;
        $quality = null;
        if (self::isLossy($format)) {
            $quality = $image?->quality ?? $type->quality[$format] ?? $installation->quality[$format];
        }
        $sharpen = $image?->sharpen ?? $type->sharpenStep ?? $installation->sharpen;

        return new self($format, $quality, $sharpen);
    }

    public static function isFormat(mixed $value): bool
    {
        return is_string($value) && in_array($value, self::FORMATS, true);
    }

    public static function isLossy(string $format): bool
    {
        return in_array($format, self::LOSSY_FORMATS, true);
    }

    public static function isSharpenStep(mixed $value): bool
    {
        return is_string($value) && in_array($value, self::SHARPEN_STEPS, true);
    }

    /** The error text for a value that is no output format (shared by the config classes). */
    public static function formatError(mixed $value): string
    {
        return "the format must be one of '" . implode("', '", self::FORMATS) . "', got " . var_export($value, true) . '.';
    }

    /** The error text for a value that is no sharpening step (shared by the config classes). */
    public static function sharpenError(mixed $value): string
    {
        return "the sharpening must be one of '" . implode("', '", self::SHARPEN_STEPS) . "', got " . var_export($value, true) . '.';
    }

    /**
     * A per-format quality map (`['jpg' => 80]`) taken strictly: keys are lossy formats, values
     * integers from 1 to 100, nothing cast. `$where` names the config place in the error.
     *
     * @return array<string, int>
     */
    public static function qualityMap(mixed $map, string $where): array
    {
        if (!is_array($map)) {
            throw new \InvalidArgumentException(
                "{$where}: 'quality' must be a map of format => quality, e.g. ['jpg' => 80], got " . var_export($map, true) . '.'
            );
        }
        foreach ($map as $format => $quality) {
            if (!is_string($format) || !self::isLossy($format)) {
                throw new \InvalidArgumentException(
                    "{$where}: 'quality' names '{$format}' — only the lossy formats '" . implode("', '", self::LOSSY_FORMATS) . "' take a quality."
                );
            }
            if (!VariantSpec::isQuality($quality)) {
                throw new \InvalidArgumentException(
                    "{$where}: quality of '{$format}' must be an integer from 1 to 100, got " . var_export($quality, true) . '.'
                );
            }
        }

        return $map;
    }
}

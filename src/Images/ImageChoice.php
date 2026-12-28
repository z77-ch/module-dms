<?php

namespace Z77\Module\Dms\Images;

/**
 * Level 3 of the image-type output settings: what a person chose for ONE image with
 * «einzeln anpassen» — only the values that deviate; null = the image type decides
 * (DMS-IMAGE-OUT-001, image-tool-bauplan §6–§7). The person may choose ANY output format,
 * quality and sharpening step; without the switch nobody chooses anything and there is no
 * choice at all.
 *
 * Stored on the document as `image.choice` (`['format' => 'jpg', 'quality' => 82,
 * 'sharpen' => 'strong']`, keys optional). Set only by server code from validated input,
 * never taken from a request as is (Rule 7). A quality given with PNG is ignored by
 * {@see ImageOutputSettings::resolve()} — PNG is lossless.
 */
final class ImageChoice
{
    public function __construct(
        public readonly ?string $format = null,
        public readonly ?int $quality = null,
        public readonly ?string $sharpen = null,
    ) {
        if ($format !== null && !ImageOutputSettings::isFormat($format)) {
            throw new \InvalidArgumentException('ImageChoice: ' . ImageOutputSettings::formatError($format));
        }
        if ($quality !== null && !VariantSpec::isQuality($quality)) {
            throw new \InvalidArgumentException("ImageChoice: the quality must be an integer from 1 to 100, got {$quality}.");
        }
        if ($sharpen !== null && !ImageOutputSettings::isSharpenStep($sharpen)) {
            throw new \InvalidArgumentException('ImageChoice: ' . ImageOutputSettings::sharpenError($sharpen));
        }
    }

    /**
     * Read a stored choice strictly: only `format`, `quality`, `sharpen`; each absent or null,
     * or a valid value of its exact type — `'82'` or `82.0` throw instead of being cast.
     */
    public static function fromArray(array $choice): self
    {
        $unknown = array_diff(array_keys($choice), ['format', 'quality', 'sharpen']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException("ImageChoice: unknown key '" . implode("', '", $unknown) . "' (allowed: 'format', 'quality', 'sharpen').");
        }
        $format  = $choice['format'] ?? null;
        $quality = $choice['quality'] ?? null;
        $sharpen = $choice['sharpen'] ?? null;
        if ($format !== null && !ImageOutputSettings::isFormat($format)) {
            throw new \InvalidArgumentException('ImageChoice: ' . ImageOutputSettings::formatError($format));
        }
        if ($quality !== null && !VariantSpec::isQuality($quality)) {
            throw new \InvalidArgumentException('ImageChoice: the quality must be an integer from 1 to 100, got ' . var_export($quality, true) . '.');
        }
        if ($sharpen !== null && !ImageOutputSettings::isSharpenStep($sharpen)) {
            throw new \InvalidArgumentException('ImageChoice: ' . ImageOutputSettings::sharpenError($sharpen));
        }

        return new self($format, $quality, $sharpen);
    }
}

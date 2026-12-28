<?php

namespace Z77\Module\Dms\Images;

use Z77\Core\DI;

/**
 * Level 1 of the image-type output settings: the installation's base quality per lossy
 * output format and its sharpening step — `dmsConfig['imageTypeDefaults']`
 * (DMS-IMAGE-OUT-001, image-tool-bauplan §6). An image type ({@see ImageProfile} with
 * `format`) records only its deviation, a person's choice per image ({@see ImageChoice})
 * deviates from both; {@see ImageOutputSettings::resolve()} combines the three.
 *
 * Read by image types only. Legacy profiles and the framework's `admin` previews keep
 * `dmsConfig['imageVariantQuality']`, the profile's boolean `sharpen` and the per-size `q`.
 *
 * Taken strictly: both lossy formats present, integers from 1 to 100, a step name, no other
 * key — a typo throws instead of encoding every image at another value.
 */
final class ImageTypeDefaults
{
    /**
     * The framework's base when the project's `dmsConfig` carries no `imageTypeDefaults` (a
     * project that overrides `dmsConfig.inc.php` as a whole without the key). Lab measurements:
     * WebP 75 sufficed at every measured size; JPG 60 is the weight compromise for large images
     * (small types raise it on level 2, see the profile docs).
     */
    public const DEFAULT_QUALITY = ['jpg' => 60, 'webp' => 75];

    public const DEFAULT_SHARPEN = 'medium';

    /**
     * @param array<string, int> $quality lossy format => 1–100, every lossy format present
     * @param string             $sharpen one of {@see ImageOutputSettings::SHARPEN_STEPS}
     */
    public function __construct(
        public readonly array $quality = self::DEFAULT_QUALITY,
        public readonly string $sharpen = self::DEFAULT_SHARPEN,
    ) {
        $where = "dmsConfig['imageTypeDefaults']";
        ImageOutputSettings::qualityMap($quality, $where);
        $missing = array_diff(ImageOutputSettings::LOSSY_FORMATS, array_keys($quality));
        if ($missing !== []) {
            throw new \InvalidArgumentException(
                "{$where}: 'quality' must name every lossy format, missing '" . implode("', '", $missing) . "'."
            );
        }
        if (!ImageOutputSettings::isSharpenStep($sharpen)) {
            throw new \InvalidArgumentException("{$where}: " . ImageOutputSettings::sharpenError($sharpen));
        }
    }

    /**
     * Build from the config value; null (the key is absent) = the framework's base. Anything
     * else must be `['quality' => [...], 'sharpen' => '…']`, both keys present, nothing more.
     */
    public static function fromArray(mixed $cfg): self
    {
        if ($cfg === null) {
            return new self();
        }
        $where = "dmsConfig['imageTypeDefaults']";
        if (!is_array($cfg)) {
            throw new \InvalidArgumentException("{$where} must be an array with 'quality' and 'sharpen', got " . var_export($cfg, true) . '.');
        }
        $unknown = array_diff(array_keys($cfg), ['quality', 'sharpen']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException("{$where}: unknown key '" . implode("', '", $unknown) . "' (allowed: 'quality', 'sharpen').");
        }
        foreach (['quality', 'sharpen'] as $key) {
            if (!array_key_exists($key, $cfg)) {
                throw new \InvalidArgumentException("{$where}: '{$key}' is missing.");
            }
        }
        if (!ImageOutputSettings::isSharpenStep($cfg['sharpen'])) {
            throw new \InvalidArgumentException("{$where}: " . ImageOutputSettings::sharpenError($cfg['sharpen']));
        }

        return new self(ImageOutputSettings::qualityMap($cfg['quality'], $where), $cfg['sharpen']);
    }

    /** The installation's level 1, read from the project's `dmsConfig` (override wins). */
    public static function fromConfig(): self
    {
        return self::fromArray(
            DI::getConfigManager()
                ->getArrayConfig('App/Config/dmsConfig', 'Z77\\Module\\Dms')
                ->get('imageTypeDefaults')
        );
    }
}

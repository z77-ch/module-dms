<?php

namespace Z77\Module\Dms\Images;

/**
 * A named set of image sizes (OPEN-8) — e.g. `slider` → {mobile, tablet, desktop}.
 * Immutable value object assembled from a module's `imageProfilesConfig.inc.php`.
 *
 * Two kinds, told apart by `format` ({@see isImageType()}):
 *
 * **Legacy profile (no `format`)** — exactly as before: the sizes are computed by
 * {@see GdImageProcessor} in the source format, at `dmsConfig['imageVariantQuality']` or a
 * size's own `q`.
 *
 * `preserveOriginal` is the profile-level counterpart of the per-document
 * `showOriginal` flag: when true, images saved under this profile are NOT reprocessed
 * through GD — the original bytes are served untouched (only the framework `admin`
 * thumbnail is generated for the management tool). Use it when a profile's images are
 * always hand-prepared (sharp hero/slider artwork).
 *
 * `sharpen` (default true) switches the unsharp mask after the downscale off for every
 * variant of the profile: sharpening costs about 40 % of a variant's bytes
 * (documents.md DMS-VARIANT-QUALITY-001). The framework's own `s`/`m` are not affected.
 *
 * **Image type (`format` set)** — DMS-IMAGE-OUT-001, image-tool-bauplan §6: the sizes are
 * written in that output format, quality and sharpening come from three levels (installation
 * {@see ImageTypeDefaults} → this type → a person's {@see ImageChoice}, the lower wins,
 * {@see ImageOutputSettings::resolve()}). The type records only its deviation: `quality` per
 * lossy format (`['jpg' => 80]`) and `sharpen` as a step name ({@see $sharpenStep}). The sizes
 * carry no `q` and no `format` (three levels, not four), all sizes with `h` share one aspect
 * (±1 %) — the type's aspect — and are cropped to it (`fit` `cover`; `contain` throws);
 * `preserveOriginal` throws, a boolean `sharpen` throws. The boolean {@see $sharpen} is a
 * legacy switch and means nothing for an image type.
 */
final class ImageProfile
{
    /** Reserved config key that flags the profile, not a variant. */
    private const KEY_PRESERVE_ORIGINAL = 'preserveOriginal';

    /** Reserved config key: the profile's sharpening switch (legacy) or step (image type), not a variant. */
    private const KEY_SHARPEN = 'sharpen';

    /** Reserved config key: the output format that makes the profile an image type. */
    private const KEY_FORMAT = 'format';

    /** Reserved config key: an image type's quality deviation per lossy format. */
    private const KEY_QUALITY = 'quality';

    /** Reserved config key: what a person reads instead of the name; a string, an array is a size of that name. */
    private const KEY_LABEL = 'label';

    /** Tolerance of the shared aspect of an image type's sizes with `h` (relative). */
    private const ASPECT_TOLERANCE = 0.01;

    /**
     * @param array<string, VariantSpec> $variants keyed by variant name
     * @param string|null        $format      output format of an image type; null = legacy profile
     * @param array<string, int> $quality     image type only: quality deviation per lossy format
     * @param string|null        $sharpenStep image type only: sharpening deviation; null = level 1
     * @param string|null        $label       what a person reads ({@see label()}); null = derived from the name
     */
    public function __construct(
        public readonly string $name,
        public readonly array $variants,
        public readonly bool $preserveOriginal = false,
        public readonly bool $sharpen = true,
        public readonly ?string $format = null,
        public readonly array $quality = [],
        public readonly ?string $sharpenStep = null,
        private readonly ?string $label = null,
    ) {
        if ($label !== null && trim($label) === '') {
            throw new \InvalidArgumentException("ImageProfile '{$name}': 'label' must not be empty.");
        }
        if ($variants === [] && !$preserveOriginal) {
            throw new \InvalidArgumentException(
                "ImageProfile '{$name}': has no variants and does not preserve the original — it would generate nothing."
            );
        }
        if ($format === null) {
            if ($quality !== [] || $sharpenStep !== null) {
                throw new \InvalidArgumentException(
                    "ImageProfile '{$name}': 'quality' and a sharpening step need 'format' — only an image type takes them."
                );
            }
        } else {
            $this->assertImageType();
        }
    }

    /**
     * Build a profile from its config block, e.g.
     * `fromConfig('slider', ['mobile' => ['w' => 768], 'desktop' => ['w' => 1920], 'preserveOriginal' => true])`
     * or, an image type, `fromConfig('tile', ['format' => 'webp', 'sharpen' => 'strong', 't550' => ['w' => 550, 'h' => 800]])`.
     * The reserved keys `preserveOriginal`, `sharpen`, `format`, `quality` and `label` are separated from
     * the variant entries; null reads as «not set». Without `format`, `sharpen` must be a real
     * boolean: `'no'` or `0` throws instead of being read as some truth value; with `format` it
     * must be a step name.
     */
    public static function fromConfig(string $name, array $cfg): self
    {
        $label = null;
        if (is_string($cfg[self::KEY_LABEL] ?? null)) {
            $label = $cfg[self::KEY_LABEL];
            unset($cfg[self::KEY_LABEL]);
        }
        $format = $cfg[self::KEY_FORMAT] ?? null;
        unset($cfg[self::KEY_FORMAT]);
        if ($format !== null) {
            return self::imageTypeFromConfig($name, $format, $cfg, $label);
        }
        if (isset($cfg[self::KEY_QUALITY])) {
            throw new \InvalidArgumentException(
                "ImageProfile '{$name}': 'quality' needs 'format' — only an image type takes it; a legacy size deviates with 'q'."
            );
        }
        unset($cfg[self::KEY_QUALITY]);

        $preserveOriginal = (bool) ($cfg[self::KEY_PRESERVE_ORIGINAL] ?? false);
        unset($cfg[self::KEY_PRESERVE_ORIGINAL]);

        $sharpen = $cfg[self::KEY_SHARPEN] ?? true;
        if (!is_bool($sharpen)) {
            throw new \InvalidArgumentException(
                "ImageProfile '{$name}': 'sharpen' must be true or false, got " . var_export($sharpen, true)
                . " (a sharpening step needs 'format')."
            );
        }
        unset($cfg[self::KEY_SHARPEN]);

        $variants = [];
        foreach ($cfg as $variantName => $variantCfg) {
            if (!is_array($variantCfg)) {
                throw new \InvalidArgumentException(
                    "ImageProfile '{$name}': variant '{$variantName}' must be a config array."
                );
            }
            $variants[$variantName] = VariantSpec::fromConfig((string) $variantName, $variantCfg, $sharpen);
        }

        return new self($name, $variants, $preserveOriginal, $sharpen, label: $label);
    }

    /** What a person reads: the config's `label`, else the name as words («kachel-hoch» → «Kachel hoch»). */
    public function label(): string
    {
        return $this->label ?? self::labelOf($this->name);
    }

    /** A type's name as words, for a type without a `label` — image and video types alike. */
    public static function labelOf(string $name): string
    {
        $words = str_replace(['-', '_'], ' ', $name);

        return mb_strtoupper(mb_substr($words, 0, 1)) . mb_substr($words, 1);
    }

    /** The widest size — what a picture has to give; null only for a profile without sizes. */
    public function largest(): ?VariantSpec
    {
        $largest = null;
        foreach ($this->variants as $spec) {
            if ($largest === null || $spec->width > $largest->width) {
                $largest = $spec;
            }
        }

        return $largest;
    }

    /**
     * Whether a picture (display orientation) fills the largest size without enlarging: the widest
     * frame of the type's aspect inside it is wide enough — the verdict of «Bild anpassen».
     */
    public function fits(int $width, int $height): bool
    {
        $aspect = $this->aspect();
        $widest = $aspect !== null ? min($width, (int) floor($height * $aspect + 1e-6)) : $width;

        return $widest >= ($this->largest()?->width ?? 0);
    }

    /** Whether this profile is an image type (it names an output format). */
    public function isImageType(): bool
    {
        return $this->format !== null;
    }

    /**
     * The image type's aspect (width / height) from its sizes with `h`; null for a legacy
     * profile and for a type of width-only sizes (free aspect). Sizes without `h` follow it.
     */
    public function aspect(): ?float
    {
        if ($this->format === null) {
            return null;
        }
        foreach ($this->variants as $spec) {
            if ($spec->height !== null) {
                return $spec->width / $spec->height;
            }
        }

        return null;
    }

    public function variant(string $name): ?VariantSpec
    {
        return $this->variants[$name] ?? null;
    }

    /**
     * @return list<string>
     */
    public function variantNames(): array
    {
        return array_keys($this->variants);
    }

    /**
     * An image type's config block: format, optional quality map and sharpening step, sizes.
     * A size with `h` is cropped to the type's aspect, so it gets `fit` `cover` unless the
     * config names another `fit` — which the constructor then refuses.
     */
    private static function imageTypeFromConfig(string $name, mixed $format, array $cfg, ?string $label): self
    {
        $where = "ImageProfile '{$name}'";
        if (!ImageOutputSettings::isFormat($format)) {
            throw new \InvalidArgumentException("{$where}: " . ImageOutputSettings::formatError($format));
        }
        if (array_key_exists(self::KEY_PRESERVE_ORIGINAL, $cfg)) {
            throw new \InvalidArgumentException(
                "{$where}: 'preserveOriginal' is not allowed on an image type — its images are always computed."
            );
        }

        $quality = [];
        if (isset($cfg[self::KEY_QUALITY])) {
            $quality = ImageOutputSettings::qualityMap($cfg[self::KEY_QUALITY], $where);
        }
        unset($cfg[self::KEY_QUALITY]);

        $sharpenStep = $cfg[self::KEY_SHARPEN] ?? null;
        if ($sharpenStep !== null && !ImageOutputSettings::isSharpenStep($sharpenStep)) {
            throw new \InvalidArgumentException("{$where}: on an image type " . ImageOutputSettings::sharpenError($sharpenStep));
        }
        unset($cfg[self::KEY_SHARPEN]);

        $variants = [];
        foreach ($cfg as $variantName => $variantCfg) {
            if (!is_array($variantCfg)) {
                throw new \InvalidArgumentException("{$where}: variant '{$variantName}' must be a config array.");
            }
            foreach (['q', 'format'] as $key) {
                if (array_key_exists($key, $variantCfg)) {
                    throw new \InvalidArgumentException(
                        "{$where}: size '{$variantName}' must not carry '{$key}' — an image type sets it once for all its sizes."
                    );
                }
            }
            if (isset($variantCfg['h']) && !array_key_exists('fit', $variantCfg)) {
                $variantCfg['fit'] = VariantSpec::FIT_COVER;
            }
            $variants[$variantName] = VariantSpec::fromConfig((string) $variantName, $variantCfg);
        }

        return new self($name, $variants, format: $format, quality: $quality, sharpenStep: $sharpenStep, label: $label);
    }

    /**
     * The image-type rules that hold however the profile was built (config or constructor).
     */
    private function assertImageType(): void
    {
        $where = "ImageProfile '{$this->name}'";
        if (!ImageOutputSettings::isFormat($this->format)) {
            throw new \InvalidArgumentException("{$where}: " . ImageOutputSettings::formatError($this->format));
        }
        if ($this->preserveOriginal) {
            throw new \InvalidArgumentException("{$where}: 'preserveOriginal' is not allowed on an image type.");
        }
        ImageOutputSettings::qualityMap($this->quality, $where);
        if ($this->sharpenStep !== null && !ImageOutputSettings::isSharpenStep($this->sharpenStep)) {
            throw new \InvalidArgumentException("{$where}: " . ImageOutputSettings::sharpenError($this->sharpenStep));
        }

        $aspect = null;
        foreach ($this->variants as $spec) {
            if ($spec->quality !== null || $spec->format !== null) {
                throw new \InvalidArgumentException(
                    "{$where}: size '{$spec->name}' must not carry a quality or a format — an image type sets them once."
                );
            }
            if ($spec->height === null) {
                continue;
            }
            if ($spec->fit !== VariantSpec::FIT_COVER) {
                throw new \InvalidArgumentException(
                    "{$where}: size '{$spec->name}' — an image type crops to its aspect; 'fit' must be 'cover' (or absent), not '{$spec->fit}'."
                );
            }
            $ratio = $spec->width / $spec->height;
            if ($aspect === null) {
                $aspect = $ratio;
            } elseif (abs($ratio / $aspect - 1) > self::ASPECT_TOLERANCE) {
                throw new \InvalidArgumentException(sprintf(
                    "%s: size '%s' (%d × %d) has another aspect than the type's first size with 'h' (%.4f against %.4f, more than 1 %% apart).",
                    $where, $spec->name, $spec->width, $spec->height, $ratio, $aspect
                ));
            }
        }
    }
}

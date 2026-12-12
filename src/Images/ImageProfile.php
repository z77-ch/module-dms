<?php

namespace Z77\Module\Dms\Images;

/**
 * A named set of image sizes (OPEN-8) — e.g. `slider` → {mobile, tablet, desktop}.
 * Immutable value object assembled from a module's `imageProfilesConfig.inc.php`.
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
 */
final class ImageProfile
{
    /** Reserved config key that flags the profile, not a variant. */
    private const KEY_PRESERVE_ORIGINAL = 'preserveOriginal';

    /** Reserved config key: the profile's sharpening switch, not a variant. */
    private const KEY_SHARPEN = 'sharpen';

    /**
     * @param array<string, VariantSpec> $variants keyed by variant name
     */
    public function __construct(
        public readonly string $name,
        public readonly array $variants,
        public readonly bool $preserveOriginal = false,
        public readonly bool $sharpen = true,
    ) {
        if ($variants === [] && !$preserveOriginal) {
            throw new \InvalidArgumentException(
                "ImageProfile '{$name}': has no variants and does not preserve the original — it would generate nothing."
            );
        }
    }

    /**
     * Build a profile from its config block, e.g.
     * `fromConfig('slider', ['mobile' => ['w' => 768], 'desktop' => ['w' => 1920], 'preserveOriginal' => true])`.
     * The reserved keys `preserveOriginal` and `sharpen` are separated from the variant
     * entries. `sharpen` must be a real boolean: `'no'` or `0` throws instead of being read
     * as some truth value.
     */
    public static function fromConfig(string $name, array $cfg): self
    {
        $preserveOriginal = (bool) ($cfg[self::KEY_PRESERVE_ORIGINAL] ?? false);
        unset($cfg[self::KEY_PRESERVE_ORIGINAL]);

        $sharpen = $cfg[self::KEY_SHARPEN] ?? true;
        if (!is_bool($sharpen)) {
            throw new \InvalidArgumentException(
                "ImageProfile '{$name}': 'sharpen' must be true or false, got " . var_export($sharpen, true) . '.'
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

        return new self($name, $variants, $preserveOriginal, $sharpen);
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
}

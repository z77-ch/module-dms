<?php

namespace Z77\Module\Dms\Videos;

/**
 * One configured size of a {@see VideoType}: the slot on the page (`w` × `h`, both required), the
 * CSS media condition it is made for (null = the base, for every other screen) and the type's
 * `fit`. {@see judge()} is the ONE size check of the DMS — upload, window and marks ask it
 * (DMS-VIDEO-TYPE-001, video-type-bauplan §5, §7).
 */
final class VideoSize
{
    /** The page fills the container with the video: any aspect, the sides may be cut off. */
    public const FIT_COVER = 'cover';

    /** The page shows the whole video inside the container: any aspect. */
    public const FIT_CONTAIN = 'contain';

    /** Without `fit`: how far a file's aspect may lie from the size's own, in percent. */
    private const ASPECT_TOLERANCE_PERCENT = 1;

    private const KEYS = ['w', 'h', 'media'];

    /** Variant names the store uses itself; a size name is a part of the address like them. */
    private const RESERVED_NAMES = ['s', 'm', 'l', 'xl'];

    /** `(feature)` or `(feature: value)`; the value is a number with an optional unit, a ratio or a keyword. */
    private const MEDIA_FEATURE = '\([a-z][a-z-]*(?: ?: ?(?:[0-9]+(?:\.[0-9]+)?[a-z]{0,4}(?: ?\/ ?[0-9]+)?|[a-z][a-z-]*))?\)';

    private const MEDIA_MAX_LENGTH = 200;

    /**
     * @param string|null $media see {@see isMediaCondition()}
     * @param string|null $fit   {@see FIT_COVER}, {@see FIT_CONTAIN} or null (the file has the size's own aspect)
     */
    public function __construct(
        public readonly string $name,
        public readonly int $width,
        public readonly int $height,
        public readonly ?string $media = null,
        public readonly ?string $fit = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9-]*$/D', $name) !== 1) {
            throw new \InvalidArgumentException(
                "VideoSize '{$name}': a size name is a part of the address — lower-case letters, digits and hyphens, a letter first."
            );
        }
        if (in_array($name, self::RESERVED_NAMES, true) || str_starts_with($name, 'orig') || str_starts_with($name, 'poster')) {
            throw new \InvalidArgumentException("VideoSize '{$name}': the name is used by the document store.");
        }
        if ($width < 1 || $height < 1) {
            throw new \InvalidArgumentException("VideoSize '{$name}': 'w' and 'h' must be positive integers.");
        }
        if ($media !== null && !self::isMediaCondition($media)) {
            throw new \InvalidArgumentException(
                "VideoSize '{$name}': 'media' must be a CSS media condition like '(max-width: 768px)', got " . var_export($media, true) . '.'
            );
        }
        if (!self::isFit($fit)) {
            throw new \InvalidArgumentException("VideoSize '{$name}': 'fit' must be 'cover' or 'contain', got '{$fit}'.");
        }
    }

    /** The name as the Drive shows it: a size has no label of its own. */
    public function label(): string
    {
        return ucfirst($this->name);
    }

    /** Build a size from its config block; a missing, wrongly typed or unknown key throws. */
    public static function fromConfig(string $name, array $cfg, ?string $fit): self
    {
        foreach (array_keys($cfg) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                throw new \InvalidArgumentException("VideoSize '{$name}': unknown key '{$key}' (known: " . implode(', ', self::KEYS) . ').');
            }
        }
        foreach (['w', 'h'] as $key) {
            if (!is_int($cfg[$key] ?? null)) {
                throw new \InvalidArgumentException("VideoSize '{$name}': '{$key}' is required and must be a positive integer.");
            }
        }
        $media = $cfg['media'] ?? null;
        if ($media !== null && !is_string($media)) {
            throw new \InvalidArgumentException("VideoSize '{$name}': 'media' must be a string.");
        }

        return new self($name, $cfg['w'], $cfg['h'], $media, $fit);
    }

    public static function isFit(mixed $fit): bool
    {
        return $fit === null || $fit === self::FIT_COVER || $fit === self::FIT_CONTAIN;
    }

    /**
     * Whether a string is a media condition a size may carry. It goes into an HTML attribute, and a
     * browser drops a condition it cannot read without a word — so only a small, common part of the
     * CSS syntax is accepted, in lower case: `(feature: value)`, several joined by ` and `,
     * alternatives by a comma, an optional `screen and` / `all and` (with `only` / `not`) in front.
     */
    public static function isMediaCondition(string $media): bool
    {
        $feature = self::MEDIA_FEATURE;
        $query   = "(?:(?:only |not )?(?:screen|all) and )?{$feature}(?: and {$feature})*";

        return strlen($media) <= self::MEDIA_MAX_LENGTH && preg_match("/^{$query}(?:, ?{$query})*$/D", $media) === 1;
    }

    /**
     * Whether a probed file fits this size: null = it does, else the reason for the person (German).
     * Its DISPLAY dimensions count (rotation and pixel aspect applied by the probe). A file the probe
     * refused fits no size: its reason is the answer.
     */
    public function judge(VideoInfo $info): ?string
    {
        return $info->isAccepted() ? $this->judgeDimensions($info->width, $info->height) : $info->message();
    }

    /**
     * The rule behind {@see judge()}. Without `fit`: the size's aspect within 1 % and at least its
     * dimensions; `cover`: any aspect, width AND height at least the container's; `contain`: any
     * aspect, at least one side reaches the container. No upper cap — larger serves dense screens.
     */
    public function judgeDimensions(int $width, int $height): ?string
    {
        $wide = $width >= $this->width;
        $high = $height >= $this->height;

        $wanted = match (true) {
            $this->fit === self::FIT_CONTAIN => $wide || $high ? null : "{$this->width} breit oder {$this->height} hoch",
            $this->fit === null && !$this->hasAspectOf($width, $height) => "Seitenverhältnis {$this->width} × {$this->height}",
            default => $wide && $high ? null : "mindestens {$this->width} × {$this->height}",
        };

        return $wanted === null ? null : "{$width} × {$height}, verlangt {$wanted}";
    }

    /** `abs((W/H) / (w/h) − 1) ≤ 1 %`, in integers: a file exactly at the limit passes. */
    public function hasAspectOf(int $width, int $height): bool
    {
        $file = $width * $this->height;
        $size = $this->width * $height;

        return abs($file - $size) * 100 <= $size * self::ASPECT_TOLERANCE_PERCENT;
    }

    /**
     * Delivery only ({@see MediaVideo}): which file plays in this size when it has none of its own. One of
     * the size's aspect, else those of the nearest aspect; among them the smallest that covers the size,
     * else the largest (video-type-bauplan §12). How the page shows a file of another shape: {@see MediaVideo::forPath()}.
     *
     * @param array<string, array{w: int, h: int}> $files key => dimensions, all above 0
     * @return string|null the key; null only without a file
     */
    public function standIn(array $files): ?string
    {
        $aspect  = $this->width / $this->height;
        $far     = static fn(array $file): float => abs(log($file['w'] / $file['h'] / $aspect));
        $choices = array_filter($files, fn(array $file): bool => $this->hasAspectOf($file['w'], $file['h']));
        if ($choices === [] && $files !== []) {
            $nearest = min(array_map($far, $files));
            $choices = array_filter($files, static fn(array $file): bool => $far($file) - $nearest < 1e-9);
        }

        $covers = fn(array $file): bool => $file['w'] >= $this->width && $file['h'] >= $this->height;
        $large  = array_filter($choices, $covers);
        $pixels = static fn(array $a, array $b): int => $a['w'] * $a['h'] <=> $b['w'] * $b['h'];
        uasort($choices, $pixels);
        uasort($large, $pixels);
        $key = $large !== [] ? array_key_first($large) : array_key_last($choices);

        return $key === null ? null : (string) $key;
    }
}

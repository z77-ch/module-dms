<?php

namespace Z77\Module\Dms\Videos;

use Z77\Module\Dms\Images\ImageProfile;

/**
 * A video type (DMS-VIDEO-TYPE-001, video-type-bauplan §5): the sizes a display video of a folder
 * has, each delivered as one finished MP4 — the server converts nothing. Immutable value object
 * assembled from the project's `videoTypesConfig.inc.php` ({@see VideoTypeRegistry}). `fit` belongs
 * to the type: a page gets one `object-fit` for the whole video.
 */
final class VideoType
{
    /** A set is staged within the open chunked uploads one person may hold. */
    public const MAX_SIZES = 8;

    private const KEY_FIT = 'fit';

    /** What a person reads instead of the name; a string, an array is a size of that name. */
    private const KEY_LABEL = 'label';

    /**
     * @param array<string, VideoSize> $sizes size name => size, in the order of the config; exactly
     *                                        one without `media` (the base)
     */
    public function __construct(
        public readonly string $name,
        public readonly array $sizes,
        public readonly ?string $fit = null,
        private readonly ?string $label = null,
    ) {
        if ($label !== null && trim($label) === '') {
            throw new \InvalidArgumentException("VideoType '{$name}': 'label' must not be empty.");
        }
        // One plain word: it stands in the document's record and is posted by the window.
        if (preg_match('/^[a-z0-9_-]+$/iD', $name) !== 1) {
            throw new \InvalidArgumentException("VideoType '{$name}': a type name takes letters, digits, '_' and '-' only.");
        }
        if (!VideoSize::isFit($fit)) {
            throw new \InvalidArgumentException("VideoType '{$name}': 'fit' must be 'cover' or 'contain', got '{$fit}'.");
        }
        if (count($sizes) > self::MAX_SIZES) {
            throw new \InvalidArgumentException("VideoType '{$name}': " . count($sizes) . ' sizes, at most ' . self::MAX_SIZES . ' are possible.');
        }

        $bases = [];
        foreach ($sizes as $size) {
            if ($size->fit !== $fit) {
                throw new \InvalidArgumentException("VideoType '{$name}': size '{$size->name}' has another 'fit' than its type.");
            }
            if ($size->media === null) {
                $bases[] = $size->name;
            }
        }
        if (count($bases) !== 1) {
            throw new \InvalidArgumentException(
                "VideoType '{$name}': exactly one size must have no 'media' (the base for every other screen), found "
                . ($bases === [] ? 'none' : implode(', ', $bases)) . '.'
            );
        }
    }

    /**
     * Build a type from its config block, e.g.
     * `fromConfig('slider', ['fit' => 'cover', 'mobile' => ['w' => 720, 'h' => 1280, 'media' => '(max-width: 768px)'], 'desktop' => ['w' => 1920, 'h' => 800]])`.
     * Every key but `fit` and `label` is a size; null reads as «not set». Anything else throws.
     */
    public static function fromConfig(string $name, array $cfg): self
    {
        $fit = $cfg[self::KEY_FIT] ?? null;
        unset($cfg[self::KEY_FIT]);
        if (!VideoSize::isFit($fit)) {
            throw new \InvalidArgumentException("VideoType '{$name}': 'fit' must be 'cover' or 'contain', got " . var_export($fit, true) . '.');
        }

        $label = null;
        if (is_string($cfg[self::KEY_LABEL] ?? null)) {
            $label = $cfg[self::KEY_LABEL];
            unset($cfg[self::KEY_LABEL]);
        }

        $sizes = [];
        foreach ($cfg as $key => $sizeCfg) {
            if (!is_array($sizeCfg)) {
                throw new \InvalidArgumentException("VideoType '{$name}': unknown key '{$key}' — beside 'fit' and 'label' every key is a size with a config array.");
            }
            try {
                $sizes[(string) $key] = VideoSize::fromConfig((string) $key, $sizeCfg, $fit);
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException("VideoType '{$name}': " . $e->getMessage(), 0, $e);
            }
        }

        return new self($name, $sizes, $fit, $label);
    }

    /** What a person reads: the config's `label`, else the name as words. */
    public function label(): string
    {
        return $this->label ?? ImageProfile::labelOf($this->name);
    }

    /**
     * The size a file's dimensions speak for: of those it passes one of its own orientation, among
     * them the largest. Orientation first, because with `fit` a large upright phone film passes the
     * wide desktop size too.
     *
     * @param array<string, mixed> $taken sizes (as keys) that are not free
     * @return string|null null = it passes no free size
     */
    public function sizeFor(int $width, int $height, array $taken = []): ?string
    {
        $best = null;
        foreach ($this->sizes as $name => $size) {
            if (isset($taken[$name]) || $size->judgeDimensions($width, $height) !== null) {
                continue;
            }
            $rank = [-abs(($width <=> $height) - ($size->width <=> $size->height)), $size->width * $size->height];
            if ($best === null || $rank > $best[1]) {
                $best = [(string) $name, $rank];
            }
        }

        return $best[0] ?? null;
    }

    /**
     * A proposal which file fills which size: from the largest file down, each takes the free size
     * {@see sizeFor()} names. A person may change it; it stores nothing.
     *
     * @param array<string, VideoInfo> $files key => what the probe read
     * @return array<string, string> size => key of its file; sizes without a file are absent
     */
    public function suggest(array $files): array
    {
        uasort($files, static fn (VideoInfo $a, VideoInfo $b): int => $b->width * $b->height <=> $a->width * $a->height);

        $taken = [];
        foreach ($files as $key => $info) {
            $size = $info->isAccepted() ? $this->sizeFor($info->width, $info->height, $taken) : null;
            if ($size !== null) {
                $taken[$size] = (string) $key;
            }
        }

        return $taken;
    }

    /** Why a file fits no size of the type, one reason per size: «Desktop: 640 × 360, verlangt …». */
    public function reasons(VideoInfo $info): string
    {
        if (!$info->isAccepted()) {
            return $info->message();
        }
        $reasons = [];
        foreach ($this->sizes as $size) {
            $reason = $size->judge($info);
            if ($reason !== null) {
                $reasons[] = "{$size->label()}: {$reason}";
            }
        }

        return $reasons === [] ? '' : implode('; ', $reasons) . '.';
    }
}

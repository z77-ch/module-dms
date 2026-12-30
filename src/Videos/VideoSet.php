<?php

namespace Z77\Module\Dms\Videos;

use Z77\Module\Dms\Entities\Document;

/**
 * The files of a display video (DMS-VIDEO-TYPE-001, video-type-bauplan §6) — the ONE reader of
 * `Document.video` together with the variant rows. The leading file IS the document's original and
 * has no row; every other size is a variant blob with its own row.
 */
final class VideoSet
{
    /** Variant name of a size's poster: `poster-<size>` (no size may be named like that). */
    public const POSTER_PREFIX = 'poster-';

    /** Extension and MIME every file of a set is stored with. */
    public const EXT  = 'mp4';
    public const MIME = 'video/mp4';

    /**
     * @param string $leading the size the original fills
     * @param array<string, array{w: int, h: int, bytes: int, name: string, variant: ?string, poster: ?string}> $files
     *        size => the stored file; `variant` null = the original, `poster` = the variant name of its poster
     * @param float|null $posterAt the second the frames were taken at
     * @param string $seenAt the stale-edit stamp
     */
    private function __construct(
        public readonly string $leading,
        public readonly array $files,
        public readonly ?float $posterAt,
        public readonly string $seenAt,
    ) {
    }

    /** The set of a display video; null for every other document, a plain video included. */
    public static function of(Document $doc): ?self
    {
        if (!$doc->isDisplayVideo()) {
            return null;
        }
        $video    = $doc->getVideo();
        $variants = $doc->getVariants();
        $leading  = (string) ($video['leading'] ?? '');
        $files    = [];
        foreach ((array) ($video['names'] ?? []) as $size => $name) {
            $size = (string) $size;
            $row  = $size === $leading
                ? ['w' => $doc->getWidth(), 'h' => $doc->getHeight(), 'bytes' => $doc->getSizeBytes()]
                : ($variants[$size] ?? null);
            if (!is_array($row)) {
                continue;
            }
            $files[$size] = [
                'w'       => (int) ($row['w'] ?? 0),
                'h'       => (int) ($row['h'] ?? 0),
                'bytes'   => (int) ($row['bytes'] ?? 0),
                'name'    => (string) $name,
                'variant' => $size === $leading ? null : $size,
                'poster'  => isset($variants[self::POSTER_PREFIX . $size]) ? self::POSTER_PREFIX . $size : null,
            ];
        }

        return new self($leading, $files, is_numeric($video['posterAt'] ?? null) ? (float) $video['posterAt'] : null, (string) ($video['at'] ?? ''));
    }
}

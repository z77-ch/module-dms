<?php

namespace Z77\Module\Dms\Videos;

use Z77\Module\Dms\Blob\BlobStorage;
use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Services\DocumentService;

/**
 * What a template needs to play a display video — the answer behind the {@see \mediaVideo()} helper,
 * the twin of {@see \Z77\Module\Dms\Images\MediaSrcset} (DMS-VIDEO-TYPE-001, video-type-bauplan §12).
 * One source per configured size; a size without a file gets a stored one ({@see VideoSize::standIn()}).
 * Data only, raw: the template escapes every value.
 */
final class MediaVideo
{
    /** @param VideoTypeRegistry|null $types null = read from the project config with the first display video */
    public function __construct(
        private DocumentService $docs,
        private ?VideoTypeRegistry $types = null,
    ) {
    }

    /**
     * The display video at the structural slug path (`'front/slider/see.mp4'`), only when `/media`
     * hands it to anybody; null for everything else, a plain video included.
     *
     * - `sources`: in the order of the config, the size without `media` last — a browser takes the
     *   FIRST source whose condition holds. `width` / `height` = the configured size (the slot), not
     *   the file's. A condition that would lead to the file the base plays anyway is left out.
     * - `poster`, `width`, `height`: the base's. A source's `poster` is made from the file it plays; null = none.
     * - `fit`: the type's; for a type without one `cover` when a file has to fill a slot of another
     *   shape (owner 2026-12-29, Q4: the slot stays filled, the sides are cut). `contain` stays: a
     *   stand-in is shown whole, with bars (owner 2026-12-29).
     * - The type gone from the config, or not known in the partition: the leading file alone, in its own size.
     *
     * @return array{sources: list<array{src: string, type: string, media: ?string, width: int, height: int, poster: ?string}>, poster: ?string, width: int, height: int, fit: ?string}|null
     */
    public function forPath(string $path): ?array
    {
        $segments = array_values(array_filter(explode('/', $path), static fn(string $s): bool => $s !== ''));
        $hit      = $this->docs->resolve($segments);
        if ($hit === null || $hit['variant'] !== BlobStorage::ORIGINAL) {
            return null;
        }
        $doc = $hit['document'];
        $set = VideoSet::of($doc);
        if ($set === null || !$this->docs->isPubliclyDelivered($doc)) {
            return null;
        }

        $type  = $this->typeOf($doc);
        // A file whose size left the config is no choice any more — except the leading one, the original.
        $files = array_filter(
            $set->files,
            static fn(array $file, string $size): bool => $file['w'] > 0 && $file['h'] > 0 && ($size === $set->leading || isset($type?->sizes[$size])),
            ARRAY_FILTER_USE_BOTH,
        );
        if ($files === []) {
            return null;
        }

        $fit     = $type?->fit;
        $sources = [];
        if ($type === null) {
            $file = reset($files);
            $base = $this->source($doc, $file, null, $file['w'], $file['h']);
        } else {
            $base = null;
            foreach ($type->sizes as $name => $size) {
                $file = $files[$name] ?? $files[$size->standIn($files)];
                if ($type->fit === null && !$size->hasAspectOf($file['w'], $file['h'])) {
                    $fit = VideoSize::FIT_COVER;
                }
                $source = $this->source($doc, $file, $size->media, $size->width, $size->height);
                if ($size->media === null) {
                    $base = $source;
                } else {
                    $sources[] = $source;
                }
            }
        }
        if ($base === null || in_array(null, $sources, true)) {
            return null; // no public address (a broken folder chain)
        }
        while ($sources !== [] && end($sources)['src'] === $base['src']) {
            array_pop($sources);
        }
        $sources[] = $base;

        return [
            'sources' => $sources,
            'poster'  => $base['poster'],
            'width'   => $base['width'],
            'height'  => $base['height'],
            'fit'     => $fit,
        ];
    }

    /** The type the video was stored for (`Document.profile`), not the folder's now: a move changes no file. */
    private function typeOf(Document $doc): ?VideoType
    {
        $name     = $doc->getProfile();
        $folderId = $doc->getFolderId();
        $ident    = $name === null || $folderId === null ? null : $this->docs->partitionIdentOf($folderId);
        if ($ident === null) {
            return null;
        }
        $this->types ??= VideoTypeRegistry::fromConfig();

        return $this->types->get($ident, $name);
    }

    /**
     * @param array{variant: ?string, poster: ?string} $file a file of the {@see VideoSet}
     * @return array{src: string, type: string, media: ?string, width: int, height: int, poster: ?string}|null
     */
    private function source(Document $doc, array $file, ?string $media, int $width, int $height): ?array
    {
        $src = $this->docs->publicUrl($doc, $file['variant']);

        return $src === null ? null : [
            'src'    => $src,
            'type'   => VideoSet::MIME,
            'media'  => $media,
            'width'  => $width,
            'height' => $height,
            'poster' => $file['poster'] === null ? null : $this->docs->publicUrl($doc, $file['poster']),
        ];
    }
}

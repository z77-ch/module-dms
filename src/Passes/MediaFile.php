<?php

namespace Z77\Module\Dms\Passes;

use Z77\Module\Dms\Services\DocumentService;

/**
 * What a template needs of a passed-through document — the answer behind the {@see \mediaFile()} helper,
 * beside {@see \Z77\Module\Dms\Images\MediaSrcset} and {@see \Z77\Module\Dms\Videos\MediaVideo}
 * (DMS-PASS-TYPE-001). Data only, raw: the template escapes every value and decides by `mime` or `type`
 * how it shows the file.
 */
final class MediaFile
{
    public function __construct(private DocumentService $docs)
    {
    }

    /**
     * The passed-through document with this id or at this structural slug path ({@see DocumentService::named()}),
     * only when `/media` hands it to anybody; null for everything else — a computed picture, a display
     * video, a plain file.
     *
     * @return array{url: string, type: string, mime: string, ext: string, width: ?int, height: ?int, bytes: int, alt: string, caption: string}|null
     */
    public function of(int|string $document): ?array
    {
        $doc  = $this->docs->named($document);
        $type = $doc !== null ? $this->docs->passTypeOf($doc) : null;
        $url  = $type !== null && $this->docs->isPubliclyDelivered($doc) ? $this->docs->publicUrl($doc) : null;

        return $url === null ? null : [
            'url'    => $url,
            'type'   => $type->name,
            'mime'   => $doc->getMimeType(),
            'ext'    => $doc->getExt(),
            'width'  => $doc->getWidth(),
            'height' => $doc->getHeight(),
            'bytes'  => $doc->getSizeBytes(),
        ] + $this->docs->textsOf($doc);
    }
}

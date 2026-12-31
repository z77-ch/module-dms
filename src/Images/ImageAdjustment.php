<?php

namespace Z77\Module\Dms\Images;

/**
 * What a person set in «Bild anpassen» for a picture that is stored only with it (DMS-DRIVE-TAKE-001,
 * {@see \Z77\Module\Dms\Services\UploadService::copyFrom()}): the type, the crop, the deviating values.
 * Built by server code from validated input ({@see \Z77\Module\Dms\Services\ImageAdjustService}).
 */
final class ImageAdjustment
{
    /** @param array{x: int, y: int, w: int, h: int}|null $crop display orientation; null = the whole picture */
    public function __construct(
        public readonly ImageProfile $type,
        public readonly ?array $crop,
        public readonly ?ImageChoice $choice,
    ) {}
}

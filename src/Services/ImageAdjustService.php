<?php

namespace Z77\Module\Dms\Services;

use Z77\Core\Exception\NotFoundException;
use Z77\Imaging\Imaging;
use Z77\Imaging\ImagingException;
use Z77\Imaging\Probe;
use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Images\DocumentKind;
use Z77\Module\Dms\Images\ImageAdjustment;
use Z77\Module\Dms\Images\ImageAdjustPreview;
use Z77\Module\Dms\Images\ImageChoice;
use Z77\Module\Dms\Images\ImageOutputSettings;
use Z77\Module\Dms\Images\ImageProfile;
use Z77\Module\Dms\Images\ImageTypeRenderer;
use Z77\Module\Dms\Types\FolderRule;
use Z77\Module\Dms\ValueObjects\ActivityEvent;
use Z77\Shared\Throttle\FileThrottle;

/**
 * «Bild anpassen» (DMS-IMAGE-OUT-001 stage 5, image-tool-bauplan §8): the crop and the choice of
 * ONE picture of an image-type folder, the preview to compare, and the computation.
 *
 * Gated on `manage` of the document ({@see Authz}) — the same right as the other changes of a
 * document's variants ({@see DocumentService::recomputeImage()}); a denial reads as not found.
 * Everything a request names is checked here again (Rule 7): the crop lies inside the picture
 * and has the type's aspect (within 1 %, then snapped to it exactly), the format is one this
 * machine writes, the quality one of {@see QUALITY_STEPS}, the sharpening one of the steps; a
 * transparent picture never becomes a JPG. A value equal to what the type gives is no
 * deviation and is not stored («Vorgabe»).
 *
 * Two people on one picture (§8): the dialog carries the record's stamp (`image.at`) it was
 * opened with; «Übernehmen» compares it under the lock and refuses a stale one — never a silent
 * overwrite.
 *
 * A picture that is still to be COPIED into a folder ({@see forCopyInto()}, the media picker's «Aus dem
 * Drive», DMS-DRIVE-TAKE-001): the same dialog on the source, with the types of that folder. The source is
 * only read (`read`, not `manage`) and never written; {@see copy()} stores the copy, {@see apply()} refuses.
 *
 * The preview: the master (crop at the largest size, lossless, unsharpened) is computed once per
 * picture and crop under the installation's lock; each change of format, quality or sharpening
 * only encodes it again — throttled per person ({@see FileThrottle}), so dragging a control
 * cannot queue heavy renders. Its files live in {@see ImageAdjustPreview} and go on apply and on
 * close; anything older than an hour at the next preview call.
 */
final class ImageAdjustService
{
    /** The quality steps the dialog offers and the server accepts (the lab's, owner 2026-12-28). */
    public const QUALITY_STEPS = [95, 90, 85, 80, 75, 70, 60, 50];

    /** Previews per person and window — the client waits for a pause, this is the server's cap. */
    public const PREVIEW_LIMIT  = 30;
    public const PREVIEW_WINDOW = 60;

    /** The box of the step-1 picture, px (the Drive's own `m` preview is 480 px). */
    private const STAGE_BOX = 1600;

    /** Tolerance of a crop's aspect against the type's before it is snapped (as the config's). */
    private const ASPECT_TOLERANCE = 0.01;

    public function __construct(
        private DocumentService $docs,
        private SaveService $save,
        private Authz $authz,
        private ImageAdjustPreview $previews,
        private FileThrottle $throttle,
        private int $previewLimit = self::PREVIEW_LIMIT,
        private int $previewWindow = self::PREVIEW_WINDOW,
        private ?FolderRule $copyInto = null,
    ) {}

    public static function create(): self
    {
        return new self(
            DocumentService::create(),
            SaveService::create(),
            Authz::create(),
            ImageAdjustPreview::forInstallation(),
            new FileThrottle(rtrim(str_replace('\\', '/', ABS_BASE_PATH), '/') . '/var/lib/dms/throttle'),
        );
    }

    /** This service for pictures that are to be copied into a folder with this rule; the caller judged folder and source. */
    public function forCopyInto(FolderRule $rule): self
    {
        $copy           = clone $this;
        $copy->copyInto = $rule;

        return $copy;
    }

    /**
     * Whether a document is a picture that can be adjusted at all, whoever asks: a still JPEG / PNG /
     * WebP that its folder gives an image type, not «Original ausliefern».
     */
    public function isAdjustable(Document $doc): bool
    {
        return $this->typesOf($this->asCopy($doc)) !== [];
    }

    /**
     * Whether «Bild anpassen» is offered for a document — no throw, for the Drive's buttons:
     * {@see isAdjustable()}, and the person has `manage`.
     */
    public function offers(Document $doc): bool
    {
        return $this->isAdjustable($doc) && $this->authz->allows('document', (int) $doc->getId(), 'manage');
    }

    /**
     * What the dialog needs for one picture: the type, the values the type gives (per format),
     * the current crop and choice, the formats this machine writes, the stamp it is opened with.
     * `types` are the candidates of the select «Bildtyp» — the image types of the folder's list, in
     * its order; one = no select. Another one is chosen by asking again with its name, the frame then
     * has its aspect; {@see preview()} and {@see apply()} take the same name.
     *
     * @param string|null $typeName one of `types`; null = the picture's own, else the one its shape speaks for
     * @return array{doc: Document, type: ImageProfile, types: list<ImageProfile>, aspect: ?float, target: array{w: int, h: ?int},
     *               crop: ?array{x: int, y: int, w: int, h: int}, cropAuto: bool, inShape: bool,
     *               choice: array{format: ?string, quality: ?int, sharpen: ?string},
     *               defaults: array{format: string, sharpen: string, quality: array<string, int>},
     *               formats: list<string>, transparent: bool, seenAt: string}
     * @throws NotFoundException|ImageAdjustRefused
     */
    public function state(int $id, ?string $typeName = null): array
    {
        [$doc, $type] = $this->target($id, $typeName);
        $width  = (int) $doc->getWidth();
        $height = (int) $doc->getHeight();
        $aspect = $type->aspect();
        $image  = $doc->getImage();
        $crop   = $image['crop'] ?? null;
        $auto   = ($image['cropAuto'] ?? false) === true;
        if ($crop !== null && !ImageTypeRenderer::fitsCrop($crop, $width, $height, $aspect)) {
            $crop = null;
        }
        $crop ??= ImageTypeRenderer::centreCrop($width, $height, $aspect);
        $choice = is_array($image['choice'] ?? null) ? $image['choice'] : [];

        return [
            'doc'         => $doc,
            'type'        => $type,
            'types'       => array_values($this->typesOf($doc)),
            'aspect'      => $aspect,
            'target'      => $this->targetSize($type),
            'crop'        => $crop,
            'cropAuto'    => $auto,
            'inShape'     => ImageTypeRenderer::centreCrop($width, $height, $aspect) === null,
            'choice'      => [
                'format'  => is_string($choice['format'] ?? null) ? $choice['format'] : null,
                'quality' => is_int($choice['quality'] ?? null) ? $choice['quality'] : null,
                'sharpen' => is_string($choice['sharpen'] ?? null) ? $choice['sharpen'] : null,
            ],
            'defaults'    => $this->defaults($type),
            'formats'     => array_values(array_filter(ImageOutputSettings::FORMATS, fn (string $f): bool => $this->save->imageRenderer()->writes($f))),
            'transparent' => $this->transparent($doc),
            // A copy has no record yet: what may not change under the dialog are the source's bytes.
            'seenAt'      => $this->copyInto !== null ? $doc->getChecksum() : (string) ($image['at'] ?? ''),
        ];
    }

    /**
     * The picture of step 1, computed once per original (cached with the preview files).
     *
     * @return array{path: string, mime: string}
     * @throws NotFoundException|ImageAdjustRefused|\Z77\Module\Dms\Images\ComputationBusy
     */
    public function stage(int $id): array
    {
        [$doc] = $this->target($id);
        $source = $this->source($doc);
        $key    = $doc->getChecksum() . '|' . $source['orientation'] . '|' . self::STAGE_BOX . '|' . Imaging::PIPELINE;
        $ext    = $this->save->imageRenderer()->writes('webp') ? 'webp' : 'jpg';
        $name   = $this->save->underImageLock(fn (): string => $this->previews->cached($id, 'stage', $key, $ext, function () use ($source): string {
            return $this->save->imageRenderer()->renderStage($source['path'], $source['orientation'], $source['width'], $source['height'], self::STAGE_BOX)['bytes'];
        }));

        return $this->file($id, $name);
    }

    /**
     * The comparison for the dialog's values: the master («Original (zugeschnitten)») and one
     * encoding of it. Validated as {@see apply()} validates, throttled per person.
     *
     * @param array<string, mixed>|null $crop the posted `x`, `y`, `w`, `h`
     * @return array{original: array{name: string, bytes: int, w: int, h: int, cropped: bool},
     *               ours: array{name: string, bytes: int, w: int, h: int, format: string, quality: ?int, sharpen: string}}
     * @throws NotFoundException|ImageAdjustRefused|\Z77\Module\Dms\Images\ComputationBusy
     */
    public function preview(int $id, ?array $crop, string $format, string $quality, string $sharpen, ?string $typeName = null): array
    {
        [$doc, $type] = $this->target($id, $typeName);
        $who = 'dms-adjust-preview:' . $this->authz->current()->userId;
        if (!$this->throttle->allow($who, $this->previewLimit, $this->previewWindow)) {
            throw new ImageAdjustRefused('Zu viele Vorschauen in kurzer Zeit. Bitte einen Moment warten.', ImageAdjustRefused::THROTTLED);
        }
        $this->previews->sweep();

        [$rect, $choice] = $this->validated($doc, $type, $crop, $format, $quality, $sharpen);
        $source   = $this->source($doc);
        $renderer = $this->save->imageRenderer();
        $settings = $renderer->settings($type, $choice);
        $target   = $this->targetSize($type);
        $cropW    = $rect['w'] ?? $source['width'];
        $key      = $doc->getChecksum() . '|' . $source['orientation'] . '|' . json_encode($rect) . '|' . $target['w'] . '|' . Imaging::PIPELINE;

        return $this->save->underImageLock(function () use ($id, $source, $rect, $type, $renderer, $settings, $target, $cropW, $key): array {
            $master = $this->previews->cached($id, 'master', $key, 'png', function () use ($source, $rect, $type, $renderer): string {
                return $renderer->renderMaster($source['path'], $source['orientation'], $rect, $source['width'], $source['height'], $type)['bytes'];
            });
            $masterPath = (string) $this->previews->find($id, $master);
            $ours       = $renderer->renderFromMaster($masterPath, $settings, $target['w'] < $cropW);
            $name       = $this->previews->put($id, $settings->format, $ours['bytes']);
            $size       = @getimagesize($masterPath);

            return [
                'original' => [
                    'name'    => $master,
                    'bytes'   => (int) filesize($masterPath),
                    'w'       => $size !== false ? (int) $size[0] : $ours['w'],
                    'h'       => $size !== false ? (int) $size[1] : $ours['h'],
                    'cropped' => $rect !== null,
                ],
                'ours'     => [
                    'name'    => $name,
                    'bytes'   => strlen($ours['bytes']),
                    'w'       => $ours['w'],
                    'h'       => $ours['h'],
                    'format'  => $settings->format,
                    'quality' => $settings->quality,
                    'sharpen' => $target['w'] < $cropW ? $settings->sharpen : 'none',
                ],
            ];
        });
    }

    /**
     * One file of the dialog by its name, for the gated action that serves it.
     *
     * @return array{path: string, mime: string}
     * @throws NotFoundException
     */
    public function file(int $id, string $name): array
    {
        $this->gate($id);
        $path = $this->previews->find($id, $name);
        if ($path === null) {
            throw new NotFoundException('Preview not found.');
        }
        $mime = match (pathinfo($name, PATHINFO_EXTENSION)) {
            'png'   => 'image/png',
            'webp'  => 'image/webp',
            default => 'image/jpeg',
        };

        return ['path' => $path, 'mime' => $mime];
    }

    /** The dialog was closed or moved on: its files go. Gated like the rest. @throws NotFoundException */
    public function discard(int $id): void
    {
        $this->gate($id);
        $this->previews->discard($id);
    }

    /**
     * «Übernehmen»: the type's sizes computed with this crop and these values, the record written
     * (`cropAuto` false — the mark «Ausschnitt automatisch» goes), the preview files removed.
     *
     * @param array<string, mixed>|null $crop the posted `x`, `y`, `w`, `h`
     * @param string $seenAt the record's stamp the dialog was opened with ('' = none)
     * @throws NotFoundException|ImageAdjustRefused|\Z77\Module\Dms\Images\ComputationBusy
     * @throws ImagingException|\RuntimeException the computation failed (nothing written)
     */
    public function apply(int $id, ?array $crop, string $format, string $quality, string $sharpen, string $seenAt, ?int $by, ?string $typeName = null): Document
    {
        if ($this->copyInto !== null) {
            throw new \LogicException('ImageAdjustService: a picture to be copied is stored by copy().');
        }
        [$doc, $type] = $this->target($id, $typeName);
        [$rect, $choice] = $this->validated($doc, $type, $crop, $format, $quality, $sharpen);

        $doc = $this->save->underImageLock(function () use ($id, $type, $rect, $choice, $seenAt, $by): Document {
            $doc = $this->docs->get($id); // read again: the one holding the lock may have changed it
            if ($doc === null) {
                throw new NotFoundException('Document not found.');
            }
            if ((string) ($doc->getImage()['at'] ?? '') !== $seenAt) {
                throw new ImageAdjustRefused('Das Bild wurde inzwischen geändert. Bitte den Dialog neu laden.', ImageAdjustRefused::STALE);
            }
            $this->save->adjustImageType($doc, $type, $rect, $choice, $by, fn (Document $d) => $this->docs->invalidateMaterialized($d));

            return $doc;
        });
        $this->previews->discard($id);
        ActivityLog::document(ActivityEvent::DOCUMENT_IMAGE_ADJUSTED, $id, $doc->getFolderId());

        return $doc;
    }

    /**
     * «Übernehmen» for a picture that is to be copied: only now the copy is stored, computed with this crop
     * and these values. `$folderId` is asked last, after everything that can refuse: it may make the folder.
     *
     * @param array<string, mixed>|null $crop the posted `x`, `y`, `w`, `h`
     * @param string $seenAt the checksum the dialog was opened with
     * @param \Closure(): int $folderId
     * @throws NotFoundException|ImageAdjustRefused|\Z77\Module\Dms\Images\ComputationBusy
     * @throws \RuntimeException the picture is not taken, with the reason
     */
    public function copy(int $id, ?array $crop, string $format, string $quality, string $sharpen, string $seenAt, ?int $by, ?string $typeName, \Closure $folderId): Document
    {
        if ($this->copyInto === null) {
            throw new \LogicException('ImageAdjustService: no folder to copy into.');
        }
        [$doc, $type]    = $this->target($id, $typeName);
        [$rect, $choice] = $this->validated($doc, $type, $crop, $format, $quality, $sharpen);
        if ($doc->getChecksum() !== $seenAt) {
            throw new ImageAdjustRefused('Das Bild wurde inzwischen geändert. Bitte den Dialog neu laden.', ImageAdjustRefused::STALE);
        }
        $copy = UploadService::create()->copyFrom($doc, $folderId(), $by, new ImageAdjustment($type, $rect, $choice));
        $this->previews->discard($id);

        return $copy;
    }

    /** `manage` on the picture; the source of a copy is only read. @throws NotFoundException */
    private function gate(int $id): void
    {
        $this->authz->require('document', $id, $this->copyInto !== null ? 'read' : 'manage');
    }

    /** What the copy of a source will start as: nothing of the source's own type, crop or marks. Never stored. */
    private function asCopy(Document $doc): Document
    {
        if ($this->copyInto === null) {
            return $doc;
        }
        $copy = clone $doc;
        $copy->setProfile(null);
        $copy->setImage([]);
        $copy->setShowOriginal(false);
        $copy->setKept(null);

        return $copy;
    }

    /**
     * The document and the image type it is computed as, gated ({@see gate()}).
     *
     * @param string|null $typeName the type the person chose; must be one the folder allows
     * @return array{0: Document, 1: ImageProfile}
     * @throws NotFoundException|ImageAdjustRefused
     */
    private function target(int $id, ?string $typeName = null): array
    {
        $this->gate($id);
        $doc   = $this->docs->get($id);
        $doc   = $doc !== null ? $this->asCopy($doc) : null;
        $types = $doc !== null ? $this->typesOf($doc) : [];
        if ($types === []) {
            throw new NotFoundException('No adjustable image.');
        }
        $type = $typeName === null
            ? $this->ruleOf($doc)->imageProfileFor($doc)
            : $types[$typeName] ?? throw new ImageAdjustRefused('Diesen Bildtyp gibt es in diesem Ordner nicht. Bitte den Dialog neu laden.');

        return [$doc, $type];
    }

    /**
     * The image types the picture may be computed as: those of its folder's list; without a list the
     * partition's `default` where that is one. [] = «Bild anpassen» is not offered.
     *
     * @return array<string, ImageProfile> by name
     */
    private function typesOf(Document $doc): array
    {
        if ($doc->getKind() !== DocumentKind::Image->value || $doc->isDeleted() || $doc->showOriginal()
            || !ImageTypeRenderer::isEligibleMime($doc->getMimeType()) || $doc->getWidth() === null || $doc->getHeight() === null) {
            return [];
        }
        $rule = $this->ruleOf($doc);
        if ($rule->passTypeOf($doc) !== null) {
            return []; // stored unchanged: there is nothing to adjust
        }
        if ($rule->list !== null) {
            return $rule->list->imageTypes;
        }

        return $rule->profile?->isImageType() ? [$rule->profile->name => $rule->profile] : [];
    }

    private function ruleOf(Document $doc): FolderRule
    {
        return $this->copyInto ?? $this->save->folderRules()->of($doc->getFolderId());
    }

    /**
     * The posted values, checked and reduced to what deviates from the type.
     *
     * @return array{0: ?array{x: int, y: int, w: int, h: int}, 1: ?ImageChoice}
     * @throws ImageAdjustRefused
     */
    private function validated(Document $doc, ImageProfile $type, ?array $crop, string $format, string $quality, string $sharpen): array
    {
        $width  = (int) $doc->getWidth();
        $height = (int) $doc->getHeight();
        $aspect = $type->aspect();
        $rect   = $this->crop($crop, $width, $height, $aspect);
        if ($rect === null && ImageTypeRenderer::centreCrop($width, $height, $aspect) !== null) {
            throw new ImageAdjustRefused('Bitte einen Ausschnitt wählen: das Bild hat eine andere Form als der Bildtyp.');
        }

        $defaults = $this->defaults($type);
        $format   = trim($format);
        if ($format !== '' && !ImageOutputSettings::isFormat($format)) {
            throw new ImageAdjustRefused('Unbekanntes Format.');
        }
        if ($format !== '' && !$this->save->imageRenderer()->writes($format)) {
            throw new ImageAdjustRefused('Dieses Format schreibt der Server nicht.');
        }
        $resolved = $format !== '' ? $format : $defaults['format'];
        if ($resolved === 'jpg' && $this->transparent($doc)) {
            throw new ImageAdjustRefused('Das Bild hat Transparenz, JPG hat keine. Bitte PNG oder WebP wählen.');
        }

        $quality = trim($quality);
        $q       = null;
        if ($quality !== '') {
            if (preg_match('/\A[0-9]{1,3}\z/', $quality) !== 1 || !in_array((int) $quality, self::QUALITY_STEPS, true)) {
                throw new ImageAdjustRefused('Diese Stufe gibt es nicht.');
            }
            $q = (int) $quality;
        }
        if (!ImageOutputSettings::isLossy($resolved) || $q === ($defaults['quality'][$resolved] ?? null)) {
            $q = null; // PNG is lossless; the type's own value is no deviation
        }

        $sharpen = trim($sharpen);
        if ($sharpen !== '' && !ImageOutputSettings::isSharpenStep($sharpen)) {
            throw new ImageAdjustRefused('Diese Schärfe gibt es nicht.');
        }
        $s = $sharpen !== '' && $sharpen !== $defaults['sharpen'] ? $sharpen : null;
        $f = $format !== '' && $format !== $defaults['format'] ? $format : null;

        return [$rect, $f === null && $q === null && $s === null ? null : new ImageChoice($f, $q, $s)];
    }

    /**
     * A posted crop: four integers inside the picture, at least 1 × 1; for a type with an aspect
     * that aspect within 1 %, then snapped to it exactly (the height follows the width; at the
     * picture's edge it moves inside, never out). The whole picture is no crop (null).
     *
     * @param array<string, mixed>|null $crop
     * @return array{x: int, y: int, w: int, h: int}|null
     * @throws ImageAdjustRefused
     */
    private function crop(?array $crop, int $width, int $height, ?float $aspect): ?array
    {
        if ($crop === null || $crop === []) {
            return null;
        }
        $rect = [];
        foreach (['x', 'y', 'w', 'h'] as $key) {
            $value = $crop[$key] ?? null;
            if (is_string($value)) {
                $value = trim($value);
            }
            if (is_int($value)) {
                $rect[$key] = $value;
            } elseif (is_string($value) && preg_match('/\A[0-9]{1,6}\z/', $value) === 1) {
                $rect[$key] = (int) $value;
            } else {
                throw new ImageAdjustRefused('Der Ausschnitt braucht vier ganze Zahlen.');
            }
        }
        if ($rect['w'] < 1 || $rect['h'] < 1 || $rect['x'] + $rect['w'] > $width || $rect['y'] + $rect['h'] > $height) {
            throw new ImageAdjustRefused('Der Ausschnitt liegt nicht ganz im Bild.');
        }
        if ($aspect !== null) {
            if (abs(($rect['w'] / $rect['h']) / $aspect - 1) > self::ASPECT_TOLERANCE) {
                throw new ImageAdjustRefused('Der Ausschnitt hat nicht die Form des Bildtyps.');
            }
            $h = max(1, (int) round($rect['w'] / $aspect));
            if ($h > $height) {
                $h          = $height;
                $rect['w']  = min($width, max(1, (int) round($height * $aspect)));
                $rect['x']  = min($rect['x'], $width - $rect['w']);
            }
            $rect['h'] = $h;
            $rect['y'] = min($rect['y'], $height - $h);
        }
        if ($rect === ['x' => 0, 'y' => 0, 'w' => $width, 'h' => $height]) {
            return null;
        }

        return $rect;
    }

    /** @return array{format: string, sharpen: string, quality: array<string, int>} the type's own values */
    private function defaults(ImageProfile $type): array
    {
        $renderer = $this->save->imageRenderer();
        $base     = $renderer->settings($type, null);
        $quality  = [];
        foreach (ImageOutputSettings::LOSSY_FORMATS as $format) {
            $quality[$format] = (int) $renderer->settings($type, new ImageChoice($format))->quality;
        }

        return ['format' => $base->format, 'sharpen' => $base->sharpen, 'quality' => $quality];
    }

    /** The type's largest size: what the comparison shows at 100 %. @return array{w: int, h: ?int} */
    private function targetSize(ImageProfile $type): array
    {
        $largest = $type->largest();

        return $largest !== null ? ['w' => $largest->width, 'h' => $largest->height] : ['w' => 0, 'h' => null];
    }

    /** @return array{path: string, orientation: int, width: int, height: int} @throws ImageAdjustRefused */
    private function source(Document $doc): array
    {
        $source = $this->save->imageSource($doc);
        if ($source === null) {
            throw new ImageAdjustRefused('Das Original fehlt.');
        }

        return $source;
    }

    /** Whether a pixel of the original is really transparent; in doubt false (the computation decides). */
    private function transparent(Document $doc): bool
    {
        $source = $this->save->imageSource($doc);
        if ($source === null) {
            return false;
        }
        try {
            return Probe::inspect($source['path'])->alpha && Probe::isTransparent($source['path']);
        } catch (ImagingException $e) {
            error_log('[dms] transparency not checked: ' . $e->getMessage());
            return false;
        }
    }
}

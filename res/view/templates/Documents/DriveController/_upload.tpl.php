<?php
/**
 * DMS Drive — upload modal. Since 2026-10-09 it renders THE upload component
 * (`Z77\Shared` `partials/upload`, UPLOAD-001) instead of the Drive's own 396-line
 * uploader: one request per file, three in flight, a row per file with its own bar and its
 * own outcome, drag & drop, and the component's `ask` mode for «überschreiben?» — which is
 * exactly what this screen always did, now shared with every other upload.
 *
 * What stays the Drive's own:
 *   - the target FOLDER and «Original ausliefern» ride as `$fields` INSIDE the component's
 *     form, so they travel with every file of the run;
 *   - the video POSTER frame comes from `documents/upload-poster.js`
 *     (`data-upload-extra="dms-poster"`) — a canvas grab the kernel has no business knowing;
 *   - the two caps: the transport cap for every file, a smaller one for `image/*` because
 *     GD decodes the pixels ({@see \Z77\Shared\Upload\UploadPolicy::$maxBytesPer});
 *   - the CHUNKED transport (F3): a file bigger than one chunk goes through
 *     `documents/chunk-upload.js` (`data-upload-transport="dms-chunk"`) to the
 *     `drive/chunk-*` endpoints ({@see \Z77\Module\Dms\Ui\ChunkedUploadTrait}) — past
 *     the transport cap; smaller files keep the one-request path.
 *
 * @var \Z77\Shared\Upload\UploadPolicy $uploadPolicy
 * @var int|null $folderId       target folder pre-selected (the folder open in the Drive)
 * @var list<array{id:int, parent:?int, name:string}> $folderOptions
 * @var string|null $targetDelivery effective delivery of the pre-selected folder
 * @var array{base:string, chunkBytes:int, max:int} $chunkTransport config of the `dms-chunk` transport
 * @var list<string> $targetImages  image types of the folder shown first («Kachel · 1100 × 1600 · WebP»), [] = none
 * @var list<string> $targetVideos  its video types («Slider · 1920 × 800, 768 × 1024 · MP4»), [] = none
 * @var list<string> $targetPasses  its pass-through types («Animation · GIF · bis 3 MB»), [] = none
 *
 * Types (DMS-IMAGE-OUT-001 stage 5, DMS-FOLDER-KEY-001): each folder option carries the lines of ALL
 * the types the folder takes (`data-dms-image-type`, `data-dms-video-type`, `data-dms-pass-type`, JSON lists) and, with an
 * image type, its upload hint (`data-upload-image`, the component checks size and transparency before
 * sending). Under «Zielordner» stand «Bildtyp: …», «Videotyp: …» and «Unverändert: …»; the switch «Bilder einzeln anpassen» (`adjust_each`, `data-upload-image-adjust`; both pieces from
 * `partials/uploadImageType`, shared with the media picker's upload) opens «Bild anpassen»
 * for the run's pictures, and «Originalbild unverändert ausliefern» is offered only in a folder
 * without any type (elsewhere the server ignores it). drive.js follows a change of the target; without it the server's
 * state for the folder shown first stays, and the server decides either way.
 */
ob_start();
?>
<div class="be-form__grid be-form__grid--single">
    <div class="be-form__field" data-z77-field-wrapper>
        <label for="dms-upload-folder">Zielordner</label>
        <?php if ($folderOptions === []): ?>
        <p class="be-form__hint">Es gibt noch keinen Ordner. Bitte zuerst einen Ordner anlegen.</p>
        <?php else: ?>
        <?= $this->partial('partials/folderField', ['selectId' => 'dms-upload-folder', 'nodes' => $folderOptions, 'selected' => $folderId], 'Z77\\Module\\Dms') ?>
        <?= $this->partial('partials/uploadImageType', ['part' => 'line', 'typeLine' => $targetImages, 'videoLine' => $targetVideos, 'passLine' => $targetPasses, 'live' => true], 'Z77\\Module\\Dms') ?>
        <?php endif; ?>
    </div>
    <?= $this->partial('partials/uploadImageType', ['part' => 'switch', 'typeLine' => $targetImages, 'live' => true], 'Z77\\Module\\Dms') ?>
    <div class="be-form__field" data-z77-field-wrapper data-dms-upload-original<?= $targetImages !== [] || $targetVideos !== [] || $targetPasses !== [] ? ' hidden' : '' ?>>
        <label class="be-switch">
            <input type="checkbox" class="be-switch__input" name="show_original" value="1">
            <span class="be-switch__track"><span class="be-switch__thumb"></span></span>
            <span class="be-switch__label">Originalbild unverändert ausliefern</span>
        </label>
    </div>
</div>
<?php
$fields = (string) ob_get_clean();
?>
<div class="be-modal__header">
    <h2 class="be-modal__title">Dateien hochladen</h2>
</div>
<?php // No action row: the upload has no submit — the component sends each file as it is
      // chosen — and the dialog's × closes (ADR-049 addendum 2026-12-08). ?>
<div class="be-modal__body">
    <?php if ($targetDelivery === 'public'): ?>
    <?php // The consequence, stated before the file is chosen: inside a public partition
          // every upload is world-readable via /media (ADR-017 inheritance). ?>
    <p class="be-form__hint be-form__hint--warn">
        <strong>Zielordner liefert öffentlich aus.</strong> Was hier landet, ist ohne
        Anmeldung über <code>/media</code> erreichbar, auch für Suchmaschinen.
    </p>
    <?php endif; ?>

    <?= $this->partial('partials/upload', [
        'policy' => $uploadPolicy,
        'fields' => $fields,
        'extra'  => 'dms-poster',
        'transport'       => 'dms-chunk',
        'transportConfig' => $chunkTransport,
    ], 'Z77\Shared') ?>
</div>

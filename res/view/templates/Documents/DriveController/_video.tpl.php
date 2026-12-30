<?php
/**
 * DMS Drive — «Video zuordnen» (DMS-VIDEO-TYPE-001, board «Videotyp Drive» V1, V2, owner 2026-12-29):
 * the window behind an upload into a folder with a video type, and «Video anpassen …» of a stored
 * display video. Two screens of ONE window, like `_adjust`:
 *
 *  - the assignment: per size of the type a select of the files that fit it, their dimensions and
 *    weight, a missing size as a plain sentence, the poster of each file, whole; below, THE
 *    upload component for further files and the files that fit nowhere;
 *  - «Poster ändern»: the film of each file whole, one tab per size that has one, a slider for the moment. What it shows
 *    is the poster.
 *
 * The parts that follow the assignment are `_videoPart` (`#dms-video-head`, `-sizes`, `-misfits`); the
 * server renders them again on every change ({@see \Z77\Module\Dms\Ui\VideoAssignTrait::videoAction()}).
 * `documents/video-assign.js` sends the choice, takes the frames and writes texts with textContent only.
 *
 * @var array $video {@see \Z77\Module\Dms\Ui\VideoAssignTrait::videoVm()} + `videoShell()`
 */
$v      = $video;
$formId = 'dms-video-form';
$config = [
    'doc'      => $v['docId'],
    'folder'   => $v['folderId'],
    'region'   => $v['region'],
    'name'     => $v['name'],
    'posterAt' => $v['posterAt'],
    'frameMax' => $v['frameMax'],
    'verb'     => $v['stored'] ? 'Video anpassen' : 'Video zuordnen',
    'urls'     => $v['urls'],
];
$part = fn (string $name): string => $this->partial('Documents/DriveController/_videoPart', ['part' => $name, 'video' => $v], 'Z77\\Module\\Dms');
?>
<div class="dms-video" data-dms-video data-step="assign" data-uploads="<?= e(implode(',', $v['uploads'])) ?>">
    <div class="be-modal__header">
        <h2 class="be-modal__title" data-video-title><?= e($v['typeLabel'] . ': ' . $config['verb']) ?></h2>
    </div>
    <?php ob_start(); ?>
    <button type="button" class="be-btn be-btn--ghost" data-video-poster data-video-only="assign">Poster ändern</button>
    <span class="z77-form-actions__spacer"></span>
    <span class="z77-form-actions__sep" aria-hidden="true" data-video-only="poster" hidden></span>
    <button type="button" class="be-btn be-btn--quiet" data-video-back data-video-only="poster" hidden>Zurück</button>
    <?php $extra = (string) ob_get_clean(); ?>
    <?= $this->partial('partials/modalActions', [
        'submit'      => 'Übernehmen',
        'submitAttrs' => ['form' => $formId, 'data-video-apply' => '1'],
        'extra'       => $extra,
    ], 'Z77\\Shared') ?>
    <div class="be-modal__body be-modal__body--blocks">
        <form id="<?= e($formId) ?>" class="dms-video__form" action="<?= e($v['urls']['apply']) ?>" method="post" data-dirty="clean">
            <input type="hidden" name="entity_csrf" value="<?= e($v['entityCsrf']) ?>">
            <input type="hidden" name="seen_at" value="<?= e($v['seenAt']) ?>">
            <input type="hidden" name="second" value="" data-video-second>
            <?= $part('head') ?>
            <?= $part('sizes') ?>
        </form>
        <div data-video-only="assign" data-video-zone>
            <?= $this->partial('partials/upload', [
                'policy'          => $v['uploadPolicy'],
                'fields'          => '<input type="hidden" name="folder_id" value="' . (int) $v['folderId'] . '">',
                'transport'       => 'dms-chunk',
                'transportConfig' => $v['transport'],
            ], 'Z77\\Shared') ?>
            <?= $part('misfits') ?>
        </div>
        <?php // The question before a video of the same name is replaced; the script opens a copy over the window. ?>
        <template data-video-taken>
            <div>
                <p data-video-taken-text></p>
                <?= $this->partial('partials/modalActions', [
                    'submit'      => '',
                    'extra'       => '<button type="button" class="be-btn be-btn--danger" data-video-overwrite>Überschreiben</button>'
                        . '<span class="z77-form-actions__spacer"></span><span class="z77-form-actions__sep" aria-hidden="true"></span>'
                        . '<button type="button" class="be-btn be-btn--quiet" data-video-keep>Abbrechen</button>',
                    'end'         => true,
                ], 'Z77\\Shared') ?>
            </div>
        </template>
        <script type="application/json" data-video-data><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
    </div>
</div>

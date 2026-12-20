<?php
/**
 * @var \Z77\Module\Dms\Entities\Document $doc
 * @var list<array{id:int, parent:?int, name:string}> $folderOptions
 * @var string $entityCsrf
 * @var string $postUrl  submit target (defaults to the legacy documents endpoint; the Drive passes its own)
 */
$current = $doc->getFolderId();
?>
<form data-fetch-post="<?= e($postUrl ?? $base . '/document/move') ?>">
    <input type="hidden" name="id"          value="<?= (int)$doc->getId() ?>">
    <input type="hidden" name="entity_csrf" value="<?= e($entityCsrf) ?>">
    <div class="be-modal__header"><h2 class="be-modal__title">Dokument verschieben</h2></div>
    <?= $this->partial('partials/modalActions', ['submit' => 'Verschieben'], 'Z77\\Shared') ?>
    <div class="be-modal__body">
        <div class="be-form__grid" style="grid-template-columns:1fr">
            <div class="be-form__field" data-z77-field-wrapper>
                <label for="dms-move-folder">Zielordner für «<?= e($doc->getDisplayName()) ?>»</label>
                <?= $this->partial('partials/folderField', ['selectId' => 'dms-move-folder', 'nodes' => $folderOptions, 'selected' => $current], 'Z77\\Module\\Dms') ?>
            </div>
        </div>
    </div>
</form>

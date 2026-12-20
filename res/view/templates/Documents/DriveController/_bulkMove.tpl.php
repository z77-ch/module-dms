<?php
/**
 * DMS Drive — bulk move modal (v1 bulk actions). The selection travels as ONE hidden
 * CSV field; the POST goes back to `drive/bulk-move` ({@see DriveControllerTrait::bulkMoveAction}).
 *
 * @var int                              $count
 * @var string                           $countLabel    "N Dokumente" / "1 Dokument"
 * @var list<string>                     $names         display names of the selection
 * @var string                           $idsCsv        "33,35,…"
 * @var int|null                         $currentFolder
 * @var list<array{id:int, parent:?int, name:string}> $folderOptions
 * @var string                           $postUrl
 */
?>
<form data-fetch-post="<?= e($postUrl) ?>">
    <input type="hidden" name="ids" value="<?= e($idsCsv) ?>">
    <div class="be-modal__header"><h2 class="be-modal__title"><?= e($countLabel) ?> verschieben</h2></div>
    <?= $this->partial('partials/modalActions', ['submit' => 'Verschieben'], 'Z77\\Shared') ?>
    <div class="be-modal__body">
        <ul style="max-height:10rem;overflow-y:auto;margin:0 0 .8rem;padding:0 0 0 1.1rem">
            <?php foreach ($names as $name): ?>
            <li style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($name) ?></li>
            <?php endforeach; ?>
        </ul>
        <div class="be-form__grid" style="grid-template-columns:1fr">
            <div class="be-form__field" data-z77-field-wrapper>
                <label for="dms-bulk-move-folder">Zielordner</label>
                <?= $this->partial('partials/folderField', ['selectId' => 'dms-bulk-move-folder', 'nodes' => $folderOptions, 'selected' => $currentFolder], 'Z77\\Module\\Dms') ?>
            </div>
        </div>
    </div>
</form>

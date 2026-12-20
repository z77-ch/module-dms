<?php
/**
 * DMS Drive — the ⋮ of one document in the «Papierkorb» window (core.js «context menu», owner
 * 2026-12-20; two buttons per row until then). Both items post to the trash
 * ({@see \Z77\Module\Dms\Ui\DriveControllerTrait::trashAction()}) with the document's own token and
 * the state the list is in; the answer fills the window again. Restoring needs the original folder,
 * deleting respects the retention period — the server decides, a refusal is a flash.
 *
 * @var int    $id
 * @var string $name
 * @var string $entityCsrf
 * @var string $postUrl  the trash, with the Drive selection and the list state
 */
$ic = static fn(string $name): string => '<svg class="be-icon" width="15" height="15" aria-hidden="true"><use href="#' . $name . '"/></svg>';
?>
<div class="be-menu" role="menu" aria-label="Aktionen — «<?= e($name) ?>»">
    <form class="be-menu__form" role="none" data-fetch-post="<?= e($postUrl) ?>">
        <input type="hidden" name="entity_csrf" value="<?= e($entityCsrf) ?>">
        <input type="hidden" name="op"          value="restore">
        <input type="hidden" name="id"          value="<?= (int) $id ?>">
        <button type="submit" class="be-menu__item" role="menuitem"><?= raw($ic('icon-upload')) ?> Wiederherstellen</button>
    </form>
    <form class="be-menu__form" role="none" data-fetch-post="<?= e($postUrl) ?>">
        <input type="hidden" name="entity_csrf" value="<?= e($entityCsrf) ?>">
        <input type="hidden" name="op"          value="purge">
        <input type="hidden" name="id"          value="<?= (int) $id ?>">
        <button type="submit" class="be-menu__item be-menu__item--danger" role="menuitem"><?= raw($ic('icon-trash')) ?> Endgültig löschen</button>
    </form>
</div>

<?php
/**
 * DMS Drive — confirm step of «Papierkorb leeren» (DMS-FORM-ACTIONS-001, 2026-10-10), loaded into
 * the trash window itself from its action row (GET `drive/trash?…&confirm=purge-all`). A field-less
 * confirm, so its bar stays at the bottom (`end`, the one exception ADR-049 allows). The POST goes
 * to the trash — {@see \Z77\Module\Dms\Ui\DriveControllerTrait::trashAction()} applies `op=purgeAll`
 * (the global Fetch CSRF gate is the authority, DMS-SEC-001) and answers with the list. «Zurück»
 * returns to the list as it was, without emptying.
 *
 * Emptying means the WHOLE trash: the count is every entry, and while a search is active the step
 * says that the search does not limit it (owner 2026-12-20).
 *
 * @var \Z77\Shared\Listing\ListState $state   the list the step was opened from
 * @var \Z77\Shared\Paging\Paging $paging      … and what its search found
 * @var int    $total     documents in the trash (what «alle» means)
 * @var array<string, int> $keep  the Drive selection (folder, doc)
 * @var string $trashUrl
 */
$keepQuery = http_build_query($keep);
$postUrl   = $trashUrl . ($keepQuery !== '' ? '?' . $keepQuery : '');
$backQuery = trim($keepQuery . '&' . $state->query(['page' => $paging->page]), '&');
$backUrl   = $trashUrl . ($backQuery !== '' ? '?' . $backQuery : '');
?>
<div class="be-list" data-window="dms-trash" data-window-entity="dms:trash" data-window-title="Papierkorb leeren" data-window-width="58rem">
    <form class="be-list__section" data-fetch-post="<?= e($postUrl) ?>">
        <input type="hidden" name="op" value="purgeAll">
        <p><strong><?= $total === 1 ? '1 Dokument' : 'Alle ' . (int) $total . ' Dokumente' ?> im Papierkorb endgültig löschen?</strong></p>
        <?php if ($state->isActive()): ?>
        <p class="be-modal__alert be-modal__alert--info">Die Suche gilt hier nicht: Gelöscht wird der ganze Papierkorb, nicht nur <?= $paging->total === 1 ? 'das gefundene Dokument' : 'die ' . $paging->total . ' gefundenen Dokumente' ?>.</p>
        <?php endif; ?>
        <p>Datei und Eintrag werden unwiderruflich entfernt. Dokumente mit laufender Aufbewahrungsfrist bleiben im Papierkorb.</p>
        <?= $this->partial('partials/modalActions', ['submit' => 'Endgültig löschen', 'kind' => 'danger', 'cancel' => 'Zurück', 'cancelHref' => $backUrl, 'end' => true], 'Z77\\Shared') ?>
    </form>
</div>

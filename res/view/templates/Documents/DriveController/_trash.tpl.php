<?php
/**
 * DMS Drive — «Papierkorb» ({@see \Z77\Module\Dms\Ui\DriveControllerTrait::trashAction()}, owner
 * 2026-12-20: a standard list in its window, a popup with every deleted file until then). A WINDOW
 * (ADR-047, mask `dms-trash`, one per Drive, centred); × closes. A STANDARD LIST (listing.md,
 * {@see TrashListing}): search and sort per column, 50 per page, in its own fetch region. A list
 * inside a window: no «Spalten» (table rule 7, a named exception).
 *
 * Action row (ADR-049, DMS-FORM-ACTIONS-001): «Papierkorb leeren …» acts on the whole COLLECTION —
 * never on the search — and opens the confirm step `_trashConfirmPurge` in this window (a GET with
 * `confirm=purge-all`): irreversible, so never one click. It stands inside the region, so its link
 * carries the state the list is in and «Zurück» leads back to it. «Wiederherstellen» and
 * «Endgültig löschen» act on one document: the row's ⋮ ({@see _trashActions.tpl.php}).
 *
 * @var \Z77\Shared\Listing\ListDefinition $definition
 * @var \Z77\Shared\Listing\ListState $state
 * @var \Z77\Shared\Paging\Paging $paging
 * @var list<array{id:int, name:string, folder:string, deletedAt:?\DateTimeImmutable, bytes:int, size:string}> $items  the page
 * @var int    $total       everything in the trash, whatever the search shows
 * @var array<string, int> $keep  the Drive selection (folder, doc)
 * @var string $trashUrl
 * @var string $actionsUrl  the rows' ⋮
 */
$link  = static fn(string $url, string $more = ''): string => rtrim($url . '?' . trim(http_build_query($keep) . '&' . $more, '&'), '?');
$query = $state->query(['page' => $paging->page]);
$extra = $total === 0 ? '' : '<a class="be-btn be-btn--danger" data-window-link href="'
    . e($link($trashUrl, trim($query . '&confirm=purge-all', '&'))) . '">Papierkorb leeren …</a>';
?>
<div class="be-list" data-window="dms-trash" data-window-entity="dms:trash" data-window-title="Papierkorb" data-window-width="58rem">
    <div class="be-list__section" data-fetch-region="<?= e($definition->region()) ?>">
        <?= $this->partial('partials/modalActions', ['submit' => '', 'extra' => $extra], 'Z77\\Shared') ?>
        <div class="be-list__section-header">
            <?= $this->partial('partials/listReset', ['state' => $state, 'action' => $trashUrl, 'keep' => $keep], 'Z77\\Shared') ?>
            <span class="be-list__section-badge" title="Dokumente"><?= $paging->total ?></span>
        </div>
        <?= $this->partial('partials/listFind', ['definition' => $definition, 'state' => $state, 'action' => $trashUrl, 'keep' => $keep], 'Z77\\Shared') ?>
        <div class="be-list__frame">
            <div class="be-list__table be-list__table--drop" style="<?= e($definition->style()) ?>">
                <?= $this->partial('partials/listHead', ['definition' => $definition, 'state' => $state, 'action' => $trashUrl, 'keep' => $keep], 'Z77\\Shared') ?>
                <?php foreach ($items as $it): ?>
                <div class="be-list__item">
                    <div class="be-list__row">
                        <span class="be-list__cell"><button type="button" class="be-tree__menu" title="Aktionen" aria-label="<?= e('Aktionen — «' . $it['name'] . '»') ?>" aria-haspopup="menu" aria-expanded="false" data-menu-open="<?= e($link($actionsUrl, trim($query . '&id=' . $it['id'], '&'))) ?>">⋮</button></span>
                        <label class="be-list__cell" for="<?= e($definition->inputId('f_name')) ?>" title="<?= e($it['name']) ?>"><?= e($it['name']) ?></label>
                        <label class="be-list__cell" for="<?= e($definition->inputId('f_folder')) ?>" data-priority="2" title="<?= e($it['folder']) ?>"><?= e($it['folder']) ?></label>
                        <label class="be-list__cell" for="<?= e($definition->inputId('f_deleted')) ?>"><?= e($it['deletedAt']?->format('d.m.Y') ?? '—') ?></label>
                        <span class="be-list__cell be-list__cell--num" data-priority="3"><?= e($it['size']) ?></span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if ($items === []): ?>
        <p class="be-list__empty"><?= $state->isActive() ? 'Kein Dokument gefunden.' : 'Der Papierkorb ist leer.' ?></p>
        <?php endif; ?>
        <?= $this->partial('partials/pager', [
            'paging'      => $paging,
            'pageLink'    => static fn(int $p): string => $link($trashUrl, $state->query(['page' => $p])),
            'unit'        => 'Dokumente',
            'regionLinks' => true,
        ], 'Z77\\Shared') ?>
    </div>
</div>

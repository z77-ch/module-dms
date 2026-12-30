<?php
/**
 * The media picker's grid — the documents of the shown folder that pass `accept`, in the editor's
 * order (`listByFolder`, DMS-SORT-001), 50 per page, with the search by file name above (owner
 * 2026-12-20). Tiles, not a table: the search is the quick search of the selection windows
 * (`.be-pick__bar`, `partials/listPicker`), «Zurücksetzen», count and pager are the lists' own
 * partials. The search looks in the SHOWN folder only.
 *
 * One fetch region per picker window (several may be open, one per field), so searching and paging
 * reload only this part — a running upload above goes on. Rendered in the window
 * ({@see _pick.tpl.php}) AND as the answer of an upload in the picker (`replace-html` of
 * `[data-dms-pick-grid]`), so the two cannot drift.
 *
 * Every item is a SUBMIT of the choose form (`form="<formId>" name="doc"`): the click on the picture
 * is the choice, Enter / Space too — the owner's exception to «only the icon takes» (2026-12-20).
 * One that may not be chosen is `disabled` and names its reason; `note` says what the choice does to
 * a kept picture.
 *
 * @var list<array{id:int, name:string, ext:string, thumbUrl:?string, dims:?string, choosable:bool, reason:?string, note:?string}> $items  the page
 * @var \Z77\Shared\Listing\ListState $list  the search and the page
 * @var \Z77\Shared\Paging\Paging $paging
 * @var int        $all      documents of the folder that can stand here, whatever the search shows
 * @var string     $domId    id of the picker's content — makes this region and the field unique
 * @var string     $formId
 * @var string     $pickUrl
 * @var array<string, string> $keep  the picker's state and the shown folder
 * @var string     $src      the address of what this grid shows (search, page): `refresh-region`
 *                           reloads it by this one — after «Bild anpassen» over the picker
 * @var string     $accept
 * @var int|null   $fresh   id of a document this upload just added (marked)
 * @var bool       $slot    the picker of ONE folder ({@see _pickSlot.tpl.php}): its elements are pictures and videos
 * @var bool       $typed   that folder has a list of types; without one it is plain storage
 * @var int|null   $current id the field holds now (a slot's picker marks it)
 */
$slot     = !empty($slot);
$kind     = ['image' => ['Bild', 'Bilder'], 'video' => ['Video', 'Videos']][$accept] ?? null;
[$noun, $unit] = $slot ? ['Eintrag', 'Einträge'] : ($kind ?? ['Dokument', 'Dokumente']);
$none     = $slot && $kind === null ? (!empty($typed) ? 'kein Bild und kein Video' : 'keine Datei') : 'kein ' . ($kind[0] ?? $noun);
$searched = $list->isActive();
?>
<div class="dms-pick__list" data-fetch-region="<?= e($domId) ?>-list" data-fetch-region-src="<?= e($src ?? $pickUrl) ?>" data-dms-pick-grid>
    <?php if ($all > 0): ?>
    <form class="be-pick__bar" method="get" action="<?= e($pickUrl) ?>" role="search" data-fetch-region-form>
        <?php foreach ($keep as $name => $value): ?>
        <input type="hidden" name="<?= e($name) ?>" value="<?= e((string) $value) ?>">
        <?php endforeach; ?>
        <div class="be-pick__find">
            <input class="be-input be-input--sm" type="search" id="<?= e($domId) ?>-name" name="f_name" value="<?= e($list->value('f_name')) ?>" maxlength="<?= \Z77\Shared\Listing\ListDefinition::VALUE_LENGTH ?>"
                   placeholder="Dateiname …" aria-label="<?= e($noun) ?> nach Dateiname suchen" autocomplete="off" spellcheck="false">
            <button type="submit" class="be-btn be-btn--ghost be-btn--sm">Suchen</button>
        </div>
    </form>
    <div class="be-list__section-header">
        <?= $this->partial('partials/listReset', ['state' => $list, 'action' => $pickUrl, 'keep' => $keep, 'changed' => $searched], 'Z77\\Shared') ?>
        <span class="be-list__section-badge" title="<?= e($unit) ?>"><?= $paging->total ?></span>
    </div>
    <?php endif; ?>
    <?php if ($items === []): ?>
    <p class="be-list__empty"><?= $searched ? 'Kein ' . e($noun) . ' gefunden.' : 'In diesem Ordner liegt noch ' . e($none) . '.' ?></p>
    <?php else: ?>
    <div class="dms-pick__grid">
        <?php foreach ($items as $item): ?>
        <?php $isFresh = $fresh !== null && $item['id'] === $fresh; ?>
        <?php $isCurrent = ($current ?? null) !== null && $item['id'] === $current; ?>
        <button type="submit" form="<?= e($formId) ?>" name="doc" value="<?= (int) $item['id'] ?>"
                class="dms-pick__item<?= $item['choosable'] ? '' : ' is-disabled' ?><?= $isFresh || $isCurrent ? ' is-fresh' : '' ?>"<?= $isCurrent ? ' aria-current="true"' : '' ?>
                <?= $item['choosable'] ? '' : 'disabled' ?>
                title="<?= e($item['name'] . (($item['reason'] ?? $item['note']) !== null ? ': ' . ($item['reason'] ?? $item['note']) : '')) ?>"
                <?= $isFresh ? 'data-dms-pick-fresh' : '' ?>>
            <span class="dms-pick__thumb">
                <?php if ($item['thumbUrl'] !== null): ?>
                <img src="<?= e($item['thumbUrl']) ?>" alt="" loading="lazy">
                <?php else: ?>
                <span class="dms-pick__ext" aria-hidden="true"><?= e($item['ext'] ?? '') ?></span>
                <?php endif; ?>
            </span>
            <span class="dms-pick__name"><?= e($item['name']) ?></span>
            <?php if (($item['reason'] ?? $item['note']) !== null): ?>
            <span class="dms-pick__reason"><?= e($item['reason'] ?? $item['note']) ?></span>
            <?php elseif ($item['dims'] !== null): ?>
            <span class="dms-pick__meta"><?= e($item['dims']) ?></span>
            <?php endif; ?>
        </button>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?= $this->partial('partials/pager', [
        'paging'      => $paging,
        'pageLink'    => static fn(int $p): string => \Z77\Module\Dms\Ui\MediaField::url($pickUrl, $keep + ['f_name' => $list->value('f_name'), 'page' => $p > 1 ? $p : null]),
        'unit'        => $unit,
        'regionLinks' => true,
    ], 'Z77\\Shared') ?>
</div>

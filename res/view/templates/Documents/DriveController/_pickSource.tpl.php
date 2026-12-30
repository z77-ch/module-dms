<?php
/**
 * «Aus dem Drive» of the media picker of one folder ({@see _pickSlot.tpl.php}, board P2, 2026-12-29):
 * the pictures of the whole readable Drive that fit the folder ({@see \Z77\Module\Dms\Ui\MediaSources}),
 * newest first, with the folder filter (THE tree picker), the search by file name and the pager.
 *
 * Unlike the elements' grid a click takes nothing: the picture AND the info button open the tile's
 * enlargement — a server-rendered `popover` in the look of the column search, so Esc, the click beside
 * it and the opening itself work without the script; `media-pick.js` adds the opening by hover. Its
 * «Übernehmen» submits the copy form (`doc=<id>`). The large picture is loaded when it is shown.
 *
 * @var list<array{id: int, name: string, ext: string, thumbUrl: ?string, largeUrl: ?string, dims: string, path: string, protected: bool}> $items  the page
 * @var list<array{id: int, parent: int|null, name: string, count: int}> $nodes  the folder filter
 * @var int|null   $in      the chosen folder
 * @var \Z77\Shared\Listing\ListState $list
 * @var \Z77\Shared\Paging\Paging $paging
 * @var string     $domId
 * @var string     $formId  id of the copy form
 * @var string     $pickUrl
 * @var array<string, string> $keep  the picker's state with the tab, without the folder filter
 */
use Z77\Module\Dms\Ui\MediaField;

$changed = $list->isActive() || $in !== null;
$with    = static fn (array $more): string => MediaField::url($pickUrl, $keep + $more);
$name    = $list->value('f_name');
?>
<div class="dms-pick__list" data-fetch-region="<?= e($domId) ?>-source" data-fetch-region-src="<?= e($with(['in' => $in, 'f_name' => $name, 'page' => $paging->page > 1 ? $paging->page : null])) ?>" data-dms-pick-source>
    <div class="be-pick__bar">
        <?= $this->partial('partials/treePicker', [
            'id'       => $domId . '-folder',
            'label'    => 'Ordner',
            'allLabel' => 'Alle Ordner',
            'nodes'    => $nodes,
            'value'    => $in,
            'href'     => static fn (int|string|null $id): string => $with(['in' => $id, 'f_name' => $name]),
            'labels'   => ['open' => 'Unterordner öffnen'],
        ], 'Z77\\Shared') ?>
        <form class="be-pick__find" method="get" action="<?= e($pickUrl) ?>" role="search" data-fetch-region-form>
            <?php foreach ($keep + ($in !== null ? ['in' => (string) $in] : []) as $key => $value): ?>
            <input type="hidden" name="<?= e($key) ?>" value="<?= e((string) $value) ?>">
            <?php endforeach; ?>
            <input class="be-input be-input--sm" type="search" id="<?= e($domId) ?>-source-name" name="f_name" value="<?= e($name) ?>" maxlength="<?= \Z77\Shared\Listing\ListDefinition::VALUE_LENGTH ?>"
                   placeholder="Dateiname …" aria-label="Bild nach Dateiname suchen" autocomplete="off" spellcheck="false">
            <button type="submit" class="be-btn be-btn--ghost be-btn--sm">Suchen</button>
        </form>
    </div>
    <div class="be-list__section-header">
        <?= $this->partial('partials/listReset', ['state' => $list, 'action' => $pickUrl, 'keep' => $keep, 'changed' => $changed], 'Z77\\Shared') ?>
        <span class="be-list__section-badge" title="Bilder"><?= $paging->total ?></span>
    </div>
    <?php if ($items === []): ?>
    <p class="be-list__empty">Kein passendes Bild gefunden.</p>
    <?php else: ?>
    <div class="dms-pick__grid">
        <?php foreach ($items as $item): ?>
        <?php $popId = $domId . '-zoom-' . $item['id']; ?>
        <div class="dms-pick__item" data-dms-pick-tile="<?= e($popId) ?>">
            <button type="button" class="dms-pick__take" popovertarget="<?= e($popId) ?>" popovertargetaction="show" aria-label="<?= e($item['name']) ?> vergrössern">
                <span class="dms-pick__thumb">
                    <?php if ($item['thumbUrl'] !== null): ?>
                    <img src="<?= e($item['thumbUrl']) ?>" alt="" loading="lazy">
                    <?php else: ?>
                    <span class="dms-pick__ext" aria-hidden="true"><?= e($item['ext']) ?></span>
                    <?php endif; ?>
                </span>
            </button>
            <span class="dms-pick__line">
                <button type="button" class="dms-pick__info" popovertarget="<?= e($popId) ?>" popovertargetaction="show" title="Vergrösserung" aria-label="<?= e($item['name']) ?>: Vergrösserung"><svg class="be-icon" aria-hidden="true"><use href="#icon-info"></use></svg></button>
                <span class="dms-pick__name"><?= e($item['name']) ?></span>
            </span>
            <span class="dms-pick__meta"><?= e($item['dims']) ?></span>
            <div class="be-list__find-pop dms-pick__zoom" id="<?= e($popId) ?>" popover role="dialog" aria-label="<?= e($item['name']) ?>">
                <span class="be-list__find-pop-label"><?= e($item['name']) ?></span>
                <button type="submit" form="<?= e($formId) ?>" name="doc" value="<?= $item['id'] ?>" class="be-btn be-btn--primary">Übernehmen</button>
                <?php if ($item['largeUrl'] !== null): ?>
                <img class="dms-pick__large" src="<?= e($item['largeUrl']) ?>" alt="" loading="lazy">
                <?php endif; ?>
                <span><?= e($item['path']) ?></span>
                <span class="dms-pick__facts"><span><?= e($item['dims']) ?></span><?php if ($item['protected']): ?><span class="badge badge--muted">geschützt</span><?php endif; ?></span>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?= $this->partial('partials/pager', [
        'paging'      => $paging,
        'pageLink'    => static fn (int $p): string => $with(['in' => $in, 'f_name' => $name, 'page' => $p > 1 ? $p : null]),
        'unit'        => 'Bilder',
        'regionLinks' => true,
    ], 'Z77\\Shared') ?>
</div>

<?php
/**
 * The media picker (`Ui\MediaPickerTrait::pickAction()`, bauplan P1) — fetched, a WINDOW over the
 * form it was opened from (ADR-047, mask `dms-pick`, entity `media-field:<target>`: one picker
 * per field); without the script the same markup is a page. No action row: a click on an image
 * is the choice, the window's × closes (ADR-049 addendum 2026-12-08).
 *
 * Left the folder tree below the picker's root (readable folders only, RF-4), right the shown
 * folder: its delivery, the upload component (THE upload, `drop` shape — into THIS folder, through
 * the user path; for an image-type folder with the line «Bildtyp: …», the component's image hint
 * and «Bilder einzeln anpassen», as in the Drive) and the grid with its search by file name and its pager ({@see _pickGrid.tpl.php},
 * a fetch region of its own: searching or paging leaves the upload alone). A folder click loads the
 * picker anew into this window (`data-window-link`), without the search, so the upload is bound
 * again with the new folder in its form; an upload replaces only the grid. A grid item is a submit
 * of the ONE choose form (`doc=<id>`): the answer fills the opener's media field and closes the
 * window. A document that may not be chosen (`public=1` and not delivered openly) is shown disabled
 * with its reason.
 *
 * @var string      $target        DOM id of the media field the choice goes to ('' = browse only)
 * @var string      $origin        where the picker was opened from (`_origin`, ADR-047)
 * @var array<string, string> $keep what every link and form carries (target, root, accept, public, _origin)
 * @var string      $pickUrl
 * @var string      $rootDomId     id of this content's root (the upload's bind / the grid's target)
 * @var string      $formId        id of the choose form
 * @var bool        $window
 * @var string      $title
 * @var list<array<string, mixed>> $nodes  folder nodes (MediaPickerTrait / DriveControllerTrait::folderNodes)
 * @var array{id:int, name:string, mode:string}|null $folder  the shown folder
 * @var array<string, mixed>|null $grid  what `_pickGrid` renders (null: no folder shown)
 * @var \Z77\Shared\Upload\UploadPolicy|null $uploadPolicy
 * @var string|null $uploadNote    why there is no upload here (shown instead)
 * @var string|null $imageType     the shown folder's image type («Kachel · 1100 × 1600 · WebP»), null = none
 * @var bool        $public
 * @var string      $accept
 * @var string|null $treeNote      shown when no folder can be offered
 * @var string      $csrfToken     provided by html()
 */
$window  = !empty($window);
$winAttr = $window
    ? ' data-window="dms-pick" data-window-entity="media-field:' . e($target !== '' ? $target : 'browse') . '"'
      . ' data-window-title="' . e($title) . '" data-window-width="62rem"'
    : '';
$link = static fn(int $folderId): string => \Z77\Module\Dms\Ui\MediaField::url($pickUrl, $keep + ['folder' => $folderId]);

$renderNodes = function (array $nodes) use (&$renderNodes, $link): void {
    foreach ($nodes as $n) {
        $hasChildren = !empty($n['children']);
        $current     = !empty($n['active']) ? ' aria-current="true"' : '';
        $classes     = 'dms-pick__folder' . (!empty($n['active']) ? ' is-current' : '') . (!empty($n['inactive']) ? ' is-inactive' : '');
        ?>
        <li>
            <?php if ($hasChildren): ?>
            <?php // A disclosure per folder with sub-folders, open on the way to the shown one —
                  // no script. The link inside the summary navigates; the marker toggles. ?>
            <details<?= !empty($n['onPath']) ? ' open' : '' ?>>
                <summary><a class="<?= $classes ?>" href="<?= e($link((int) $n['id'])) ?>" data-window-link<?= $current ?>><?= e($n['name']) ?></a></summary>
                <ul><?php $renderNodes($n['children']); ?></ul>
            </details>
            <?php else: ?>
            <a class="<?= $classes ?> dms-pick__folder--leaf" href="<?= e($link((int) $n['id'])) ?>" data-window-link<?= $current ?>><?= e($n['name']) ?></a>
            <?php endif; ?>
        </li>
        <?php
    }
};
// One folder and nothing below it (a module partition such as z77.ch «projects»): there is
// nothing to navigate — no tree column, the grid takes the width; the head names the folder.
$singleFolder = count($nodes) === 1 && empty($nodes[0]['children']) && $folder !== null;
$modeLabel = ['public' => 'öffentlich', 'protected' => 'geschützt', 'sealed' => 'versiegelt'];
$modeBadge = ['public' => 'badge--success', 'protected' => 'badge--muted', 'sealed' => 'badge--warning'];
?>
<div class="dms-pick" id="<?= e($rootDomId) ?>"<?= $winAttr ?>>
    <div class="dms-pick__body<?= $singleFolder ? ' dms-pick__body--single' : '' ?>">
        <?php if (!$singleFolder): ?>
        <nav class="dms-pick__tree" aria-label="Ordner">
            <?php if ($nodes === []): ?>
            <p class="be-list__empty"><?= e($treeNote ?? 'Kein Ordner, den du sehen darfst.') ?></p>
            <?php else: ?>
            <ul class="dms-pick__folders"><?php $renderNodes($nodes); ?></ul>
            <?php endif; ?>
        </nav>
        <?php endif; ?>
        <section class="dms-pick__main" aria-label="<?= e($folder !== null ? 'Ordner «' . $folder['name'] . '»' : 'Kein Ordner gewählt') ?>">
            <?php if ($folder === null): ?>
            <p class="be-list__empty">Links einen Ordner wählen.</p>
            <?php else: ?>
            <div class="dms-pick__head">
                <strong class="dms-pick__title"><?= e($folder['name']) ?></strong>
                <span class="badge <?= e($modeBadge[$folder['mode']] ?? 'badge--muted') ?>" title="Auslieferung dieses Ordners"><?= e($modeLabel[$folder['mode']] ?? $folder['mode']) ?></span>
            </div>
            <?php if ($uploadPolicy !== null): ?>
            <?php // The upload's own fields travel with every file (UPLOAD-001): the shown folder and
                  // the picker's state, so the answer can refresh THIS grid. The server checks
                  // every one of them again (`pickUploadAction`). ?>
            <?php ob_start(); ?>
            <input type="hidden" name="folder_id" value="<?= (int) $folder['id'] ?>">
            <?php foreach ($keep as $name => $value): ?>
            <input type="hidden" name="<?= e($name) ?>" value="<?= e((string) $value) ?>">
            <?php endforeach; ?>
            <?php if (($imageType ?? null) !== null): ?>
            <?php // The folder's image type, as in the Drive's upload window (DMS-IMAGE-OUT-001):
                  // its line and «Bilder einzeln anpassen» — the same partial. ?>
            <div class="be-form__grid be-form__grid--single">
                <?= $this->partial('partials/uploadImageType', ['part' => 'line', 'typeLine' => $imageType], 'Z77\\Module\\Dms') ?>
                <?= $this->partial('partials/uploadImageType', ['part' => 'switch', 'typeLine' => $imageType], 'Z77\\Module\\Dms') ?>
            </div>
            <?php endif; ?>
            <?php $uploadFields = (string) ob_get_clean(); ?>
            <?= $this->partial('partials/upload', ['policy' => $uploadPolicy, 'fields' => $uploadFields], 'Z77\\Shared') ?>
            <?php elseif ($uploadNote !== null): ?>
            <p class="be-form__hint dms-pick__note"><?= e($uploadNote) ?></p>
            <?php endif; ?>
            <?php endif; ?>
            <form method="post" action="<?= e($pickUrl) ?>" id="<?= e($formId) ?>">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken ?? '') ?>">
                <?php foreach ($keep as $name => $value): ?>
                <input type="hidden" name="<?= e($name) ?>" value="<?= e((string) $value) ?>">
                <?php endforeach; ?>
                <?php if ($folder !== null): ?>
                <input type="hidden" name="folder" value="<?= (int) $folder['id'] ?>">
                <?php endif; ?>
            </form>
            <?php if ($grid !== null): ?>
            <?= $this->partial('Documents/DriveController/_pickGrid', $grid, 'Z77\\Module\\Dms') ?>
            <?php endif; ?>
        </section>
    </div>
</div>

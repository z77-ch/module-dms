<?php
/**
 * DMS Drive — middle document-list pane (R6c). Self-contained partial shared by the
 * full-page render and the in-place `replace-html` pane update. File rows carry the
 * full-reload `href` plus the `data-pane` fetch endpoint (see {@see _tree.tpl.php}).
 * Rows are server-rendered `draggable` for the manual order (drive.js posts the drop to the
 * server-built `data-sort-url` with the row's entity token; the list order IS `sortKey`).
 *
 * @var array    $files            file row view-models
 * @var int|null $selectedFolderId
 * @var int|null $selectedDoc       current selected document (context for the ⋮ action hub)
 * @var array{ids: list<int>, url: string, pane: string}|null $recompute  the documents of the folder
 *      that wait for «Neu rechnen» (stage 5): the bar above the list, drive.js runs the loop;
 *      null when none waits or `dmsConfig['recomputeWaitingImages']` is off
 */
$listBase = $base . '/drive/list';
$paneBase = $base . '/drive/pane';
$fileUrl  = function (string $base, ?int $folderId, int $docId): string {
    return $base . ($folderId ? '?folder=' . $folderId . '&' : '?') . 'doc=' . $docId;
};
// Current drive selection appended to the ⋮ hub URL (so its active toggle refreshes this view).
$ctx = '&folder=' . ($selectedFolderId ?? '') . '&doc=' . ($selectedDoc ?? '');
?>
<div class="dms-drive__list z77-split__pane z77-split__pane--grow">
  <?php /* Trigger for the folder overlay. It sits INSIDE the split, not in the shell's header
           band, and that is the rule rather than a detail: a container query cannot reach out
           of its container, and a frontend host has no header band at all — a trigger parked
           there would leave the overlay unopenable, exactly how the retired shell column 3
           failed. `.z77-split__opener` owns the visibility (only while the nav pane is an
           overlay); `.dms-btn` gives it its look. */ ?>
  <button type="button" class="dms-drive__nav-open z77-split__opener z77-split__opener--nav dms-btn dms-btn--ghost"
          data-z77-split-open="nav">
    <svg class="dms-icon"><use href="#i-folder"/></svg> Ordner
  </button>
  <?php if (!empty($recompute)): /* pictures waiting for their image type's sizes (stage 5, board 2026-12-28) */ ?>
  <?php $n = count($recompute['ids']); ?>
  <div class="dms-filelist__waiting" role="status">
    <span class="dms-filelist__waiting-text"><?= $n === 1 ? '1 Bild wartet' : $n . ' Bilder warten' ?> auf neue Fassungen</span>
    <button type="button" class="dms-btn dms-btn--ghost" data-dms-recompute="<?= e(json_encode(['ids' => $recompute['ids'], 'url' => $recompute['url'], 'pane' => $recompute['pane']], JSON_UNESCAPED_SLASHES)) ?>">Neu rechnen</button>
  </div>
  <?php endif; ?>
  <?php if (empty($files)): ?>
    <div class="dms-filelist__empty"><?= $selectedFolderId === null
        ? 'Wähle links einen Ordner oder lege oben einen an.'
        : 'Keine Dokumente in diesem Ordner. Über «Hochladen» eine Datei ablegen.' ?></div>
  <?php else: ?>
  <?php /* Bulk selection (v1: documents only, delete + move). Modal URLs are server-built;
           drive.js only appends the checked ids (`&ids=1,2,…`). The bar itself is revealed
           by CSS `:has()` as soon as one row checkbox is checked — no JS for the reveal. */ ?>
  <div class="dms-filelist"
       data-bulk-delete-url="<?= e($base . '/drive/bulk-confirm-delete?folder=' . ($selectedFolderId ?? '')) ?>"
       data-bulk-move-url="<?= e($base . '/drive/bulk-move?folder=' . ($selectedFolderId ?? '')) ?>"
       data-sort-url="<?= e($base . '/drive/sort') ?>">
    <div class="dms-filelist-bulkbar">
      <span class="dms-filelist-bulkbar__count" data-bulk-count></span>
      <button type="button" class="dms-btn dms-btn--ghost" data-bulk-all>Alle</button>
      <button type="button" class="dms-btn dms-btn--ghost" data-bulk-none>Keine</button>
      <span class="dms-filelist-bulkbar__spacer"></span>
      <button type="button" class="dms-btn dms-btn--muted" data-bulk-action="move">Verschieben</button>
      <button type="button" class="dms-btn dms-btn--muted" data-bulk-action="delete">Löschen</button>
    </div>
    <?php foreach ($files as $f): ?>
    <div class="dms-file<?= $f['isActive'] ? ' dms-file--active' : '' ?><?= $f['active'] ? '' : ' dms-file--inactive' ?>"
         draggable="true" data-doc-id="<?= (int) $f['id'] ?>" data-sort-token="<?= e($f['sortToken']) ?>">
      <input type="checkbox" class="dms-file__select" data-bulk-check
             value="<?= (int) $f['id'] ?>" aria-label="«<?= e($f['displayName']) ?>» auswählen">
      <span class="dms-file__thumb dms-file__thumb--<?= e($f['thumbClass']) ?>">
        <?php if ($f['thumbUrl'] !== null): ?>
          <img src="<?= e($f['thumbUrl']) ?>" alt="" width="40" height="40">
        <?php else: ?>
          <svg class="dms-icon"><use href="#<?= e($f['icon']) ?>"/></svg>
        <?php endif; ?>
      </span>
      <button type="button" class="dms-rowmenu" title="Aktionen" aria-haspopup="menu" aria-expanded="false" data-menu-open="<?= $base ?>/drive/actions?type=document&id=<?= (int) $f['id'] . $ctx ?>">⋮</button>
      <?php /* `data-z77-split-open` reveals the preview pane as an overlay while the Drive is
               narrow. On a wide Drive the attribute costs nothing — the pane is visible anyway
               and the open-state attribute has no effect outside the container query. This is
               what closes DMS-PREVIEW-NARROW-001: the preview used to be hidden below 60rem
               with no way back to it. */ ?>
      <a class="dms-file__main" data-z77-split-open
         href="<?= e($fileUrl($listBase, $selectedFolderId, $f['id'])) ?>"
         data-pane="<?= e($fileUrl($paneBase, $selectedFolderId, $f['id'])) ?>">
        <div class="dms-file__name"><?= e($f['displayName']) ?></div>
        <div class="dms-file__meta">
          <span><?= e($f['ext']) ?></span><span class="dms-file__meta-sep">·</span><span><?= e($f['size']) ?></span>
          <?php if ($f['dimensions'] !== null): ?><span class="dms-file__meta-sep">·</span><span><?= e($f['dimensions']) ?></span><?php endif; ?>
          <?php if (($f['publicHint'] ?? null) !== null): /* public image without a public copy (ADR-016 addendum 2026-12-26) */ ?><span class="dms-file__meta-sep">·</span><span><?= e($f['publicHint']) ?></span><?php endif; ?>
          <?php foreach ($f['marks'] ?? [] as $mark): /* marks of a picture or a display video, derived */ ?><span class="dms-file__meta-sep">·</span><span><?= e($mark) ?></span><?php endforeach; ?>
        </div>
      </a>
      <span class="dms-file__badge dms-file__badge--<?= e($f['deliveryMode']) ?>"><?= e(ucfirst($f['deliveryMode'])) ?></span>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

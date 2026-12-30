<?php
/**
 * DMS Drive — right preview pane (R6c). Self-contained partial shared by the full-page
 * render and the in-place `replace-html` pane update. Contains no folder/file nav links
 * (only the external open/download actions), so it needs no `data-pane` wiring.
 *
 * @var array|null $preview  selected document preview view-model (null = empty state)
 */
// A large document comes down in pieces (DMS-CHUNK-DL-001): drive.js hands a link with
// `data-dms-chunk-download` to `documents/chunk-download.js`; the href stays the fallback.
$chunk     = $preview['chunk'] ?? null;
$chunkAttr = $chunk !== null
    ? ' data-dms-chunk-download="' . e($chunk['url']) . '" data-dms-chunk-name="' . e($chunk['name']) . '" data-dms-chunk-bytes="' . (int) $chunk['bytes'] . '"'
    : '';
?>
<aside class="dms-drive__preview z77-split__pane z77-split__pane--detail">
  <?php /* Only reachable — and only visible — while the pane is an overlay (narrow Drive).
           CSS hides it on a wide Drive, where the pane is simply a column. */ ?>
  <button type="button" class="dms-drive__preview-close" data-z77-split-close aria-label="Vorschau schliessen">✕</button>
  <div class="dms-preview">
    <?php if ($preview === null): ?>
      <div class="dms-preview__empty">
        <svg class="dms-icon"><use href="#i-eye"/></svg>
        <span>Ein Dokument wählen für die Vorschau.</span>
      </div>
    <?php else: ?>
      <div class="dms-preview__media">
        <?php if ($preview['imageUrl'] !== null): ?>
          <img src="<?= e($preview['imageUrl']) ?>" alt="<?= e($preview['displayName']) ?>">
        <?php else: ?>
          <svg class="dms-icon"><use href="#<?= e($preview['icon']) ?>"/></svg>
        <?php endif; ?>
      </div>
      <div class="dms-preview__body">
        <div class="dms-preview__name"><?= e($preview['displayName']) ?></div>
        <div class="dms-preview__meta">
          <span class="dms-preview__meta-key">Typ</span><span class="dms-preview__meta-value"><?= e($preview['kind']) ?> · <?= e($preview['ext']) ?></span>
          <span class="dms-preview__meta-key">Grösse</span><span class="dms-preview__meta-value"><?= e($preview['size']) ?></span>
          <?php if ($preview['dimensions'] !== null): ?>
          <span class="dms-preview__meta-key">Dimension</span><span class="dms-preview__meta-value"><?= e($preview['dimensions']) ?></span>
          <?php endif; ?>
          <span class="dms-preview__meta-key">Modus</span><span class="dms-preview__meta-value"><?= e($preview['deliveryMode']) ?></span>
          <?php if (($preview['imageType'] ?? null) !== null): /* the folder's image type (DMS-IMAGE-OUT-001, board 2026-12-28) */ ?>
          <span class="dms-preview__meta-key">Bildtyp</span><span class="dms-preview__meta-value"><?= e($preview['imageType']) ?></span>
          <?php endif; ?>
          <?php if (($preview['imageOutput'] ?? null) !== null): ?>
          <span class="dms-preview__meta-key">Fassungen</span><span class="dms-preview__meta-value"><?= e($preview['imageOutput']) ?></span>
          <?php endif; ?>
          <?php if (($preview['videoType'] ?? null) !== null): /* a display video (DMS-VIDEO-TYPE-001, board 2026-12-29) */ ?>
          <span class="dms-preview__meta-key">Videotyp</span><span class="dms-preview__meta-value"><?= e($preview['videoType']) ?></span>
          <?php endif; ?>
          <?php foreach ($preview['videoSizes'] ?? [] as $i => $size): ?>
          <span class="dms-preview__meta-key"><?= $i === 0 ? 'Grössen' : '' ?></span><span class="dms-preview__meta-value"><?= e($size) ?></span>
          <?php endforeach; ?>
          <?php $web = array_merge(($preview['publicHint'] ?? null) !== null ? [$preview['publicHint']] : [], $preview['marks'] ?? []); ?>
          <?php if ($web !== []): /* ADR-016 addendum 2026-12-26; the image type marks, derived */ ?>
          <span class="dms-preview__meta-key">Web</span><span class="dms-preview__meta-value"><?= e(implode(' · ', $web)) ?></span>
          <?php endif; ?>
          <span class="dms-preview__meta-key">Aktiv</span><span class="dms-preview__meta-value"><?= $preview['active'] ? 'ja' : 'nein' ?></span>
        </div>
        <div class="dms-preview__actions">
          <?php if (!empty($preview['chunk']['play'])): /* large video / audio: player dialog, a new tab would 413 */ ?>
          <button type="button" class="dms-btn dms-btn--ghost" data-modal="<?= e($preview['chunk']['play']) ?>"><svg class="dms-icon"><use href="#i-eye"/></svg> Öffnen</button>
          <?php else: ?>
          <a class="dms-btn dms-btn--ghost" href="<?= e($preview['previewUrl']) ?>" target="_blank" rel="noopener"<?= !empty($preview['chunk']['open']) ? $chunkAttr : '' ?>><svg class="dms-icon"><use href="#i-eye"/></svg> Öffnen</a>
          <?php endif; ?>
          <a class="dms-btn dms-btn--ghost" href="<?= e($preview['downloadUrl']) ?>" data-no-pending<?= $chunkAttr ?>><svg class="dms-icon"><use href="#i-download"/></svg> Download</a>
          <button type="button" class="dms-btn dms-btn--ghost" data-modal="<?= $base ?>/drive/edit?id=<?= (int)$preview['id'] ?>"><svg class="dms-icon"><use href="#i-edit"/></svg> Bearbeiten</button>
          <?php if (($preview['adjustUrl'] ?? null) !== null): /* image type, `manage` (stage 5) */ ?>
          <button type="button" class="dms-btn dms-btn--ghost" data-modal="<?= e($preview['adjustUrl']) ?>"><svg class="dms-icon"><use href="#i-image"/></svg> Bild anpassen …</button>
          <?php endif; ?>
          <?php if (($preview['videoUrl'] ?? null) !== null): /* a display video, `manage` */ ?>
          <button type="button" class="dms-btn dms-btn--ghost" data-modal="<?= e($preview['videoUrl']) ?>"><svg class="dms-icon"><use href="#i-video"/></svg> Video anpassen …</button>
          <?php endif; ?>
          <button type="button" class="dms-btn dms-btn--ghost" data-modal="<?= $base ?>/drive/move?id=<?= (int)$preview['id'] ?>"><svg class="dms-icon"><use href="#i-move"/></svg> Verschieben</button>
          <button type="button" class="dms-btn dms-btn--ghost" data-modal="<?= $base ?>/drive/confirm-delete?id=<?= (int)$preview['id'] ?>"><svg class="dms-icon"><use href="#i-trash"/></svg> Löschen</button>
        </div>
      </div>
    <?php endif; ?>
  </div>
</aside>

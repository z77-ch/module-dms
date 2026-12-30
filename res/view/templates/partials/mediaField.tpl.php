<?php
/**
 * THE media field (bauplan `media-picker-bauplan.md` P1, decision 1) — one DMS document chosen in
 * a backend form, stored as its ID. Any backend form renders it (the content editor's `document`
 * kind, a project's own form such as z77.ch «Projekte»):
 *
 *   <?= $this->partial('partials/mediaField', [
 *       'name'  => 'image_id',            // the hidden input's name (required)
 *       'value' => $project->getImageId(), // the chosen document id, or null
 *       'root'  => 'projekte',            // the picker's root: a partition key / slug or a folder id
 *   ], 'Z77\\Module\\Dms') ?>
 *
 * An element with a folder of its own (DMS-FOLDER-KEY-001) names that folder instead of a root — the
 * picker then opens on it, the folder's types say what fits, and `root` / `accept` are not read:
 *
 *       'slot'  => $tileFolder->getId(),  // resolved by the controller, never taken from a request
 *
 * A field of a content area (CONTENT-AREA-FOLDER-001) names the page and its slot; the picker finds
 * the folder by them, the first file makes a missing one, `accept` tells the fields of one area apart:
 *
 *       'area'  => ['slug' => 'home', 'slot' => 'slider'],  // `slot` null: a content without a blueprint
 *
 * It shows the thumbnail (`document/preview`, variant `s`, domain-gated) or an empty frame,
 * «Auswählen …» and «Entfernen», and carries the id in a hidden input. «Auswählen …» opens the
 * picker as an ADR-047 window (`data-window-open`, core.js); the choice answers with commands
 * addressed to THIS field by its DOM id (`#<id> [data-media-field-input]` / `-thumb]` / `-pick]`)
 * and closes the window. The host page loads the script `documents/media-field` (module-dms) —
 * «Entfernen» and the re-keying of a CLONED field live there (see that file).
 *
 * The id is the address: unique on the page. The host may name it (`id`); without one a fresh id
 * is generated. A field cloned from a `<template>` (a list item) carries its template's id — the
 * script gives it a fresh one at the click on «Auswählen …», before core.js opens the window, so
 * the answer finds the clone and not its sibling.
 *
 * The id is only what the browser sends: the host's SAVE MUST judge a changed one again with
 * `MediaField::refusal($id, ['slot' => …])` (without a slot `'accept' => 'image'`) — does it exist, may
 * this user read it, does it belong in this field, is it delivered publicly. The picker's checks are
 * the convenience, not the gate (Rule 7).
 *
 * @var string|null     $name     name of the hidden input — '' / absent: no name (a host that serialises
 *                                its fields itself, the content editor, reads it by `inputAttrs`)
 * @var array<string,string>|null $inputAttrs further attributes of the hidden input (the content
 *                                editor's `data-bf` / `data-bf-sub` + `data-bk`)
 * @var string|null     $class    further classes on the field root
 * @var int|string|null $value    the current document id (null / '' = none)
 * @var string|null     $id       DOM id of the field root; generated when absent or invalid
 * @var string|null     $label    the label (default «Bild», «Video» or «Dokument» by `accept`)
 * @var string|int|null $root     picker root: partition key / slug or folder id ('' = every readable partition)
 * @var int|null        $slot     id of the element's folder: the picker is bound to it
 * @var array{slug: string, slot: string|null}|null $area  the content area: before `slot` and `root`
 * @var string|null     $locked   why nothing can be chosen yet: the sentence stands in place of «Auswählen …»
 * @var string|null     $accept   'image' (default), 'video' or '' (any kind)
 * @var bool|null       $public   only documents delivered publicly may be chosen (default true)
 * @var bool|null       $required marks the label (the host's save enforces it)
 * @var string|null     $hint     a line under the field
 * @var string|null     $error    the refusal of the host's save, at the field (`aria-invalid` on the
 *                                hidden input — the frame turns red)
 * @var string|null     $base     the backend documents mount (default `/backend/documents`)
 */
use Z77\Module\Dms\Ui\MediaField;

$base     = (string) ($base ?? '/backend/documents');
$fieldId  = MediaField::target($id ?? '') ?: MediaField::newId();
$accept   = MediaField::accept($accept ?? 'image') ?? 'image';
$public   = (bool) ($public ?? true);
$docId    = is_numeric($value ?? null) && (int) $value > 0 ? (int) $value : null;
$label    = (string) ($label ?? (['image' => 'Bild', 'video' => 'Video'][$accept] ?? 'Dokument'));
$area     = is_array($area ?? null) ? $area : null;
$pickUrl  = MediaField::url($base . ($area !== null ? '/drive/pick-area' : '/drive/pick'), ['target' => $fieldId] + match (true) {
    $area !== null           => ['area' => (string) ($area['slug'] ?? ''), 'area_slot' => $area['slot'] ?? null, 'accept' => $accept, 'label' => $label, 'value' => $docId],
    ($slot ?? null) !== null => ['slot' => (int) $slot, 'label' => $label, 'value' => $docId],
    default                  => ['root' => MediaField::root($root ?? ''), 'accept' => $accept],
} + ['public' => $public]);
$inputAttr = (string) ($name ?? '') !== '' ? ' name="' . e((string) $name) . '"' : '';
foreach ((array) ($inputAttrs ?? []) as $attr => $attrValue) {
    if (preg_match('/^[a-zA-Z][a-zA-Z0-9:_-]*$/', (string) $attr) === 1 && !in_array(strtolower((string) $attr), ['name', 'value', 'type'], true)) {
        $inputAttr .= ' ' . $attr . '="' . e((string) $attrValue) . '"';
    }
}
$error     = (string) ($error ?? '');
if ($error !== '') {
    $inputAttr .= ' aria-invalid="true"';
}
$rootClass = trim('be-form__field dms-media-field ' . (string) ($class ?? ''));
?>
<div class="<?= e($rootClass) ?>" id="<?= e($fieldId) ?>" data-media-field data-z77-field-wrapper>
    <span class="be-form__label<?= !empty($required) ? ' be-form__label--required' : '' ?>" id="<?= e($fieldId) ?>-label"><?= e($label) ?></span>
    <div class="dms-media-field__body" role="group" aria-labelledby="<?= e($fieldId) ?>-label">
        <?= $this->partial('partials/mediaFieldThumb', ['thumb' => MediaField::thumb($docId, $base)], MediaField::NS) ?>
        <div class="dms-media-field__actions">
            <?php if (($locked = (string) ($locked ?? '')) !== ''): ?>
            <small class="be-form__hint"><?= e($locked) ?></small>
            <?php else: ?>
            <a class="be-btn be-btn--ghost be-btn--sm" href="<?= e($pickUrl) ?>" data-window-open="<?= e($pickUrl) ?>" data-media-field-pick>Auswählen …</a>
            <?php endif; ?>
            <?php if ($locked === '' || $docId !== null): ?>
            <button type="button" class="be-btn be-btn--quiet be-btn--sm" data-media-field-clear>Entfernen</button>
            <?php endif; ?>
        </div>
    </div>
    <input type="hidden"<?= $inputAttr ?> value="<?= $docId !== null ? $docId : '' ?>" data-media-field-input>
    <template data-media-field-empty><?= $this->partial('partials/mediaFieldThumb', ['thumb' => MediaField::thumb(null, $base)], MediaField::NS) ?></template>
    <?php if (!empty($hint)): ?>
    <small class="be-form__hint"><?= e((string) $hint) ?></small>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
    <small class="be-form__field-error" data-z77-field-error><?= e($error) ?></small>
    <?php endif; ?>
</div>

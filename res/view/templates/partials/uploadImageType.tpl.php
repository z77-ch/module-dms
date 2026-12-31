<?php
/**
 * The type pieces of a DMS upload form (DMS-IMAGE-OUT-001 stage 5, DMS-FOLDER-KEY-001 stage 3b) —
 * ONE markup for the Drive's upload window and the media picker's upload (owner 2026-12-28: the
 * picker's upload is equipped like the Drive's), so the field name and the hooks cannot drift:
 *
 *   - `line`    what the target folder takes, a line per kind: «Bildtyp: Kachel · 1100 × 1600 · WebP»,
 *               with several «Bildtypen: …, …» (`data-dms-image-type-hint`, its text in
 *               `data-dms-image-type-text`), «Videotyp: …» (`data-dms-video-type-hint` / `-text`) and
 *               «Unverändert: Animation · GIF · bis 3 MB» (`data-dms-pass-type-hint` / `-text`);
 *   - `switch`  «Bilder einzeln anpassen» — `adjust_each` → `SaveRequest::adjustEach`, opens
 *               «Bild anpassen» for the run's pictures; `data-upload-image-adjust` tells the upload
 *               component that a transparent picture into a JPG type may go (the person then picks
 *               the format per image, UPLOAD-IMAGE-001). Only where the folder has an image type.
 *
 * `$live` (the Drive, whose target is a select): all pieces stand even without a type, hidden,
 * because drive.js follows a change of the target. Without it (a fixed target, the picker's shown
 * folder) a piece is rendered only when the target has its type. Either way the server reads the
 * folder's types again for every file and ignores the switch where it does not apply (Rule 7).
 *
 * Rendered as `$this->partial('partials/uploadImageType', [...], 'Z77\\Module\\Dms')`.
 *
 * @var string                   $part       'line' | 'switch'
 * @var string|list<string>|null $typeLine   the line(s) of the target's image types, null / [] = none
 * @var list<string>             $videoLine  the lines of its video types (part `line` only)
 * @var list<string>             $passLine   the lines of its pass-through types (part `line` only)
 * @var bool                     $checked    the switch stands on (part `switch` only)
 * @var bool                     $live       render hidden without a type (a target the person changes)
 */
$lines  = static fn (mixed $value): array => array_values(array_filter((array) $value, static fn (mixed $l): bool => is_string($l) && $l !== ''));
$images = $lines($typeLine ?? null);
$videos = $lines($videoLine ?? null);
$passes = $lines($passLine ?? null);
$live   = !empty($live);
?>
<?php if (($part ?? '') === 'line' && ($images !== [] || $live)): ?>
<p class="be-form__hint" data-dms-image-type-hint<?= $images === [] ? ' hidden' : '' ?>><?= count($images) > 1 ? 'Bildtypen' : 'Bildtyp' ?>: <span data-dms-image-type-text><?= e(implode(', ', $images)) ?></span></p>
<?php endif; ?>
<?php if (($part ?? '') === 'line' && ($videos !== [] || $live)): ?>
<p class="be-form__hint" data-dms-video-type-hint<?= $videos === [] ? ' hidden' : '' ?>><?= count($videos) > 1 ? 'Videotypen' : 'Videotyp' ?>: <span data-dms-video-type-text><?= e(implode(', ', $videos)) ?></span></p>
<?php endif; ?>
<?php if (($part ?? '') === 'line' && ($passes !== [] || $live)): ?>
<p class="be-form__hint" data-dms-pass-type-hint<?= $passes === [] ? ' hidden' : '' ?>>Unverändert: <span data-dms-pass-type-text><?= e(implode(', ', $passes)) ?></span></p>
<?php endif; ?>
<?php if (($part ?? '') === 'switch' && ($images !== [] || $live)): ?>
<div class="be-form__field" data-z77-field-wrapper data-dms-upload-adjust<?= $images === [] ? ' hidden' : '' ?>>
    <label class="be-switch">
        <input type="checkbox" class="be-switch__input" name="adjust_each" value="1" data-upload-image-adjust data-help-key="adjust_each"<?= !empty($checked) ? ' checked' : '' ?>>
        <span class="be-switch__track"><span class="be-switch__thumb"></span></span>
        <span class="be-switch__label">Bilder einzeln anpassen</span>
    </label>
</div>
<?php endif; ?>

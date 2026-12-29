<?php
/**
 * The image-type pieces of a DMS upload form (DMS-IMAGE-OUT-001 stage 5, board 2026-12-28) — ONE
 * markup for the Drive's upload window and the media picker's upload (owner 2026-12-28: the
 * picker's upload is equipped like the Drive's), so the field name and the hooks cannot drift:
 *
 *   - `line`    «Bildtyp: Kachel · 1100 × 1600 · WebP» (`data-dms-image-type-hint`, its text in
 *               `data-dms-image-type-text`);
 *   - `switch`  «Bilder einzeln anpassen» — `adjust_each` → `SaveRequest::adjustEach`, opens
 *               «Bild anpassen» for the run's pictures; `data-upload-image-adjust` tells the upload
 *               component that a transparent picture into a JPG type may go (the person then picks
 *               the format per image, UPLOAD-IMAGE-001).
 *
 * `$live` (the Drive, whose target is a select): both pieces stand even without a type, hidden,
 * because drive.js follows a change of the target. Without it (a fixed target, the picker's shown
 * folder) nothing is rendered when the target has no type. Either way the server reads the folder's
 * type again for every file and ignores the switch where it does not apply (Rule 7).
 *
 * Rendered as `$this->partial('partials/uploadImageType', [...], 'Z77\\Module\\Dms')`.
 *
 * @var string      $part      'line' | 'switch'
 * @var string|null $typeLine  the line of the target's image type, null = the target has none
 * @var bool        $live      render hidden without a type (a target the person changes)
 */
$typeLine = isset($typeLine) && is_string($typeLine) && $typeLine !== '' ? $typeLine : null;
$live     = !empty($live);
if ($typeLine === null && !$live) {
    return;
}
$hidden = $typeLine === null ? ' hidden' : '';
?>
<?php if (($part ?? '') === 'line'): ?>
<p class="be-form__hint" data-dms-image-type-hint<?= $hidden ?>>Bildtyp: <span data-dms-image-type-text><?= e((string) $typeLine) ?></span></p>
<?php elseif (($part ?? '') === 'switch'): ?>
<div class="be-form__field" data-z77-field-wrapper data-dms-upload-adjust<?= $hidden ?>>
    <label class="be-switch">
        <input type="checkbox" class="be-switch__input" name="adjust_each" value="1" data-upload-image-adjust data-help-key="adjust_each">
        <span class="be-switch__track"><span class="be-switch__thumb"></span></span>
        <span class="be-switch__label">Bilder einzeln anpassen</span>
    </label>
</div>
<?php endif; ?>

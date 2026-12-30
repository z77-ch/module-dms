<?php
/**
 * DMS Drive — «Bild anpassen» (DMS-IMAGE-OUT-001 stage 5, board «Bildwerkzeug Drive» 3a / 3b,
 * owner 2026-12-28): two steps on two screens of ONE dialog.
 *
 *  - «Ausschnitt wählen»: the picture on a large stage of its own (not the Drive's 480 px
 *    preview), the frame in the type's form (free for a type of widths only), «Motiv heranholen»,
 *    «Möglichst viel zeigen», «In die Mitte», the «Schärfe-Reserve». «Zuschneiden» goes on.
 *  - «Vorschau»: the cropped original and our version side by side under one divider, their
 *    weights on the labels, «Ganzes Bild» / «100 %» / «200 %», and format, sharpening and quality
 *    as three selects whose first entry is «Vorgabe (…)» — what the type gives, stored as no
 *    deviation. «Übernehmen» computes and stores; «Ausschnitt ändern» goes back.
 *
 * In a folder with several image types the panel of step 1 starts with the select «Bildtyp»: a change
 * fetches the dialog again for that type, which opens on step 1 with its widest frame in the middle.
 *
 * ONE form carries everything «Übernehmen» sends (the per-entity token, the stamp the dialog was
 * opened with, the queue, the four crop numbers and the selects); `documents/image-adjust.js`
 * turns the numbers into the frame and asks the preview. Without the script the numbers and the
 * selects ARE the dialog and «Übernehmen» still works — the server checks every value (Rule 7).
 * Texts from the server only; the script writes with textContent.
 *
 * @var array $adjust {@see \Z77\Module\Dms\Ui\ImageAdjustTrait::adjustDialog()}
 */
$a       = $adjust;
$doc     = $a['doc'];
$id      = (int) $doc->getId();
$formId  = 'dms-adjust-' . $id;
$formats = ['jpg' => 'JPG', 'webp' => 'WebP', 'png' => 'PNG'];
$sharpen = ['none' => 'keine', 'light' => 'leicht', 'medium' => 'mittel', 'strong' => 'stark'];
$def     = $a['defaults'];
$choice  = $a['choice'];
$crop    = $a['crop'];
$w       = (int) $doc->getWidth();
$h       = (int) $doc->getHeight();

// A transparent picture never becomes a JPG (§15 Q2): JPG is not offered, and a JPG type starts
// on WebP (PNG where this machine writes no WebP) — the person sees the choice, nothing is hidden.
$jpgOff   = $a['transparent'];
$format   = $choice['format'] ?? '';
if ($jpgOff && ($format === 'jpg' || ($format === '' && $def['format'] === 'jpg'))) {
    $format = in_array('webp', $a['formats'], true) ? 'webp' : 'png';
}
$resolved = $format !== '' ? $format : $def['format'];
$quality  = $choice['quality'] !== null ? (string) $choice['quality'] : '';
$step     = !$a['typeChosen'] && ($a['inShape'] || $a['aspect'] === null) ? 'preview' : 'crop';

// «gross genug» / «zu klein»: the widest frame of the type's form against the largest size.
$target  = $a['target'];
$widest  = $a['aspect'] !== null ? min($w, (int) floor($h * $a['aspect'] + 1e-6)) : $w;
$small   = $widest < $target['w'];
$verdict = $small ? 'zu klein' . ($a['inShape'] ? '' : ' und andere Form') : 'gross genug';

$title   = static fn (string $what): string => $a['typeLabel'] . ': ' . $what . ($a['counter'] !== '' ? ' · ' . $a['counter'] : '');
$config  = [
    'id'        => $id,
    'width'     => $w,
    'height'    => $h,
    'aspect'    => $a['aspect'],
    'target'    => $target,
    'crop'      => $crop,
    'step'      => $step,
    'defaults'  => $def,
    'labels'    => ['format' => $formats, 'crop' => $title('Ausschnitt wählen'), 'preview' => $title('Vorschau')],
    'urls'      => ['preview' => $a['previewUrl'], 'discard' => $a['discardUrl'], 'next' => $a['nextUrl'], 'type' => $a['typeUrl']],
    'typeChosen' => $a['typeChosen'],
];
?>
<div class="dms-adjust" data-dms-adjust data-step="<?= e($step) ?>">
    <div class="be-modal__header">
        <h2 class="be-modal__title" data-adjust-title><?= e($title($step === 'crop' ? 'Ausschnitt wählen' : 'Vorschau')) ?></h2>
    </div>
    <?php ob_start(); ?>
    <button type="button" class="be-btn be-btn--primary" data-adjust-crop data-adjust-only="crop" hidden>Zuschneiden</button>
    <span class="z77-form-actions__spacer"></span>
    <span class="z77-form-actions__sep" aria-hidden="true"></span>
    <button type="button" class="be-btn be-btn--quiet" data-adjust-back data-adjust-only="preview" hidden>Ausschnitt ändern</button>
    <?php if ($a['nextUrl'] !== null): ?>
    <button type="button" class="be-btn be-btn--quiet" data-adjust-next hidden>Nächstes Bild</button>
    <?php endif; ?>
    <?php $extra = (string) ob_get_clean(); ?>
    <?= $this->partial('partials/modalActions', [
        'submit'      => 'Übernehmen',
        'submitAttrs' => ['form' => $formId, 'data-adjust-only' => 'preview', 'data-adjust-apply' => '1'],
        'extra'       => $extra,
    ], 'Z77\\Shared') ?>
    <div class="be-modal__body be-modal__body--blocks">
        <p class="be-list__cell--muted dms-adjust__file"><?= e($a['file']) ?></p>
        <p class="dms-adjust__verdict"><span class="badge badge--<?= $small ? 'warning' : 'success' ?>"><?= e($verdict) ?></span></p>
        <?php if (($a['notice'] ?? null) !== null): // the media picker: a picture that was already there; a protected one taken over into a public folder ?>
        <p class="be-form__hint be-form__hint--warn"><?= e($a['notice']) ?></p>
        <?php endif; ?>

        <form id="<?= e($formId) ?>" class="dms-adjust__form" action="<?= e($a['applyUrl']) ?>" method="post" data-fetch-post="<?= e($a['applyUrl']) ?>" data-dirty="clean">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="entity_csrf" value="<?= e($a['entityCsrf']) ?>">
            <input type="hidden" name="seen_at" value="<?= e($a['seenAt']) ?>">
            <input type="hidden" name="ids" value="<?= e($a['idsCsv']) ?>">
            <?php if (($a['region'] ?? null) !== null): // the host's region that follows «Übernehmen» (the media picker's grid) ?>
            <input type="hidden" name="region" value="<?= e($a['region']) ?>">
            <?php endif; ?>
            <?php if (($a['known'] ?? '') !== ''): // the pictures of the queue that were there before the upload ?>
            <input type="hidden" name="known" value="<?= e($a['known']) ?>">
            <?php endif; ?>

            <section class="dms-adjust__step" data-adjust-panel="crop" aria-label="Ausschnitt wählen">
                <div class="dms-adjust__crop" data-adjust-enhanced hidden>
                    <div class="dms-adjust__mat" data-adjust-mat>
                        <div class="dms-adjust__stage" data-adjust-stage>
                            <img src="<?= e($a['stageUrl']) ?>" alt="<?= e($doc->getDisplayName()) ?>" draggable="false" data-adjust-stage-img>
                            <div class="dms-adjust__frame" data-adjust-frame tabindex="0" role="group" aria-label="Ausschnitt: verschieben mit den Pfeiltasten, Grösse mit + und −">
                                <span class="dms-adjust__grid" aria-hidden="true"></span>
                                <span class="dms-adjust__corner dms-adjust__corner--nw" data-corner="nw" aria-hidden="true"></span>
                                <span class="dms-adjust__corner dms-adjust__corner--ne" data-corner="ne" aria-hidden="true"></span>
                                <span class="dms-adjust__corner dms-adjust__corner--sw" data-corner="sw" aria-hidden="true"></span>
                                <span class="dms-adjust__corner dms-adjust__corner--se" data-corner="se" aria-hidden="true"></span>
                            </div>
                        </div>
                    </div>
                    <div class="dms-adjust__panel">
                        <?php if ($a['typeOptions'] !== []): ?>
                        <div class="be-form__field">
                            <label for="<?= e($formId) ?>-type">Bildtyp</label>
                            <select id="<?= e($formId) ?>-type" name="image_type" data-adjust-type data-help-key="adjust_type">
                                <?php foreach ($a['typeOptions'] as $value => $label): ?>
                                <option value="<?= e((string) $value) ?>"<?= (string) $value === $a['type']->name ? ' selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                        <div class="be-form__field">
                            <label for="<?= e($formId) ?>-zoom">Motiv heranholen</label>
                            <input type="range" id="<?= e($formId) ?>-zoom" class="dms-adjust__range" data-adjust-zoom data-help-key="adjust_zoom" min="0" max="100" value="0">
                            <span class="dms-adjust__ends" aria-hidden="true"><span>weiter weg</span><span>näher heran</span></span>
                        </div>
                        <div class="dms-adjust__buttons">
                            <button type="button" class="be-btn be-btn--ghost" data-adjust-widest>Möglichst viel zeigen</button>
                            <button type="button" class="be-btn be-btn--ghost" data-adjust-centre>In die Mitte</button>
                        </div>
                        <div class="be-form__field" data-help-key="adjust_reserve">
                            <span class="dms-adjust__label">Schärfe-Reserve</span>
                            <span class="dms-adjust__meter" aria-hidden="true"><i data-adjust-reserve></i></span>
                            <span class="dms-adjust__reserve-text" data-adjust-reserve-text></span>
                        </div>
                    </div>
                </div>
                <fieldset class="dms-adjust__numbers" data-adjust-numbers>
                    <legend>Ausschnitt in Pixeln des Bildes (<?= $w ?> × <?= $h ?>)</legend>
                    <div class="be-form__grid">
                        <?php foreach (['x' => 'Links', 'y' => 'Oben', 'w' => 'Breite', 'h' => 'Höhe'] as $key => $label): ?>
                        <div class="be-form__field">
                            <label for="<?= e($formId . '-crop-' . $key) ?>"><?= e($label) ?></label>
                            <input type="number" id="<?= e($formId . '-crop-' . $key) ?>" name="crop_<?= $key ?>" min="<?= $key === 'w' || $key === 'h' ? 1 : 0 ?>" max="<?= $key === 'x' || $key === 'w' ? $w : $h ?>" step="1"
                                   value="<?= $crop !== null ? (int) $crop[$key] : '' ?>" data-adjust-number="<?= $key ?>" data-help-key="adjust_crop">
                        </div>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            </section>

            <section class="dms-adjust__step" data-adjust-panel="preview" aria-label="Vorschau">
                <div class="dms-adjust__viewer" data-adjust-enhanced data-adjust-viewer hidden>
                    <img class="dms-adjust__layer" data-adjust-layer="original" alt="Original" draggable="false">
                    <img class="dms-adjust__layer dms-adjust__layer--ours" data-adjust-layer="ours" alt="Unsere Fassung" draggable="false">
                    <span class="dms-adjust__tag" data-adjust-tag="original"></span>
                    <span class="dms-adjust__tag dms-adjust__tag--right" data-adjust-tag="ours"></span>
                    <span class="dms-adjust__divider" data-adjust-divider>
                        <span class="dms-adjust__knob" role="slider" tabindex="0" aria-label="Trennlinie" aria-valuemin="0" aria-valuemax="100" aria-valuenow="50" data-adjust-knob></span>
                    </span>
                    <span class="dms-adjust__wait" data-adjust-wait hidden>Vorschau wird gerechnet …</span>
                </div>
                <div class="be-viewtabs dms-adjust__zoomtabs" data-adjust-enhanced role="group" aria-label="Massstab" hidden>
                    <button type="button" class="be-viewtabs__tab is-active" data-adjust-scale="fit" aria-pressed="true">Ganzes Bild</button>
                    <button type="button" class="be-viewtabs__tab" data-adjust-scale="1" aria-pressed="false" data-help-key="adjust_scale">100 %</button>
                    <button type="button" class="be-viewtabs__tab" data-adjust-scale="2" aria-pressed="false">200 %</button>
                </div>
                <p class="be-form__section">Einstellen</p>
                <div class="be-form__grid">
                    <div class="be-form__field">
                        <label for="<?= e($formId) ?>-format">Format</label>
                        <select id="<?= e($formId) ?>-format" name="format" data-adjust-format data-help-key="adjust_format">
                            <option value=""<?= $format === '' ? ' selected' : '' ?><?= $jpgOff && $def['format'] === 'jpg' ? ' disabled' : '' ?>>Vorgabe (<?= e($formats[$def['format']] ?? $def['format']) ?>)</option>
                            <?php foreach ($formats as $value => $label): if (!in_array($value, $a['formats'], true)) { continue; } ?>
                            <option value="<?= e($value) ?>"<?= $format === $value ? ' selected' : '' ?><?= $jpgOff && $value === 'jpg' ? ' disabled' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="be-form__field">
                        <label for="<?= e($formId) ?>-sharpen">Nachschärfen</label>
                        <select id="<?= e($formId) ?>-sharpen" name="sharpen" data-adjust-sharpen data-help-key="adjust_sharpen">
                            <option value=""<?= $choice['sharpen'] === null ? ' selected' : '' ?>>Vorgabe (<?= e($sharpen[$def['sharpen']] ?? $def['sharpen']) ?>)</option>
                            <?php foreach ($sharpen as $value => $label): ?>
                            <option value="<?= e($value) ?>"<?= $choice['sharpen'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="be-form__field" data-adjust-quality-field<?= $resolved === 'png' ? ' hidden' : '' ?>>
                        <label for="<?= e($formId) ?>-quality" data-adjust-quality-label><?= e(($formats[$resolved] ?? '') . '-Stufe') ?></label>
                        <select id="<?= e($formId) ?>-quality" name="quality" data-adjust-quality data-help-key="adjust_quality">
                            <option value=""<?= $quality === '' ? ' selected' : '' ?> data-adjust-quality-default>Vorgabe (<?= (int) ($def['quality'][$resolved] ?? 0) ?>)</option>
                            <?php foreach ($a['qualities'] as $q): ?>
                            <option value="<?= (int) $q ?>"<?= $quality === (string) $q ? ' selected' : '' ?>><?= (int) $q ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </section>
        </form>
        <script type="application/json" data-adjust-data><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
    </div>
</div>

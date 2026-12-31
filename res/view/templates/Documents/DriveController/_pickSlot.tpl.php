<?php
/**
 * The media picker of ONE folder (`Ui\MediaSlotTrait`, DMS-FOLDER-KEY-001, board «Picker auf einen
 * Ordner» 2026-12-29) — opened by a media field with a `slot` or an `area`. A window like the picker without one
 * ({@see _pick.tpl.php}: same mask, same choice form, same grid), without a tree: the folder is the
 * field's, the head only says where one is.
 *
 * Two tabs, links that load this window again: «Hochladen» (the upload into the folder and its
 * elements, a click chooses; a content area's folder may be still to come, `folder` is then its place) and «Aus dem Drive» ({@see _pickSource.tpl.php}). Where no picture can
 * be taken the second is not there, and the first stands without a tab bar. A folder without a
 * configured type has no type lines, a slot that cannot open shows the sentence and nothing else.
 *
 * «Bilder einzeln anpassen» stands on both tabs and is one state: the tab links carry it (`adjust_each=1`),
 * `media-pick.js` keeps them in step with the switch. It belongs to the open picker, nothing stores it.
 *
 * `data-dms-pick` + `data-dms-pick-take`: `media-pick.js` sends the choice form for an element that
 * has just come into the folder — the same request as the click on its tile.
 *
 * @var string      $target      DOM id of the media field ('' = none, the page without a field)
 * @var array<string, string> $keep what every link and form carries
 * @var string      $pickUrl
 * @var string      $rootDomId
 * @var string      $region      name of the elements' fetch region
 * @var string      $formId      id of the choice form
 * @var bool        $window
 * @var string      $title
 * @var string|null $refusal     why there is no picker here: shown alone
 * @var bool        $drive       the tab «Aus dem Drive»
 * @var bool        $adjustEach  the switch «Bilder einzeln anpassen» stands on
 * @var bool        $sourceTab   whether there is that tab
 * @var string|null $uploadNote  why nothing can come into the folder
 * @var array{name: string, up: list<string>, mode: string} $folder  tab «Hochladen», as all below
 * @var list<string> $imageLine  «Kachel hoch · 1100 × 1600 · WebP», one per image type; on both tabs, [] = no switch
 * @var list<string> $videoLine  one per video type
 * @var list<string> $passLine   one per pass-through type
 * @var string|null $videoNote   the field holds a video: new films add to it, or why they cannot
 * @var array<string, mixed>|null $videoTransport  the `dms-chunk` config for films, null = the folder takes none
 * @var \Z77\Shared\Upload\UploadPolicy|null $uploadPolicy
 * @var array<string, mixed> $grid     what `_pickGrid` renders
 * @var array<string, mixed>|null $sources  what `_pickSource` renders (tab «Aus dem Drive»)
 * @var string      $csrfToken   provided by html()
 */
use Z77\Module\Dms\Ui\MediaField;

$winAttr = !empty($window)
    ? ' data-window="dms-pick" data-window-entity="media-field:' . e($target !== '' ? $target : 'browse') . '"'
      . ' data-window-title="' . e($title) . '" data-window-width="62rem"'
    : '';
$modeLabel = ['public' => 'öffentlich', 'protected' => 'geschützt', 'sealed' => 'versiegelt'];
$modeBadge = ['public' => 'badge--success', 'protected' => 'badge--muted', 'sealed' => 'badge--warning'];
$switch = ['part' => 'switch', 'typeLine' => $imageLine ?? [], 'checked' => !empty($adjustEach)];
$each   = !empty($adjustEach) ? ['adjust_each' => '1'] : [];
$tab = static fn (string $text, string $href, bool $active): string => '<a class="be-viewtabs__tab' . ($active ? ' is-active' : '') . '" href="' . e($href) . '" data-window-link'
    . ($active ? ' aria-current="page"' : '') . '>' . e($text) . '</a>';
?>
<div class="dms-pick dms-pick--slot" id="<?= e($rootDomId) ?>" data-dms-pick="<?= e($region) ?>"<?= $winAttr ?>>
    <?php if ($refusal !== null): ?>
    <p class="be-list__empty"><?= e($refusal) ?></p>
    <?php else: ?>
    <?php if ($sourceTab): ?>
    <nav class="be-viewtabs dms-pick__tabs" aria-label="Woher">
        <?= $tab('Hochladen', MediaField::url($pickUrl, $keep + $each), !$drive) ?>
        <?= $tab('Aus dem Drive', MediaField::url($pickUrl, $keep + ['view' => 'drive'] + $each), $drive) ?>
    </nav>
    <?php endif; ?>
    <section class="dms-pick__main" aria-label="<?= $drive ? 'Aus dem Drive' : 'Hochladen' ?>">
        <?php if ($drive): ?>
        <?php if ($sources === null): ?>
        <p class="be-form__hint dms-pick__note"><?= e((string) $uploadNote) ?></p>
        <?php else: ?>
        <form method="post" action="<?= e($pickUrl) ?>-copy" id="<?= e($sources['formId']) ?>">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken ?? '') ?>">
            <?php foreach ($keep as $name => $value): ?>
            <input type="hidden" name="<?= e($name) ?>" value="<?= e((string) $value) ?>">
            <?php endforeach; ?>
            <?php if ($switch['typeLine'] !== []): ?>
            <div class="be-form__grid be-form__grid--single">
                <?= $this->partial('partials/uploadImageType', $switch, MediaField::NS) ?>
            </div>
            <?php endif; ?>
        </form>
        <?= $this->partial('Documents/DriveController/_pickSource', $sources, MediaField::NS) ?>
        <?php endif; ?>
        <?php else: ?>
        <div class="dms-pick__head">
            <span class="dms-pick__title"><?php if ($folder['up'] !== []): ?><span class="dms-pick__up"><?= e(implode(' › ', $folder['up'])) ?> › </span><?php endif; ?><strong><?= e($folder['name']) ?></strong></span>
            <span class="badge <?= e($modeBadge[$folder['mode']] ?? 'badge--muted') ?>" title="Auslieferung dieses Ordners"><?= e($modeLabel[$folder['mode']] ?? $folder['mode']) ?></span>
        </div>
        <?php if ($uploadPolicy !== null): ?>
        <?php ob_start(); ?>
        <?php foreach ($keep as $name => $value): ?>
        <input type="hidden" name="<?= e($name) ?>" value="<?= e((string) $value) ?>">
        <?php endforeach; ?>
        <div class="be-form__grid be-form__grid--single">
            <?= $this->partial('partials/uploadImageType', ['part' => 'line', 'typeLine' => $imageLine, 'videoLine' => $videoLine, 'passLine' => $passLine], MediaField::NS) ?>
            <?php if ($videoNote !== null): ?>
            <p class="be-form__hint" data-dms-pick-video><?= e($videoNote) ?></p>
            <?php endif; ?>
            <?= $this->partial('partials/uploadImageType', $switch, MediaField::NS) ?>
        </div>
        <?php $uploadFields = (string) ob_get_clean(); ?>
        <?= $this->partial('partials/upload', ['policy' => $uploadPolicy, 'fields' => $uploadFields] + ($videoTransport !== null
            ? ['transport' => 'dms-chunk', 'transportConfig' => $videoTransport]
            : []), 'Z77\\Shared') ?>
        <?php elseif ($uploadNote !== null): ?>
        <p class="be-form__hint dms-pick__note"><?= e($uploadNote) ?></p>
        <?php endif; ?>
        <?= $this->partial('Documents/DriveController/_pickGrid', $grid, MediaField::NS) ?>
        <?php endif; ?>
        <?php // The choice: a tile submits it (`form=`), `media-pick.js` through the hidden button. ?>
        <form method="post" action="<?= e($pickUrl) ?>" id="<?= e($formId) ?>">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken ?? '') ?>">
            <?php foreach ($keep as $name => $value): ?>
            <input type="hidden" name="<?= e($name) ?>" value="<?= e((string) $value) ?>">
            <?php endforeach; ?>
            <button type="submit" name="doc" value="" data-dms-pick-take hidden>Auswählen</button>
        </form>
    </section>
    <?php endif; ?>
</div>

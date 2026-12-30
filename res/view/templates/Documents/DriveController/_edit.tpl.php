<?php
/**
 * DMS Drive — combined edit modal (2026-07-03, replaces the separate rename / delivery-mode /
 * ACL modals). One surface per resource: the form fields (name; folder: + `key` when editable;
 * delivery mode) post `op=save` back to the source URL; the embedded ACL section posts
 * `op=grant`/`op=revoke` and the response re-renders this whole modal in place (popup
 * re-mount), so rules are managed without closing. The lock flags are PRESENTATION — the
 * domain gates (`FolderService`/`DocumentService`, ADR-021) are authoritative.
 *
 * Layout (ADR-049 revision 2026-10-10, DMS-FORM-ACTIONS-001): ONE action row for the whole
 * modal, directly under the header — never between the fields and the ACL section. The root
 * `.dms-edit` is the popup's flex column (`_modal.scss`: `.z77-popup__body > *`), so its
 * DIRECT children must be header, action row, body — no `<form>` around them. The save form
 * therefore lives inside the body and the row's «Speichern» submits it through `form="…"`
 * (still the first submit in document order → Enter saves). The ACL forms are separate forms
 * below the fields in the same body; HTML forms cannot nest.
 *
 * Labels only (backend-screen.md §5, D7): what a field takes and why stands in the field sections
 * of `edit.help` (`data-help-key="alt"` / `"caption"` for the per-language image texts). On the
 * dialog stay the state lines (locked name, fixed key, «Effektiv aktuell», fixed mode, no rules),
 * the sealed refusal and the public warning.
 *
 * @var 'document'|'folder' $type
 * @var int     $id
 * @var string  $name
 * @var ?string $originalName   document only (uploaded file name)
 * @var ?string $ownMode        own delivery mode (null = inherit)
 * @var string  $effectiveMode  effective mode (inheritance + sealed cap applied)
 * @var bool    $sealedAbove    a sealed ancestor caps this resource
 * @var bool    $nameLocked     drive root / partition lifecycle (SUPER_USER) / system partition
 * @var bool    $modeLocked     drive root (mode fixed null)
 * @var bool    $keyEditable    folder only: SUPER_USER + human partition
 * @var ?string $key            folder only: current key
 * @var ?string $ownProfile        folder only: own image-profile assignment (null = inherit)
 * @var ?string $effectiveProfile  folder only: effective profile (inheritance applied)
 * @var list<string> $profileOptions folder only: partition's profiles without `format` ([] = hide the field)
 * @var ?\Z77\Module\Dms\Types\FolderTypeList $types folder only: the types the config gives its path (shown, not chosen)
 * @var list<array{subjectType:string, subjectId:string, rights:string}> $aces
 * @var string  $entityCsrf
 * @var bool         $isImage    document only: kind === image (shows the alt/caption fields)
 * @var list<string> $languages  document only: configured languages for the alt/caption inputs
 * @var array<string,string> $altMap      document only: current localized alt map
 * @var array<string,string> $captionMap  document only: current localized caption map
 */
$rightsList = ['read' => 'Lesen', 'write' => 'Schreiben', 'manage' => 'Verwalten'];
$modes = [
    ''          => 'Geerbt (vom übergeordneten Ordner)',
    'protected' => 'Geschützt: nur mit Login + Berechtigung',
    'public'    => 'Öffentlich: für alle abrufbar',
    'sealed'    => 'Versiegelt: verlässt nie den Tresor',
];
$own       = $ownMode ?? '';
$nameField = $type === 'folder' ? 'name' : 'display_name';
$formId    = 'dms-edit-' . $type . '-' . (int) $id;
?>
<div class="dms-edit">
    <div class="be-modal__header">
        <h2 class="be-modal__title"><?= $type === 'folder' ? 'Ordner' : 'Dokument' ?> bearbeiten: «<?= e($name) ?>»</h2>
    </div>
    <?= $this->partial('partials/modalActions', ['submit' => 'Speichern', 'submitAttrs' => ['form' => $formId]], 'Z77\\Shared') ?>
    <div class="be-modal__body">
        <form id="<?= e($formId) ?>" data-fetch-post>
            <input type="hidden" name="entity_csrf" value="<?= e($entityCsrf) ?>">
            <input type="hidden" name="op" value="save">
            <div class="be-form__grid be-form__grid--single">
                <div class="be-form__field" data-z77-field-wrapper>
                    <label><?= $type === 'folder' ? 'Ordnername' : 'Anzeigename' ?></label>
                    <?php if ($nameLocked): ?>
                    <input type="hidden" name="<?= e($nameField) ?>" value="<?= e($name) ?>">
                    <input type="text" value="<?= e($name) ?>" disabled>
                    <p class="be-form__hint">
                        Der Name ist gesperrt (System-Ordner oder Bereichs-Verwaltung, nur Super-User).
                    </p>
                    <?php else: ?>
                    <input type="text" name="<?= e($nameField) ?>" value="<?= e($name) ?>" required autocomplete="off" autofocus<?= $type === 'folder' ? ' data-help-key="name"' : '' ?>>
                    <small class="be-form__field-error" data-z77-field-error></small>
                    <?php endif; ?>
                </div>

                <?php if ($type === 'document' && $originalName !== null): ?>
                <p class="be-form__hint">
                    Originaldatei: <code><?= e($originalName) ?></code>
                </p>
                <?php endif; ?>

                <?php if ($type === 'folder' && $keyEditable): ?>
                <div class="be-form__field" data-z77-field-wrapper>
                    <label>Key</label>
                    <input type="text" name="key" value="<?= e($key ?? '') ?>" autocomplete="off"
                           pattern="[a-z0-9][a-z0-9-]*" placeholder="z.B. financial" data-help-key="key">
                    <small class="be-form__field-error" data-z77-field-error></small>
                </div>
                <?php elseif ($type === 'folder' && $key !== null): ?>
                <p class="be-form__hint">
                    Key: <code><?= e($key) ?></code> (fest, Modul-Adresse)
                </p>
                <?php endif; ?>

                <?php if (($types ?? null) !== null): ?>
                <p class="be-form__hint" data-dms-folder-types>
                    Dieser Ordner nimmt: <?= e($types->label()) ?> (Konfiguration <code><?= e($types->path) ?></code>)
                </p>
                <?php endif; ?>

                <?php if ($type === 'folder' && ($profileOptions ?? []) !== []): ?>
                <div class="be-form__field" data-z77-field-wrapper>
                    <label>Bildprofil</label>
                    <select name="profile" data-help-key="profile">
                        <option value="">Geerbt / keines<?= ($ownProfile ?? null) === null && ($effectiveProfile ?? null) !== null ? ', effektiv: ' . e($effectiveProfile) : '' ?></option>
                        <?php foreach (($profileOptions ?? []) as $p): ?>
                        <option value="<?= e($p) ?>"<?= ($ownProfile ?? null) === $p ? ' selected' : '' ?>><?= e($p) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($type === 'document' && ($isImage ?? false) && ($languages ?? [])): ?>
            <hr class="be-form__divider">
            <p class="be-form__section">Bildtexte</p>
            <div class="be-form__grid be-form__grid--single">
                <?php foreach (($languages ?? []) as $lang): ?>
                <div class="be-form__field" data-z77-field-wrapper>
                    <label>Alt-Text <?= e(strtoupper($lang)) ?></label>
                    <input type="text" name="alt_<?= e($lang) ?>" value="<?= e($altMap[$lang] ?? '') ?>" autocomplete="off" data-help-key="alt">
                </div>
                <div class="be-form__field" data-z77-field-wrapper>
                    <label>Bildunterschrift <?= e(strtoupper($lang)) ?></label>
                    <input type="text" name="caption_<?= e($lang) ?>" value="<?= e($captionMap[$lang] ?? '') ?>" autocomplete="off" data-help-key="caption">
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if (!$modeLocked): ?>
            <hr class="be-form__divider">
            <p class="be-form__section">Auslieferungs-Modus</p>
            <p class="be-form__hint">Effektiv aktuell: <?= e($effectiveMode) ?></p>
            <?php if ($sealedAbove): ?>
            <div class="be-modal__alert be-modal__alert--error">
                Ein übergeordneter Ordner ist <strong>versiegelt</strong>. Offenere Modi sind gesperrt.
            </div>
            <?php endif; ?>
            <div class="be-form__stack">
                <?php foreach ($modes as $val => $label):
                    $disabled = $sealedAbove && ($val === 'protected' || $val === 'public'); ?>
                <label class="be-choice be-choice--filled">
                    <input type="radio" class="be-choice__input" name="mode" value="<?= e($val) ?>"<?= $own === $val ? ' checked' : '' ?><?= $disabled ? ' disabled' : '' ?>>
                    <span class="be-choice__label"><?= e($label) ?></span>
                </label>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <p class="be-form__hint">
                Auslieferungs-Modus: fest (Vererbungs-Standard des Drive-Root).
            </p>
            <?php endif; ?>
        </form>

        <hr class="be-form__divider">
        <p class="be-form__section">Zugriffsrechte</p>
        <?php /* The rules gate the Drive in EVERY mode (AclService ignores deliveryMode); «public» only opens
           the delivery under /media — said so (owner 2026-11-15, DMS-ACL-HINT-001). */ ?>
        <?php if ($effectiveMode === 'public'): ?>
        <div class="be-modal__alert">
            Über /media/… kann jeder die Dateien abrufen. In der Ablage gelten trotzdem diese Regeln.
            Super-User/Besitzer haben immer Zugriff.
        </div>
        <?php endif; ?>

        <?php /* Per-rule «Entfernen» stays row-bound: it acts on that one rule (ADR-033). */ ?>
        <div class="be-modal__rows dms-acl__list">
            <?php if ($aces === []): ?>
            <p class="be-form__hint">Noch keine Regeln.</p>
            <?php else: foreach ($aces as $a): ?>
            <div class="be-modal__row dms-acl__row">
                <span class="be-modal__row-main"><?= $a['subjectType'] === 'role' ? 'Rolle' : 'Benutzer' ?>:
                    <strong><?= e($a['subjectId']) ?></strong>, <?= e($rightsList[$a['rights']] ?? $a['rights']) ?></span>
                <form data-fetch-post>
                    <input type="hidden" name="entity_csrf" value="<?= e($entityCsrf) ?>">
                    <input type="hidden" name="op"           value="revoke">
                    <input type="hidden" name="subject_type" value="<?= e($a['subjectType']) ?>">
                    <input type="hidden" name="subject"      value="<?= e($a['subjectId']) ?>">
                    <button type="submit" class="be-btn be-btn--danger">Entfernen</button>
                </form>
            </div>
            <?php endforeach; endif; ?>
        </div>

        <?php /* «Recht hinzufügen» as a one-line capture: the fields and their button in ONE
                 row, like a list's add line — the button belongs to these three fields, not to
                 the modal, so it is not in the action row above. */ ?>
        <form class="dms-acl__grant" data-fetch-post>
            <input type="hidden" name="entity_csrf" value="<?= e($entityCsrf) ?>">
            <input type="hidden" name="op"           value="grant">
            <div class="be-form__row" style="--be-form-cols: auto minmax(8rem, 1fr) auto auto">
                <select class="be-input" name="subject_type" aria-label="Art">
                    <option value="role">Rolle</option>
                    <option value="user">Benutzer-ID</option>
                </select>
                <input class="be-input" type="text" name="subject" placeholder="member / visitor oder Benutzer-ID" aria-label="Rolle oder Benutzer-ID" required>
                <select class="be-input" name="rights" aria-label="Recht">
                    <?php foreach ($rightsList as $val => $label): ?>
                    <option value="<?= e($val) ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="be-btn be-btn--primary">Recht hinzufügen</button>
            </div>
        </form>
    </div>
</div>

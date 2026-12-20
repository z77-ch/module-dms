<?php
/**
 * The TARGET FOLDER of a Drive dialog as a form field — the shared tree picker with `name`
 * (`Z77\Shared` `partials/treePicker`): the field with the chosen folder's path, a search over all
 * levels, one level at a time; without JavaScript the partial's `<select>` with every folder named
 * by its path. Shared (Rule 9) by upload, move, bulk move and folder move (owner 2026-12-20; it
 * replaced four flat, indented `<select>`s).
 *
 * WHICH folders can be chosen is the controller's `DriveControllerTrait::folderOptions()` — the set
 * the selects offered before; the server judges the posted id again (Rule 7). Rendered after the
 * form's `<label for="$selectId">`, posting `folder_id`.
 *
 * @var string $selectId   the select's id — the `<label for>` points at it
 * @var list<array{id:int, parent:?int, name:string}> $nodes  `folderOptions()`, in tree order
 * @var int|null $selected the preselected folder; one that is not offered falls back to «none», or —
 *                         for a required target — to the first folder, as the select did
 * @var string|null $noneLabel  what «no folder» reads («Wurzelbereich», posts `0`); left out = a
 *                         folder is required
 */
$noneLabel = $noneLabel ?? null;
$required  = $noneLabel === null;
$selected  = in_array($selected ?? null, array_column($nodes, 'id'), true) ? $selected : ($required ? ($nodes[0]['id'] ?? null) : null);
?>
<?= $this->partial('partials/treePicker', [
    'id'         => $selectId . '-picker',
    'name'       => 'folder_id',
    'selectId'   => $selectId,
    'label'      => 'Zielordner',
    'allLabel'   => $noneLabel ?? '– Ordner wählen –',
    'emptyValue' => $required ? '' : '0',
    'required'   => $required,
    'nodes'      => $nodes,
    'value'      => $selected,
    'labels'     => [
        'search' => 'Ordner suchen …',
        'top'    => 'Alle Ordner',
        'allIn'  => 'In «%s»',
        'open'   => 'Unterordner öffnen',
        'none'   => 'Kein Ordner gefunden.',
        'level'  => '%d Ordner',
        'clear'  => $noneLabel ?? '',
    ],
], 'Z77\\Shared') ?>

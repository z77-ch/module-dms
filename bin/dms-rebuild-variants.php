<?php

/**
 * Recompute the image variants of the documents already in the DMS — a thin wrapper around
 * {@see \Z77\Module\Dms\Services\VariantRebuild} (documents.md DMS-VARIANT-QUALITY-001). Use it
 * after `dmsConfig['imageVariantQuality']`, a profile's sizes or `q`, a folder's types
 * (`folderTypesConfig`) or its profile changed, once after the update that made JPEG variants progressive, and once after the update
 * that delivers public image originals without metadata (ADR-016 addendum 2026-12-26): it turns
 * the variants of photos whose EXIF Orientation is not 1, corrects their stored dimensions, and
 * removes a static copy of a public original that still carries the original's metadata.
 *
 * Run from the PROJECT root (the installation whose data/ holds the documents):
 *
 *   php vendor/z77/module-dms/bin/dms-rebuild-variants.php              trial run, writes nothing
 *   php vendor/z77/module-dms/bin/dms-rebuild-variants.php --apply      write the changed variants
 *   php vendor/z77/module-dms/bin/dms-rebuild-variants.php --id=42      one document only
 *   php vendor/z77/module-dms/bin/dms-rebuild-variants.php --reencode   image types: recompute even when the record matches
 *
 * Originals, addresses and access stay as they are. A second `--apply` changes nothing.
 * A row ending in «original copy: stale» names a static copy under public/media that the
 * trial run would remove; «removed» that `--apply` did. Only that file goes, nothing else.
 *
 * Image types (DMS-IMAGE-OUT-001): a picture computed by an image type (a profile with `format`) is
 * decided by its stored record (sizes, format, quality, sharpening, engine name, pipeline), so an
 * engine version update rewrites nothing; `--reencode` forces it. The row names the reason. A
 * `collision` row names two pictures of one folder on the same address: neither is touched until
 * one is renamed.
 *
 * Kept stock (CONTENT-AREA-FOLDER-001): a picture a project's script took over as it was is reported as
 * `kept` and never recomputed, also not with `--reencode` or named by `--id`. It is computed when a
 * person chooses it in the picker or applies «Bild anpassen».
 *
 * Folder types (DMS-FOLDER-KEY-001): the trial run also lists the folders whose stored profile
 * names a type that `folderTypesConfig.inc.php` does not give them, with the line to write there. Check
 * that list BEFORE `--apply`: without the line their pictures are computed as in a folder without a
 * type. `--apply` also records which older pictures show transparency.
 *
 * Exit codes: 0 = ran (also when nothing changed), 1 = it could not run or a document failed.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "dms-rebuild-variants: CLI only.\n");
    exit(1);
}

$projectRoot = str_replace('\\', '/', (string) getcwd());
if (!is_file($projectRoot . '/vendor/autoload.php')) {
    fwrite(STDERR, "Run from the project root (vendor/autoload.php not found under {$projectRoot})\n");
    exit(1);
}

define('ABS_BASE_PATH', $projectRoot);
require $projectRoot . '/vendor/autoload.php';

use Z77\Core\Bootstrap;
use Z77\Module\Dms\Services\SaveService;
use Z77\Module\Dms\Services\VariantRebuild;

$apply    = false;
$onlyId   = null;
$reencode = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $apply = true;
    } elseif ($arg === '--reencode') {
        $reencode = true;
    } elseif (preg_match('/^--id=(\d+)$/', $arg, $m)) {
        $onlyId = (int) $m[1];
    } else {
        fwrite(STDERR, "dms-rebuild-variants: unknown argument '{$arg}' (known: --apply, --id=N, --reencode).\n");
        exit(1);
    }
}

try {
    (new Bootstrap())->pullUpServices();
    $rebuild = VariantRebuild::create();
    $orphans = $apply ? [] : $rebuild->storedTypeNames();
    $rows    = $rebuild->run($apply, $onlyId, $reencode);
} catch (\Throwable $e) {
    fwrite(STDERR, 'dms-rebuild-variants: FAILED — ' . $e->getMessage() . "\n");
    exit(1);
}

$kb     = static fn (int $bytes): string => number_format($bytes / 1024, 0, '.', "'") . ' KB';
$counts = [];
$copies = 0;
$marked = 0;
$before = 0;
$after  = 0;
foreach ($rows as $row) {
    $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
    $line = sprintf('%6d  %-11s %s', $row['id'], $row['status'], $row['name']);
    if ($row['status'] === SaveService::REBUILD_CHANGED && $row['after'] !== []) {
        // An image type's trial run computes nothing: no sizes to compare, the reason says why.
        $before += array_sum($row['before']);
        $after  += array_sum($row['after']);
        $line   .= '  ' . $kb(array_sum($row['before'])) . ' -> ' . $kb(array_sum($row['after']));
    } elseif ($row['error'] !== '') {
        $line .= '  ' . $row['error'];
    }
    if (($row['reason'] ?? '') !== '') {
        $line .= '  (' . $row['reason'] . ')';
    }
    if (($row['orientation'] ?? 1) !== 1) {
        $line .= '  (orientation ' . $row['orientation'] . ')';
    }
    if (($row['copy'] ?? '') !== '') {
        $copies++;
        $line .= '  original copy: ' . $row['copy'];
    }
    $marked += (int) $row['transparency'];
    echo $line . "\n";
}

$parts = [];
foreach ($counts as $status => $n) {
    $parts[] = "{$n} {$status}";
}
echo 'dms-rebuild-variants: ' . count($rows) . ' image document(s)' . ($parts !== [] ? ' — ' . implode(', ', $parts) : '') . "\n";
if ($before > 0 || $after > 0) {
    echo '  variants of the changed documents: ' . $kb($before) . ' -> ' . $kb($after) . "\n";
}
if ($copies > 0) {
    echo '  static copies of public originals not delivered as they are now: ' . $copies . ($apply ? ' removed' : '') . "\n";
}
if ($marked > 0) {
    echo '  transparency recorded: ' . $marked . "\n";
}
if ($orphans !== []) {
    echo "  folders whose stored profile names a type that folderTypesConfig.inc.php does not give them:\n";
    foreach ($orphans as $folder) {
        echo "    folder {$folder['id']} «{$folder['name']}»: {$folder['line']}\n";
    }
}
echo $apply
    ? "  written.\n"
    : "  TRIAL RUN, nothing written. Add --apply to write the changed variants.\n";

exit(isset($counts[VariantRebuild::FAILED]) ? 1 : 0);

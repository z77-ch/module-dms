<?php

/**
 * Recompute the image variants of the documents already in the DMS — a thin wrapper around
 * {@see \Z77\Module\Dms\Services\VariantRebuild} (documents.md DMS-VARIANT-QUALITY-001). Use it
 * after `dmsConfig['imageVariantQuality']`, a profile's sizes or `q`, or a folder's profile
 * changed, and once after the update that made JPEG variants progressive.
 *
 * Run from the PROJECT root (the installation whose data/ holds the documents):
 *
 *   php vendor/z77/module-dms/bin/dms-rebuild-variants.php              trial run, writes nothing
 *   php vendor/z77/module-dms/bin/dms-rebuild-variants.php --apply      write the changed variants
 *   php vendor/z77/module-dms/bin/dms-rebuild-variants.php --id=42      one document only
 *
 * Originals, addresses and access stay as they are. A second `--apply` changes nothing.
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

$apply  = false;
$onlyId = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $apply = true;
    } elseif (preg_match('/^--id=(\d+)$/', $arg, $m)) {
        $onlyId = (int) $m[1];
    } else {
        fwrite(STDERR, "dms-rebuild-variants: unknown argument '{$arg}' (known: --apply, --id=N).\n");
        exit(1);
    }
}

try {
    (new Bootstrap())->pullUpServices();
    $rows = VariantRebuild::create()->run($apply, $onlyId);
} catch (\Throwable $e) {
    fwrite(STDERR, 'dms-rebuild-variants: FAILED — ' . $e->getMessage() . "\n");
    exit(1);
}

$kb     = static fn (int $bytes): string => number_format($bytes / 1024, 0, '.', "'") . ' KB';
$counts = [];
$before = 0;
$after  = 0;
foreach ($rows as $row) {
    $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
    $line = sprintf('%6d  %-11s %s', $row['id'], $row['status'], $row['name']);
    if ($row['status'] === SaveService::REBUILD_CHANGED) {
        $before += array_sum($row['before']);
        $after  += array_sum($row['after']);
        $line   .= '  ' . $kb(array_sum($row['before'])) . ' -> ' . $kb(array_sum($row['after']));
    } elseif ($row['error'] !== '') {
        $line .= '  ' . $row['error'];
    }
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
echo $apply
    ? "  written.\n"
    : "  TRIAL RUN, nothing written. Add --apply to write the changed variants.\n";

exit(isset($counts[VariantRebuild::FAILED]) ? 1 : 0);

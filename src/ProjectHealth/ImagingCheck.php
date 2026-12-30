<?php

namespace Z77\Module\Dms\ProjectHealth;

use Z77\Imaging\Engines;
use Z77\Module\Dms\Images\ImageProfileRegistry;
use Z77\Module\Dms\Types\FolderRules;
use Z77\Module\Dms\Videos\VideoTypeRegistry;
use Z77\Shared\Dashboard\Severity;
use Z77\Shared\ProjectHealth\CheckCategory;
use Z77\Shared\ProjectHealth\ProjectCheck;

/**
 * Health check `dms.imaging` (image-tool bauplan §12, DMS-IMAGE-OUT-001): asks only while the
 * installation defines at least one image type (a profile with `format`) — (c) also with video types
 * only — and is open when
 *
 *   (a) neither vips nor Imagick converts colour profiles here — GD computes the image types and
 *       writes the colours of a wide-gamut or CMYK photo unconverted (the document's mark
 *       «Farben nicht umgerechnet»);
 *   (b) `max_execution_time` is set and below 300 s — one image type computation of a large
 *       camera file runs in the upload request (§8, a host prerequisite; the web server's own
 *       timeout cannot be read from PHP and stays in the setup docs);
 *   (c) a folder's stored profile names a type that `folderTypesConfig` does not give it: such a
 *       name types no upload (DMS-FOLDER-KEY-001). Named with the line to write into the config.
 *
 * Reads the profile config, the folder tree, `ini_get()` and the package's engine detection only (PHP functions
 * and extensions, no `exec`, no image opened) — cheap, as {@see ProjectCheck} demands. A dashboard
 * line, no page (bauplan decision 9).
 */
final class ImagingCheck implements ProjectCheck
{
    /** Kept by {@see isOpen()} for {@see label()}. @var list<string> */
    private array $findings = [];

    /** @param (\Closure(): list<array{id: int, name: string, type: string, line: string}>)|null $storedTypeNames null = {@see FolderRules::storedTypeNames()} */
    public function __construct(private ?\Closure $storedTypeNames = null)
    {
    }

    public function id(): string
    {
        return 'dms.imaging';
    }

    public function category(): CheckCategory
    {
        return CheckCategory::Health;
    }

    public function order(): int
    {
        return 0;
    }

    public function target(): array
    {
        return ['backend', 'documents', 'drive', 'list'];
    }

    public function severity(): Severity
    {
        return Severity::Todo;
    }

    public function label(): string
    {
        return implode(' · ', $this->findings);
    }

    public function isOpen(): bool
    {
        $this->findings = [];
        $images = ImageProfileRegistry::fromConfig();
        if ($images->hasImageType() || VideoTypeRegistry::fromConfig($images)->hasVideoType()) {
            $folders = $this->storedTypeNames !== null ? ($this->storedTypeNames)() : FolderRules::create()->storedTypeNames();
            foreach ($folders as $folder) {
                $this->findings[] = "Ordner «{$folder['name']}»: Typ «{$folder['type']}» gehört in folderTypesConfig.inc.php ({$folder['line']})";
            }
        }
        if (!$images->hasImageType()) {
            return $this->findings !== [];
        }
        if (!self::colourEngineAvailable()) {
            $this->findings[] = 'Bilder: Farben werden nicht umgerechnet (kein vips/Imagick)';
        }
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && $limit < 300) {
            $this->findings[] = 'Bilder: max_execution_time ' . $limit . ' s, nötig sind 300 s';
        }

        return $this->findings !== [];
    }

    /** vips or Imagick present AND converting colour profiles — the engines the package prefers to GD. */
    private static function colourEngineAvailable(): bool
    {
        foreach (Engines::all() as $engine) {
            if ($engine->name() !== 'gd' && $engine->available() && $engine->convertsColours()) {
                return true;
            }
        }

        return false;
    }
}

<?php

namespace Z77\Module\Dms\ProjectHealth;

use Z77\Module\Dms\Content\ContentAreas;
use Z77\Shared\Content\BlockRegistry;
use Z77\Shared\Content\ContentExtensions;
use Z77\Shared\Dashboard\Severity;
use Z77\Shared\ProjectHealth\CheckCategory;
use Z77\Shared\ProjectHealth\ProjectCheck;

/**
 * Health check `dms.content-areas` (CONTENT-AREA-FOLDER-001): open while a content blueprint has a slot
 * with a `document` field whose page slug or slot key cannot name a folder ({@see ContentAreas}) — the
 * picker of that slot opens nothing until the developer renames it. Reads the module configs and the
 * block schemas only. A dashboard line, no page.
 */
final class ContentAreasCheck implements ProjectCheck
{
    /** Kept by {@see isOpen()} for {@see label()}. @var list<string> */
    private array $findings = [];

    public function id(): string
    {
        return 'dms.content-areas';
    }

    public function category(): CheckCategory
    {
        return CheckCategory::Health;
    }

    public function order(): int
    {
        return 1;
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
        return 'Kein Ordnername (a–z, 0–9 und -): ' . implode(' · ', $this->findings);
    }

    public function isOpen(): bool
    {
        $this->findings = [];
        $blocks = null;
        foreach (ContentExtensions::assemble()->blueprints() as $slug => $blueprint) {
            $page = ContentAreas::isFolderName((string) $slug);
            foreach ($blueprint->slots() as $slot) {
                if ($page && ContentAreas::isFolderName($slot['key'])) {
                    continue;
                }
                $blocks ??= BlockRegistry::assemble();
                if (self::holdsDocument($blocks->schema($slot['type']) ?? [])) {
                    $this->findings[] = "Seite «{$slug}», Bereich «{$slot['key']}»";
                }
            }
        }

        return $this->findings !== [];
    }

    /** @param list<array<string, mixed>> $fields */
    private static function holdsDocument(array $fields): bool
    {
        foreach ($fields as $field) {
            $item = $field['item'] ?? null;
            if (($field['kind'] ?? '') === 'document' || $item === 'document' || (is_array($item) && self::holdsDocument($item))) {
                return true;
            }
        }

        return false;
    }
}

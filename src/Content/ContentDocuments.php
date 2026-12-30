<?php

namespace Z77\Module\Dms\Content;

use Z77\Module\Dms\Ui\MediaField;
use Z77\Shared\Content\DocumentReferences;

/**
 * The DMS behind the content editor's `document` fields (media-picker bauplan P2b), declared in
 * `dmsConfig['contentDocuments']` and folded in by `ContentExtensions::assemble()`.
 *
 *   - {@see refusal()}: the server's check of a document id that is new in its area on save — it must
 *     lie in the folder of that area ({@see ContentAreas}, CONTENT-AREA-FOLDER-001) and name a
 *     live document the session may read, of the field's `accept` kind, and (unless the
 *     descriptor says `public => false`) one `/media` delivers openly: a content page is
 *     public, a protected image would silently show nothing there. The picker's rule
 *     ({@see MediaField::refusal()}), asked again — the picker is the convenience, this is the gate.
 *   - {@see pickerRoot()}: the partition of content images — the module key {@see MODULE_KEY}
 *     through {@see ContentAreas::partition()}, so a project points it at another partition
 *     with the ONE existing mechanism, `dmsConfig['moduleFolders']` (`'content' => 'web'`).
 *     A partition this call CREATES is set up there; an existing one stays as people have set
 *     it — never switched implicitly (bauplan decision 4).
 */
final class ContentDocuments implements DocumentReferences
{
    /** The module key of content images in the DMS (a code constant, S2) — remappable via `moduleFolders`. */
    public const MODULE_KEY = 'content';

    private ?string $root = null;

    private ?ContentAreas $areas = null;

    public function refusal(int $id, array $field): ?string
    {
        $area = $field['area'] ?? null;
        if (!is_array($area)) {
            return MediaField::refusal($id, $field);
        }
        try {
            // Find-only: a save makes no folder. Where nobody has stored anything nothing can lie (0).
            $folder = ($this->areas ??= ContentAreas::create())->find((string) ($area['slug'] ?? ''), $area['slot'] ?? null);
        } catch (AreaRefused $e) {
            return 'Nr. ' . $id . ' kann hier nicht stehen. ' . $e->getMessage();
        }

        // Whether a document follows the folder's list is `MediaField::typeRefusal()`'s to say, for the
        // picker's choice and for this save alike.
        return MediaField::refusal($id, ['slot' => (int) $folder?->getId()] + $field);
    }

    public function pickerRoot(): string
    {
        if ($this->root === null) {
            $this->root = (string) ContentAreas::create()->partition()->root()->getId();
        }

        return $this->root;
    }
}

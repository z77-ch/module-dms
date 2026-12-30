<?php

namespace Z77\Module\Dms\Images;

use Z77\Module\Dms\Entities\Document;

/**
 * The marks of an image-type document in the Drive (DMS-IMAGE-OUT-001, image-tool-bauplan §7) —
 * DERIVED on display from the document and what its folder says now, never stored: a
 * recompute that fixes the cause makes the mark go.
 *
 *  - «Ausschnitt automatisch» — the normal upload cropped a differing aspect from the centre
 *    (`image.cropAuto`);
 *  - «Farben nicht umgerechnet» — GD computed a picture whose profile is not sRGB
 *    (`image.colour` false, only then — §15 Q5);
 *  - «Kleiner als Bildtyp» — a variant narrower than its configured size (the source or the crop
 *    is smaller; never enlarged, §15 Q1);
 *  - «Typ passt nicht zum Ordner» — the document's type is not in its folder's list any more, or
 *    not yet computed (moved, restored, the config changed — §15 Q3, folder-key-bauplan §3.3);
 *  - «Fassungen fehlen» — a configured size of the type has no row (the computation failed, was
 *    busy, or waits for the person's adjustment).
 *
 * Beside them one that is stored: «Alter Stand» — kept stock ({@see Document::isKept()}): the picture
 * has the sizes it was taken over with, whatever the folder says. It stands alone; the others compare
 * with a type this picture was never computed for.
 *
 * A document without an `image` record carries a mark only when it is an eligible picture in an
 * folder that gives it an image type it does not record yet (a recompute after a move did not run).
 */
final class ImageMarks
{
    public const KEPT         = 'kept';
    public const AUTO_CROP    = 'auto-crop';
    public const COLOUR       = 'colour';
    public const SMALLER      = 'smaller';
    public const TYPE_CHANGED = 'type-changed';
    public const MISSING      = 'missing';

    /** The German texts of the Drive (literals, as the Drive's other texts). */
    public const LABELS = [
        self::KEPT         => 'Alter Stand',
        self::AUTO_CROP    => 'Ausschnitt automatisch',
        self::COLOUR       => 'Farben nicht umgerechnet',
        self::SMALLER      => 'Kleiner als Bildtyp',
        self::TYPE_CHANGED => 'Typ passt nicht zum Ordner',
        self::MISSING      => 'Fassungen fehlen',
    ];

    /**
     * @param ImageProfile|null $effective the profile the folder gives this document now
     *                                     ({@see \Z77\Module\Dms\Types\FolderRule::imageProfileFor()})
     * @return array<string, string> mark => label, in the order of {@see LABELS}
     */
    public static function of(Document $doc, ?ImageProfile $effective): array
    {
        if ($doc->getKind() !== DocumentKind::Image->value || $doc->isDeleted()) {
            return [];
        }
        if ($doc->isKept()) {
            return self::labels([self::KEPT]);
        }
        $image  = $doc->getImage();
        $isType = $effective?->isImageType() ?? false;
        $moved  = $doc->getProfile() !== $effective?->name;

        if ($image === []) {
            $eligible = ImageTypeRenderer::isEligibleMime($doc->getMimeType()) && !$doc->showOriginal();

            return $isType && $eligible && $moved ? self::labels([self::TYPE_CHANGED]) : [];
        }
        if ($moved) {
            return self::labels([self::TYPE_CHANGED]);
        }
        if (!$isType) {
            return []; // the folder lost its list and the rebuild made legacy variants
        }

        $marks    = [];
        $variants = $doc->getVariants();
        if (($image['cropAuto'] ?? false) === true) {
            $marks[] = self::AUTO_CROP;
        }
        if (($image['colour'] ?? null) === false) {
            $marks[] = self::COLOUR;
        }
        $missing = false;
        $smaller = false;
        foreach ($effective->variants as $name => $spec) {
            $row = $variants[$name] ?? null;
            if (!is_array($row) || ($row['ext'] ?? null) === null) {
                $missing = true;
                continue;
            }
            if ((int) ($row['w'] ?? 0) < $spec->width) {
                $smaller = true;
            }
        }
        if ($smaller) {
            $marks[] = self::SMALLER;
        }
        if ($missing) {
            $marks[] = self::MISSING;
        }

        return self::labels($marks);
    }

    /** @param list<string> $marks @return array<string, string> */
    private static function labels(array $marks): array
    {
        return array_intersect_key(self::LABELS, array_flip($marks));
    }
}

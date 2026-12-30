<?php

namespace Z77\Module\Dms\Services;

use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Images\DocumentKind;

/**
 * Recomputes the image variants of documents that are already stored, without a new upload
 * (DMS-VARIANT-QUALITY-001): after the quality, a profile's sizes, a folder's list of types or
 * its profile changed, or to bring variants from before the progressive JPEG up to date. The pass
 * behind `bin/dms-rebuild-variants.php`.
 *
 * Per document it is {@see SaveService::rebuildVariants}: compared by bytes, so a second
 * pass changes nothing. This class adds what the save path does not know — which documents
 * there are, and that a public document's static copies under `public/media` must go before
 * its bytes change (they refill on the next hit). The public address stays; the `?v=` token
 * of a changed variant moves with its bytes ({@see DocumentService::publicUrl}).
 *
 * Since the public copies of image originals (ADR-016 addendum 2026-12-26) the pass also
 * turns the variants of images whose EXIF Orientation is not 1 and corrects their stored
 * dimensions, and it removes a static copy of a public ORIGINAL that is not the public copy
 * (written before, with the original's metadata) — that one file per document, compared by
 * bytes, never a directory ({@see DocumentService::staleOriginalCopy()}).
 *
 * Image types (DMS-IMAGE-OUT-001): a picture an image type computes is decided by its record;
 * `$reencode` forces the computation, `reason` says why a row changes, and a picture whose
 * address collides with another of its folder is reported ({@see SaveService::REBUILD_COLLISION})
 * and left untouched — not a failure. A picture in a folder that lists video types only is skipped.
 *
 * Kept stock ({@see Document::isKept()}) is reported as {@see SaveService::REBUILD_KEPT} and its variants
 * are never touched, also not with `$reencode` or named by `$onlyId`: a person chooses or adjusts it.
 *
 * With `$apply` the pass also fills {@see Document::$transparent} of pictures stored before it
 * existed (DMS-FOLDER-KEY-001), read from the original.
 *
 * Not a DI singleton (placement decision B): built once via {@see create()}.
 */
final class VariantRebuild
{
    /** The pass could not finish this document; the message is in the row, the others go on. */
    public const FAILED = 'failed';

    /** `copy` of a row: a static copy of the original that is not the public copy — found (trial run) or removed. */
    public const COPY_STALE   = 'stale';
    public const COPY_REMOVED = 'removed';

    public function __construct(
        private DocumentService $documents,
        private SaveService $saves,
    ) {}

    public static function create(): self
    {
        return new self(DocumentService::create(), SaveService::create());
    }

    /**
     * Folders whose stored profile names a type the config no longer gives them — listed, never
     * rewritten ({@see \Z77\Module\Dms\Types\FolderRules::storedTypeNames()}).
     *
     * @return list<array{id: int, name: string, type: string, line: string}>
     */
    public function storedTypeNames(): array
    {
        return $this->saves->folderRules()->storedTypeNames();
    }

    /**
     * One row per live image document, in id order. `$apply` false = the trial run: every
     * row says what WOULD change, nothing is written. `$onlyId` limits the pass to one
     * document (an unknown, deleted or non-image id yields no row).
     *
     * `copy` names a static copy of the original under `public/media` that is not what public
     * delivery hands out now: {@see COPY_STALE} in the trial run, {@see COPY_REMOVED} with
     * `$apply`, '' when there is none. `$reencode` recomputes the image-type variants even when
     * their record matches (an engine update the owner wants to see); `reason` names why. `transparency` = recorded now.
     *
     * @return list<array{id: int, name: string, status: string, before: array<string, int>, after: array<string, int>, orientation: int, copy: string, error: string, reason: string, transparency: bool}>
     */
    public function run(bool $apply, ?int $onlyId = null, bool $reencode = false): array
    {
        $docs = $onlyId !== null ? array_filter([$this->documents->get($onlyId)]) : $this->documents->listAll();
        usort($docs, static fn (Document $a, Document $b): int => (int) $a->getId() <=> (int) $b->getId());

        $rows = [];
        foreach ($docs as $doc) {
            if (!(DocumentKind::tryFrom($doc->getKind())?->hasImageVariants() ?? false)) {
                continue;
            }
            $row = ['id' => (int) $doc->getId(), 'name' => $doc->getOriginalName(), 'status' => self::FAILED, 'before' => [], 'after' => [], 'orientation' => 1, 'copy' => '', 'error' => '', 'reason' => '', 'transparency' => false];
            try {
                $row = $this->saves->rebuildVariants(
                    $doc,
                    $apply,
                    fn (Document $d) => $this->documents->invalidateMaterialized($d),
                    $reencode,
                ) + $row;
                if ($this->documents->staleOriginalCopy($doc, $apply)) {
                    $row['copy'] = $apply ? self::COPY_REMOVED : self::COPY_STALE;
                }
                $row['transparency'] = $apply && $this->saves->recordTransparency($doc);
            } catch (\Throwable $e) {
                $row['status'] = self::FAILED;
                $row['error']  = $e->getMessage();
            }
            $rows[] = $row;
        }

        return $rows;
    }
}

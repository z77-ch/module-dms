<?php

namespace Z77\Module\Dms\Services;

use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Images\DocumentKind;

/**
 * Recomputes the image variants of documents that are already stored, without a new upload
 * (DMS-VARIANT-QUALITY-001): after the quality, a profile's sizes or a folder's profile
 * changed, or to bring variants from before the progressive JPEG up to date. The pass
 * behind `bin/dms-rebuild-variants.php`.
 *
 * Per document it is {@see SaveService::rebuildVariants}: compared by bytes, so a second
 * pass changes nothing. This class adds what the save path does not know — which documents
 * there are, and that a public document's static copies under `public/media` must go before
 * its bytes change (they refill on the next hit). The public address stays; the `?v=` token
 * of a changed variant moves with its bytes ({@see DocumentService::publicUrl}).
 *
 * Not a DI singleton (placement decision B): built once via {@see create()}.
 */
final class VariantRebuild
{
    /** The pass could not finish this document; the message is in the row, the others go on. */
    public const FAILED = 'failed';

    public function __construct(
        private DocumentService $documents,
        private SaveService $saves,
    ) {}

    public static function create(): self
    {
        return new self(DocumentService::create(), SaveService::create());
    }

    /**
     * One row per live image document, in id order. `$apply` false = the trial run: every
     * row says what WOULD change, nothing is written. `$onlyId` limits the pass to one
     * document (an unknown, deleted or non-image id yields no row).
     *
     * @return list<array{id: int, name: string, status: string, before: array<string, int>, after: array<string, int>, error: string}>
     */
    public function run(bool $apply, ?int $onlyId = null): array
    {
        $docs = $onlyId !== null ? array_filter([$this->documents->get($onlyId)]) : $this->documents->listAll();
        usort($docs, static fn (Document $a, Document $b): int => (int) $a->getId() <=> (int) $b->getId());

        $rows = [];
        foreach ($docs as $doc) {
            if (!(DocumentKind::tryFrom($doc->getKind())?->hasImageVariants() ?? false)) {
                continue;
            }
            $row = ['id' => (int) $doc->getId(), 'name' => $doc->getOriginalName(), 'status' => self::FAILED, 'before' => [], 'after' => [], 'error' => ''];
            try {
                $row = $this->saves->rebuildVariants(
                    $doc,
                    $apply,
                    fn (Document $d) => $this->documents->invalidateMaterialized($d),
                ) + $row;
            } catch (\Throwable $e) {
                $row['error'] = $e->getMessage();
            }
            $rows[] = $row;
        }

        return $rows;
    }
}

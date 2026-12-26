<?php

namespace Z77\Module\Dms\Services;

use Z77\Core\DI;
use Z77\Module\Dms\Blob\BlobStorage;
use Z77\Module\Dms\Blob\LocalBlobStorage;
use Z77\Persistence\Resolver\UnifiedEntityManager;
use Z77\Module\Dms\Images\GdImageProcessor;
use Z77\Module\Dms\Images\ImageProcessor;
use Z77\Module\Dms\Images\ImageProfileRegistry;
use Z77\Module\Dms\Images\Metadata\ExifOrientation;
use Z77\Module\Dms\Images\UploadTypes;
use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\ValueObjects\ActivityEvent;
use Z77\Shared\Libraries\Convention\Naming;
use Z77\Shared\ValueObjects\UploadedFile;

/**
 * Source-independent persistence of a new document (Phase 3): validated bytes + meta →
 * `BlobStorage` (the bytes) + a `Document` record (the metadata). Serves both the HTTP
 * upload path (via `UploadService`) and module-generated files (`saveGenerated()`).
 *
 * **Two-phase save** — the blob key is the document `id`, and the `id` is only assigned
 * on flush (collection mode). So the record is persisted first to obtain the `id`, then
 * the original (and any image derivatives) are written under that `id`, then the record
 * is persisted again with the resulting `variants` map. Uploads are infrequent, so the
 * second flush is a non-issue.
 *
 * **Orientation** (ADR-016 addendum 2026-12-26): a camera may store a portrait photo landscape
 * and say so in the EXIF Orientation tag. Once the original is in the store, the tag is read
 * ({@see orientationOf()}); the variants are cut from the turned pixels and the document's
 * `width`/`height` are the DISPLAY dimensions (swapped for Orientation 5 to 8), so variants,
 * document and the public copy of the original agree (`MediaBlockRenderer`'s proportion check).
 * The stored original itself is never changed.
 *
 * Not a DI singleton (placement decision B): the consumer builds it once via
 * {@see create()}; the constructor stays explicit for isolated testing.
 */
final class SaveService
{
    public function __construct(
        private BlobStorage $blob,
        private UnifiedEntityManager $em,
        private ImageProfileRegistry $profiles,
        private ImageProcessor $imageProcessor,
        private UploadTypes $types = new UploadTypes(),
    ) {}

    public static function create(): self
    {
        return new self(
            new LocalBlobStorage(),
            DI::getUnifiedEntityManager(),
            ImageProfileRegistry::fromConfig(),
            GdImageProcessor::fromConfig(),
            UploadTypes::fromConfig(),
        );
    }

    /**
     * Persist an uploaded file's bytes + metadata. The MIME type in $req is the
     * server-side sniff; an unclassifiable type (not on the allowlist) is rejected.
     *
     * @throws \RuntimeException when the MIME type is not allowlisted
     */
    public function save(string $bytes, SaveRequest $req): Document
    {
        $this->assertFolderTarget($req->folderId);

        $ext  = strtolower(pathinfo($req->originalName, PATHINFO_EXTENSION));
        $kind = $this->types->kindFor($req->mimeType, $ext);
        if ($kind === null) {
            throw new \RuntimeException("SaveService: file type '{$req->mimeType}' is not allowed.");
        }

        $now = gmdate('c');
        $doc = new Document();
        $doc->setFolderId($req->folderId);
        $doc->setDisplayName($req->displayName !== '' ? $req->displayName : $req->originalName);
        $doc->setOriginalName($req->originalName);
        $doc->setExt($ext);
        $doc->setMimeType($req->mimeType);
        $doc->setKind($kind->value);
        $doc->setSizeBytes(strlen($bytes));
        $doc->setChecksum(hash('sha256', $bytes));
        $doc->setSource($req->source);
        $doc->setShowOriginal($req->showOriginal);
        $doc->setProfile($this->resolveProfile($req)?->name); // the RESOLVED profile (auto or explicit)
        $doc->setRetentionUntil($req->retentionUntil);
        $doc->setMeta($req->meta);
        // DMS rebuild (ADR-017 / R1): ownership, active gate, slug, image dimensions.
        $doc->setOwnerId($req->ownerId ?? $req->createdBy);
        $doc->setActive($req->active);
        $doc->setSortKey($this->em->getRepository(Document::class)->nextSortKey($req->folderId)); // manual order: append
        $doc->setSlug($this->uniqueSlug(
            $req->displayName !== '' ? $req->displayName : $req->originalName,
            $doc->getFolderId(),
            $ext,
        ));
        if ($kind->hasImageVariants()) {
            $size = @getimagesizefromstring($bytes);
            if ($size !== false) {
                $doc->setWidth($size[0] ?? null);
                $doc->setHeight($size[1] ?? null);
            }
        }
        $doc->setCreatedBy($req->createdBy);
        $doc->setCreatedAt($now);
        $doc->setUpdatedAt($now);

        // Phase 1: persist to obtain the auto-increment id (= blob key).
        $this->em->persist($doc);
        $this->em->flush();
        $id = $doc->getId();

        // Phase 2: write the original, then derivatives, then record variants.
        $this->blob->put($id, BlobStorage::ORIGINAL, $ext, $bytes);

        if ($kind->hasImageVariants()) {
            $orientation = $this->orientationOf($id, $ext, $req->mimeType);
            $turned      = $this->orientDimensions($doc, $orientation);
            $variants    = $this->generateVariants($id, $ext, $bytes, $req, $orientation);
            if ($variants !== [] || $turned) {
                $doc->setVariants($variants);
                $doc->setUpdatedAt(gmdate('c'));
                $this->em->persist($doc);
                $this->em->flush();
            }
        }

        ActivityLog::document($req->source === 'generated' ? ActivityEvent::DOCUMENT_GENERATED : ActivityEvent::DOCUMENT_UPLOADED, (int) $id, $req->folderId);

        return $doc;
    }

    /**
     * Persist an UPLOADED file WITHOUT loading it into memory: the original is MOVED into
     * the blob (`move_uploaded_file`) and the checksum is streamed — so a multi-GB video
     * never enters PHP memory. Only an IMAGE original is read back (small) to produce its
     * `s/m/l/xl` derivatives. The caller ({@see UploadService}) may pass the checksum it
     * already computed for the duplicate check to avoid a second streamed pass.
     *
     * `$isHttpUpload` false = the file is NOT a PHP upload temp file but one the server
     * assembled itself (chunked upload, F3): it is then renamed instead of
     * `move_uploaded_file`d, which would refuse it.
     *
     * @throws \RuntimeException when the MIME type is not allowlisted or the temp file is unreadable
     */
    public function saveFromUpload(UploadedFile $file, SaveRequest $req, ?string $checksum = null, bool $isHttpUpload = true): Document
    {
        $this->assertFolderTarget($req->folderId);

        $ext  = strtolower(pathinfo($req->originalName, PATHINFO_EXTENSION));
        $kind = $this->types->kindFor($req->mimeType, $ext);
        if ($kind === null) {
            throw new \RuntimeException("SaveService: file type '{$req->mimeType}' is not allowed.");
        }

        // Checksum + image dimensions MUST be read before the move (the temp path is gone
        // after it). `sha256()` streams the file; `imageSize()` reads only the header.
        $sum = $checksum ?? $file->sha256();
        if ($sum === null) {
            throw new \RuntimeException('SaveService: cannot read the uploaded temp file.');
        }

        $now = gmdate('c');
        $doc = new Document();
        $doc->setFolderId($req->folderId);
        $doc->setDisplayName($req->displayName !== '' ? $req->displayName : $req->originalName);
        $doc->setOriginalName($req->originalName);
        $doc->setExt($ext);
        $doc->setMimeType($req->mimeType);
        $doc->setKind($kind->value);
        $doc->setSizeBytes($file->size);
        $doc->setChecksum($sum);
        $doc->setSource($req->source);
        $doc->setShowOriginal($req->showOriginal);
        $doc->setProfile($this->resolveProfile($req)?->name); // the RESOLVED profile (auto or explicit)
        $doc->setRetentionUntil($req->retentionUntil);
        $doc->setMeta($req->meta);
        $doc->setOwnerId($req->ownerId ?? $req->createdBy);
        $doc->setActive($req->active);
        $doc->setSortKey($this->em->getRepository(Document::class)->nextSortKey($req->folderId)); // manual order: append
        $doc->setSlug($this->uniqueSlug(
            $req->displayName !== '' ? $req->displayName : $req->originalName,
            $doc->getFolderId(),
            $ext,
        ));
        if ($kind->hasImageVariants()) {
            $dim = $file->imageSize();
            if ($dim !== null) {
                $doc->setWidth($dim[0]);
                $doc->setHeight($dim[1]);
            }
        }
        $doc->setCreatedBy($req->createdBy);
        $doc->setCreatedAt($now);
        $doc->setUpdatedAt($now);

        // Phase 1: persist to obtain the id (= blob key).
        $this->em->persist($doc);
        $this->em->flush();
        $id = (int) $doc->getId();

        // Phase 2: MOVE the original into the blob (no bytes in memory).
        $this->blob->putFile($id, BlobStorage::ORIGINAL, $ext, $file->tmpPath, $isHttpUpload);

        // Phase 3: derivatives.
        if ($kind->hasImageVariants()) {
            // Image original — read the small original back from the blob and run GD, turned
            // to display orientation; the dimensions follow.
            $orientation = $this->orientationOf($id, $ext, $req->mimeType);
            $turned      = $this->orientDimensions($doc, $orientation);
            $variants    = $this->variantsFromStoredOriginal($id, $ext, $req, $orientation);
            if ($variants !== [] || $turned) {
                $doc->setVariants($variants);
                $doc->setUpdatedAt(gmdate('c'));
                $this->em->persist($doc);
                $this->em->flush();
            }
        } elseif ($req->posterBytes !== null && $kind->acceptsPoster()) {
            // Video poster (P4): the ONE client image is the pixel source — run it through
            // the SAME `s/m/l/xl` pipeline as an image, and take the document's dimensions
            // from it. The variant blobs land under this video's id (`<id>/s.jpg` next to
            // `orig.mp4`); delivery + thumbnail then work exactly like an image.
            $variants = $this->generateVariants($id, 'jpg', $req->posterBytes, $req);
            $size     = @getimagesizefromstring($req->posterBytes);
            if ($size !== false) {
                $doc->setWidth($size[0] ?? null);
                $doc->setHeight($size[1] ?? null);
            }
            if ($variants !== [] || $size !== false) {
                $doc->setVariants($variants);
                $doc->setUpdatedAt(gmdate('c'));
                $this->em->persist($doc);
                $this->em->flush();
            }
        }

        ActivityLog::document(ActivityEvent::DOCUMENT_UPLOADED, $id, $req->folderId);

        return $doc;
    }

    /**
     * In-place overwrite of an uploaded document (the move-based sibling of {@see replace}):
     * MOVE the new original into the blob, stream the checksum, renew the byte-derived
     * fields; identity/ACL/mode/slug/URL stay. Authorization guards are the CALLER's job.
     * `$isHttpUpload` as in {@see saveFromUpload}.
     *
     * @throws \RuntimeException when the new MIME type is not allowlisted or the temp file is unreadable
     */
    public function replaceFromUpload(Document $doc, UploadedFile $file, SaveRequest $req, ?string $checksum = null, bool $isHttpUpload = true): Document
    {
        $ext  = $doc->getExt();
        $kind = $this->types->kindFor($req->mimeType, $ext);
        if ($kind === null) {
            throw new \RuntimeException("SaveService: file type '{$req->mimeType}' is not allowed.");
        }

        $sum = $checksum ?? $file->sha256();
        if ($sum === null) {
            throw new \RuntimeException('SaveService: cannot read the uploaded temp file.');
        }

        $w = $h = null;
        if ($kind->hasImageVariants()) {
            $dim = $file->imageSize();
            if ($dim !== null) {
                [$w, $h] = $dim;
            }
        }

        $id = (int) $doc->getId();

        // Clear old variants, then move the new original in.
        $this->blob->delete($id);
        $this->blob->putFile($id, BlobStorage::ORIGINAL, $ext, $file->tmpPath, $isHttpUpload);

        // TODO poster on overwrite (P4): a re-uploaded video drops its old poster variants and
        // gets none back here. Applying `$req->posterBytes` on the overwrite path is optional
        // for the first cut — wire it the same way as `saveFromUpload` when needed.
        $variants = [];
        if ($kind->hasImageVariants()) {
            $orientation = $this->orientationOf($id, $ext, $req->mimeType);
            if ($w !== null && $h !== null) {
                [$w, $h] = GdImageProcessor::orientedSize($w, $h, $orientation);
            }
            $variants = $this->variantsFromStoredOriginal($id, $ext, $req, $orientation);
        }

        $doc->setMimeType($req->mimeType);
        $doc->setKind($kind->value);
        $doc->setSizeBytes($file->size);
        $doc->setChecksum($sum);
        $doc->setShowOriginal($req->showOriginal);
        $doc->setVariants($variants);
        $doc->setWidth($w);
        $doc->setHeight($h);
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();
        ActivityLog::document(ActivityEvent::DOCUMENT_OVERWRITTEN, $id, $doc->getFolderId());

        return $doc;
    }

    /**
     * Read a stored (image) original back from the blob and generate its derivatives. The
     * original was just moved in, so it is on disk; images are small enough to read whole
     * (GD needs the pixels), and `GdImageProcessor` guards its own pixel-memory budget.
     *
     * @return array<string, array{w:int,h:int,bytes:int}>
     */
    private function variantsFromStoredOriginal(int $id, string $ext, SaveRequest $req, int $orientation = 1): array
    {
        $path = $this->blob->path($id, BlobStorage::ORIGINAL, $ext);
        if ($path === null) {
            return [];
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            return [];
        }

        return $this->generateVariants($id, $ext, $bytes, $req, $orientation);
    }

    /**
     * Replace an existing document's BYTES in place (upload overwrite): the byte-derived
     * fields (mime, kind, size, checksum, dimensions) and the image variants renew; the
     * identity and access state — `id` (= blob key), `slug`, `/media` URL, owner, ACL,
     * `deliveryMode`, `active`, `createdBy/At` — stay untouched. `showOriginal` follows
     * the new request (chosen in the upload modal); the stored `profile` is kept.
     *
     * Same original name ⇒ same extension, so the blob files are simply rewritten.
     * Transactionless like {@see save} (ARCH-A003): a blob failure mid-replace can leave
     * bytes/metadata inconsistent — the record is only flushed after the blob writes.
     * Authorization/policy guards (manage, sealed, retention) are the CALLER's job
     * ({@see UploadService}); this is byte/metadata mechanics only.
     *
     * @throws \RuntimeException when the new MIME type is not allowlisted
     */
    public function replace(Document $doc, string $bytes, SaveRequest $req): Document
    {
        $ext  = $doc->getExt();
        $kind = $this->types->kindFor($req->mimeType, $ext);
        if ($kind === null) {
            throw new \RuntimeException("SaveService: file type '{$req->mimeType}' is not allowed.");
        }

        $id = (int) $doc->getId();

        // Bytes first: clear ALL old blob files (a shrinking variant set must not leave
        // orphans), then write the new original + derivatives.
        $this->blob->delete($id);
        $this->blob->put($id, BlobStorage::ORIGINAL, $ext, $bytes);

        $variants    = [];
        $orientation = 1;
        if ($kind->hasImageVariants()) {
            $orientation = $this->orientationOf($id, $ext, $req->mimeType);
            $variants    = $this->generateVariants($id, $ext, $bytes, $req, $orientation);
        }

        $doc->setMimeType($req->mimeType);
        $doc->setKind($kind->value);
        $doc->setSizeBytes(strlen($bytes));
        $doc->setChecksum(hash('sha256', $bytes));
        $doc->setShowOriginal($req->showOriginal);
        $doc->setVariants($variants);
        $doc->setWidth(null);
        $doc->setHeight(null);
        if ($kind->hasImageVariants()) {
            $size = @getimagesizefromstring($bytes);
            if ($size !== false) {
                $doc->setWidth($size[0] ?? null);
                $doc->setHeight($size[1] ?? null);
                $this->orientDimensions($doc, $orientation);
            }
        }
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();
        ActivityLog::document(ActivityEvent::DOCUMENT_OVERWRITTEN, $id, $doc->getFolderId());

        return $doc;
    }

    /**
     * Convenience for module-generated files (e.g. invoice PDFs): same pipeline,
     * `source = generated`.
     */
    public function saveGenerated(string $bytes, SaveRequest $req): Document
    {
        return $this->save($bytes, new SaveRequest(
            originalName: $req->originalName,
            mimeType: $req->mimeType,
            folderId: $req->folderId,
            displayName: $req->displayName,
            source: 'generated',
            profile: $req->profile,
            showOriginal: $req->showOriginal,
            createdBy: $req->createdBy,
            retentionUntil: $req->retentionUntil,
            meta: $req->meta,
            ownerId: $req->ownerId,
            active: $req->active,
        ));
    }

    /** {@see rebuildVariants} outcomes. */
    public const REBUILD_NOT_IMAGE   = 'not-image';   // no image original (a video's poster source is not stored)
    public const REBUILD_NO_ORIGINAL = 'no-original'; // the original blob is missing or unreadable
    public const REBUILD_SKIPPED     = 'skipped';     // GD could not decode it or it does not fit the memory limit
    public const REBUILD_UNCHANGED   = 'unchanged';   // the stored variants are already what the rules produce
    public const REBUILD_CHANGED     = 'changed';     // at least one variant differs, is new or is no longer produced

    /**
     * Recompute the image variants of an EXISTING document from its stored original, by the
     * rules as they stand now: the folder's effective profile (as for a new upload), the
     * installation quality, the variant's own `q`, progressive JPEG (DMS-VARIANT-QUALITY-001).
     * The original, the document's identity, its address and its checksum stay untouched.
     *
     * The EXIF orientation of the original is applied (ADR-016 addendum 2026-12-26): an image
     * stored before that has unturned variants and stored dimensions; both are corrected here,
     * the dimensions count as a change like a variant's bytes.
     *
     * Compared by bytes, so it is idempotent: a second pass finds every variant `unchanged`
     * and writes nothing. With `$apply` false nothing is written at all (the trial run).
     * When nothing can be generated (`skipped`), the stored variants stay as they are.
     *
     * `$beforeWrite` is called once, before the first byte changes and only when something
     * does: the caller drops the static copies there, which afterwards could no longer be
     * derived from the old variant names ({@see DocumentService::invalidateMaterialized}).
     *
     * @param (\Closure(Document): void)|null $beforeWrite
     * @return array{status: string, before: array<string, int>, after: array<string, int>, orientation: int}
     *         variant name => bytes, as stored before and as the rules produce; the original's
     *         EXIF orientation (1 = as stored)
     */
    public function rebuildVariants(Document $doc, bool $apply, ?\Closure $beforeWrite = null): array
    {
        $id     = (int) $doc->getId();
        $ext    = $doc->getExt();
        $old    = $doc->getVariants();
        $before = [];
        foreach ($old as $name => $meta) {
            $before[(string) $name] = (int) ($meta['bytes'] ?? 0);
        }
        $orientation = 1;
        $result      = static function (string $status, array $after = []) use ($before, &$orientation): array {
            return ['status' => $status, 'before' => $before, 'after' => $after, 'orientation' => $orientation];
        };

        $kind = \Z77\Module\Dms\Images\DocumentKind::tryFrom($doc->getKind());
        if ($kind === null || !$kind->hasImageVariants()) {
            return $result(self::REBUILD_NOT_IMAGE);
        }
        $bytes = $this->blob->get($id, BlobStorage::ORIGINAL, $ext);
        if ($bytes === null) {
            return $result(self::REBUILD_NO_ORIGINAL);
        }

        $req = new SaveRequest(
            originalName: $doc->getOriginalName(),
            mimeType: $doc->getMimeType(),
            folderId: $doc->getFolderId(),
            showOriginal: $doc->showOriginal(),
        );
        $orientation = $this->orientationOf($id, $ext, $doc->getMimeType());
        $size        = @getimagesizefromstring($bytes);
        $generated   = $this->imageProcessor->generate($bytes, $ext, $this->specsFor($req), $orientation);
        unset($bytes);
        if ($generated === []) {
            return $result(self::REBUILD_SKIPPED);
        }
        // The display dimensions the document must carry; a header GD read but getimagesize did not keeps the stored ones.
        [$width, $height] = $size !== false
            ? GdImageProcessor::orientedSize((int) $size[0], (int) $size[1], $orientation)
            : [$doc->getWidth(), $doc->getHeight()];
        $dimsChanged = $width !== $doc->getWidth() || $height !== $doc->getHeight();

        $after   = [];
        $metas   = [];
        $changed = [];
        foreach ($generated as $name => $pv) {
            $after[$name] = strlen($pv->bytes);
            $metas[$name] = $pv->toMeta();
            $oldExt       = is_array($old[$name] ?? null) && !empty($old[$name]['ext']) ? (string) $old[$name]['ext'] : $ext;
            if (!isset($old[$name]) || $oldExt !== $pv->ext || $this->blob->get($id, $name, $oldExt) !== $pv->bytes) {
                $changed[] = $name;
            }
        }
        $orphans = array_diff(array_keys($old), array_keys($generated));
        if ($changed === [] && $orphans === [] && !$dimsChanged) {
            return $result(self::REBUILD_UNCHANGED, $after);
        }
        if (!$apply) {
            return $result(self::REBUILD_CHANGED, $after);
        }

        if ($beforeWrite !== null) {
            $beforeWrite($doc);
        }
        foreach ($changed as $name) {
            $this->blob->put($id, $name, $generated[$name]->ext, $generated[$name]->bytes);
        }
        foreach ($orphans as $name) {
            $oldExt = is_array($old[$name]) && !empty($old[$name]['ext']) ? (string) $old[$name]['ext'] : $ext;
            $this->blob->deleteVariant($id, (string) $name, $oldExt);
        }
        // An unchanged variant keeps its stored row: its address token must not move while
        // its bytes do not (a row from before the `sum` stamp carries the checksum token).
        foreach ($metas as $name => $meta) {
            if (!in_array($name, $changed, true)) {
                $metas[$name] = $old[$name];
            }
        }
        $doc->setVariants($metas);
        $doc->setWidth($width);
        $doc->setHeight($height);
        $doc->setProfile($this->resolveProfile($req)?->name);
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();

        return $result(self::REBUILD_CHANGED, $after);
    }

    /**
     * Generate, store, and describe the image derivatives for one document.
     *
     * @return array<string, array{w:int,h:int,bytes:int}>
     */
    private function generateVariants(int $id, string $ext, string $bytes, SaveRequest $req, int $orientation = 1): array
    {
        $specs = $this->specsFor($req);

        $variants = [];
        foreach ($this->imageProcessor->generate($bytes, $ext, $specs, $orientation) as $name => $pv) {
            $this->blob->put($id, $name, $pv->ext, $pv->bytes);
            $variants[$name] = $pv->toMeta();
        }

        return $variants;
    }

    /**
     * The EXIF Orientation of a stored image original (1..8), read from the blob by
     * `Metadata\ExifOrientation` — a header read, the pixels are not decoded. 1 when the blob is
     * missing, the format carries no tag, or the reader is in doubt or fails: a wrong turn is
     * worse than none.
     */
    private function orientationOf(int $id, string $ext, string $mime): int
    {
        $path = $this->blob->path($id, BlobStorage::ORIGINAL, $ext);
        if ($path === null) {
            return 1;
        }
        try {
            $orientation = ExifOrientation::read($path, strtolower(trim(explode(';', $mime, 2)[0])));
        } catch (\Throwable $e) {
            error_log("[dms] orientation of document {$id} not read: " . $e->getMessage());
            return 1;
        }

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /**
     * Swap the document's stored (header) dimensions to display dimensions when the orientation
     * turns the picture by a quarter. True when they changed.
     */
    private function orientDimensions(Document $doc, int $orientation): bool
    {
        $w = $doc->getWidth();
        $h = $doc->getHeight();
        if ($w === null || $h === null || $orientation < 5) {
            return false;
        }
        [$dw, $dh] = GdImageProcessor::orientedSize($w, $h, $orientation);
        $doc->setWidth($dw);
        $doc->setHeight($dh);

        return $dw !== $w || $dh !== $h;
    }

    /**
     * Which variant specs to produce: when the original is preserved (per-document
     * `showOriginal` or per-profile `preserveOriginal`), only the framework thumbnail.
     * When a PROJECT profile resolves ({@see resolveProfile} — explicit request name,
     * else the folder-assigned/inherited profile, else the partition's `default`), the
     * `admin` contribution shrinks to the two sizes the management tool actually uses —
     * the list thumbnail (`s`) and the preview-pane size (`m`) — plus the project
     * variants; the big `l`/`xl` sizes would only duplicate the project's own large
     * variants (decided with the dev 2026-07-13). Without a project profile the FULL
     * `admin` ladder is generated — it is then the only usable size set.
     *
     * @return list<\Z77\Module\Dms\Images\VariantSpec>
     */
    private function specsFor(SaveRequest $req): array
    {
        $admin    = $this->profiles->admin();
        $profile  = $this->resolveProfile($req);
        $preserve = $req->showOriginal || ($profile?->preserveOriginal ?? false);

        if ($preserve) {
            $thumb = $admin->variant(ImageProfileRegistry::ADMIN_THUMB);
            return $thumb !== null ? [$thumb] : [];
        }

        if ($profile === null || $profile === $admin) {
            return array_values($admin->variants); // no project profile → full admin ladder
        }

        $specs = [];
        foreach ([ImageProfileRegistry::ADMIN_THUMB, ImageProfileRegistry::ADMIN_PREVIEW] as $name) {
            $spec = $admin->variant($name);
            if ($spec !== null) {
                $specs[] = $spec;
            }
        }
        foreach ($profile->variants as $spec) {
            $specs[] = $spec;
        }

        return $specs;
    }

    /**
     * A save target must be a real folder BELOW the drive root: documents always live in
     * a folder (ADR-020), and never directly in the drive root (ADR-021 rule 2 — it
     * organizes partitions and is no public path segment, so such a document could never
     * be addressed).
     */
    private function assertFolderTarget(?int $folderId): void
    {
        if ($folderId === null) {
            throw new \RuntimeException('SaveService: a document must be saved into a folder.');
        }
        $folder = $this->em->getRepository(\Z77\Module\Dms\Entities\Folder::class)->find($folderId);
        if ($folder !== null && $folder->getParentId() === null) {
            throw new \RuntimeException('SaveService: the drive root cannot store documents (ADR-021).');
        }
    }

    /**
     * Resolve the project {@see \Z77\Module\Dms\Images\ImageProfile} for a save request.
     *
     * Explicit `$req->profile` keeps the strict semantics: it must exist in the target
     * partition (or be the framework `admin`), otherwise the save throws — a programmatic
     * caller naming a profile expects exactly that set.
     *
     * `$req->profile === null` means AUTO (the Drive upload and any caller without an
     * explicit choice): the effective folder profile (the target folder's own
     * `Folder::$profile`, else the nearest ancestor's — the `deliveryMode` inheritance
     * pattern) decides, else the partition's `default` profile, else no project profile
     * (only the `admin` derivatives). Lenient by design: a stale folder assignment (the
     * config lost the profile later) falls back instead of failing the upload.
     *
     * Returns null when no project profile applies (the `admin` set is always added by
     * {@see specsFor} regardless).
     */
    private function resolveProfile(SaveRequest $req): ?\Z77\Module\Dms\Images\ImageProfile
    {
        [$ident, $folderProfile] = $this->chainInfoOf($req->folderId);

        if ($req->profile !== null) {
            if ($req->profile === ImageProfileRegistry::ADMIN) {
                return $this->profiles->admin();
            }
            $profile = $ident !== null ? $this->profiles->get($ident, $req->profile) : null;
            if ($profile === null) {
                throw new \RuntimeException(
                    "SaveService: image profile '{$req->profile}' is not defined for partition '"
                    . ($ident ?? '(unresolved)') . "'."
                );
            }
            return $profile;
        }

        if ($ident === null) {
            return null;
        }
        $profile = $folderProfile !== null ? $this->profiles->get($ident, $folderProfile) : null;

        return $profile ?? $this->profiles->get($ident, ImageProfileRegistry::DEFAULT);
    }

    /**
     * Walk the folder chain up to the drive root and collect the two profile-resolution
     * inputs in one pass: the PARTITION ident (`key ?? slug` of the chain link just below
     * the root — a keyless human partition is addressed by its slug, the `?key=` mount
     * pattern) and the EFFECTIVE folder profile (the start folder's own `profile`, else
     * the nearest ancestor's, partition included). Derived, never stored (ADR-020).
     *
     * @return array{0: ?string, 1: ?string} [partitionIdent, effectiveFolderProfile]
     */
    private function chainInfoOf(?int $folderId): array
    {
        $repo  = $this->em->getRepository(\Z77\Module\Dms\Entities\Folder::class);
        $index = [];
        foreach ($repo->findAll() as $folder) {
            if ($folder->getId() !== null) {
                $index[$folder->getId()] = $folder;
            }
        }

        $cur     = $folderId;
        $prev    = null;
        $profile = null;
        $guard   = \Z77\Module\Dms\Entities\Folder::MAX_CHAIN;
        while ($cur !== null && $guard-- > 0) {
            $folder = $index[$cur] ?? null;
            if ($folder === null) {
                return [null, null];
            }
            if ($folder->getParentId() === null) {
                // $folder is the drive root; the previous link is the partition.
                $ident = $prev?->getKey() ?? ($prev !== null && $prev->getSlug() !== '' ? $prev->getSlug() : null);
                return [$ident, $profile];
            }
            $profile ??= $folder->getProfile();
            $prev = $folder;
            $cur  = $folder->getParentId();
        }

        return [null, null];
    }

    /**
     * URL-safe document slug, unique among the live documents that share the same folder
     * AND extension (ADR-017 §8 / R5). The structural `/media` resolve matches a path leaf
     * on slug + ext and refuses to serve when more than one live document matches
     * ({@see DocumentService::resolve}); de-duplicating here guarantees that never happens.
     *
     * The base is {@see Naming::toSlug} of the file name (extension dropped); `-2`, `-3`…
     * break a collision (same scheme as folder slugs, {@see FolderController::uniqueSlug}).
     * A punctuation-only name falls back to `datei`. Documents of a different extension in
     * the same folder do not collide (the leaf disambiguates by ext).
     */
    private function uniqueSlug(string $name, ?int $folderId, string $ext): string
    {
        $base = Naming::toSlug(pathinfo($name, PATHINFO_FILENAME));
        if ($base === '') {
            $base = 'datei';
        }

        $taken = [];
        foreach ($this->em->getRepository(Document::class)->findByFolder($folderId) as $sibling) {
            if (!$sibling->isDeleted() && $sibling->getExt() === $ext) {
                $taken[$sibling->getSlug()] = true;
            }
        }

        $slug = $base;
        $n    = 2;
        while (isset($taken[$slug])) {
            $slug = $base . '-' . $n++;
        }

        return $slug;
    }
}

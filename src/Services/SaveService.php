<?php

namespace Z77\Module\Dms\Services;

use Z77\Core\DI;
use Z77\Imaging\EncodeFailed;
use Z77\Imaging\FormatNotSupported;
use Z77\Imaging\Imaging;
use Z77\Imaging\ImagingException;
use Z77\Imaging\InsufficientMemory;
use Z77\Imaging\Probe;
use Z77\Imaging\SourceInfo;
use Z77\Imaging\UnsupportedSource;
use Z77\Module\Dms\Blob\BlobStorage;
use Z77\Module\Dms\Blob\LocalBlobStorage;
use Z77\Persistence\Resolver\UnifiedEntityManager;
use Z77\Module\Dms\Images\ComputationLock;
use Z77\Module\Dms\Images\ImageAdjustment;
use Z77\Module\Dms\Images\DocumentKind;
use Z77\Module\Dms\Images\GdImageProcessor;
use Z77\Module\Dms\Images\ImageChoice;
use Z77\Module\Dms\Images\ImageProcessor;
use Z77\Module\Dms\Images\ImageProfile;
use Z77\Module\Dms\Images\ImageProfileRegistry;
use Z77\Module\Dms\Images\ImageTypeRenderer;
use Z77\Module\Dms\Images\Metadata\ExifOrientation;
use Z77\Module\Dms\Images\UploadTypes;
use Z77\Module\Dms\Images\VariantSpec;
use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Passes\PassContent;
use Z77\Module\Dms\Types\FolderRule;
use Z77\Module\Dms\Types\FolderRules;
use Z77\Module\Dms\Types\FolderTypeList;
use Z77\Module\Dms\ValueObjects\ActivityEvent;
use Z77\Module\Dms\Videos\Mp4Probe;
use Z77\Module\Dms\Videos\VideoFile;
use Z77\Module\Dms\Videos\VideoSet;
use Z77\Module\Dms\Videos\VideoType;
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
 * **The folder's list** (DMS-FOLDER-KEY-001, folder-key-bauplan §3): a folder the project's config
 * gives a list of types takes these and refuses everything else — here, on all four byte paths
 * ({@see save}, {@see saveFromUpload}, {@see replace}, {@see replaceFromUpload}), before anything is
 * stored. The file's content decides which type it gets ({@see listedImageType()},
 * {@see saveSingleVideo()}), never a request. A folder without a list refuses nothing and follows its
 * profile ({@see FolderRule}).
 *
 * **Pass-through types** (DMS-PASS-TYPE-001, content-area-folder-bauplan §11): asked first on every byte
 * path ({@see passed()}). A file that passes is stored as it came, under the type's name, with the Drive
 * previews of a picture and nothing else computed.
 *
 * **Image types** (DMS-IMAGE-OUT-001, image-tool-bauplan §8): a still JPEG, PNG or WebP that gets a
 * type (a profile with `format`) is probed BEFORE anything is stored (above the pixel limit, or
 * transparent into a JPG type: refused with the reason); document and original are stored as today,
 * the Drive previews `s` / `m` made with GD as today, then the
 * type's sizes with `z77/imaging` from the stored original's PATH ({@see ImageTypeRenderer}, every
 * output through the metadata stripper) — under the installation's {@see ComputationLock}. A
 * differing aspect is cropped from the centre and marked; a failed computation leaves original
 * and previews and no half set («Fassungen fehlen», {@see imageFailure()}). «Originalbild
 * unverändert ausliefern» is ignored there and a new slug is unique regardless of the
 * extension (§9, Q8). Where the type is only the partition's `default` (no list), every other file
 * (GIF, SVG, animated, a video's poster) gets the full `admin` ladder, as without a project profile.
 * Without `format` none of this runs — byte for byte as before.
 *
 * **Video types** (DMS-VIDEO-TYPE-001, video-type-bauplan §8): an MP4 into a list with video types is
 * probed and stored as a set of one ({@see saveSingleVideo()}) or refused. An existing display video
 * is never replaced through the byte paths, because they empty the whole blob directory
 * ({@see assertReplaceable()}). Sets of several files: {@see saveVideoSet()}, {@see changeVideoSet()}.
 *
 * Not a DI singleton (placement decision B): the consumer builds it once via
 * {@see create()}; the constructor stays explicit for isolated testing.
 */
final class SaveService
{
    /**
     * Why the image-type computation of a document failed in this process (document id => German
     * reason), for the upload row's warning. Per request, never stored: the Drive derives
     * «Fassungen fehlen» from the variants ({@see \Z77\Module\Dms\Images\ImageMarks}).
     *
     * @var array<int, string>
     */
    private static array $imageFailures = [];

    /**
     * The documents stored in this process with «Bilder einzeln anpassen» on, as an image type
     * (document id => true) — the upload answer then opens «Bild anpassen» (stage 5). Per request,
     * never stored.
     *
     * @var array<int, true>
     */
    private static array $adjustRequested = [];

    public function __construct(
        private BlobStorage $blob,
        private UnifiedEntityManager $em,
        private ImageProfileRegistry $profiles,
        private ImageProcessor $imageProcessor,
        private UploadTypes $types = new UploadTypes(),
        // Image types only — built on first use, so an installation without image types never
        // reads their config or touches var/lib/dms.
        private ?ImageTypeRenderer $renderer = null,
        private ?ComputationLock $lock = null,
        // Reads its configs on first use too: the public delivery builds this service and never asks for a type.
        private ?FolderRules $rules = null,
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

    /** What a folder takes and which profile its pictures follow, resolved with this service's profiles. */
    public function folderRules(): FolderRules
    {
        return $this->rules ??= new FolderRules($this->em, $this->profiles);
    }

    /** Whether the document was stored in this process as an image type with «Bilder einzeln anpassen» on. */
    public static function adjustRequested(int $documentId): bool
    {
        return isset(self::$adjustRequested[$documentId]);
    }

    /**
     * Why the image-type sizes of a document saved in THIS request are missing, or null (computed,
     * or no image type). The upload row shows it as its warning.
     */
    public static function imageFailure(int $documentId): ?string
    {
        return self::$imageFailures[$documentId] ?? null;
    }

    /**
     * Persist an uploaded file's bytes + metadata. The MIME type in $req is the
     * server-side sniff; an unclassifiable type (not on the allowlist) is rejected.
     *
     * @throws \RuntimeException when the MIME type is not allowlisted, or an image-type refusal
     */
    public function save(string $bytes, SaveRequest $req): Document
    {
        $this->assertFolderTarget($req->folderId);

        $ext  = strtolower(pathinfo($req->originalName, PATHINFO_EXTENSION));
        $rule = $this->folderRules()->of($req->folderId);
        if ($rule->list !== null) {
            $copy = $this->tempCopy($bytes);
            try {
                if (($passed = $this->passed($rule->list, $ext, $copy, $req->profile)) !== null) {
                    return $this->storeBytes($bytes, $req->passedThrough($passed->mime), $ext, $passed->kind, null, null, $passed);
                }
                if ($rule->list->videoTypes !== [] && FolderTypeList::isVideoName($req->originalName)) {
                    return $this->saveSingleVideo($rule->list, new UploadedFile($req->originalName, $copy, strlen($bytes)), $req, null, false);
                }
                $type = $this->listedImageType($rule->list, $req, $copy);

                return $this->typed($copy, $type, $req->imageChoice, $req->adjustEach,
                    fn (?array $typed): Document => $this->storeBytes($bytes, $req, $ext, DocumentKind::Image, $type, $typed));
            } finally {
                @unlink($copy);
            }
        }

        $kind = $this->types->kindFor($req->mimeType, $ext);
        if ($kind === null) {
            throw new \RuntimeException("SaveService: file type '{$req->mimeType}' is not allowed.");
        }
        $profile = $this->resolveProfile($req, $rule);
        $type    = $kind->hasImageVariants() ? $this->imageTypeOf($profile, $req->mimeType) : null;
        if ($type === null) {
            return $this->storeBytes($bytes, $req, $ext, $kind, $profile, null);
        }

        $probe = $this->tempCopy($bytes);
        try {
            return $this->typed($probe, $type, $req->imageChoice, $req->adjustEach,
                fn (?array $typed): Document => $this->storeBytes($bytes, $req, $ext, $kind, $profile, $typed));
        } finally {
            @unlink($probe);
        }
    }

    /**
     * @param array{type: ImageProfile, compute: bool, choice: ?ImageChoice}|null $typed
     */
    private function storeBytes(string $bytes, SaveRequest $req, string $ext, DocumentKind $kind, ?ImageProfile $profile, ?array $typed, ?PassContent $passed = null): Document
    {
        $showOriginal = $this->showOriginalIn($profile, $req->showOriginal);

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
        $doc->setShowOriginal($showOriginal);
        $doc->setProfile($passed?->type->name ?? $profile?->name); // the RESOLVED profile (auto or explicit)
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
            $passed !== null || ($profile?->isImageType() ?? false),
        ));
        if ($kind->hasImageVariants()) {
            $size = @getimagesizefromstring($bytes);
            if ($size !== false) {
                $doc->setWidth($size[0] ?? null);
                $doc->setHeight($size[1] ?? null);
            }
        } elseif ($passed !== null) {
            $doc->setWidth($passed->width);
            $doc->setHeight($passed->height);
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
            $doc->setTransparent($passed === null ? $this->transparencyOf($id, $ext, $req->mimeType) : null);
            $variants    = $typed !== null
                ? $this->imageTypeVariants($doc, $bytes, $orientation, $typed, $req->createdBy)
                : $this->generateVariants($id, $ext, $bytes, $passed !== null ? $this->adminPreviewSpecs() : $this->legacySpecs($profile, $showOriginal), $orientation);
            if ($variants !== [] || $turned || $typed !== null || $doc->getTransparent() !== null) {
                $doc->setVariants($variants);
                $doc->setUpdatedAt(gmdate('c'));
                $this->em->persist($doc);
                $this->em->flush();
            }
        } else {
            $this->addPoster($doc, $kind, $req, $profile, $showOriginal, $passed);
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
     * @throws \RuntimeException when the MIME type is not allowlisted or the temp file is unreadable, or an image-type refusal
     */
    public function saveFromUpload(UploadedFile $file, SaveRequest $req, ?string $checksum = null, bool $isHttpUpload = true): Document
    {
        $this->assertFolderTarget($req->folderId);

        $ext  = strtolower(pathinfo($req->originalName, PATHINFO_EXTENSION));
        $rule = $this->folderRules()->of($req->folderId);
        if ($rule->list !== null) {
            if (($passed = $this->passed($rule->list, $ext, $file->tmpPath, $req->profile)) !== null) {
                return $this->storeUpload($file, $req->passedThrough($passed->mime), $checksum, $isHttpUpload, $ext, $passed->kind, null, null, $passed);
            }
            if ($rule->list->videoTypes !== [] && FolderTypeList::isVideoName($req->originalName)) {
                return $this->saveSingleVideo($rule->list, $file, $req, $checksum, $isHttpUpload);
            }
            $type = $this->listedImageType($rule->list, $req, $file->tmpPath);

            return $this->typed($file->tmpPath, $type, $req->imageChoice, $req->adjustEach,
                fn (?array $typed): Document => $this->storeUpload($file, $req, $checksum, $isHttpUpload, $ext, DocumentKind::Image, $type, $typed));
        }

        $kind = $this->types->kindFor($req->mimeType, $ext);
        if ($kind === null) {
            throw new \RuntimeException("SaveService: file type '{$req->mimeType}' is not allowed.");
        }
        $profile = $this->resolveProfile($req, $rule);
        $type    = $kind->hasImageVariants() ? $this->imageTypeOf($profile, $req->mimeType) : null;
        if ($type === null) {
            return $this->storeUpload($file, $req, $checksum, $isHttpUpload, $ext, $kind, $profile, null);
        }

        // The probe reads the upload's temp file — before the move, before anything is stored.
        return $this->typed($file->tmpPath, $type, $req->imageChoice, $req->adjustEach,
            fn (?array $typed): Document => $this->storeUpload($file, $req, $checksum, $isHttpUpload, $ext, $kind, $profile, $typed));
    }

    /**
     * @param array{type: ImageProfile, compute: bool, choice: ?ImageChoice}|null $typed
     */
    private function storeUpload(UploadedFile $file, SaveRequest $req, ?string $checksum, bool $isHttpUpload, string $ext, DocumentKind $kind, ?ImageProfile $profile, ?array $typed, ?PassContent $passed = null): Document
    {
        // Checksum + image dimensions MUST be read before the move (the temp path is gone
        // after it). `sha256()` streams the file; `imageSize()` reads only the header.
        $sum = $checksum ?? $file->sha256();
        if ($sum === null) {
            throw new \RuntimeException('SaveService: cannot read the uploaded temp file.');
        }
        $showOriginal = $this->showOriginalIn($profile, $req->showOriginal);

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
        $doc->setShowOriginal($showOriginal);
        $doc->setProfile($passed?->type->name ?? $profile?->name); // the RESOLVED profile (auto or explicit)
        $doc->setRetentionUntil($req->retentionUntil);
        $doc->setMeta($req->copyOf === null ? $req->meta : ['copiedFrom' => (int) $req->copyOf->getId()] + $req->meta);
        if ($req->copyOf !== null) {
            $doc->setAlt($req->copyOf->getAltMap());
            $doc->setCaption($req->copyOf->getCaptionMap());
        }
        $doc->setOwnerId($req->ownerId ?? $req->createdBy);
        $doc->setActive($req->active);
        $doc->setSortKey($this->em->getRepository(Document::class)->nextSortKey($req->folderId)); // manual order: append
        $doc->setSlug($this->uniqueSlug(
            $req->displayName !== '' ? $req->displayName : $req->originalName,
            $doc->getFolderId(),
            $ext,
            $passed !== null || ($profile?->isImageType() ?? false),
        ));
        if ($kind->hasImageVariants()) {
            $dim = $file->imageSize();
            if ($dim !== null) {
                $doc->setWidth($dim[0]);
                $doc->setHeight($dim[1]);
            }
        } elseif ($passed !== null) {
            $doc->setWidth($passed->width);
            $doc->setHeight($passed->height);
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
            $doc->setTransparent($passed === null ? $this->transparencyOf($id, $ext, $req->mimeType) : null);
            $variants    = $typed !== null
                ? $this->imageTypeVariants($doc, null, $orientation, $typed, $req->createdBy, $req->adjustment)
                : $this->variantsFromStoredOriginal($id, $ext, $passed !== null ? $this->adminPreviewSpecs() : $this->legacySpecs($profile, $showOriginal), $orientation);
            if ($variants !== [] || $turned || $typed !== null || $doc->getTransparent() !== null) {
                $doc->setVariants($variants);
                $doc->setUpdatedAt(gmdate('c'));
                $this->em->persist($doc);
                $this->em->flush();
            }
        } else {
            $this->addPoster($doc, $kind, $req, $profile, $showOriginal, $passed);
        }

        if ($req->copyOf !== null) {
            ActivityLog::document(ActivityEvent::DOCUMENT_COPIED, $id, $req->folderId, sourceDocumentId: (int) $req->copyOf->getId());
        } else {
            ActivityLog::document(ActivityEvent::DOCUMENT_UPLOADED, $id, $req->folderId);
        }

        return $doc;
    }

    /**
     * In-place overwrite of an uploaded document (the move-based sibling of {@see replace}):
     * MOVE the new original into the blob, stream the checksum, renew the byte-derived
     * fields; identity/ACL/mode/slug/URL stay. Authorization guards are the CALLER's job.
     * `$isHttpUpload` as in {@see saveFromUpload}.
     *
     * An image type: the new picture gets the centre crop again (marked), the person's format,
     * quality and sharpening are kept (§15 Q4). In a folder with a list the entry keeps its type
     * while the list has it; a file the list does not take is refused here too.
     *
     * @throws \RuntimeException when the new MIME type is not allowlisted or the temp file is unreadable, or an image-type refusal
     */
    public function replaceFromUpload(Document $doc, UploadedFile $file, SaveRequest $req, ?string $checksum = null, bool $isHttpUpload = true): Document
    {
        $this->assertReplaceable($doc);
        $ext  = $doc->getExt();
        $rule = $this->folderRules()->of($doc->getFolderId());
        if ($rule->list !== null) {
            if (($passed = $this->passed($rule->list, $ext, $file->tmpPath, $req->profile, $doc->getProfile())) !== null) {
                return $this->replaceUpload($doc, $file, $req->passedThrough($passed->mime), $checksum, $isHttpUpload, $ext, $passed->kind, null, null, $passed);
            }
            $type = $this->listedImageType($rule->list, $req, $file->tmpPath, $doc->getProfile());

            return $this->typed($file->tmpPath, $type, $req->imageChoice ?? $this->storedChoice($doc), $req->adjustEach,
                fn (?array $typed): Document => $this->replaceUpload($doc, $file, $req, $checksum, $isHttpUpload, $ext, DocumentKind::Image, $type, $typed));
        }
        if (($passed = $this->passedAgain($doc, $rule, $file->tmpPath, $req->profile)) !== null) {
            return $this->replaceUpload($doc, $file, $req->passedThrough($passed->mime), $checksum, $isHttpUpload, $ext, $passed->kind, null, null, $passed);
        }

        $kind = $this->types->kindFor($req->mimeType, $ext);
        if ($kind === null) {
            throw new \RuntimeException("SaveService: file type '{$req->mimeType}' is not allowed.");
        }
        $profile = $this->resolveProfile($req, $rule);
        $type    = $kind->hasImageVariants() ? $this->imageTypeOf($profile, $req->mimeType) : null;
        if ($type === null) {
            return $this->replaceUpload($doc, $file, $req, $checksum, $isHttpUpload, $ext, $kind, $profile, null);
        }

        return $this->typed($file->tmpPath, $type, $req->imageChoice ?? $this->storedChoice($doc), $req->adjustEach,
            fn (?array $typed): Document => $this->replaceUpload($doc, $file, $req, $checksum, $isHttpUpload, $ext, $kind, $profile, $typed));
    }

    /**
     * @param array{type: ImageProfile, compute: bool, choice: ?ImageChoice}|null $typed
     */
    private function replaceUpload(Document $doc, UploadedFile $file, SaveRequest $req, ?string $checksum, bool $isHttpUpload, string $ext, DocumentKind $kind, ?ImageProfile $profile, ?array $typed, ?PassContent $passed = null): Document
    {
        $sum = $checksum ?? $file->sha256();
        if ($sum === null) {
            throw new \RuntimeException('SaveService: cannot read the uploaded temp file.');
        }
        $showOriginal = $this->showOriginalIn($profile, $req->showOriginal);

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

        $variants = [];
        $doc->setTransparent($kind->hasImageVariants() && $passed === null ? $this->transparencyOf($id, $ext, $req->mimeType) : null);
        if ($kind->hasImageVariants()) {
            $orientation = $this->orientationOf($id, $ext, $req->mimeType);
            if ($w !== null && $h !== null) {
                [$w, $h] = GdImageProcessor::orientedSize($w, $h, $orientation);
            }
            if ($typed !== null) {
                $doc->setWidth($w);
                $doc->setHeight($h);
                $doc->setProfile($typed['type']->name);
                $variants = $this->imageTypeVariants($doc, null, $orientation, $typed, $req->createdBy);
            } else {
                $variants = $this->variantsFromStoredOriginal($id, $ext, $passed !== null ? $this->adminPreviewSpecs() : $this->legacySpecs($profile, $showOriginal), $orientation);
                $this->dropImageRecordIn($doc, $profile);
            }
        } else {
            // The old poster went with the blobs: it showed the old video.
            [$variants, $w, $h] = $this->posterVariants($id, $kind, $req, $profile, $showOriginal);
            [$w, $h] = $passed !== null ? [$passed->width, $passed->height] : [$w, $h];
        }

        $this->endKept($doc, $profile, $typed !== null);
        if ($typed === null && $passed === null) {
            $this->endUnknownName($doc, $profile);
        }
        $this->recordPassed($doc, $passed);
        $doc->setMimeType($req->mimeType);
        $doc->setKind($kind->value);
        $doc->setSizeBytes($file->size);
        $doc->setChecksum($sum);
        $doc->setShowOriginal($showOriginal);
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
     * The poster of a video (P4), the same on every byte path (DMS-POSTER-GEN-001): the ONE
     * supplied image is the pixel source — it runs through the SAME `s/m/l/xl` pipeline as an
     * image, and the document's dimensions are the poster's. The variant blobs land under the
     * video's id (`<id>/s.jpg` next to `orig.mp4`); delivery + thumbnail then work exactly like
     * an image. In an image-type folder a poster is not computed as the type: the `admin` ladder.
     *
     * Nothing (`[[], null, null]`) without a poster, for a kind that takes none, and for bytes
     * that are no picture — a bad poster never fails the video.
     *
     * @return array{0: array<string, array{w:int,h:int,bytes:int}>, 1: ?int, 2: ?int} variants, width, height
     */
    private function posterVariants(int $id, DocumentKind $kind, SaveRequest $req, ?ImageProfile $profile, bool $showOriginal): array
    {
        if ($req->posterBytes === null || !$kind->acceptsPoster()) {
            return [[], null, null];
        }
        $size = @getimagesizefromstring($req->posterBytes);
        if ($size === false) {
            return [[], null, null];
        }

        return [
            $this->generateVariants($id, 'jpg', $req->posterBytes, $this->legacySpecs($profile, $showOriginal)),
            $size[0],
            $size[1],
        ];
    }

    /**
     * {@see posterVariants()} for a NEW document, whose record is already flushed (its id is the blob key).
     * A film that passed through keeps its own size: the poster is a preview, no measure of it.
     */
    private function addPoster(Document $doc, DocumentKind $kind, SaveRequest $req, ?ImageProfile $profile, bool $showOriginal, ?PassContent $passed): void
    {
        [$variants, $w, $h] = $this->posterVariants((int) $doc->getId(), $kind, $req, $profile, $showOriginal);
        if ($w === null) {
            return;
        }
        [$w, $h] = $passed !== null ? [$passed->width, $passed->height] : [$w, $h];
        $doc->setWidth($w);
        $doc->setHeight($h);
        $doc->setVariants($variants);
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();
    }

    /**
     * Read a stored (image) original back from the blob and generate its derivatives. The
     * original was just moved in, so it is on disk; images are small enough to read whole
     * (GD needs the pixels), and `GdImageProcessor` guards its own pixel-memory budget.
     *
     * @param list<VariantSpec> $specs
     * @return array<string, array{w:int,h:int,bytes:int}>
     */
    private function variantsFromStoredOriginal(int $id, string $ext, array $specs, int $orientation = 1): array
    {
        $path = $this->blob->path($id, BlobStorage::ORIGINAL, $ext);
        if ($path === null) {
            return [];
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            return [];
        }

        return $this->generateVariants($id, $ext, $bytes, $specs, $orientation);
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
     * ({@see UploadService}); this is byte/metadata mechanics only. An image type as in
     * {@see replaceFromUpload()}.
     *
     * @throws \RuntimeException when the new MIME type is not allowlisted, or an image-type refusal
     */
    public function replace(Document $doc, string $bytes, SaveRequest $req): Document
    {
        $this->assertReplaceable($doc);
        $ext  = $doc->getExt();
        $rule = $this->folderRules()->of($doc->getFolderId());
        if ($rule->list !== null) {
            $copy = $this->tempCopy($bytes);
            try {
                if (($passed = $this->passed($rule->list, $ext, $copy, $req->profile, $doc->getProfile())) !== null) {
                    return $this->replaceBytes($doc, $bytes, $req->passedThrough($passed->mime), $ext, $passed->kind, null, null, $passed);
                }
                $type = $this->listedImageType($rule->list, $req, $copy, $doc->getProfile());

                return $this->typed($copy, $type, $req->imageChoice ?? $this->storedChoice($doc), $req->adjustEach,
                    fn (?array $typed): Document => $this->replaceBytes($doc, $bytes, $req, $ext, DocumentKind::Image, $type, $typed));
            } finally {
                @unlink($copy);
            }
        }
        if ($rule->passTypeOf($doc) !== null) {
            $copy = $this->tempCopy($bytes);
            try {
                $passed = $this->passedAgain($doc, $rule, $copy, $req->profile);
            } finally {
                @unlink($copy);
            }

            return $this->replaceBytes($doc, $bytes, $req->passedThrough($passed->mime), $ext, $passed->kind, null, null, $passed);
        }

        $kind = $this->types->kindFor($req->mimeType, $ext);
        if ($kind === null) {
            throw new \RuntimeException("SaveService: file type '{$req->mimeType}' is not allowed.");
        }
        $profile = $this->resolveProfile($req, $rule);
        $type    = $kind->hasImageVariants() ? $this->imageTypeOf($profile, $req->mimeType) : null;
        if ($type === null) {
            return $this->replaceBytes($doc, $bytes, $req, $ext, $kind, $profile, null);
        }

        $probe = $this->tempCopy($bytes);
        try {
            return $this->typed($probe, $type, $req->imageChoice ?? $this->storedChoice($doc), $req->adjustEach,
                fn (?array $typed): Document => $this->replaceBytes($doc, $bytes, $req, $ext, $kind, $profile, $typed));
        } finally {
            @unlink($probe);
        }
    }

    /**
     * @param array{type: ImageProfile, compute: bool, choice: ?ImageChoice}|null $typed
     */
    private function replaceBytes(Document $doc, string $bytes, SaveRequest $req, string $ext, DocumentKind $kind, ?ImageProfile $profile, ?array $typed, ?PassContent $passed = null): Document
    {
        $id           = (int) $doc->getId();
        $showOriginal = $this->showOriginalIn($profile, $req->showOriginal);

        // Bytes first: clear ALL old blob files (a shrinking variant set must not leave
        // orphans), then write the new original + derivatives.
        $this->blob->delete($id);
        $this->blob->put($id, BlobStorage::ORIGINAL, $ext, $bytes);

        $doc->setWidth(null);
        $doc->setHeight(null);
        $variants = [];
        $doc->setTransparent($kind->hasImageVariants() && $passed === null ? $this->transparencyOf($id, $ext, $req->mimeType) : null);
        if ($kind->hasImageVariants()) {
            $orientation = $this->orientationOf($id, $ext, $req->mimeType);
            $size        = @getimagesizefromstring($bytes);
            if ($size !== false) {
                $doc->setWidth($size[0] ?? null);
                $doc->setHeight($size[1] ?? null);
                $this->orientDimensions($doc, $orientation);
            }
            if ($typed !== null) {
                $doc->setProfile($typed['type']->name);
                $variants = $this->imageTypeVariants($doc, $bytes, $orientation, $typed, $req->createdBy);
            } else {
                $variants = $this->generateVariants($id, $ext, $bytes, $passed !== null ? $this->adminPreviewSpecs() : $this->legacySpecs($profile, $showOriginal), $orientation);
                $this->dropImageRecordIn($doc, $profile);
            }
        } else {
            [$variants, $w, $h] = $this->posterVariants($id, $kind, $req, $profile, $showOriginal);
            $doc->setWidth($passed !== null ? $passed->width : $w);
            $doc->setHeight($passed !== null ? $passed->height : $h);
        }

        $this->endKept($doc, $profile, $typed !== null);
        if ($typed === null && $passed === null) {
            $this->endUnknownName($doc, $profile);
        }
        $this->recordPassed($doc, $passed);
        $doc->setMimeType($req->mimeType);
        $doc->setKind($kind->value);
        $doc->setSizeBytes(strlen($bytes));
        $doc->setChecksum(hash('sha256', $bytes));
        $doc->setShowOriginal($showOriginal);
        $doc->setVariants($variants);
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
            posterBytes: $req->posterBytes,
            imageChoice: $req->imageChoice,
            adjustEach: $req->adjustEach,
        ));
    }

    /** {@see rebuildVariants} outcomes. */
    public const REBUILD_NOT_IMAGE   = 'not-image';   // no image original (a video's poster source is not stored)
    public const REBUILD_NO_ORIGINAL = 'no-original'; // the original blob is missing or unreadable
    public const REBUILD_SKIPPED     = 'skipped';     // GD could not decode it or it does not fit the memory limit
    public const REBUILD_UNCHANGED   = 'unchanged';   // the stored variants are already what the rules produce
    public const REBUILD_CHANGED     = 'changed';     // at least one variant differs, is new or is no longer produced
    public const REBUILD_KEPT        = 'kept';        // kept stock ({@see Document::isKept()}) — left untouched, also by `$reencode`
    public const REBUILD_COLLISION   = 'collision';   // image type: another picture of the folder has the same slug — left untouched (§9, Q8)

    /**
     * Recompute the image variants of an EXISTING document from its stored original, by the
     * rules as they stand now: the profile the folder gives this picture ({@see FolderRule}), the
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
     * **Image types** (DMS-IMAGE-OUT-001, §8): an eligible picture that follows an image type — its
     * own while the folder's list has it, else the one its shape speaks for — is decided by its RECORD, not its bytes — same profile, every size
     * with the size, `ext`, `q` and `sharpen` the three levels give now (the stored choice
     * included), no surplus row, the best engine's NAME and `Imaging::PIPELINE` as recorded. An
     * engine version update or a copy on another machine rewrites nothing and moves no `?v=`
     * token; `$reencode` forces the computation. The stored crop is kept while it fits the type,
     * else the centre crop is taken and marked. A variant whose ext changed or that vanished
     * leaves no blob behind. A picture with the slug of another picture of its folder is left
     * untouched ({@see REBUILD_COLLISION}). A transparent picture whose type writes JPG is left
     * as it is ({@see REBUILD_SKIPPED}): it waits for «Bild anpassen» (§15 Q2). `reason` names why
     * a row changes. A document whose folder is no image type (any more) follows the byte
     * comparison and loses its `image` record (stage 5: a stale record let the original into the
     * srcset). The computation and the writes run under the installation's lock.
     *
     * **Kept stock** ({@see Document::isKept()}) is left as it is, whatever the caller asks
     * ({@see REBUILD_KEPT}): every recomputation passes here, so this is the one gate. The person's
     * choice takes the mark off first ({@see DocumentService::computeKept()}).
     *
     * `$beforeWrite` is called once, before the first byte changes and only when something
     * does: the caller drops the static copies there, which afterwards could no longer be
     * derived from the old variant names ({@see DocumentService::invalidateMaterialized}).
     *
     * @param (\Closure(Document): void)|null $beforeWrite
     * @return array{status: string, before: array<string, int>, after: array<string, int>, orientation: int, reason: string}
     *         variant name => bytes, as stored before and as the rules produce (empty in the
     *         trial run of an image type: nothing is computed to decide); the original's EXIF
     *         orientation (1 = as stored); why it changes
     */
    public function rebuildVariants(Document $doc, bool $apply, ?\Closure $beforeWrite = null, bool $reencode = false): array
    {
        $id     = (int) $doc->getId();
        $ext    = $doc->getExt();
        $old    = $doc->getVariants();
        $before = self::bytesOf($old);
        $orientation = 1;
        $result      = static function (string $status, array $after = [], string $reason = '') use ($before, &$orientation): array {
            return ['status' => $status, 'before' => $before, 'after' => $after, 'orientation' => $orientation, 'reason' => $reason];
        };

        $kind = DocumentKind::tryFrom($doc->getKind());
        if ($kind === null || !$kind->hasImageVariants()) {
            return $result(self::REBUILD_NOT_IMAGE);
        }
        if ($doc->isKept()) {
            return $result(self::REBUILD_KEPT, [], 'taken over as it is: computed when a person chooses or adjusts it');
        }
        $rule = $this->folderRules()->of($doc->getFolderId());
        if ($rule->passTypeOf($doc) !== null) {
            return $result(self::REBUILD_SKIPPED, [], 'passed through: nothing to compute');
        }
        if ($rule->list !== null && $rule->list->imageTypes === []) {
            // It lay there before the list came: it keeps its sizes, no image type applies there and
            // the Drive ladder would take them away.
            return $result(self::REBUILD_SKIPPED, [], 'the folder\'s list has no image type');
        }
        // The shape is read from the file: a record from before the EXIF orientation may name the unturned size.
        $path    = $rule->list !== null ? $this->blob->path($id, BlobStorage::ORIGINAL, $ext) : null;
        $profile = $rule->imageProfileFor($doc, $path !== null ? $this->displaySize($path, $doc->getMimeType()) : null);

        $type = !$doc->showOriginal() ? $this->imageTypeOf($profile, $doc->getMimeType()) : null;
        if ($type !== null) {
            $path = $this->blob->path($id, BlobStorage::ORIGINAL, $ext);
            if ($path === null) {
                return $result(self::REBUILD_NO_ORIGINAL);
            }
            $info = $this->inspect($path, refuse: false);
            if ($info !== null && !$info->withinLimits()) {
                return $result(self::REBUILD_SKIPPED, [], 'above the pixel limit');
            }
            if ($info !== null) {
                $orientation = $this->orientationOf($id, $ext, $doc->getMimeType());

                return $this->rebuildImageType($doc, $type, $path, $orientation, $apply, $beforeWrite, $reencode, $result, $info->alpha);
            }
            // Animated, or not a still JPEG / PNG / WebP by content: the `admin` ladder, as on upload.
        }

        $bytes = $this->blob->get($id, BlobStorage::ORIGINAL, $ext);
        if ($bytes === null) {
            return $result(self::REBUILD_NO_ORIGINAL);
        }

        $orientation = $this->orientationOf($id, $ext, $doc->getMimeType());
        $size        = @getimagesizefromstring($bytes);
        $generated   = $this->imageProcessor->generate($bytes, $ext, $this->legacySpecs($profile, $doc->showOriginal()), $orientation);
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
        // A record of an image type the folder no longer has (it went back to a legacy profile,
        // or the profile lost its `format`): the variants are legacy now, the record goes with
        // them — left behind, it would make the srcset and the marks read stale type rows.
        $staleRecord = $doc->getImage() !== [];
        if ($changed === [] && $orphans === [] && !$dimsChanged && !$staleRecord) {
            return $result(self::REBUILD_UNCHANGED, $after);
        }
        $reason = $staleRecord ? 'image type record dropped' : '';
        if (!$apply) {
            return $result(self::REBUILD_CHANGED, $after, $reason);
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
        $doc->setProfile($profile?->name);
        if ($staleRecord) {
            $doc->setImage([]);
        }
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();
        // A variant that came back to the source format (its folder is no image type any more)
        // leaves no blob of its former ext behind; in a legacy-only installation nothing changes ext.
        $this->removeStaleBlobs($id, $ext, $old, $metas);

        return $result(self::REBUILD_CHANGED, $after, $reason);
    }

    /**
     * The image-type branch of {@see rebuildVariants()}: decided by the record, computed in full
     * under the lock before the first write, written at once.
     *
     * @param \Closure(string, array<string, int>=, string=): array $result
     */
    private function rebuildImageType(Document $doc, ImageProfile $type, string $path, int $orientation, bool $apply, ?\Closure $beforeWrite, bool $reencode, \Closure $result, bool $alpha = false): array
    {
        $id  = (int) $doc->getId();
        $ext = $doc->getExt();
        $old = $doc->getVariants();

        // Two pictures on one variant address (§9, Q8): neither is touched until one is renamed.
        foreach ($this->em->getRepository(Document::class)->findByFolder($doc->getFolderId()) as $sibling) {
            if ($sibling->getId() !== $doc->getId() && !$sibling->isDeleted() && $sibling->getSlug() === $doc->getSlug()
                && $sibling->getKind() === DocumentKind::Image->value) {
                return $result(self::REBUILD_COLLISION, [], 'address collision with document ' . $sibling->getId() . ' (' . $sibling->getOriginalName() . ')');
            }
        }

        $size = @getimagesize($path);
        [$width, $height] = $size !== false
            ? GdImageProcessor::orientedSize((int) $size[0], (int) $size[1], $orientation)
            : [$doc->getWidth(), $doc->getHeight()];
        if ($width === null || $height === null) {
            return $result(self::REBUILD_SKIPPED, [], 'size not readable');
        }
        $dimsChanged = $width !== $doc->getWidth() || $height !== $doc->getHeight();

        $image   = $doc->getImage();
        $reasons = [];
        $choice  = null;
        if (is_array($image['choice'] ?? null) && $image['choice'] !== []) {
            try {
                $choice = ImageChoice::fromArray($image['choice']);
            } catch (\InvalidArgumentException) {
                $reasons[] = 'stored choice invalid, dropped';
            }
        }
        $renderer = $this->renderer();
        $settings = $renderer->settings($type, $choice);
        // A transparent picture into a JPG type (§15 Q2): never flattened silently. It keeps its
        // state («Fassungen fehlen» or «Typ passt nicht zum Ordner») until a person picks PNG
        // or WebP in «Bild anpassen».
        if ($settings->format === 'jpg' && $alpha && $this->isTransparent($path)) {
            return $result(self::REBUILD_SKIPPED, [], 'transparent picture into jpg: waits for «Bild anpassen»');
        }
        $aspect   = $type->aspect();
        $crop     = $image['crop'] ?? null;
        $cropAuto = ($image['cropAuto'] ?? false) === true;
        $keep     = $image !== [] && ($crop === null
            ? ImageTypeRenderer::centreCrop($width, $height, $aspect) === null
            : ImageTypeRenderer::fitsCrop($crop, $width, $height, $aspect));
        if (!$keep) {
            $crop     = ImageTypeRenderer::centreCrop($width, $height, $aspect);
            $cropAuto = $crop !== null;
            if ($crop !== null) {
                $reasons[] = 'new auto crop';
            }
        }
        $planned = $renderer->plan($type, $settings, $crop['w'] ?? $width, $crop['h'] ?? $height);
        $engine  = $renderer->engineFor($settings);

        if ($image === []) {
            $reasons[] = 'no image record';
        } elseif (($image['engine'] ?? null) === null) {
            $reasons[] = 'sizes missing';
        } else {
            if ($image['engine'] !== $engine) {
                $reasons[] = 'engine ' . $image['engine'] . ' -> ' . $engine;
            }
            if (($image['pipeline'] ?? null) !== Imaging::PIPELINE) {
                $reasons[] = 'pipeline ' . var_export($image['pipeline'] ?? null, true) . ' -> ' . Imaging::PIPELINE;
            }
        }
        if ($doc->getProfile() !== $type->name) {
            $reasons[] = 'profile ' . ($doc->getProfile() ?? '-') . ' -> ' . $type->name;
        }
        if ($dimsChanged) {
            $reasons[] = 'dimensions';
        }
        if ($reencode) {
            $reasons[] = 're-encode';
        }
        $rowReasons = [];
        foreach ($planned as $name => $row) {
            $stored = $old[$name] ?? null;
            if (!is_array($stored)) {
                $rowReasons['sizes'] = 'sizes missing';
                continue;
            }
            $storedExt = !empty($stored['ext']) ? (string) $stored['ext'] : $ext;
            if ($storedExt !== $row['ext']) {
                $rowReasons['format'] = 'format ' . $storedExt . ' -> ' . $row['ext'];
                continue;
            }
            if ((int) ($stored['w'] ?? 0) !== $row['w'] || (int) ($stored['h'] ?? 0) !== $row['h']) {
                $rowReasons['size'] = 'size';
            }
            if (($stored['q'] ?? null) !== $row['q']) {
                $rowReasons['quality'] = 'quality';
            }
            if (($stored['sharpen'] ?? null) !== $row['sharpen']) {
                $rowReasons['sharpen'] = 'sharpening';
            }
        }
        $adminNames = [ImageProfileRegistry::ADMIN_THUMB, ImageProfileRegistry::ADMIN_PREVIEW];
        $surplus    = array_values(array_diff(array_map('strval', array_keys($old)), array_map('strval', array_keys($planned)), $adminNames));
        if ($surplus !== []) {
            $rowReasons['surplus'] = 'surplus ' . implode('/', $surplus);
        }
        $reasons    = array_values(array_unique(array_merge($reasons, array_values($rowReasons))));
        $typeChange = $reasons !== [];

        // The Drive previews stay GD's, compared by bytes like any legacy variant.
        $bytes = @file_get_contents($path);
        $admin = $bytes !== false ? $this->imageProcessor->generate($bytes, $ext, $this->adminPreviewSpecs(), $orientation) : [];
        unset($bytes);
        $adminChanged = [];
        foreach ($admin as $name => $pv) {
            $oldExt = is_array($old[$name] ?? null) && !empty($old[$name]['ext']) ? (string) $old[$name]['ext'] : $ext;
            if (!isset($old[$name]) || $oldExt !== $pv->ext || $this->blob->get($id, $name, $oldExt) !== $pv->bytes) {
                $adminChanged[] = (string) $name;
            }
        }
        $previewFallback = $admin === []
            && (!isset($old[ImageProfileRegistry::ADMIN_THUMB]) || !isset($old[ImageProfileRegistry::ADMIN_PREVIEW]))
            && $renderer->previewsWithoutGd($doc->getMimeType());
        if ($adminChanged !== [] || $previewFallback) {
            $reasons[] = 'drive previews';
        }

        if ($reasons === []) {
            return $result(self::REBUILD_UNCHANGED, self::bytesOf($old));
        }
        $reason = implode(', ', $reasons);
        if (!$apply) {
            return $result(self::REBUILD_CHANGED, [], $reason);
        }

        return $this->lock()->run(function () use ($doc, $type, $path, $orientation, $beforeWrite, $result, $reason, $id, $ext, $old, $image, $choice, $settings, $crop, $cropAuto, $width, $height, $planned, $admin, $adminChanged, $adminNames, $previewFallback, $typeChange, $renderer): array {
            // Computed in full before the first byte is written: no half set.
            $rendered = $typeChange ? $renderer->render($path, $orientation, $crop, $width, $height, $type, $settings) : null;
            $previews = $previewFallback ? $this->previewsWithoutGd($id, $path, $orientation, $doc->getMimeType()) : [];

            if ($beforeWrite !== null) {
                $beforeWrite($doc);
            }
            $metas = $old;
            foreach ($adminChanged as $name) {
                $this->blob->put($id, $name, $admin[$name]->ext, $admin[$name]->bytes);
                $metas[$name] = $admin[$name]->toMeta();
            }
            foreach ($previews as $name => $pv) {
                $this->blob->put($id, $name, $pv->ext, $pv->bytes);
                $metas[$name] = $pv->toMeta();
            }
            if ($rendered !== null) {
                foreach (array_keys($old) as $name) {
                    if (!isset($planned[$name]) && !in_array((string) $name, $adminNames, true)) {
                        unset($metas[$name]);
                    }
                }
                foreach ($rendered['variants'] as $name => $pv) {
                    $this->blob->put($id, $name, $pv->ext, $pv->bytes);
                    $metas[$name] = $pv->toMeta();
                }
                // The stale-edit stamp moves only when crop or choice do.
                $sameEdit = $image !== [] && ($image['crop'] ?? null) === $crop && ($image['choice'] ?? []) === self::choiceArray($choice);
                $doc->setImage([
                    'crop'          => $crop,
                    'cropAuto'      => $cropAuto,
                    'choice'        => self::choiceArray($choice),
                    'engine'        => $rendered['engine'],
                    'engineVersion' => $rendered['engineVersion'],
                    'pipeline'      => Imaging::PIPELINE,
                    'colour'        => $rendered['colourConverted'],
                    'by'            => $sameEdit ? ($image['by'] ?? null) : null,
                    'at'            => $sameEdit ? ($image['at'] ?? gmdate('c')) : gmdate('c'),
                ]);
                unset(self::$imageFailures[$id]);
            }
            $doc->setVariants($metas);
            $doc->setWidth($width);
            $doc->setHeight($height);
            $doc->setProfile($type->name);
            $doc->setUpdatedAt(gmdate('c'));
            $this->em->persist($doc);
            $this->em->flush();
            $this->removeStaleBlobs($id, $ext, $old, $metas);

            return $result(self::REBUILD_CHANGED, self::bytesOf($metas), $reason);
        });
    }

    /**
     * The image type a picture gets in a folder with a list, judged from the file before anything is
     * stored: a still JPEG, PNG or WebP by its content, the type by its shape in display orientation.
     *
     * @param string      $path the file as it arrived
     * @param string|null $own  the type of the entry it replaces: kept while the list has it
     * @throws \RuntimeException the list does not take it, with what it takes; above the pixel limit
     */
    private function listedImageType(FolderTypeList $list, SaveRequest $req, string $path, ?string $own = null): ImageProfile
    {
        $ext  = strtolower(pathinfo($req->originalName, PATHINFO_EXTENSION));
        $kind = $list->imageTypes !== [] && !FolderTypeList::isVideoName($req->originalName) && ImageTypeRenderer::isEligibleMime($req->mimeType)
            ? $this->types->kindFor($req->mimeType, $ext)
            : null;
        $size = $kind === DocumentKind::Image && $this->inspect($path, refuse: true) !== null ? $this->displaySize($path, $req->mimeType) : null;
        $type = $size === null ? null : match (true) {
            $req->profile !== null                       => $list->imageTypes[$req->profile] ?? null, // trusted code naming one
            isset($list->imageTypes[(string) $own])      => $list->imageTypes[(string) $own],
            default                                      => $list->imageTypeFor(...$size),
        };

        // The one file a pass-through type names that ends here and is no still JPEG, PNG or WebP.
        $still = $ext === 'gif' && $kind === null && $list->passTypeNaming($ext) !== null;

        return $type ?? throw new \RuntimeException($list->refusal($still ? 'Ein GIF ohne Bewegung geht hier nicht durch: bitte als JPG, PNG oder WebP hochladen.' : ''));
    }

    /**
     * What a file is that a pass-through type of the list takes unchanged ({@see FolderTypeList::passTypeFor()}),
     * or null = the image and video types judge it. Read from the content, before anything is stored.
     *
     * @param string      $ext   the extension it is stored under
     * @param string|null $asked the type trusted code names; another one is refused
     * @param string|null $own   the type of the entry it replaces: while the list has it the entry keeps it,
     *                           and the new file must be one that this type takes
     * @throws \RuntimeException it is not taken, with what the folder takes and why
     */
    private function passed(FolderTypeList $list, string $ext, string $path, ?string $asked = null, ?string $own = null): ?PassContent
    {
        if ($list->passTypes === []) {
            return null;
        }
        $type = $list->passTypeFor($ext, static fn (): bool => PassContent::isStill($path));
        if ($own !== null && $list->has($own) && (isset($list->passTypes[$own]) ? $own : null) !== $type?->name) {
            throw new \RuntimeException($list->refusal('Der Eintrag behält seinen Typ, und dieser nimmt die neue Datei nicht.'));
        }
        if ($type === null) {
            return null;
        }
        if ($asked !== null && $asked !== $type->name) {
            throw new \RuntimeException($list->refusal());
        }
        try {
            return PassContent::read($type, $ext, $path, $this->types);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException($list->refusal($e->getMessage()), 0, $e);
        }
    }

    /**
     * The new file of an entry that was passed through, in a folder WITHOUT a list: the type it came with
     * judges it, or null = it was not passed through. An entry never carries a type that has not read its bytes.
     *
     * @param string|null $asked the type trusted code names; another one is refused
     * @throws \RuntimeException the type does not take the file, with its reason
     */
    private function passedAgain(Document $doc, FolderRule $rule, string $path, ?string $asked): ?PassContent
    {
        $type = $rule->passTypeOf($doc);
        if ($type === null) {
            return null;
        }
        $refusal = "Der Eintrag behält seinen Typ «{$type->label()}», und dieser nimmt die neue Datei nicht.";
        if (!$type->names($doc->getExt()) || ($asked !== null && $asked !== $type->name)) {
            throw new \RuntimeException($refusal);
        }
        try {
            return PassContent::read($type, $doc->getExt(), $path, $this->types);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException("{$refusal} {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * New bytes that no type judged: a recorded name the partition does not know as an image profile goes. It
     * may be a pass-through type of another partition, or of a config that had it before and has it again later.
     */
    private function endUnknownName(Document $doc, ?ImageProfile $profile): void
    {
        $ident = $this->folderRules()->of($doc->getFolderId())->ident;
        $name  = $doc->getProfile();
        if ($name !== null && $doc->getImage() === [] && ($ident === null || !$this->profiles->has($ident, $name))) {
            $doc->setProfile($profile?->name);
        }
    }

    /** The record of a stored file that passed through: what it was read as, its type, and nothing computed. */
    private function recordPassed(Document $doc, ?PassContent $passed): void
    {
        if ($passed !== null) {
            $doc->setProfile($passed->type->name);
            $doc->setImage([]);
            $doc->setMimeType($passed->mime);
            $doc->setKind($passed->kind->value);
            $doc->setWidth($passed->width ?? $doc->getWidth());
            $doc->setHeight($passed->height ?? $doc->getHeight());
        }
    }

    /**
     * Whether a stored document passes through in a folder, judged on its file as an upload there; its record
     * then names the type. Only the fields are set, no byte changes and nothing is written: the caller persists.
     *
     * @return bool false = the image and video types judge it, or the folder has no list
     * @throws \RuntimeException the list's pass-through type does not take the file
     */
    public function passInto(Document $doc, int $folderId): bool
    {
        $passed = $this->passedIn($doc, $this->folderRules()->of($folderId)->list);
        $this->recordPassed($doc, $passed);

        return $passed !== null;
    }

    private function passedIn(Document $doc, ?FolderTypeList $list): ?PassContent
    {
        $path = $list !== null && !$doc->isDisplayVideo() ? $this->blob->path((int) $doc->getId(), BlobStorage::ORIGINAL, $doc->getExt()) : null;

        return $path === null ? null : $this->passed($list, $doc->getExt(), $path);
    }

    /**
     * The byte replace of a document empties its whole blob directory: a display video would lose every
     * other size.
     *
     * @throws \RuntimeException
     */
    private function assertReplaceable(Document $doc): void
    {
        if ($doc->isDisplayVideo()) {
            throw new \RuntimeException(self::displayVideoRefusal($doc->getDisplayName()));
        }
    }

    /** What an ordinary overwrite of a display video answers. */
    public static function displayVideoRefusal(string $name): string
    {
        return "«{$name}» ist ein Video mit Videotyp. Seine Dateien werden über «Video zuordnen» ersetzt.";
    }

    /**
     * Why a stored document may not move into a folder, or null (folder-key-bauplan §3.3). A folder
     * without a list takes everything. With one: a display video whose type the list has (the server
     * converts none), what one of its pass-through types takes, and every still picture when it has
     * image types — a type the list does not have is computed anew as the one the picture's shape speaks for.
     */
    public function moveRefusal(Document $doc, int $folderId): ?string
    {
        $rule = $this->folderRules()->of($folderId);
        if ($rule->list === null) {
            return null;
        }
        if ($doc->isDisplayVideo()) {
            return $rule->videoTypeFor($doc) !== null ? null : $rule->list->refusal();
        }
        try {
            if ($this->passedIn($doc, $rule->list) !== null) {
                return null;
            }
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        if ($rule->passTypeOf($doc) !== null) {
            $doc = clone $doc; // it passed where it lies; here the image types judge it by its shape
            $doc->setProfile(null);
        }
        $path = $rule->imageProfileFor($doc) !== null ? $this->blob->path((int) $doc->getId(), BlobStorage::ORIGINAL, $doc->getExt()) : null;

        return $path !== null && $this->inspect($path, refuse: false) !== null ? null : $rule->list->refusal();
    }

    /**
     * One file into a list with video types without the window (no script, an importer, a module):
     * probed, and stored under the type and size its dimensions speak for ({@see FolderTypeList::videoTypeFor()},
     * {@see VideoType::sizeFor()}), without a poster. The probe decides, not the sniffed MIME.
     *
     * @throws \RuntimeException no MP4, or it fits no size (nothing stored)
     */
    private function saveSingleVideo(FolderTypeList $list, UploadedFile $file, SaveRequest $req, ?string $checksum, bool $isHttpUpload): Document
    {
        $info = Mp4Probe::probe($file->tmpPath);
        $type = $list->videoTypeFor([$info]);
        if ($type === null) {
            throw new \RuntimeException($list->refusal($list->videoReasons($info)));
        }
        $size = (string) $type->sizeFor($info->width, $info->height);

        return $this->saveVideoSet($type, [$size => VideoFile::of($file, $info, $checksum, null, $isHttpUpload)], $req);
    }

    /**
     * Store a NEW display video (video-type-bauplan §6): one document, the file with the most pixels as
     * its original, every other size as a variant, the posters computed. The files are MOVED. The
     * caller has judged every file for its size and checked the frames ({@see VideoTypeService}). When a
     * write fails the record goes again and the files return to where they waited.
     *
     * @param array<string, VideoFile> $files size of the type => its file, at least one
     * @param SaveRequest $req folder, display name, owner, source …; its file name, MIME, profile and poster are not read
     * @param float|null $posterAt the second the frames were taken at
     * @throws \Z77\Module\Dms\Images\ComputationBusy
     */
    public function saveVideoSet(VideoType $type, array $files, SaveRequest $req, ?float $posterAt = null): Document
    {
        $this->assertFolderTarget($req->folderId);
        $leading = self::leadingOf($files);

        return $this->lock()->run(function () use ($type, $files, $req, $posterAt, $leading): Document {
            $lead    = $files[$leading];
            $posters = $this->renderVideoPosters($type, $files, $leading);
            $name    = $req->displayName !== '' ? $req->displayName : $lead->name;
            $now     = gmdate('c');

            $doc = new Document();
            $doc->setFolderId($req->folderId);
            $doc->setDisplayName($name);
            $doc->setSource($req->source);
            $doc->setRetentionUntil($req->retentionUntil);
            $doc->setMeta($req->meta);
            $doc->setOwnerId($req->ownerId ?? $req->createdBy);
            $doc->setActive($req->active);
            $doc->setSortKey($this->em->getRepository(Document::class)->nextSortKey($req->folderId));
            // The name is a person's text («Version 2.1»): only a real file extension is dropped from it.
            $doc->setSlug($this->uniqueSlug(preg_replace(['/\.mp4$/iD', '#[/\\\\]#'], ['', ' '], $name) . '.' . VideoSet::EXT, $req->folderId, VideoSet::EXT, $this->folderRules()->of($req->folderId)->slugIgnoresExt()));
            $doc->setCreatedBy($req->createdBy);
            $doc->setCreatedAt($now);
            $doc->setUpdatedAt($now);
            $this->describeLeadingFile($doc, $lead);
            $variants = array_map(static fn ($pv): array => $pv->toMeta(), $posters);
            foreach ($files as $size => $file) {
                if ($size !== $leading) {
                    $variants[$size] = self::videoRow($file);
                }
            }
            $doc->setVariants($variants);
            $doc->setProfile($type->name);
            $doc->setVideo([
                'leading'  => $leading,
                'names'    => array_map(static fn (VideoFile $file): string => $file->name, $files),
                'posterAt' => $posters !== [] ? $posterAt : null,
                'by'       => $req->createdBy,
                'at'       => self::editStamp(),
            ]);
            $this->em->persist($doc);
            $this->em->flush();
            $id = (int) $doc->getId();

            $moved = [];
            try {
                foreach ($posters as $variant => $pv) {
                    $this->blob->put($id, (string) $variant, $pv->ext, $pv->bytes);
                }
                foreach ($files as $size => $file) {
                    $variant = $size === $leading ? BlobStorage::ORIGINAL : (string) $size;
                    $this->blob->putFile($id, $variant, VideoSet::EXT, $file->path, $file->isHttpUpload);
                    $moved[$variant] = $file->path;
                }
            } catch (\Throwable $e) {
                foreach ($moved as $variant => $path) {
                    $stored = $this->blob->path($id, $variant, VideoSet::EXT);
                    if ($stored !== null && !is_file($path)) {
                        @rename($stored, $path);
                    }
                }
                $this->blob->delete($id);
                $this->em->remove($doc);
                throw $e;
            }

            ActivityLog::document($req->source === 'generated' ? ActivityEvent::DOCUMENT_GENERATED : ActivityEvent::DOCUMENT_UPLOADED, $id, $req->folderId);

            return $doc;
        });
    }

    /**
     * Change the files of a stored display video (video-type-bauplan §6): afterwards the set is exactly
     * `$assignment`. A stored file is named by the size it fills now and stays, or changes its size
     * name; a {@see VideoFile} is added or takes the place of what was there; a size that is not named
     * goes with its poster. Identity, slug and access stay.
     *
     * The leading file never goes away silently: `$leading` is the size the stored original fills
     * from now on, or the size whose NEW file replaces it in place. The caller has judged every file,
     * asked for the right, compared the stamp under the lock and passes the size.
     *
     * @param array<string, VideoFile|string> $assignment size => a new file, or the stored size it is taken from
     * @param \Closure(Document): void $beforeWrite drops the static copies BEFORE the variant map changes
     * @throws \RuntimeException a stored file is missing (nothing written)
     */
    public function changeVideoSet(Document $doc, VideoType $type, array $assignment, string $leading, ?float $posterAt, ?int $by, \Closure $beforeWrite): void
    {
        $set = VideoSet::of($doc);
        if ($set === null || !isset($assignment[$leading])
            || (is_string($assignment[$leading]) && $assignment[$leading] !== $set->leading)
            || (!is_string($assignment[$leading]) && in_array($set->leading, $assignment, true))) {
            throw new \LogicException('SaveService: the leading file of a video set must stay or be replaced.');
        }

        $this->lock()->run(function () use ($doc, $set, $type, $assignment, $leading, $posterAt, $by, $beforeWrite): void {
            $id      = (int) $doc->getId();
            $old     = $doc->getVariants();
            $new     = array_filter($assignment, 'is_object');
            $posters = $this->renderVideoPosters($type, $new, $leading);
            $metas   = [];
            $moves   = []; // [from, to, ext] of stored blobs whose size gets another name
            $names   = [];
            foreach ($assignment as $size => $source) {
                if (is_object($source)) {
                    $names[$size] = $source->name;
                    if ($size !== $leading) {
                        $metas[$size] = self::videoRow($source);
                    }
                    continue;
                }
                $names[$size] = $set->files[$source]['name'];
                $blobs = [VideoSet::POSTER_PREFIX . $source => VideoSet::POSTER_PREFIX . $size];
                if ($size !== $leading) {
                    $blobs[$source] = $size;
                }
                foreach ($blobs as $from => $to) {
                    if (!isset($old[$from])) {
                        continue;
                    }
                    $metas[$to] = $old[$from];
                    if ($from !== $to) {
                        $ext = (string) ($old[$from]['ext'] ?? VideoSet::EXT);
                        if ($this->blob->path($id, (string) $from, $ext) === null) {
                            throw new \RuntimeException("SaveService: the stored file '{$from}' of document {$id} is missing.");
                        }
                        $moves[] = [(string) $from, (string) $to, $ext];
                    }
                }
            }
            // The Drive previews show the leading file: they stay with it.
            if (is_string($assignment[$leading])) {
                $metas += array_intersect_key($old, [ImageProfileRegistry::ADMIN_THUMB => true, ImageProfileRegistry::ADMIN_PREVIEW => true]);
            }

            $beforeWrite($doc);
            // Two sizes may exchange their files: first all aside (no size name holds an underscore), then in place.
            foreach ($moves as [$from, $to, $ext]) {
                $this->blob->putFile($id, '_' . $to, $ext, (string) $this->blob->path($id, $from, $ext), false);
            }
            foreach ($moves as [, $to, $ext]) {
                $this->blob->putFile($id, $to, $ext, (string) $this->blob->path($id, '_' . $to, $ext), false);
            }
            foreach ($new as $size => $file) {
                $this->blob->putFile($id, $size === $leading ? BlobStorage::ORIGINAL : (string) $size, VideoSet::EXT, $file->path, $file->isHttpUpload);
            }
            foreach ($posters as $variant => $pv) {
                $this->blob->put($id, (string) $variant, $pv->ext, $pv->bytes);
                $metas[$variant] = $pv->toMeta();
            }

            if (isset($new[$leading])) {
                $this->describeLeadingFile($doc, $new[$leading]);
            }
            $hasPoster = array_filter(array_keys($metas), static fn ($name): bool => str_starts_with((string) $name, VideoSet::POSTER_PREFIX)) !== [];
            $doc->setVariants($metas);
            $doc->setProfile($type->name);
            $doc->setKept(null);
            $doc->setVideo([
                'leading'  => $leading,
                'names'    => $names,
                'posterAt' => $posters !== [] ? $posterAt : ($hasPoster ? $set->posterAt : null),
                'by'       => $by,
                'at'       => self::editStamp(),
            ]);
            $this->saveChangedVideo($doc, $old);
        });
    }

    /**
     * Another poster for ONE stored size of a display video; for the leading size the Drive previews
     * follow. The caller has checked the frame against the stored file, asked for the right and
     * compared the stamp under the lock.
     *
     * @param \Closure(Document): void $beforeWrite as in {@see changeVideoSet()}
     * @return bool false = the picture could not be computed; nothing was written
     */
    public function replaceVideoPoster(Document $doc, VideoType $type, string $size, string $frame, ?float $posterAt, ?int $by, \Closure $beforeWrite): bool
    {
        return $this->lock()->run(function () use ($doc, $type, $size, $frame, $posterAt, $by, $beforeWrite): bool {
            $posters = $this->renderFrame($type, $size, $frame, $size === ($doc->getVideo()['leading'] ?? null));
            if ($posters === []) {
                return false;
            }
            $beforeWrite($doc);
            $old   = $doc->getVariants();
            $metas = $old;
            foreach ($posters as $variant => $pv) {
                $this->blob->put((int) $doc->getId(), (string) $variant, $pv->ext, $pv->bytes);
                $metas[$variant] = $pv->toMeta();
            }
            $doc->setVariants($metas);
            $doc->setVideo(['posterAt' => $posterAt, 'by' => $by, 'at' => self::editStamp()] + $doc->getVideo());
            $this->saveChangedVideo($doc, $old);

            return true;
        });
    }

    /** @param array<string, array<string, mixed>> $old the variant rows before the change */
    private function saveChangedVideo(Document $doc, array $old): void
    {
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();
        $this->removeStaleBlobs((int) $doc->getId(), VideoSet::EXT, $old, $doc->getVariants());
        ActivityLog::document(ActivityEvent::DOCUMENT_VIDEO_CHANGED, (int) $doc->getId(), $doc->getFolderId());
    }

    /**
     * The file that becomes the original of a new set: the most pixels, then the most bytes.
     *
     * @param array<string, VideoFile> $files
     */
    public static function leadingOf(array $files): string
    {
        $leading = null;
        foreach ($files as $size => $file) {
            $rank = [$file->info->width * $file->info->height, $file->bytes];
            if ($leading === null || $rank > $best) {
                [$leading, $best] = [(string) $size, $rank];
            }
        }

        return $leading ?? throw new \InvalidArgumentException('SaveService: a video set needs at least one file.');
    }

    /** The document's own fields describe its original, for a display video the leading file. */
    private function describeLeadingFile(Document $doc, VideoFile $file): void
    {
        $doc->setOriginalName($file->name);
        $doc->setExt(VideoSet::EXT);
        $doc->setMimeType(VideoSet::MIME);
        $doc->setKind(DocumentKind::Video->value);
        $doc->setSizeBytes($file->bytes);
        $doc->setChecksum($file->sha256);
        $doc->setWidth($file->info->width);
        $doc->setHeight($file->info->height);
    }

    /** @return array{w: int, h: int, bytes: int, ext: string, sum: string} the variant row of a size file */
    private static function videoRow(VideoFile $file): array
    {
        return [
            'w'     => $file->info->width,
            'h'     => $file->info->height,
            'bytes' => $file->bytes,
            'ext'   => VideoSet::EXT,
            'sum'   => substr($file->sha256, 0, 8),
        ];
    }

    /**
     * @param array<string, VideoFile> $files
     * @return array<string, \Z77\Module\Dms\Images\ProcessedVariant> variant name => poster; a file without a usable frame has none
     */
    private function renderVideoPosters(VideoType $type, array $files, string $leading): array
    {
        $posters = [];
        foreach ($files as $size => $file) {
            if ($file->poster !== null) {
                $posters += $this->renderFrame($type, (string) $size, $file->poster, $size === $leading);
            }
        }

        return $posters;
    }

    /**
     * The poster of one size, as wide as its frame but at most twice the configured width, and from the
     * leading file's frame the Drive previews. [] when the picture cannot be computed.
     *
     * @return array<string, \Z77\Module\Dms\Images\ProcessedVariant>
     */
    private function renderFrame(VideoType $type, string $size, string $frame, bool $leading): array
    {
        $dim = @getimagesizefromstring($frame);
        if ($dim === false || $dim[0] < 1) {
            return [];
        }
        $specs = [new VariantSpec(VideoSet::POSTER_PREFIX . $size, min($dim[0], 2 * $type->sizes[$size]->width))];

        return $this->imageProcessor->generate($frame, 'jpg', $leading ? [...$specs, ...$this->adminPreviewSpecs()] : $specs);
    }

    /**
     * Runs $work under the installation's image computation lock — for a caller that must read
     * the document again after the wait ({@see DocumentService::recomputeImage()}). Re-entrant:
     * the rebuild inside takes the same lock without waiting.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     * @throws \Z77\Module\Dms\Images\ComputationBusy
     */
    public function underImageLock(\Closure $work): mixed
    {
        return $this->lock()->run($work);
    }

    /**
     * «Bild anpassen» (DMS-IMAGE-OUT-001 stage 5, §8): the type's sizes of ONE picture computed
     * again from its stored original with the crop and the choice a person set. The caller has
     * validated both ({@see \Z77\Module\Dms\Services\ImageAdjustService}) and holds the lock;
     * this method takes it again (re-entrant). Computed in full before the first write — a
     * failure writes nothing. `$beforeWrite` drops the static copies BEFORE the variant map
     * changes ({@see DocumentService::invalidateMaterialized()}). The Drive previews stay as they
     * are; a row that is no size of the type goes, a row that changed its ext leaves no blob
     * behind. The record: the crop (null = the whole picture), `cropAuto` false, the choice
     * (deviations only), engine, pipeline, colour, the person and the stale-edit stamp `at`.
     *
     * @param array{x: int, y: int, w: int, h: int}|null $crop display orientation
     * @param \Closure(Document): void|null $beforeWrite
     * @throws \Z77\Imaging\ImagingException|\RuntimeException the computation failed (nothing written)
     */
    public function adjustImageType(Document $doc, ImageProfile $type, ?array $crop, ?ImageChoice $choice, ?int $by, ?\Closure $beforeWrite = null): void
    {
        $source = $this->imageSource($doc);
        if ($source === null) {
            throw new \RuntimeException('SaveService: the original of document ' . $doc->getId() . ' is missing or has no size.');
        }

        $this->lock()->run(function () use ($doc, $type, $crop, $choice, $by, $beforeWrite, $source): void {
            $id       = (int) $doc->getId();
            $ext      = $doc->getExt();
            $renderer = $this->renderer();
            $out      = $renderer->render($source['path'], $source['orientation'], $crop, $source['width'], $source['height'], $type, $renderer->settings($type, $choice));

            if ($beforeWrite !== null) {
                $beforeWrite($doc);
            }
            $old   = $doc->getVariants();
            $metas = $old;
            $keep  = [ImageProfileRegistry::ADMIN_THUMB, ImageProfileRegistry::ADMIN_PREVIEW];
            foreach (array_keys($old) as $name) {
                if (!isset($type->variants[$name]) && !in_array((string) $name, $keep, true)) {
                    unset($metas[$name]);
                }
            }
            foreach ($out['variants'] as $name => $pv) {
                $this->blob->put($id, $name, $pv->ext, $pv->bytes);
                $metas[$name] = $pv->toMeta();
            }
            $doc->setKept(null);
            $doc->setVariants($metas);
            $doc->setImage([
                'crop'          => $crop,
                'cropAuto'      => false,
                'choice'        => self::choiceArray($choice),
                'engine'        => $out['engine'],
                'engineVersion' => $out['engineVersion'],
                'pipeline'      => Imaging::PIPELINE,
                'colour'        => $out['colourConverted'],
                'by'            => $by,
                'at'            => self::editStamp(),
            ]);
            $doc->setProfile($type->name);
            $doc->setUpdatedAt(gmdate('c'));
            $this->em->persist($doc);
            $this->em->flush();
            $this->removeStaleBlobs($id, $ext, $old, $metas);
            unset(self::$imageFailures[$id]);
        });
    }

    /**
     * The stale-edit stamp of an `image` record: ISO 8601 with microseconds, so two edits within
     * one second still differ ({@see \Z77\Module\Dms\Services\ImageAdjustService} compares it).
     */
    public static function editStamp(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s.uP');
    }

    /**
     * The stored original of an image as the computation reads it: its path, its EXIF
     * orientation and the document's DISPLAY size. Null when the blob is missing or the size is
     * unknown.
     *
     * @return array{path: string, orientation: int, width: int, height: int}|null
     */
    public function imageSource(Document $doc): ?array
    {
        $id   = (int) $doc->getId();
        $path = $this->blob->path($id, BlobStorage::ORIGINAL, $doc->getExt());
        $w    = $doc->getWidth();
        $h    = $doc->getHeight();
        if ($path === null || $w === null || $h === null || $w < 1 || $h < 1) {
            return null;
        }

        return ['path' => $path, 'orientation' => $this->orientationOf($id, $doc->getExt(), $doc->getMimeType()), 'width' => $w, 'height' => $h];
    }

    /** The adapter to `z77/imaging` this service computes with (the tests pin an engine). */
    public function imageRenderer(): ImageTypeRenderer
    {
        return $this->renderer();
    }

    /**
     * Generate, store, and describe the image derivatives for one document.
     *
     * @param list<VariantSpec> $specs
     * @return array<string, array{w:int,h:int,bytes:int}>
     */
    private function generateVariants(int $id, string $ext, string $bytes, array $specs, int $orientation = 1): array
    {
        $variants = [];
        foreach ($this->imageProcessor->generate($bytes, $ext, $specs, $orientation) as $name => $pv) {
            $this->blob->put($id, $name, $pv->ext, $pv->bytes);
            $variants[$name] = $pv->toMeta();
        }

        return $variants;
    }

    /**
     * The image profile when the file is computed as an image type: the resolved profile names a
     * `format` and the stored MIME is a still-picture format the type takes. Null otherwise.
     */
    private function imageTypeOf(?ImageProfile $profile, string $mime): ?ImageProfile
    {
        return $profile !== null && $profile->isImageType() && ImageTypeRenderer::isEligibleMime($mime) ? $profile : null;
    }

    /**
     * The image-type preflight of a byte path, then the store: the container is read BEFORE
     * anything is stored (cheap, no lock) — another format by content or animated → stored as
     * any other file of the folder; above the pixel limit → refused. Then, under the
     * installation's lock, the transparency rule (§15 Q2) and the store with the computation.
     *
     * @param \Closure(array{type: ImageProfile, compute: bool, choice: ?ImageChoice}|null): Document $store
     * @throws \RuntimeException a refusal with its reason (nothing stored), {@see \Z77\Module\Dms\Images\ComputationBusy}
     */
    private function typed(string $probe, ImageProfile $type, ?ImageChoice $choice, bool $adjustEach, \Closure $store): Document
    {
        $info = $this->inspect($probe, refuse: true);
        if ($info === null) {
            return $store(null);
        }

        return $this->lock()->run(function () use ($probe, $info, $type, $choice, $adjustEach, $store): Document {
            $settings = $this->renderer()->settings($type, $choice);
            $compute  = true;
            if ($settings->format === 'jpg' && $info->alpha && $this->isTransparent($probe)) {
                if (!$adjustEach) {
                    throw new \RuntimeException(sprintf(
                        'Bild mit Transparenz: der Bildtyp «%s» speichert JPG ohne Transparenz. Ausweg: «Bilder einzeln anpassen» und PNG oder WebP wählen.',
                        $type->label(),
                    ));
                }
                $compute = false; // stored with original and previews; the adjustment opens at once (stage 5)
            }

            $doc = $store(['type' => $type, 'compute' => $compute, 'choice' => $choice]);
            if ($adjustEach && $doc->getId() !== null) {
                self::$adjustRequested[(int) $doc->getId()] = true;
            }

            return $doc;
        });
    }

    /**
     * The container of a candidate source: null when it is not computed as an image type
     * (another format by content, animated). Above the pixel limit: refused when `$refuse`
     * (before anything is stored), else handed back for the caller to judge.
     */
    private function inspect(string $path, bool $refuse): ?SourceInfo
    {
        try {
            $info = Probe::inspect($path);
        } catch (UnsupportedSource) {
            return null;
        }
        if ($info->animated) {
            return null;
        }
        if ($refuse && !$info->withinLimits()) {
            throw new \RuntimeException(sprintf(
                'Bild zu gross: %d × %d px, höchstens %d Megapixel und %d px pro Seite.',
                $info->width, $info->height, intdiv(Imaging::MAX_PIXELS, 1_000_000), Imaging::MAX_SIDE,
            ));
        }

        return $info;
    }

    /** Whether a pixel is really transparent; in doubt (the engine could not look) false — the computation then decides. */
    private function isTransparent(string $path): bool
    {
        try {
            return Probe::isTransparent($path);
        } catch (ImagingException $e) {
            error_log('[dms] transparency not checked: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * The Drive previews `s` / `m` by GD (decision 5), then the type's sizes by the adapter from the
     * stored original's path, and the `image` record on the document. The crop starts at the
     * centre (a differing aspect is marked) unless a person set it before the picture was stored
     * (`$adjustment`); the person's format, quality and sharpening come
     * with `$typed['choice']`. A failure leaves original and previews and no size of the type.
     *
     * @param string|null $bytes the original when already in memory (the byte paths), else read for GD only
     * @param array{type: ImageProfile, compute: bool, choice: ?ImageChoice} $typed
     * @return array<string, array<string, mixed>> the variant rows
     */
    private function imageTypeVariants(Document $doc, ?string $bytes, int $orientation, array $typed, ?int $by, ?ImageAdjustment $adjustment = null): array
    {
        $id   = (int) $doc->getId();
        $ext  = $doc->getExt();
        $type = $typed['type'];
        $path = (string) $this->blob->path($id, BlobStorage::ORIGINAL, $ext);
        unset(self::$imageFailures[$id]);

        $bytes  ??= @file_get_contents($path);
        $variants = $bytes !== false ? $this->generateVariants($id, $ext, $bytes, $this->adminPreviewSpecs(), $orientation) : [];
        unset($bytes); // the type's sizes are computed from the file, not from bytes in memory
        if ($variants === [] && $this->renderer()->previewsWithoutGd($doc->getMimeType())) {
            foreach ($this->previewsWithoutGd($id, $path, $orientation, $doc->getMimeType()) as $name => $pv) {
                $this->blob->put($id, $name, $pv->ext, $pv->bytes);
                $variants[$name] = $pv->toMeta();
            }
        }

        $width  = $doc->getWidth();
        $height = $doc->getHeight();
        $crop   = match (true) {
            $adjustment !== null                => $adjustment->crop,
            $width !== null && $height !== null => ImageTypeRenderer::centreCrop($width, $height, $type->aspect()),
            default                             => null,
        };
        $record = [
            'crop'     => $crop,
            'cropAuto' => $crop !== null && $adjustment === null,
            'choice'   => self::choiceArray($typed['choice']),
            'by'       => $by,
            'at'       => gmdate('c'),
        ];

        if (!$typed['compute']) {
            self::$imageFailures[$id] = 'Fassungen fehlen: wartet auf «Bild anpassen».';
        } elseif ($width === null || $height === null) {
            self::$imageFailures[$id] = 'Fassungen fehlen: Bildgrösse nicht lesbar.';
        } else {
            try {
                $renderer = $this->renderer();
                $out      = $renderer->render($path, $orientation, $crop, $width, $height, $type, $renderer->settings($type, $typed['choice']));
                foreach ($out['variants'] as $name => $pv) {
                    $this->blob->put($id, $name, $pv->ext, $pv->bytes);
                    $variants[$name] = $pv->toMeta();
                }
                $record += [
                    'engine'        => $out['engine'],
                    'engineVersion' => $out['engineVersion'],
                    'pipeline'      => Imaging::PIPELINE,
                    'colour'        => $out['colourConverted'],
                ];
            } catch (\Throwable $e) {
                error_log("[dms] image type '{$type->name}' of document {$id} not computed: " . $e->getMessage());
                self::$imageFailures[$id] = 'Fassungen fehlen: ' . match (true) {
                    $e instanceof InsufficientMemory => 'zu wenig Speicher auf dem Server.',
                    $e instanceof FormatNotSupported => 'dieses Format schreibt der Server nicht.',
                    $e instanceof EncodeFailed       => 'das Bild liess sich nicht schreiben.',
                    default                          => 'die Berechnung ist fehlgeschlagen.',
                };
            }
        }
        $doc->setImage($record);

        return $variants;
    }

    /**
     * The Drive previews by `z77/imaging` where GD's memory guard refused (§15 Q6). Best effort:
     * a failure leaves the document without previews, as GD alone would.
     *
     * @return array<string, \Z77\Module\Dms\Images\ProcessedVariant>
     */
    private function previewsWithoutGd(int $id, string $path, int $orientation, string $mime): array
    {
        try {
            $quality = $this->imageProcessor instanceof GdImageProcessor ? $this->imageProcessor->quality() : GdImageProcessor::DEFAULT_QUALITY;

            return $this->renderer()->renderPreviews($path, $orientation, $mime, $this->adminPreviewSpecs(), $quality);
        } catch (\Throwable $e) {
            error_log("[dms] Drive previews of document {$id} not computed: " . $e->getMessage());
            return [];
        }
    }

    /** Blobs of rows that vanished or changed their ext — `put()` wrote the new name beside them. */
    private function removeStaleBlobs(int $id, string $ext, array $old, array $new): void
    {
        foreach ($old as $name => $row) {
            $oldExt = is_array($row) && !empty($row['ext']) ? (string) $row['ext'] : $ext;
            $newExt = null;
            if (isset($new[$name])) {
                $newExt = is_array($new[$name]) && !empty($new[$name]['ext']) ? (string) $new[$name]['ext'] : $ext;
            }
            if ($newExt !== $oldExt) {
                $this->blob->deleteVariant($id, (string) $name, $oldExt);
            }
        }
    }

    /** @return array<string, int> variant name => bytes of a stored map */
    private static function bytesOf(array $variants): array
    {
        $bytes = [];
        foreach ($variants as $name => $row) {
            $bytes[(string) $name] = (int) ($row['bytes'] ?? 0);
        }

        return $bytes;
    }

    /** The stored person's choice of a document, or null (none, or no longer valid). */
    private function storedChoice(Document $doc): ?ImageChoice
    {
        $choice = $doc->getImage()['choice'] ?? null;
        if (!is_array($choice) || $choice === []) {
            return null;
        }
        try {
            return ImageChoice::fromArray($choice);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @return array<string, int|string> only the values the person set */
    private static function choiceArray(?ImageChoice $choice): array
    {
        if ($choice === null) {
            return [];
        }

        return array_filter(
            ['format' => $choice->format, 'quality' => $choice->quality, 'sharpen' => $choice->sharpen],
            static fn ($v): bool => $v !== null,
        );
    }

    /**
     * The file of a kept document was replaced: its variants are the folder's now, so nothing stays of the
     * type it came with ($typed: the new record is written already).
     */
    private function endKept(Document $doc, ?ImageProfile $profile, bool $typed): void
    {
        if (!$doc->isKept()) {
            return;
        }
        $doc->setKept(null);
        if (!$typed) {
            $doc->setImage([]);
            $doc->setProfile($profile?->name);
        }
    }

    /** A replaced picture no longer computed as the type of its folder keeps no record of it. */
    private function dropImageRecordIn(Document $doc, ?ImageProfile $profile): void
    {
        if ($profile?->isImageType() ?? false) {
            $doc->setImage([]);
        }
    }

    /**
     * «Originalbild unverändert ausliefern» is not offered in a folder with an image type (board
     * 2026-12-28): the server ignores it there, whatever the request says.
     */
    private function showOriginalIn(?ImageProfile $profile, bool $requested): bool
    {
        return $requested && !($profile?->isImageType() ?? false);
    }

    private function tempCopy(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'z77img');
        if ($path === false || file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new \RuntimeException('SaveService: cannot write the temp copy to inspect the image.');
        }

        return $path;
    }

    private function renderer(): ImageTypeRenderer
    {
        return $this->renderer ??= ImageTypeRenderer::fromConfig();
    }

    private function lock(): ComputationLock
    {
        return $this->lock ??= ComputationLock::forInstallation();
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

        return $path !== null ? self::orientationIn($path, $mime, "document {$id}") : 1;
    }

    /** {@see orientationOf()} for a file wherever it lies; `$what` names it in the log. */
    private static function orientationIn(string $path, string $mime, string $what): int
    {
        try {
            $orientation = ExifOrientation::read($path, strtolower(trim(explode(';', $mime, 2)[0])));
        } catch (\Throwable $e) {
            error_log("[dms] orientation of {$what} not read: " . $e->getMessage());
            return 1;
        }

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /** The size a picture file is shown at, its orientation applied; null = not readable. @return array{0: int, 1: int}|null */
    private function displaySize(string $path, string $mime): ?array
    {
        $size = @getimagesize($path);

        return $size !== false && $size[0] > 0 && $size[1] > 0
            ? GdImageProcessor::orientedSize((int) $size[0], (int) $size[1], self::orientationIn($path, $mime, 'a picture'))
            : null;
    }

    /**
     * Whether the stored original has a transparent pixel ({@see Document::getTransparent()}); null =
     * unknown (no JPEG, PNG or WebP, animated, or this machine could not look).
     */
    private function transparencyOf(int $id, string $ext, string $mime): ?bool
    {
        $path = ImageTypeRenderer::isEligibleMime($mime) ? $this->blob->path($id, BlobStorage::ORIGINAL, $ext) : null;
        try {
            return $path !== null ? Probe::isTransparent($path) : null;
        } catch (ImagingException) {
            return null;
        }
    }

    /**
     * Fill {@see Document::getTransparent()} for a picture stored before the field existed (the
     * rebuild). Nothing is written when it is known or cannot be told.
     *
     * @return bool whether it was filled
     */
    public function recordTransparency(Document $doc): bool
    {
        if ($doc->getTransparent() !== null || $this->folderRules()->of($doc->getFolderId())->passTypeOf($doc) !== null) {
            return false; // known, or passed through: nothing is recorded for it
        }
        $transparent = $this->transparencyOf((int) $doc->getId(), $doc->getExt(), $doc->getMimeType());
        if ($transparent === null) {
            return false;
        }
        $doc->setTransparent($transparent);
        $this->em->persist($doc);
        $this->em->flush();

        return true;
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
     * Which variant specs GD produces for a file that is NOT computed as an image type: when the
     * original is preserved (per-document `showOriginal` or per-profile `preserveOriginal`), only
     * the framework thumbnail. When a PROJECT profile resolves ({@see resolveProfile} — explicit
     * request name, else the folder-assigned/inherited profile, else the partition's `default`),
     * the `admin` contribution shrinks to the two sizes the management tool actually uses — the
     * list thumbnail (`s`) and the preview-pane size (`m`) — plus the project variants; the big
     * `l`/`xl` sizes would only duplicate the project's own large variants (decided with the dev
     * 2026-07-13). Without a project profile the FULL `admin` ladder is generated — it is then
     * the only usable size set. An image type's sizes are never GD's: a file of an image-type
     * folder that is not computed as the type (GIF, SVG, animated, a poster) gets the full `admin`
     * ladder, as without a project profile.
     *
     * @return list<VariantSpec>
     */
    private function legacySpecs(?ImageProfile $profile, bool $showOriginal): array
    {
        if ($profile?->isImageType()) {
            $profile = null;
        }
        $admin    = $this->profiles->admin();
        $preserve = $showOriginal || ($profile?->preserveOriginal ?? false);

        if ($preserve) {
            $thumb = $admin->variant(ImageProfileRegistry::ADMIN_THUMB);
            return $thumb !== null ? [$thumb] : [];
        }

        if ($profile === null || $profile === $admin) {
            return array_values($admin->variants); // no project profile → full admin ladder
        }

        $specs = $this->adminPreviewSpecs();
        foreach ($profile->variants as $spec) {
            $specs[] = $spec;
        }

        return $specs;
    }

    /** @return list<VariantSpec> the Drive's list thumbnail and preview-pane size */
    private function adminPreviewSpecs(): array
    {
        $admin = $this->profiles->admin();
        $specs = [];
        foreach ([ImageProfileRegistry::ADMIN_THUMB, ImageProfileRegistry::ADMIN_PREVIEW] as $name) {
            $spec = $admin->variant($name);
            if ($spec !== null) {
                $specs[] = $spec;
            }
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
     * The profile of a new file in a folder WITHOUT a list.
     *
     * Explicit `$req->profile` keeps the strict semantics: it must exist in the target
     * partition (or be the framework `admin`), otherwise the save throws — a programmatic
     * caller naming a profile expects exactly that set.
     *
     * `$req->profile === null` means AUTO (the Drive upload and any caller without an explicit
     * choice): the folder's rule — the assigned legacy profile, its own or the nearest inherited,
     * else the partition's `default`, else no project profile (null: only the `admin`
     * derivatives, which {@see legacySpecs} always adds).
     */
    private function resolveProfile(SaveRequest $req, FolderRule $rule): ?ImageProfile
    {
        if ($req->profile === null) {
            return $rule->profile;
        }
        if ($req->profile === ImageProfileRegistry::ADMIN) {
            return $this->profiles->admin();
        }

        return ($rule->ident !== null ? $this->profiles->get($rule->ident, $req->profile) : null)
            ?? throw new \RuntimeException(
                "SaveService: image profile '{$req->profile}' is not defined for partition '"
                . ($rule->ident ?? '(unresolved)') . "'."
            );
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
     * the same folder do not collide (the leaf disambiguates by ext) — except where a file gets a
     * type (`$anyExt`, {@see FolderRule::slugIgnoresExt()}): there every variant carries the type's
     * ext, so `foto.png` beside `foto.jpg` would share `foto.t1100.webp`; the slug is then unique
     * regardless of the ext, across pictures and videos (`foto-2`, §15 Q8). Existing addresses never change.
     */
    private function uniqueSlug(string $name, ?int $folderId, string $ext, bool $anyExt = false): string
    {
        $base = Naming::toSlug(pathinfo($name, PATHINFO_FILENAME));
        if ($base === '') {
            $base = 'datei';
        }

        $taken = [];
        foreach ($this->em->getRepository(Document::class)->findByFolder($folderId) as $sibling) {
            if (!$sibling->isDeleted() && ($anyExt || $sibling->getExt() === $ext)) {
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

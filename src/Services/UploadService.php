<?php

namespace Z77\Module\Dms\Services;

use Z77\Core\DI;
use Z77\Core\Exception\NotFoundException;
use Z77\Module\Dms\Images\DocumentKind;
use Z77\Module\Dms\Images\ImageAdjustment;
use Z77\Module\Dms\Images\ImageTypeRenderer;
use Z77\Module\Dms\Images\UploadTypes;
use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Types\FolderTypeList;
use Z77\Module\Dms\Videos\VideoSet;
use Z77\Shared\ValueObjects\UploadedFile;

/**
 * HTTP-side adapter for the save path (Phase 3): turns a validated {@see UploadedFile}
 * into a {@see SaveRequest} and delegates to {@see SaveService}. It owns the upload-time
 * gates — error check, size limit, and the MIME allowlist ({@see DocumentKind::fromMime})
 * on a server-side sniff — but stays HTTP-agnostic (it never touches `$_FILES`; the
 * `Request` bridge produced the VO). The location IS the target `folderId` (ADR-020);
 * write access on it is enforced in the domain (session principal).
 *
 * Same-name handling (decided 2026-07-02):
 *  - same original name + IDENTICAL bytes (checksum) → {@see DuplicateUploadException}
 *    (dedupe — the caller surfaces an informational skip);
 *  - same original name + different bytes → {@see NameConflictException} unless the
 *    caller passes `overwrite: true` (the user confirmed) — then the existing document
 *    is replaced IN PLACE ({@see SaveService::replace}: id/slug/URL/ACL/mode stay).
 *    Overwrite additionally requires `manage` on the existing document (a folder-write
 *    holder must not destroy someone else's content) and is refused for an effectively
 *    `sealed` document or one under an active retention period.
 */
final class UploadService
{
    /**
     * Memory head-room reserved for the running request (framework + PHP baseline) before
     * an image's decoded pixels + GD working copies must fit. Subtracted from `memory_limit`
     * in {@see effectiveMaxUploadBytes}. A conservative fixed proxy for `memory_get_usage()`
     * (which is not meaningful outside a request), tunable after seeing real backend memory.
     */
    private const BASE_RESERVE = 64 * 1024 * 1024;

    public function __construct(
        private SaveService $saveService,
        private Authz $authz,
        private int $maxBytes = PHP_INT_MAX,
        private UploadTypes $types = new UploadTypes(),
    ) {}

    /**
     * The default cap is the server's own effective per-file limit
     * ({@see serverMaxBytes}) — there is no separate app knob to drift out of sync with
     * PHP. A caller may still pass a stricter ceiling.
     */
    public static function create(?int $maxBytes = null): self
    {
        return new self(SaveService::create(), Authz::create(), $maxBytes ?? self::serverMaxBytes(), UploadTypes::fromConfig());
    }

    /**
     * The server's effective per-file upload ceiling in bytes: the smaller of
     * `upload_max_filesize` and `post_max_size` (a `0`/unset limit = unlimited). This is
     * the real limit PHP enforces, so the app cap follows it — raising the ceiling is a
     * PHP-config change (php.ini / `.user.ini`), not a code change. NOTE: this is only the
     * transport ceiling; a large file is still loaded whole into memory during save, so
     * `memory_limit` is the tighter gate for big files (guarded in {@see save}).
     */
    public static function serverMaxBytes(): int
    {
        return min(self::iniBytes('upload_max_filesize'), self::iniBytes('post_max_size'));
    }

    /**
     * The stricter per-file ceiling for files whose bytes must enter RAM — i.e. IMAGES
     * (GD decodes the pixels) and a client poster. Since P0 a non-image upload original is
     * MOVED into the blob and never read, so it is bounded by {@see serverMaxBytes} (the
     * transport cap) alone; a big video passes on cyon regardless of `memory_limit`.
     *
     * = `min( serverMaxBytes(), floor( (memory_limit - BASE_RESERVE) / 1.2 ) )`. The `/1.2`
     * mirrors {@see fitsMemory} (the decoded string plus overhead); an unlimited
     * `memory_limit` (-1) falls back to the transport cap. Clamped ≥ 0. The client applies
     * this as `data-max-image-bytes` to `image/*` only; the server's `fitsMemory` guard in
     * {@see save} remains the authoritative second line.
     */
    public static function effectiveMaxUploadBytes(): int
    {
        $transport = self::serverMaxBytes();
        $memLimit  = self::iniBytes('memory_limit');
        if ($memLimit === PHP_INT_MAX) {
            return $transport; // unlimited memory → bounded only by transport
        }
        $usable = $memLimit - self::BASE_RESERVE;
        if ($usable <= 0) {
            return 0;
        }

        return min($transport, intdiv($usable * 5, 6)); // *5/6 ≈ /1.2
    }

    /**
     * Whether a file of $size bytes can be loaded whole into the remaining memory budget.
     * Needs ~1.2× the size (the byte string plus PHP/framework overhead); an unlimited
     * `memory_limit` (-1) always fits. Measured from USED bytes, not reserved — see
     * {@see GdImageProcessor::fitsMemory} (DMS-MEM-001): `memory_get_usage(true)` counts
     * ZendMM's reusable cached chunks and yields false negatives in a persistent worker.
     */
    private function fitsMemory(int $size): bool
    {
        $limit = self::iniBytes('memory_limit');
        if ($limit === PHP_INT_MAX) {
            return true; // unlimited
        }
        $needed    = $size + intdiv($size, 5); // 1.2×
        $available = $limit - memory_get_usage(false);

        return $needed <= $available;
    }

    /** An ini byte-size directive in bytes; empty / `0` / `-1` (unlimited) → PHP_INT_MAX. */
    private static function iniBytes(string $key): int
    {
        $raw = trim((string) ini_get($key));
        if ($raw === '' || $raw === '0' || $raw === '-1') {
            return PHP_INT_MAX;
        }
        $value = (int) $raw;

        return match (strtoupper(substr($raw, -1))) {
            'G'     => $value * 1024 ** 3,
            'M'     => $value * 1024 ** 2,
            'K'     => $value * 1024,
            default => $value,
        };
    }

    /**
     * Validate and store one uploaded file.
     *
     * @throws DuplicateUploadException identical bytes already live in the folder (skip)
     * @throws NameConflictException    same name, different bytes, no overwrite consent
     * @throws \RuntimeException        on an upload error, an oversize file, an unreadable
     *                                  temp file, a non-allowlisted type, or a blocked overwrite
     */
    public function save(
        UploadedFile $file,
        ?int $folderId = null,
        ?string $profile = null,
        bool $showOriginal = false,
        ?int $createdBy = null,
        bool $overwrite = false,
        ?UploadedFile $poster = null,
        bool $adjustEach = false,
    ): Document {
        // Upload = write into the target folder (a document always lives in a folder;
        // ADR-020/021 — SaveService additionally rejects the drive root as a target).
        // Enforced in the domain, session principal.
        if ($folderId === null) {
            throw new \RuntimeException('UploadService: a target folder is required.');
        }
        $this->authz->require('folder', $folderId, 'write');

        if (!$file->isOk()) {
            throw new \RuntimeException("UploadService: upload failed (error {$file->error}).");
        }
        if ($file->size > $this->maxBytes) {
            throw new \RuntimeException(
                "UploadService: file exceeds the {$this->maxBytes}-byte limit ({$file->size})."
            );
        }

        return $this->store($file, $folderId, $profile, $showOriginal, $createdBy, $overwrite, $poster, true, $adjustEach);
    }

    /**
     * Store a file the SERVER assembled from the chunks of a chunked upload (F3,
     * {@see ChunkedUploadService::finish}) — the same pipeline as {@see save}: write gate,
     * allowlist on the sniffed bytes, image memory guard, streamed checksum, duplicate /
     * name conflict / guarded overwrite. Two differences, both because the file is not a
     * PHP upload temp file: it is RENAMED into the blob (`move_uploaded_file` would refuse
     * it), and the transport cap ({@see $maxBytes}, one request) does not apply — the
     * chunked service enforced its own total limit (`dmsConfig['maxUploadBytes']`) at begin.
     *
     * @throws DuplicateUploadException identical bytes already live in the folder (skip)
     * @throws NameConflictException    same name, different bytes, no overwrite consent
     * @throws \RuntimeException        unreadable file, a non-allowlisted type, a blocked overwrite
     */
    public function saveAssembled(
        UploadedFile $file,
        int $folderId,
        bool $showOriginal = false,
        ?int $createdBy = null,
        bool $overwrite = false,
        ?UploadedFile $poster = null,
        bool $adjustEach = false,
    ): Document {
        $this->authz->require('folder', $folderId, 'write');

        if (!$file->isOk()) {
            throw new \RuntimeException('UploadService: the assembled file is missing.');
        }

        return $this->store($file, $folderId, null, $showOriginal, $createdBy, $overwrite, $poster, false, $adjustEach);
    }

    /**
     * Take a picture over from another folder: its stored original is saved again as a new
     * document of the target folder, through the same pipeline as an upload (list, memory guard,
     * type by shape, public copy without metadata). The source and its folder stay as they are; the
     * copy keeps its image texts and names it in `meta.copiedFrom`.
     *
     * Only a picture the folder can use is taken: live and active, not sealed (a copy would leave the
     * vault), and in a folder with a list {@see FolderTypeList::fitsSource()}. The same original twice into one
     * folder is one document: the one that is there is handed back, untouched. A taken name counts
     * up («see-2.jpg»), nothing is ever overwritten.
     *
     * With `$adjustment` the copy is stored as the person set it before it existed; then only a NEW copy is
     * made: one that came into the folder meanwhile is refused, its crop may be somebody else's.
     *
     * @throws \Z77\Core\Exception\NotFoundException no `read` on the source, no `write` on the target
     * @throws \RuntimeException                     the picture is not taken, with the reason
     */
    public function copyFrom(Document $source, int $targetFolderId, ?int $createdBy = null, ?ImageAdjustment $adjustment = null): Document
    {
        $this->authz->require('document', (int) $source->getId(), 'read');
        $this->authz->require('folder', $targetFolderId, 'write');

        $docs   = DocumentService::create();
        $source = $docs->get((int) $source->getId()) ?? throw new NotFoundException('Nicht gefunden.');
        if ($docs->effectiveDeliveryMode($source) === 'sealed') {
            throw new \RuntimeException('Ein versiegeltes Bild lässt sich nicht übernehmen.');
        }
        $rule = $this->saveService->folderRules()->of($targetFolderId);
        if (!self::isCopySource($source, $rule->list) || $docs->passTypeOf($source) !== null || !$docs->isActiveChain($source)) {
            throw new \RuntimeException($rule->list !== null
                ? 'Dieses Bild passt nicht in diesen Ordner: Es ist zu klein, hat Transparenz oder ist kein JPG, PNG oder WebP.'
                : 'Dieses Bild lässt sich nicht übernehmen: Es ist inaktiv oder kein JPG, PNG oder WebP.');
        }
        $original = $this->saveService->imageSource($source)['path'] ?? throw new \RuntimeException('Das Original dieses Bildes fehlt.');

        // Looked up and stored under one lock: two clicks at once give one document.
        return $this->saveService->underImageLock(function () use ($docs, $source, $original, $targetFolderId, $createdBy, $adjustment): Document {
            $there = $this->copyIn($source, $targetFolderId);
            if ($there !== null) {
                return $adjustment === null ? $there : throw new ImageAdjustRefused('Dieses Bild liegt inzwischen in diesem Ordner. Bitte «Bild anpassen» schliessen und das Bild noch einmal übernehmen.', ImageAdjustRefused::STALE);
            }
            $taken = [];
            foreach ($docs->listByFolder($targetFolderId) as $doc) {
                $taken[mb_strtolower($doc->getOriginalName())] = true;
            }

            $temp = tempnam(sys_get_temp_dir(), 'z77copy');
            if ($temp === false || !copy($original, $temp)) {
                throw new \RuntimeException('UploadService: cannot copy the original.');
            }
            try {
                return $this->store(
                    new UploadedFile(self::freeName($source, $taken), $temp, (int) filesize($temp)),
                    $targetFolderId,
                    $adjustment?->type->name,
                    false,
                    $createdBy,
                    false,
                    null,
                    false,
                    copyOf: $source,
                    adjustment: $adjustment,
                );
            } finally {
                @unlink($temp);
            }
        });
    }

    /** The same picture, already in that folder and readable for this person, or null ({@see copyFrom()} hands it back). */
    public function copyIn(Document $source, int $targetFolderId): ?Document
    {
        foreach (DocumentService::create()->listByFolder($targetFolderId) as $doc) {
            if ($doc->getChecksum() === $source->getChecksum() && $this->authz->allows('document', (int) $doc->getId(), 'read')) {
                return $doc;
            }
        }

        return null;
    }

    /** Whether a document's original can be taken over into a folder of this list (null = any still picture) — by its record alone. */
    public static function isCopySource(Document $doc, ?FolderTypeList $list): bool
    {
        return $doc->getKind() === DocumentKind::Image->value
            && ImageTypeRenderer::isEligibleMime($doc->getMimeType())
            && $doc->getWidth() !== null && $doc->getHeight() !== null
            && ($list?->fitsSource($doc->getWidth(), $doc->getHeight(), $doc->getTransparent()) ?? true);
    }

    /** @param array<string, true> $taken lower-case original names of the target folder */
    private static function freeName(Document $source, array $taken): string
    {
        $ext  = $source->getExt();
        $name = trim(str_replace(['/', '\\'], '-', $source->getDisplayName()));
        $stem = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === $ext ? substr($name, 0, -strlen($ext) - 1) : $name;
        $stem = $stem !== '' ? $stem : 'bild';
        for ($i = 1, $free = "{$stem}.{$ext}"; isset($taken[mb_strtolower($free)]); $free = "{$stem}-{$i}.{$ext}") {
            $i++;
        }

        return $free;
    }

    /**
     * The ONE pipeline behind {@see save}, {@see saveAssembled} and {@see copyFrom}, after the write gate and
     * the transport checks: classify, memory guard, checksum, duplicate / conflict / overwrite,
     * then the move into the blob (`$isHttpUpload` picks `move_uploaded_file` or a rename).
     */
    private function store(
        UploadedFile $file,
        int $folderId,
        ?string $profile,
        bool $showOriginal,
        ?int $createdBy,
        bool $overwrite,
        ?UploadedFile $poster,
        bool $isHttpUpload,
        bool $adjustEach = false,
        ?Document $copyOf = null,
        ?ImageAdjustment $adjustment = null,
    ): Document {
        $list = $this->saveService->folderRules()->of($folderId)->list;
        if ($list !== null && !$list->takes($file->originalName, $file->sniffMime())) {
            throw new \RuntimeException($list->refusal());
        }
        // An MP4 into a folder's list: the probe decides, not the sniffed MIME (some cameras' MP4 reads
        // as audio). SaveService probes the file and refuses what fits no size.
        [$kind, $mime] = $list !== null && FolderTypeList::isVideoName($file->originalName) ? [DocumentKind::Video, VideoSet::MIME] : $this->classify($file);

        // The upload original is MOVED into the blob (never read into memory). Only an IMAGE
        // original is decoded in RAM (GD needs the pixels), so the memory pre-check applies
        // ONLY to images — a big video is bounded by the transport cap, not by memory_limit.
        // The check pre-empts an OOM fatal that would orphan the Document row (ARCH-A003).
        if ($kind->hasImageVariants() && !$this->fitsMemory($file->size)) {
            throw new \RuntimeException(
                "UploadService: image too large for the available memory ({$file->size} bytes) — "
                . 'raise memory_limit.'
            );
        }

        // Streamed checksum (no whole-file read) for the duplicate / conflict decision;
        // reused by SaveService so the file is hashed only once.
        $checksum = $file->sha256();
        if ($checksum === null) {
            throw new \RuntimeException('UploadService: cannot read the uploaded temp file.');
        }

        $request = new SaveRequest(
            originalName: $file->originalName,
            mimeType: $mime,
            folderId: $folderId,
            source: 'uploaded',
            profile: $profile,
            showOriginal: $showOriginal,
            createdBy: $createdBy,
            posterBytes: $this->posterBytesFor($kind, $poster),
            // «Bilder einzeln anpassen» (stage 5): read only where it means something — a
            // transparent picture into a JPG type is then stored instead of refused.
            adjustEach: $adjustEach,
            copyOf: $copyOf,
            imageChoice: $adjustment?->choice,
            adjustment: $adjustment,
        );

        $existing = $this->findLiveByName($folderId, $file->originalName);
        if ($existing !== null) {
            // A non-backend identity (a member mount) must not learn whether an INACTIVE document
            // holds the same bytes: the plain name conflict for both, never `duplicate`
            // (EXT-DMS-03, DMS-CONFLICT-HIDDEN-001 — the rule of DMS-ZIP-INACTIVE-001).
            $user   = DI::getAuthService()->getCurrentUser();
            $hidden = !($user !== null && $user->isBackendRealm()) && !DocumentService::create()->isActiveChain($existing);
            if (!$hidden && $existing->getChecksum() === $checksum) {
                throw new DuplicateUploadException(
                    t('dms.upload.duplicate', ['name' => $file->originalName]),
                    (int) $existing->getId(),
                );
            }
            if ($existing->isDisplayVideo()) {
                // No «überschreiben?»: the byte replace would take its other sizes away.
                throw new \RuntimeException(SaveService::displayVideoRefusal($existing->getDisplayName()));
            }
            if (!$overwrite) {
                throw new NameConflictException(
                    t('dms.upload.conflict', ['name' => $file->originalName])
                );
            }

            return $this->replaceExisting($existing, $file, $request, $checksum, $isHttpUpload);
        }

        $doc = $this->saveService->saveFromUpload($file, $request, $checksum, $isHttpUpload);
        // An image landing in a public folder gets its public copy now, not at the first visit
        // (ADR-016 addendum 2026-12-26); best effort, never fails the upload.
        $docs = DocumentService::create();
        $docs->ensurePublicOriginal($doc);
        $docs->ensurePublicVideo($doc);

        return $doc;
    }

    /**
     * The allowlist decision on the SNIFFED bytes: the kind and the MIME to store. The
     * installation may add types by extension (dmsConfig extraUploadTypes, F4): those store
     * the listed MIME (or octet-stream) instead of the sniff — never the client's.
     *
     * @return array{0: DocumentKind, 1: string}
     * @throws \RuntimeException when the type is not allowed
     */
    private function classify(UploadedFile $file): array
    {
        if (!UploadTypes::isStorable($file->extension())) {
            throw new \RuntimeException(t('dms.upload.noExtension'));
        }
        $sniffed = $file->sniffMime();
        $kind    = $this->types->kindFor($sniffed, $file->extension());
        if ($kind === null) {
            throw new \RuntimeException("UploadService: file type '{$sniffed}' is not allowed.");
        }

        return [$kind, $this->types->storedMime($sniffed, $file->extension())];
    }

    /**
     * Overwrite path (user-confirmed): guards, then in-place replace. `manage` on the
     * existing document (owner/ACL/admin), never a plain folder-write; an effectively
     * `sealed` document never leaves/changes its vault state via an upload; a running
     * retention period blocks content destruction just like a purge.
     */
    private function replaceExisting(Document $existing, UploadedFile $file, SaveRequest $request, string $checksum, bool $isHttpUpload): Document
    {
        $id = (int) $existing->getId();
        $this->authz->require('document', $id, 'manage');

        $docs = DocumentService::create();
        if ($docs->effectiveDeliveryMode($existing) === 'sealed') {
            throw new \RuntimeException(t('dms.upload.sealed'));
        }
        $until = $existing->getRetentionUntil();
        if ($existing->isRetained()) {
            throw new \RuntimeException(t('dms.upload.retention', ['until' => $until]));
        }

        // In-place replace keeps id/slug/URL: the static copy would keep serving the OLD
        // bytes (the web server ignores the `?v=` token), so drop it before the bytes change.
        $docs->invalidateMaterialized($existing);

        $doc = $this->saveService->replaceFromUpload($existing, $file, $request, $checksum, $isHttpUpload);
        // The replace removed the old public copy with the blob directory; the new one now.
        $docs->ensurePublicOriginal($doc);

        return $doc;
    }

    /**
     * The poster bytes to hand to the save path, or null. A poster is accepted ONLY for a
     * kind that {@see DocumentKind::acceptsPoster()} (video) and MUST itself sniff to an
     * image — a bad/oversized/non-image poster is ignored, NEVER an error (it must not fail
     * the video upload). The poster is small (a downscaled JPEG) but still memory-guarded.
     */
    private function posterBytesFor(DocumentKind $kind, ?UploadedFile $poster): ?string
    {
        if ($poster === null || !$poster->isOk() || !$kind->acceptsPoster()) {
            return null;
        }
        $posterKind = DocumentKind::fromMime($poster->sniffMime(), $poster->extension());
        if ($posterKind !== DocumentKind::Image || !$this->fitsMemory($poster->size)) {
            return null;
        }

        return $poster->bytes();
    }

    /** The live document with this original name in the folder, or null. */
    private function findLiveByName(?int $folderId, string $originalName): ?Document
    {
        foreach (DocumentService::create()->listByFolder($folderId) as $doc) {
            if ($doc->getOriginalName() === $originalName) {
                return $doc;
            }
        }

        return null;
    }
}

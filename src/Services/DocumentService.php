<?php

namespace Z77\Module\Dms\Services;

use Z77\Core\DI;
use Z77\Core\Exception\NotFoundException;
use Z77\Core\Http\Response\DeliveryPolicy;
use Z77\Core\Http\Response\FileResponse;
use Z77\Core\Libraries\Cache\DataCache;
use Z77\Module\Dms\Blob\BlobStorage;
use Z77\Module\Dms\Blob\LocalBlobStorage;
use Z77\Persistence\Resolver\UnifiedEntityManager;
use Z77\Module\Dms\Content\ContentAreas;
use Z77\Module\Dms\Images\DocumentKind;
use Z77\Module\Dms\Images\GdImageProcessor;
use Z77\Module\Dms\Images\ImageMarks;
use Z77\Module\Dms\Images\ImageProfile;
use Z77\Module\Dms\Images\Metadata\ExifOrientation;
use Z77\Module\Dms\Images\Metadata\ImageMetadataStripper;
use Z77\Module\Dms\Images\Metadata\StripOutcome;
use Z77\Module\Dms\Images\UploadTypes;
use Z77\Module\Dms\Passes\PassMarks;
use Z77\Module\Dms\Passes\PassType;
use Z77\Module\Dms\Passes\PassTypeRegistry;
use Z77\Module\Dms\Entities\AccessControlEntry;
use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Entities\Folder;
use Z77\Module\Dms\ValueObjects\ActivityEvent;
use Z77\Shared\Mail\Attachment;
use Z77\Shared\Mail\Mailer;
use Z77\Shared\Mail\Message;
use Z77\Module\Dms\Repositories\AccessControlEntryRepository;
use Z77\Module\Dms\Repositories\DocumentRepository;
use Z77\Module\Dms\Repositories\FolderRepository;
use Z77\Module\Dms\Videos\VideoMarks;
use Z77\Module\Dms\Videos\VideoSet;
use Z77\Shared\Libraries\Convention\Naming;

/**
 * The public façade modules use for documents (ADR-016 / ADR-017) — the only DMS API a
 * consuming module sees. It hides the split between metadata (repositories / entity
 * manager) and bytes (`BlobStorage`), and owns the access policy that the lower layers
 * stay free of: soft-deleted documents are never listed or served.
 *
 * Access follows the ownership + ACL model (ADR-017): a document's `deliveryMode`
 * (`sealed|protected|public`, inherited via the folder chain) decides whether bytes are
 * gated. The `/media` delivery (the `OutputController`) resolves a structural path via
 * {@see resolve()}, branches on {@see effectiveDeliveryMode()}, and for protected/sealed
 * gates with `AclService::canRead()` BEFORE any byte. ACEs are managed here via
 * {@see grant()}/{@see revoke()}; the `active` output gate via {@see setActive()}.
 *
 * Delivery (`serve`) returns a {@see FileResponse}; the byte transfer is always the
 * portable PHP range-stream (web-server-accelerated delivery was rejected — see ADR-017).
 *
 * A PUBLIC image original is never handed out as stored: the public read points
 * ({@see servePublic()}, {@see materialize()}, {@see publicFileForPath()}) all go through
 * {@see publicOriginalPath()}, a copy without metadata (GPS, camera, dates, names) beside the
 * original (ADR-016 addendum 2026-12-26). The login paths keep the original as it is.
 *
 * Not a DI singleton (placement decision B): built on demand via {@see create()}.
 */
final class DocumentService
{
    /** DataCache namespace for the media-url resolve indexes (see media-url-helper-bauplan). */
    private const CACHE_NS = 'DmsMediaUrl';

    /**
     * How long a browser or proxy may keep a PUBLIC `/media` answer — the PHP fallback and the
     * static copy alike (DMS-PUBLIC-CACHE-001, ADR-017 amendment 2026-12-12): one day, no
     * `immutable`, so taking a document off `public` reaches every cache within a day.
     */
    public const PUBLIC_CACHE_CONTROL = 'public, max-age=86400';

    /**
     * Version of the pipeline that makes the public copy of an image original (ADR-016 addendum
     * 2026-12-26). It is part of the copy's blob name, of its ETag and of its `?v=` token: raise
     * it when the copy's bytes would come out differently (another stripper rule, another
     * orientation handling) — every public original then gets a new copy, a new token and a new
     * ETag, without stored state.
     */
    public const PUBLIC_CLEAN_VERSION = 1;

    /** Blob name of the public copy beside `orig` (no profile variant may be named `orig…`, {@see \Z77\Module\Dms\Images\VariantSpec}). */
    private const CLEAN_VARIANT = BlobStorage::ORIGINAL . '-clean-v' . self::PUBLIC_CLEAN_VERSION;

    /** Built on first use: the metadata stripper (part of module-dms, `Images\Metadata`). */
    private ?ImageMetadataStripper $stripper = null;

    /** Built on first use: GD with the installation's quality, for an original that must be turned. */
    private ?GdImageProcessor $gd = null;

    /**
     * What each folder says about its files, resolved once per instance for the marks
     * ({@see imageMarks()}, {@see videoMarks()}, {@see passMarks()}).
     *
     * @var array<int, \Z77\Module\Dms\Types\FolderRule>
     */
    private array $folderRules = [];

    /** Read on first use ({@see passTypeOf()}). */
    private ?PassTypeRegistry $passes = null;

    public function __construct(
        private DocumentRepository $documents,
        private FolderRepository $folders,
        private UnifiedEntityManager $em,
        private BlobStorage $blob,
        private SaveService $saveService,
        private AccessControlEntryRepository $aces,
        private Authz $authz,
        private DataCache $cache,
        /** Who else claims a folder's name and place: `(Folder): ?string`, the reason or null ({@see assertFolderMayChange()}). */
        private ?\Closure $folderClaim = null,
    ) {}

    public static function create(): self
    {
        $uem = DI::getUnifiedEntityManager();

        $service = new self(
            $uem->getRepository(Document::class),
            $uem->getRepository(Folder::class),
            $uem,
            new LocalBlobStorage(),
            SaveService::create(),
            $uem->getRepository(AccessControlEntry::class),
            Authz::create(),
            DI::getCacheManager()->data(),
            static fn (Folder $folder): ?string => ContentAreas::create()->claims($folder),
        );
        // The grants modules declare on their partitions (`dmsPartitionGrants`), applied once
        // per installation — on the first DMS use after a deploy, so an existing installation
        // gets a new declaration without a setup step. Once per process; never throws.
        ModuleGrants::ensure($service);

        return $service;
    }

    // ── read ────────────────────────────────────────────────────────────────

    /**
     * Live (non-deleted) documents in a folder, in the EDITOR'S order: `sortKey`, id as the
     * stable tie-breaker — never file/record order (a SQL driver has no order without
     * `ORDER BY`). This is the order the Drive shows and a consumer (slider, gallery) renders.
     *
     * @return Document[]
     */
    public function listByFolder(?int $folderId): array
    {
        $docs = $this->live($this->documents->findByFolder($folderId));
        usort($docs, static fn(Document $a, Document $b) =>
            [$a->getSortKey(), (int) $a->getId()] <=> [$b->getSortKey(), (int) $b->getId()]);

        return $docs;
    }

    /**
     * All live documents under a partition root (the whole subtree, ADR-020).
     *
     * @return Document[]
     */
    public function listByRoot(int $rootId): array
    {
        $index = $this->folderIndex();

        return array_values(array_filter(
            $this->listAll(),
            fn(Document $d) => $this->rootIdOf($d->getFolderId(), $index) === $rootId
        ));
    }

    /**
     * Every live document (all partitions).
     *
     * @return Document[]
     */
    public function listAll(): array
    {
        return $this->live($this->documents->findAll());
    }

    /**
     * A live document by id, or null (also null if soft-deleted).
     */
    public function get(int $id): ?Document
    {
        $doc = $this->documents->find($id);

        return ($doc instanceof Document && !$doc->isDeleted()) ? $doc : null;
    }

    /**
     * The partition a folder belongs to (the child of the drive root at the top of its
     * parent chain, ADR-021), or null for an unknown folder or the drive root itself.
     * A partition resolves to itself. The scope of an entity IS this derivation — never
     * a stored field (ADR-020).
     */
    public function rootOf(int $folderId): ?Folder
    {
        $index  = $this->folderIndex();
        $rootId = $this->rootIdOf($folderId, $index);

        return $rootId !== null ? ($index[$rootId] ?? null) : null;
    }

    /**
     * The partition IDENT of a folder for image-profile resolution: the partition root's
     * `key ?? slug` (a keyless, human-created partition is addressed by its slug — the
     * `?key=` mount pattern; ADR-020 rev.). Null for an unknown folder / the drive root.
     */
    public function partitionIdentOf(int $folderId): ?string
    {
        $root = $this->rootOf($folderId);
        if ($root === null) {
            return null;
        }

        return $root->getKey() ?? ($root->getSlug() !== '' ? $root->getSlug() : null);
    }

    /**
     * Partition id for a folder id via the given index (cycle-guarded), or null. The
     * partition is the chain link just BELOW the top (`parentId = null` = the drive
     * root, ADR-021); the drive root itself has no partition.
     *
     * @param array<int, Folder> $index
     */
    private function rootIdOf(?int $folderId, array $index): ?int
    {
        $cur   = $folderId;
        $prev  = null;
        $guard = Folder::MAX_CHAIN;
        while ($cur !== null && $guard-- > 0) {
            $folder = $index[$cur] ?? null;
            if ($folder === null) {
                return null;
            }
            if ($folder->getParentId() === null) {
                return $prev; // $cur is the drive root; the previous link is the partition
            }
            $prev = $cur;
            $cur  = $folder->getParentId();
        }

        return null;
    }

    /**
     * The single drive root (ADR-021 rule 1): get-or-create, plus self-healing — any
     * OTHER top-level folder (pre-ADR-021 data, or a corrupt second top) is adopted as a
     * child of the root, so the single-root invariant holds after every call. System
     * path (trusted, like {@see rootFolder}); reads stay find-only
     * ({@see FolderRepository::findDriveRoot}).
     */
    public function driveRoot(): Folder
    {
        $drive = $this->folders->findDriveRoot();

        if ($drive === null) {
            $drive = new Folder();
            $drive->setKey(Folder::DRIVE_KEY);
            $drive->setName('Drive');
            $drive->setParentId(null);
            $drive->setSystem(true);
            $drive->setOwnerId(null); // null = z77 core / system (ADR-017 convention)
            $drive->setSlug(Folder::DRIVE_KEY);
            $drive->setSortKey(0);
            $this->em->persist($drive);
            $this->em->flush();

            // S3 (TOCTOU): a concurrent create may have won — re-resolve deterministically.
            $winner = $this->folders->findDriveRoot();
            $drive  = $winner instanceof Folder ? $winner : $drive;
        }

        // Adopt strays: every remaining top-level folder becomes a partition (a child of
        // the drive root) — pre-ADR-021 partitions keep their id/slug, URLs stay stable.
        $adopted = false;
        foreach ($this->folders->findBy(['parent_id' => null]) as $stray) {
            if ($stray->getId() !== $drive->getId()) {
                $stray->setParentId($drive->getId());
                $this->em->persist($stray);
                $adopted = true;
            }
        }
        if ($adopted) {
            $this->em->flush();
        }

        return $drive;
    }

    /**
     * Get-or-create the partition a module declares (ADR-020 rule 3/4 / ADR-021). The
     * `$key` MUST be a code constant of the module — NEVER request input (S2,
     * root-squatting) — and never the reserved {@see Folder::DRIVE_KEY}. System path,
     * ungated like `saveGenerated`: a missing partition is created as a `system = true`
     * child of the drive root (rename/move/delete-locked — its slug is the top segment
     * of every public URL of the partition, S4) with no owner (the SUPER_USER grants
     * access, ADR-020 "existence vs. access"). Key uniqueness is get-or-create by
     * construction; deterministic on a duplicate (File driver, no unique index — S3):
     * the smallest id wins.
     */
    public function rootFolder(string $key, ?string $name = null): Folder
    {
        if ($key === Folder::DRIVE_KEY) {
            throw new \InvalidArgumentException(
                "Folder key '" . Folder::DRIVE_KEY . "' is reserved for the drive root (ADR-021)."
            );
        }

        $existing = $this->folders->findRootByKey($key);
        if ($existing instanceof Folder) {
            return $existing;
        }

        $folder = new Folder();
        $folder->setKey($key); // validates the charset (S2); throws on garbage
        $folder->setName($name ?? $key);
        $folder->setParentId($this->driveRoot()->getId()); // partitions are root children (ADR-021)
        $folder->setSystem(true);
        $folder->setOwnerId(null);
        $folder->setSlug($this->uniqueRootSlug($name ?? $key));
        $folder->setSortKey($this->nextRootSortKey());
        $this->em->persist($folder);
        $this->em->flush();
        ActivityLog::folder(ActivityEvent::FOLDER_CREATED, (int) $folder->getId(), $folder->getParentId());

        // S3 (TOCTOU): a concurrent create may have won — re-resolve deterministically.
        $winner = $this->folders->findRootByKey($key);

        return $winner instanceof Folder ? $winner : $folder;
    }

    /**
     * The module's scoped write handle (ADR-021 rule 4). The target partition is the
     * module's own `$moduleKey` unless `dmsConfig['moduleFolders']` remaps it
     * (`['<module-key>' => '<partition-key>']` — the optional remapping foreseen by
     * ADR-020; the module key itself stays a CODE constant, S2). The partition is
     * ensured get-or-create ({@see rootFolder}); every write through the handle is
     * confined to that subtree ({@see ModuleDrive}). `$name` names a partition this call
     * CREATES (the Drive shows it; default: the key) — an existing one keeps its name.
     */
    public function forModule(string $moduleKey, ?string $name = null): ModuleDrive
    {
        $targetKey = $this->moduleTargetKey($moduleKey);
        // Whether THIS call creates the partition — a module may set up what is new
        // (ModuleDrive::created()), never re-decide what a person has set since.
        $existed   = $this->folders->findRootByKey($targetKey) instanceof Folder;

        $drive = new ModuleDrive(
            $this,
            $this->folders,
            $this->em,
            $this->aces,
            $this->blob,
            $this->rootFolder($targetKey, $name),
            !$existed,
        );
        if (!$existed) {
            // A partition created just now gets the module's declared grants at once.
            ModuleGrants::ensureCreated($moduleKey, $drive);
        }

        return $drive;
    }

    /**
     * The module's handle on its partition ONLY when the partition exists — find-only, never
     * creates (unlike {@see forModule()}). The same `moduleFolders` resolution. Null = there is
     * no partition yet (the module has stored nothing).
     */
    public function findModule(string $moduleKey): ?ModuleDrive
    {
        $targetKey = $this->moduleTargetKey($moduleKey);
        $root      = $this->folders->findRootByKey($targetKey);
        if (!$root instanceof Folder) {
            return null;
        }

        return new ModuleDrive($this, $this->folders, $this->em, $this->aces, $this->blob, $root, false);
    }

    /** The partition key a module writes into: its own key unless `dmsConfig['moduleFolders']` remaps it. */
    public function moduleTargetKey(string $moduleKey): string
    {
        $map = DI::getModuleManager()->getModuleConfig('dms')?->get('moduleFolders', []) ?? [];

        return (is_array($map) ? ($map[$moduleKey] ?? null) : null) ?? $moduleKey;
    }

    /**
     * URL-safe root slug, unique among the roots AND the directories in `public/media` (`-2`/`-3`…
     * on collision): a hand-placed directory there must not become a partition, the framework
     * would look after it as its own.
     */
    private function uniqueRootSlug(string $name): string
    {
        $base = Naming::toSlug($name);
        if ($base === '') {
            $base = 'bereich';
        }
        $taken = [];
        foreach ($this->folders->findRoots() as $root) {
            $taken[$root->getSlug()] = true;
        }
        $slug = $base;
        $n    = 2;
        while (isset($taken[$slug]) || $this->mediaDirectoryExists($slug)) {
            $slug = $base . '-' . $n++;
        }

        return $slug;
    }

    /**
     * Is `public/media/<slug>` taken on the disk, a link included? A partition's slug must avoid it:
     * the slug is the first segment of the `/media` path. Asked for a NEW slug only: a partition's
     * own directory is its own.
     */
    public function mediaDirectoryExists(string $slug): bool
    {
        $path = $this->mediaBase() . '/' . $slug;

        return file_exists($path) || is_link($path);
    }

    /** Next free sortKey at the top level (appended after the existing roots). */
    private function nextRootSortKey(): int
    {
        $max = -1;
        foreach ($this->folders->findRoots() as $root) {
            $max = max($max, $root->getSortKey());
        }

        return $max + 1;
    }

    // ── delivery ──────────────────────────────────────────────────────────────

    /**
     * Build the response for a (already authorised) document. `$variant` selects an
     * image derivative (null = the original); `$download` forces an attachment instead
     * of inline display.
     *
     * The original is reported to `dmsConfig['activityHook']`, at its first piece
     * ({@see ActivityLog::delivered}): a caller holding a gate of its own is covered. A variant
     * never is, and `$report: false` is for the anonymous public `/media` delivery, which is
     * nobody's action (DMS-ACTIVITY-001).
     *
     * @throws NotFoundException when the document is deleted, the variant is unknown,
     *                           or the bytes are missing
     */
    public function serve(Document $doc, ?string $variant = null, bool $download = false, ?string $cacheControl = null, bool $report = true): FileResponse
    {
        if ($doc->isDeleted()) {
            throw new NotFoundException('Document not found.');
        }

        $variantName = $variant ?? BlobStorage::ORIGINAL;
        if ($variantName !== BlobStorage::ORIGINAL && !array_key_exists($variantName, $doc->getVariants())) {
            throw new NotFoundException("Unknown variant '{$variantName}'.");
        }

        $ext  = $this->variantExt($doc, $variantName);
        $mime = $this->variantMime($doc, $variantName);

        $path = $this->blob->path($doc->getId(), $variantName, $ext);
        if ($path === null) {
            throw new NotFoundException('Document bytes not found.');
        }

        // A type allowed by extension only (F4) is never rendered by a browser.
        $attachment = $download || DocumentKind::tryFrom($doc->getKind())?->alwaysDownload();
        $etag       = $doc->getChecksum() . '-' . $variantName;
        // A variant's bytes change without the original's checksum (a rebuild, a format or
        // quality change): its own content stamp is part of its ETag, so a cache revalidating
        // the address without the `?v=` token gets the new bytes, never a 304 for the old ones
        // (image-tool-bauplan §9). A row from before the stamp keeps the short form.
        $sum = $variantName !== BlobStorage::ORIGINAL ? ($doc->getVariants()[$variantName]['sum'] ?? null) : null;
        if (is_string($sum) && preg_match('/^[0-9a-f]{8}$/', $sum) === 1) {
            $etag .= '-' . $sum;
        }

        if ($report && $variantName === BlobStorage::ORIGINAL) {
            ActivityLog::delivered(
                // What the browser gets, not what was asked: the output policy may force a download.
                $attachment || !DeliveryPolicy::allowsInline($mime) ? ActivityEvent::DOCUMENT_DOWNLOADED : ActivityEvent::DOCUMENT_OPENED,
                (int) $doc->getId(),
                $doc->getFolderId(),
                $path,
                $etag,
            );
        }

        return new FileResponse(
            path: $path,
            filename: $doc->getOriginalName(),
            mimeType: $mime,
            disposition: $attachment ? FileResponse::ATTACHMENT : FileResponse::INLINE,
            etag: $etag,
            // Default to the safe (private) policy; the public `/media` branch passes an
            // explicit public one-day `cacheControl` (OutputController, DMS-PUBLIC-CACHE-001).
            cacheControl: $cacheControl ?? 'private, no-cache',
        );
    }

    /**
     * The answer of the PUBLIC `/media` branch (OutputController): nobody's action, so nothing is
     * reported (DMS-ACTIVITY-001), the one-day public cache (DMS-PUBLIC-CACHE-001). A variant is
     * served as {@see serve()} serves it — GD wrote it, it carries no metadata. The ORIGINAL of an
     * image is its public copy ({@see publicOriginalPath()}): no metadata, and its own ETag
     * ({@see publicOriginalEtag()}), because its bytes are not the original's. Never the stored
     * original: no copy = 404. An original without a clean copy by design ({@see hasCleanCopy()}:
     * not an image, or an SVG) is served by {@see serve()} exactly as before.
     *
     * Re-gates on {@see isPubliclyDelivered()}, so a caller cannot hand out a protected byte.
     *
     * @throws NotFoundException when the document is not publicly delivered, the variant is
     *                           unknown, or there is no public copy of the original
     */
    public function servePublic(Document $doc, ?string $variant = null): FileResponse
    {
        if (!$this->isPubliclyDelivered($doc)) {
            throw new NotFoundException('Media not found.');
        }
        if ($variant !== null && $variant !== BlobStorage::ORIGINAL) {
            return $this->serve($doc, $variant, download: false, cacheControl: self::PUBLIC_CACHE_CONTROL, report: false);
        }
        if (!self::hasCleanCopy($doc->getKind(), $doc->getMimeType())) {
            return $this->serve($doc, null, download: false, cacheControl: self::PUBLIC_CACHE_CONTROL, report: false);
        }

        $path = $this->publicOriginalPath($doc);
        if ($path === null) {
            throw new NotFoundException('Media not found.');
        }

        return new FileResponse(
            path: $path,
            filename: $doc->getOriginalName(),
            mimeType: $doc->getMimeType(),
            disposition: DocumentKind::tryFrom($doc->getKind())?->alwaysDownload() ? FileResponse::ATTACHMENT : FileResponse::INLINE,
            etag: self::publicOriginalEtag($doc->getChecksum(), $doc->getKind(), $doc->getMimeType()),
            cacheControl: self::PUBLIC_CACHE_CONTROL,
        );
    }

    /**
     * Is the PUBLIC original of a document of this kind and MIME a clean copy without metadata?
     * An image, except SVG: a vector graphic from a design tool carries no camera or GPS data, and
     * its active content is handled by `DeliveryPolicy::SVG_CSP` on every hit (owner decision
     * 2026-12-26, changing decision 6 of the ADR-016 addendum). Every other kind: out of scope,
     * delivered as stored.
     */
    public static function hasCleanCopy(string $kind, string $mime): bool
    {
        return $kind === DocumentKind::Image->value && !self::isSvgMime($mime);
    }

    /** The SVG test of `DeliveryPolicy::classify()`: an `image/*` type containing `svg`. */
    private static function isSvgMime(string $mime): bool
    {
        $bare = self::bareMime($mime);

        return str_starts_with($bare, 'image/') && str_contains($bare, 'svg');
    }

    /**
     * The `?v=` token of a document's PUBLIC original. An image is delivered as its public copy,
     * whose bytes depend on the original AND on the pipeline that made it, so the token is derived
     * from both (checksum + {@see PUBLIC_CLEAN_VERSION}); no state is stored. Any other kind, and
     * an SVG ({@see hasCleanCopy()}), is delivered as stored and keeps the checksum prefix.
     */
    public static function publicOriginalToken(string $checksum, string $kind, string $mime = ''): string
    {
        return self::hasCleanCopy($kind, $mime)
            ? substr(hash('sha256', $checksum . '|public-clean|' . self::PUBLIC_CLEAN_VERSION), 0, 8)
            : substr($checksum, 0, 8);
    }

    /**
     * The ETag of a document's PUBLIC original: for an image the public copy's
     * (`<checksum>-orig-clean<version>`), never the stored original's `<checksum>-orig` — a cache
     * holding the original under that tag must not be told it is still valid. Any other kind as
     * {@see serve()} names it.
     */
    public static function publicOriginalEtag(string $checksum, string $kind, string $mime = ''): string
    {
        return self::hasCleanCopy($kind, $mime)
            ? $checksum . '-' . BlobStorage::ORIGINAL . '-clean' . self::PUBLIC_CLEAN_VERSION
            : $checksum . '-' . BlobStorage::ORIGINAL;
    }

    /**
     * May `/media` hand out a document of this kind and format at all? Every kind but an image:
     * yes, as before (PDF, video and Office metadata are a known issue, ADR-016 addendum
     * 2026-12-26). SVG: yes, as before ({@see hasCleanCopy()}). Any other image: only in a format
     * whose metadata the stripper can remove (JPEG, PNG, WebP, GIF; BMP and ICO carry none). HEIC,
     * AVIF, TIFF and any other `image/*` are not publicly deliverable — never the stored original
     * instead (owner decision 2026-12-26).
     */
    public function isPublicFormat(Document $doc): bool
    {
        if (!self::hasCleanCopy($doc->getKind(), $doc->getMimeType())) {
            return true;
        }

        return $this->stripper()->supports(self::bareMime($doc->getMimeType()));
    }

    /**
     * The file the PUBLIC read points hand out as a document's original — the one resolver behind
     * {@see servePublic()}, {@see materialize()} and {@see publicFileForPath()} (ADR-016 addendum
     * 2026-12-26). Not an access gate: the caller has judged {@see isPubliclyDelivered()}.
     *
     * - Not an image, or an SVG ({@see hasCleanCopy()}): the stored original.
     * - An image: its public copy `<id>/orig-clean-v<version>.<ext>` beside the original, made on
     *   the first call and kept until the bytes change (replace and purge remove the whole
     *   blob directory). Orientation 1: the original with its metadata stripped, pixels and
     *   ICC profile untouched. Orientation 2 to 8: the pixels turned by GD and re-encoded
     *   ({@see GdImageProcessor::orient()}); when that does not fit the memory guard, the
     *   stripped original with ONLY the Orientation tag kept (a browser turns it).
     * - Null — the original is not publicly deliverable: an image format the stripper does not
     *   support, a file it judges malformed, a missing blob, any failure. Never a fallback to
     *   `orig`.
     *
     * Written to a temp file beside the original and renamed, so a concurrent first hit never
     * reads half a file; two first hits write the same bytes, the later rename wins.
     */
    public function publicOriginalPath(Document $doc): ?string
    {
        if ($doc->isDeleted()) {
            return null;
        }
        $id   = (int) $doc->getId();
        $ext  = $doc->getExt();
        $orig = $this->blob->path($id, BlobStorage::ORIGINAL, $ext);
        if ($orig === null) {
            return null;
        }
        if (!self::hasCleanCopy($doc->getKind(), $doc->getMimeType())) {
            return $orig;
        }
        if (!$this->isPublicFormat($doc)) {
            return null;
        }
        $clean = $this->blob->path($id, self::CLEAN_VARIANT, $ext);
        if ($clean !== null) {
            return $clean;
        }

        $tmp = dirname($orig) . '/' . self::CLEAN_VARIANT . '.' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            if (!$this->buildCleanOriginal($doc, $orig, $tmp)) {
                @unlink($tmp);
                return null;
            }
            $this->blob->putFile($id, self::CLEAN_VARIANT, $ext, $tmp, false);
        } catch (\Throwable $e) {
            error_log("[dms] public copy of document {$id} not written: " . $e->getMessage());
            @unlink($tmp);
            return null;
        }
        @unlink($tmp); // gone after the rename; left only when the store had to copy it
        // The copies of earlier pipeline versions are of no use any more.
        for ($v = 1; $v < self::PUBLIC_CLEAN_VERSION; $v++) {
            try {
                $this->blob->deleteVariant($id, BlobStorage::ORIGINAL . '-clean-v' . $v, $ext);
            } catch (\Throwable) {
                // a leftover goes with the next replace or purge
            }
        }

        return $this->blob->path($id, self::CLEAN_VARIANT, $ext);
    }

    /**
     * Makes the public copy of a document right after a save, when the document is publicly
     * delivered as it stands (the common case: an upload into a public folder), so the first
     * visitor does not pay for it. Best effort: a failure is logged and leaves the save a save —
     * the copy is made on the first public read then, or the original is not delivered.
     */
    public function ensurePublicOriginal(Document $doc): void
    {
        try {
            if (self::hasCleanCopy($doc->getKind(), $doc->getMimeType()) && $this->isPubliclyDelivered($doc)) {
                $this->publicOriginalPath($doc);
            }
        } catch (\Throwable $e) {
            error_log('[dms] public copy after the save of document ' . (int) $doc->getId() . ': ' . $e->getMessage());
        }
    }

    /**
     * Makes the static copies of a display video right after its files changed, when the document is
     * publicly delivered as it stands: the first copy of a film of several hundred MB belongs into the
     * person's request, not into the first visitor's (video-type-bauplan §12). Best effort, as
     * {@see ensurePublicOriginal()}; nothing for every other document. The Drive previews are not public
     * content and wait for a hit.
     */
    public function ensurePublicVideo(Document $doc): void
    {
        try {
            $set = VideoSet::of($doc);
            if ($set === null || !$this->isPubliclyDelivered($doc)) {
                return;
            }
            foreach ($set->files as $file) {
                $this->materialize($doc, $file['variant'] ?? BlobStorage::ORIGINAL);
                if ($file['poster'] !== null) {
                    $this->materialize($doc, $file['poster']);
                }
            }
        } catch (\Throwable $e) {
            error_log('[dms] static copies of video ' . (int) $doc->getId() . ': ' . $e->getMessage());
        }
    }

    /**
     * For the Drive: is this image's original withheld from `/media` although its folder delivers
     * publicly? An image format without a public copy, or (with `$build`) a file the stripper
     * judged malformed. `$build` false checks the format only — a list of many rows makes no copy;
     * true makes the copy when it is missing, as the first public hit would.
     */
    public function publicOriginalWithheld(Document $doc, bool $build = true): bool
    {
        if ($doc->isDeleted() || !self::hasCleanCopy($doc->getKind(), $doc->getMimeType()) || $this->effectiveDeliveryMode($doc) !== 'public') {
            return false;
        }
        if (!$this->isPublicFormat($doc)) {
            return true;
        }

        return $build && $this->publicOriginalPath($doc) === null;
    }

    /**
     * Whether `public/media` holds a copy of the document's ORIGINAL that is not what public
     * delivery hands out now — a copy written before the public copies existed (with the
     * original's metadata), or one of a document no longer publicly delivered. With `$apply` it
     * is removed (the next public hit writes the right one); the trial run only reports. Compared
     * by bytes, so a second pass finds nothing. Only this one file, never a directory
     * (`bin/dms-rebuild-variants.php`, ADR-016 addendum 2026-12-26).
     */
    public function staleOriginalCopy(Document $doc, bool $apply): bool
    {
        $dir = $this->materializedDir($doc);
        if ($dir === null || !$this->mediaPathIsOwn($this->folderSlugPath($doc))) {
            return false;
        }
        $file = $dir . '/' . $this->materializedName($doc, BlobStorage::ORIGINAL);
        if (!is_file($file) || is_link($file)) {
            return false;
        }

        $stale = true;
        if ($this->isPubliclyDelivered($doc)) {
            $temp     = null;
            $expected = $apply ? $this->publicOriginalPath($doc) : $this->trialPublicOriginal($doc, $temp);
            $stale    = $expected === null || @hash_file('sha256', $expected) !== @hash_file('sha256', $file);
            if ($temp !== null) {
                @unlink($temp);
            }
        }
        if ($stale && $apply && !$this->removeCopy($file)) {
            $this->reportStuckCopies([$file]);
        }

        return $stale;
    }

    /**
     * What {@see publicOriginalPath()} would hand out, without writing into the store: the
     * existing copy, or one built into a temp file outside the installation (`$temp`, the
     * caller removes it).
     */
    private function trialPublicOriginal(Document $doc, ?string &$temp): ?string
    {
        $id   = (int) $doc->getId();
        $ext  = $doc->getExt();
        $orig = $this->blob->path($id, BlobStorage::ORIGINAL, $ext);
        if ($orig === null || !self::hasCleanCopy($doc->getKind(), $doc->getMimeType())) {
            return $orig;
        }
        if (!$this->isPublicFormat($doc)) {
            return null;
        }
        $clean = $this->blob->path($id, self::CLEAN_VARIANT, $ext);
        if ($clean !== null) {
            return $clean;
        }
        $temp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/z77-clean-' . bin2hex(random_bytes(8)) . '.' . $ext;
        try {
            return $this->buildCleanOriginal($doc, $orig, $temp) ? $temp : null;
        } catch (\Throwable $e) {
            error_log("[dms] trial public copy of document {$id}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Writes the public copy of an image original to `$target`; true when it was written. See
     * {@see publicOriginalPath()} for what the copy holds.
     */
    private function buildCleanOriginal(Document $doc, string $source, string $target): bool
    {
        $mime = self::bareMime($doc->getMimeType());
        try {
            $orientation = ExifOrientation::read($source, $mime);
        } catch (\Throwable) {
            $orientation = 1; // in doubt, no turn
        }
        $orientation = $orientation >= 1 && $orientation <= 8 ? $orientation : 1;

        if ($orientation !== 1) {
            $bytes    = @file_get_contents($source);
            $oriented = $bytes !== false ? $this->gd()->orient($bytes, $doc->getExt(), $orientation) : null;
            unset($bytes);
            if ($oriented !== null) {
                return file_put_contents($target, $oriented) === strlen($oriented);
            }
        }

        // Orientation 1: strip only. Turned but too big for GD: strip, keeping the Orientation tag alone.
        $outcome = $this->stripper()->strip($source, $target, $mime, $orientation);
        if ($outcome === StripOutcome::Malformed) {
            error_log('[dms] public copy: document ' . (int) $doc->getId() . ' is not a well-formed ' . $mime . '; its original is not delivered publicly.');
        }

        return $outcome === StripOutcome::Cleaned && is_file($target);
    }

    private function stripper(): ImageMetadataStripper
    {
        return $this->stripper ??= new ImageMetadataStripper();
    }

    private function gd(): GdImageProcessor
    {
        return $this->gd ??= GdImageProcessor::fromConfig();
    }

    /** A MIME without parameters, lower case (`IMAGE/JPEG; x=y` → `image/jpeg`). */
    private static function bareMime(string $mime): string
    {
        return strtolower(trim(explode(';', $mime, 2)[0]));
    }

    /**
     * The stored extension of a variant blob. A derivative can differ from the document's
     * own extension (a video's poster variants are `jpg`); the ext is recorded in the variant
     * meta ({@see ProcessedVariant::toMeta}). Falls back to the document extension for the
     * original and for legacy image variants persisted before the ext was stored (there the
     * variant ext always equalled the document ext, so the fallback is correct).
     */
    private function variantExt(Document $doc, string $variantName): string
    {
        return self::variantExtFromMap($variantName, $doc->getVariants(), $doc->getExt());
    }

    /**
     * A variant may have a different extension than the original (a video poster is `jpg`
     * though the video is `mp4`) — its MIME goes by the VARIANT's own extension.
     */
    private function variantMime(Document $doc, string $variantName): string
    {
        return $variantName === BlobStorage::ORIGINAL
            ? $doc->getMimeType()
            : self::mimeForExt($this->variantExt($doc, $variantName), $doc->getMimeType());
    }

    /** Ext of a variant from a stored variants map (entity-free twin of {@see variantExt}). */
    private static function variantExtFromMap(string $variantName, array $variants, string $docExt): string
    {
        if ($variantName === BlobStorage::ORIGINAL) {
            return $docExt;
        }
        $meta = $variants[$variantName] ?? null;

        return (is_array($meta) && !empty($meta['ext'])) ? (string) $meta['ext'] : $docExt;
    }

    /** Best-effort MIME for a served variant (an image derivative, a size of a display video), by extension; `$fallback` otherwise. */
    private static function mimeForExt(string $ext, string $fallback): string
    {
        return match (strtolower($ext)) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png'         => 'image/png',
            'webp'        => 'image/webp',
            'gif'         => 'image/gif',
            'avif'        => 'image/avif',
            'mp4'         => 'video/mp4',
            default       => $fallback,
        };
    }

    /**
     * The ONLY way to build a public `/media` URL for templates/modules (decided
     * 2026-07-02). Appends a content-version token (`?v=` + checksum prefix) so an
     * in-place byte replace ({@see SaveService::replace}) busts long-lived browser
     * caches: the static file may be cached for a year (deploy `.htaccess`), the token
     * changes exactly when the bytes change — path and identity stay stable. Never
     * assemble a `/media` path by hand — a hand-built URL has no version token and goes
     * stale after a replace.
     *
     * Pure URL building — NO access gate (delivery is gated by the OutputController /
     * the static copy only exists for effectively-public, active-chain documents). For a
     * non-public document the returned URL simply 404s. Returns null for a soft-deleted
     * document or a broken/unslugged folder chain.
     */
    public function publicUrl(Document $doc, ?string $variant = null): ?string
    {
        if ($doc->isDeleted()) {
            return null;
        }

        return $this->buildPublicUrl(
            $this->folderSlugPath($doc),
            $doc->getSlug(),
            $variant,
            $doc->getExt(),
            $doc->getVariants(),
            $doc->getChecksum(),
            $doc->getKind(),
            $doc->getMimeType(),
        );
    }

    /**
     * The single `/media` URL assembler — used by {@see publicUrl()} (entity path) AND the
     * cached {@see urlForPath()} (template path), so both produce byte-identical URLs. Returns
     * null for an unslugged document, a broken/empty folder-slug chain, or a missing variant.
     * Appends the `?v=` content-version token: for the original the document checksum, for a
     * variant its own content stamp (`sum`, {@see \Z77\Module\Dms\Images\ProcessedVariant::toMeta}) —
     * recomputed variants change their bytes while the original and its checksum stay
     * (DMS-VARIANT-QUALITY-001). A variant stored before that stamp existed keeps the
     * checksum token, so its address does not change until its bytes do. The original of an
     * image (not an SVG) is delivered as its public copy, so its token is {@see publicOriginalToken()}.
     */
    private function buildPublicUrl(
        string $relPath,
        string $slug,
        ?string $variant,
        string $docExt,
        array $variants,
        string $checksum,
        string $kind,
        string $mime,
    ): ?string {
        if ($slug === '' || $relPath === '') {
            return null;
        }
        if ($variant !== null && !array_key_exists($variant, $variants)) {
            return null;
        }
        $ext  = $variant !== null ? self::variantExtFromMap($variant, $variants, $docExt) : $docExt;
        $file = $slug . ($variant !== null ? '.' . $variant : '') . '.' . $ext;

        if ($variant === null) {
            $token = self::publicOriginalToken($checksum, $kind, $mime);
        } else {
            $sum   = $variants[$variant]['sum'] ?? null;
            $token = is_string($sum) && preg_match('/^[a-f0-9]{8}$/D', $sum) === 1 ? $sum : substr($checksum, 0, 8);
        }

        return '/media/' . $relPath . '/' . $file . '?v=' . $token;
    }

    /**
     * Public `/media` URL for a document addressed by its structural slug path
     * (`'front/imgs/logo.png'` = partition-root slug + folder slugs + `<slug>.<ext>`).
     * Combines {@see resolve()} + {@see publicUrl()} so a caller (e.g. the `mediaUrl()`
     * template helper) never walks the tree itself. `$variant` selects an image variant
     * of the SAME document (the path always names the original leaf).
     *
     * Returns null when the path resolves to nothing (unknown / soft-deleted / ambiguous).
     * Builds the URL blindly like {@see publicUrl()} — it does NOT gate on `deliveryMode`;
     * a non-public document yields a URL that 404s at delivery.
     */
    public function urlForPath(string $path, ?string $variant = null): ?string
    {
        $key   = implode('/', array_filter(explode('/', $path), static fn($s) => $s !== ''));
        $entry = $this->publicPathIndex()[$key] ?? null;
        if ($entry === null) {
            return null;
        }

        return $this->buildPublicUrl(
            $entry['relPath'],
            $entry['slug'],
            $variant,
            $entry['ext'],
            $entry['variants'],
            $entry['checksum'],
            $entry['kind'],
            $entry['mime'],
        );
    }

    /**
     * The template-facing image bundle for a DMS document by structural slug path: the public
     * URL plus the localized `alt` / `caption` (current request language → i18n default → empty,
     * the {@see t()} resolution order) and the intrinsic pixel dimensions. Backs the
     * {@see \mediaImage()} helper; same index + cache as {@see urlForPath}. Returns null when the
     * path resolves to nothing.
     *
     * @return array{url: string, alt: string, caption: string, width: ?int, height: ?int}|null
     */
    public function imageForPath(string $path, ?string $variant = null): ?array
    {
        $key   = implode('/', array_filter(explode('/', $path), static fn($s) => $s !== ''));
        $entry = $this->publicPathIndex()[$key] ?? null;
        if ($entry === null) {
            return null;
        }
        $url = $this->buildPublicUrl(
            $entry['relPath'], $entry['slug'], $variant, $entry['ext'], $entry['variants'], $entry['checksum'], $entry['kind'], $entry['mime'],
        );
        if ($url === null) {
            return null;
        }

        // Dimensions must match the DELIVERED image, not the original. For a named derivative
        // use the variant's own w/h (ProcessedVariant::toMeta); for the original (variant null)
        // fall back to the document dimensions. buildPublicUrl() already returned null for an
        // unknown variant, so a non-null $variant is guaranteed present in the variants map here.
        $width  = $entry['width'] ?? null;
        $height = $entry['height'] ?? null;
        if ($variant !== null && isset($entry['variants'][$variant])) {
            $width  = $entry['variants'][$variant]['w'] ?? $width;
            $height = $entry['variants'][$variant]['h'] ?? $height;
        }

        return [
            'url'     => $url,
            'alt'     => $this->localizeMap($entry['alt'] ?? []),
            'caption' => $this->localizeMap($entry['caption'] ?? []),
            'width'   => $width,
            'height'  => $height,
        ];
    }

    /**
     * The live document a template names: by its id (what a form field stores) or by the structural
     * slug path of its original (`'front/kacheln/see.jpg'`; a variant's path names none). The one
     * resolver behind {@see \mediaSrcset()}, {@see \mediaVideo()} and {@see \mediaFile()}. No gate: the caller asks
     * {@see isPubliclyDelivered()}.
     */
    public function named(int|string $document): ?Document
    {
        if (is_int($document)) {
            return $this->get($document);
        }
        $hit = $this->resolve(array_values(array_filter(explode('/', $document), static fn (string $s): bool => $s !== '')));

        return $hit !== null && $hit['variant'] === BlobStorage::ORIGINAL ? $hit['document'] : null;
    }

    /**
     * `alt` and `caption` of a document in the current request language, raw ('' = none).
     *
     * @return array{alt: string, caption: string}
     */
    public function textsOf(Document $doc): array
    {
        return ['alt' => $this->localizeMap($doc->getAltMap()), 'caption' => $this->localizeMap($doc->getCaptionMap())];
    }

    /**
     * Resolve a `{ lang: text }` map to the current request language, falling back to the i18n
     * default language, then to the empty string (the {@see t()} resolution order).
     *
     * @param array<string,string> $map
     */
    private function localizeMap(array $map): string
    {
        if ($map === []) {
            return '';
        }
        $current = DI::getRequest()->getLanguage();
        if (!empty($map[$current])) {
            return (string) $map[$current];
        }

        return (string) ($map[DI::getI18n()->getDefaultLanguage()] ?? '');
    }

    /**
     * Read-gated byte delivery for a management surface (RF-4a): the current principal
     * needs effective `read` on the document (session principal, domain-enforced — a UI
     * gate is bypassable). For a BACKEND identity this does NOT require the active chain:
     * management must be able to preview inactive documents. Anyone else (a project's
     * member mount) gets only what is active on an active chain, the rule of the member ZIP
     * (DMS-ZIP-INACTIVE-001, ADR-017 amendment 2026-12-12 — DMS-DELIVERY-ACTIVE-001).
     * Denial → 404 (no existence leak).
     *
     * @throws NotFoundException when unknown, soft-deleted, not readable, or inactive for a non-backend identity
     */
    public function serveFor(int $id, ?string $variant = null, bool $download = false): FileResponse
    {
        $this->authz->require('document', $id, 'read');
        $doc = $this->get($id);
        if ($doc === null) {
            throw new NotFoundException('Document not found.');
        }
        $user = DI::getAuthService()->getCurrentUser();
        if (!($user !== null && $user->isBackendRealm()) && !$this->isActiveChain($doc)) {
            throw new NotFoundException('Document not found.');
        }

        return $this->serve($doc, $variant, $download);
    }

    /**
     * The file behind a `/media` path (`media/public/imgs/logo.png`, with or without the leading
     * slash or a `?v=` key) for server-side reading — only when the document is public and on an
     * active chain, exactly what `/media` delivers (module-newsletter's inline mail images,
     * `Mail\DmsImages`): for the original of an image its public copy, never the stored original
     * ({@see publicOriginalPath()}). Null otherwise.
     */
    public function publicFileForPath(string $path): ?string
    {
        $segments = array_values(array_filter(explode('/', (string) strtok(trim($path), '?')), static fn($s) => $s !== ''));
        if (($segments[0] ?? '') !== 'media') {
            return null;
        }
        $hit = $this->resolve(array_slice($segments, 1));
        if ($hit === null || !$this->isPubliclyDelivered($hit['document'])) {
            return null;
        }

        if ($hit['variant'] === BlobStorage::ORIGINAL) {
            return $this->publicOriginalPath($hit['document']);
        }

        return $this->blob->path($hit['document']->getId(), $hit['variant'], $this->variantExt($hit['document'], $hit['variant']));
    }

    /**
     * Resolve a structural `/media` path (ADR-017 §8 / ADR-020) to a document + variant.
     * The leading segments are the folder-slug chain from the tree top — the FIRST segment
     * is the partition-root slug (ADR-020 rule 5; the root is a real folder now, so it is
     * simply the first chain link). The last segment is the file: `<doc-slug>.<ext>`
     * (original) or `<doc-slug>.<variant>.<ext>` (a derivative — the variant lives in the
     * filename, ADR §8). Slugs never contain a dot, so the filename splits unambiguously.
     *
     * Pure resolution — NO `deliveryMode`/ACL/`active` gate (that is the OutputController's
     * job, R4c). Soft-deleted documents do not resolve. Returns `null` when the folder
     * chain, the document, or the requested variant does not exist, OR when more than one
     * live document shares the slug+ext in the folder (ambiguous → never serve a guess;
     * per-folder document-slug uniqueness is a save-side concern, R5).
     *
     * @param list<string> $segments the full path after `/media`
     * @return array{document: Document, variant: string}|null
     */
    public function resolve(array $segments): ?array
    {
        if ($segments === []) {
            return null;
        }

        $filename       = array_pop($segments);
        $folderSegments = $segments;

        // A document always lives in a folder — a bare `/media/<file>` (no folder
        // segment) never resolves. The minimum is `/media/<root-slug>/<file>`.
        if ($folderSegments === []) {
            return null;
        }

        // Walk the folder-slug chain from the drive root's children (ADR-021 rule 2: the
        // root's own slug is NOT a path segment — the first hop is the partition slug).
        $drive = $this->folders->findDriveRoot();
        if ($drive === null) {
            return null; // no root yet (fresh install, nothing seeded) — nothing resolves
        }
        $folders  = $this->folders->findAll();
        $parentId = $drive->getId();
        foreach ($folderSegments as $slugSegment) {
            $match = null;
            foreach ($folders as $folder) {
                if ($folder->getParentId() === $parentId && $folder->getSlug() === $slugSegment) {
                    $match = $folder;
                    break;
                }
            }
            if ($match === null) {
                return null;
            }
            $parentId = $match->getId();
        }

        // Split the filename into <slug>[.<variant>].<ext>.
        $parts = explode('.', $filename);
        $count = count($parts);
        if ($count === 2) {
            [$slug, $variant, $ext] = [$parts[0], BlobStorage::ORIGINAL, $parts[1]];
        } elseif ($count === 3) {
            [$slug, $variant, $ext] = [$parts[0], $parts[1], $parts[2]];
        } else {
            return null;
        }
        $ext = strtolower($ext);

        // Exactly one live document must match. For the ORIGINAL leaf the ext is the
        // document's own; for a VARIANT leaf the ext belongs to the variant (a video poster
        // is `slug.s.jpg` though the video is `slug.mp4`), so match on the variant's stored ext.
        $candidates = [];
        foreach ($this->documents->findByFolder($parentId) as $doc) {
            if ($doc->isDeleted() || $doc->getSlug() !== $slug) {
                continue;
            }
            if ($variant === BlobStorage::ORIGINAL) {
                if ($doc->getExt() === $ext) {
                    $candidates[] = $doc;
                }
            } elseif (array_key_exists($variant, $doc->getVariants()) && $this->variantExt($doc, $variant) === $ext) {
                $candidates[] = $doc;
            }
        }
        if (count($candidates) !== 1) {
            return null;
        }

        return ['document' => $candidates[0], 'variant' => $variant];
    }

    /**
     * Effective delivery mode of a document (ADR-017 §3): own mode if set, else the
     * nearest ancestor folder's mode, else the root default `protected`. A `sealed`
     * ancestor (or own `sealed`) caps the whole subtree — the vault can never be opened.
     * Drives the OutputController branch: `public` = served openly; `protected`/`sealed`
     * = ACL `READ` + `active` gate before any byte.
     */
    public function effectiveDeliveryMode(Document $doc): string
    {
        return $this->resolveEffective($doc->getDeliveryMode(), $doc->getFolderId());
    }

    /**
     * Whether `/media` hands this document to anybody, without a login: not soft-deleted, a
     * kind and format public delivery may hand out ({@see isPublicFormat()}: an image only in a
     * format with a public copy), effectively `public`, and the whole active chain holds (the
     * OutputController's open branch). The one predicate behind the lazy fill
     * ({@see materialize}), the server-side read ({@see publicFileForPath}) and a page that
     * embeds the document (the media content blocks) — {@see publicUrl()} builds its URL
     * blindly, so a caller that must not print a dead link asks this first. An image whose
     * public copy fails (malformed) passes here and still answers 404 for its original.
     */
    public function isPubliclyDelivered(Document $doc): bool
    {
        return !$doc->isDeleted()
            && $this->isPublicFormat($doc)
            && $this->effectiveDeliveryMode($doc) === 'public'
            && $this->isActiveChain($doc);
    }

    /**
     * Effective delivery mode of a folder — like {@see effectiveDeliveryMode} but the
     * ancestor walk starts at the folder's parent (the folder's own mode is its own).
     */
    public function effectiveFolderDeliveryMode(Folder $folder): string
    {
        return $this->resolveEffective($folder->getDeliveryMode(), $folder->getParentId());
    }

    /**
     * Resolve an effective delivery mode: own mode if set, else the nearest ancestor
     * folder's mode, else the default `protected`; a `sealed` anywhere in
     * `own + ancestors` caps the whole result to `sealed`. `$ancestorStartId` is where the
     * ancestor walk begins (a document → its folder; a folder → its parent). The chain
     * ends at the partition root — a real folder whose own mode inherits down (ADR-020).
     */
    private function resolveEffective(?string $ownMode, ?int $ancestorStartId): string
    {
        $sealed    = ($ownMode === 'sealed');
        $inherited = null;

        if ($ancestorStartId !== null) {
            $index   = $this->folderIndex();
            $current = $index[$ancestorStartId] ?? null;
            $guard   = Folder::MAX_CHAIN;
            while ($current !== null && $guard-- > 0) {
                $mode = $current->getDeliveryMode();
                if ($mode === 'sealed') {
                    $sealed = true;
                }
                if ($inherited === null && $mode !== null) {
                    $inherited = $mode;
                }
                $pid     = $current->getParentId();
                $current = $pid !== null ? ($index[$pid] ?? null) : null;
            }
            if ($current !== null) {
                // The walk hit the chain limit (too deep, or a cycle): a seal above the cut
                // would go unseen, so the answer is the closed one (DMS-DEPTH-001).
                $sealed = true;
            }
        }

        if ($sealed) {
            return 'sealed';
        }
        return $ownMode ?? $inherited ?? 'protected';
    }

    // ── mutate ──────────────────────────────────────────────────────────────

    /**
     * Persist a module-generated file (e.g. an invoice PDF).
     */
    public function saveGenerated(string $bytes, SaveRequest $req): Document
    {
        $doc = $this->saveService->saveGenerated($bytes, $req); // nothing materialized yet — lazy fill
        $this->ensurePublicOriginal($doc);                      // an image into a public folder: its public copy now
        $this->ensurePublicVideo($doc);

        return $doc;
    }

    /**
     * Rename a document (metadata only — the display name shown in the tool). Empty
     * input is ignored; the blob and original filename are never touched.
     *
     * @throws NotFoundException when the document is unknown
     */
    public function rename(int $id, string $displayName): void
    {
        $this->authz->require('document', $id, 'manage');
        $doc = $this->get($id);
        if ($doc === null) {
            throw new NotFoundException('Document not found.');
        }

        $displayName = trim($displayName);
        if ($displayName === '') {
            return;
        }

        $unchanged = $displayName === $doc->getDisplayName();
        $doc->setDisplayName($displayName);
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();
        if (!$unchanged) {
            ActivityLog::document(ActivityEvent::DOCUMENT_RENAMED, $id, $doc->getFolderId());
        }
    }

    /**
     * Set the localized image texts (`alt` / `caption`) — user-editable via the Drive edit
     * modal, gated like {@see rename()} (effective `manage`, session principal). Each map is
     * `{ lang: text }`; only configured languages are kept, values are trimmed + control-char
     * stripped (they render into an HTML `alt` attribute and a `<figcaption>` — output stays
     * `e()`-escaped), empty strings dropped so the map stays sparse.
     *
     * @param array<string,string> $alt
     * @param array<string,string> $caption
     */
    public function setImageText(int $id, array $alt, array $caption): void
    {
        $this->authz->require('document', $id, 'manage');
        $doc = $this->get($id);
        if ($doc === null) {
            throw new NotFoundException('Document not found.');
        }

        $doc->setAlt($this->cleanTextMap($alt));
        $doc->setCaption($this->cleanTextMap($caption));
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();
    }

    /**
     * Keep only configured languages, trim + strip control characters, drop empties.
     *
     * @param array<string,string> $map
     * @return array<string,string>
     */
    private function cleanTextMap(array $map): array
    {
        $out = [];
        foreach (DI::getI18n()->getLanguages() as $lang) {
            $val = preg_replace('/[\x00-\x1F\x7F]/', '', trim((string) ($map[$lang] ?? ''))) ?? '';
            if ($val !== '') {
                $out[$lang] = $val;
            }
        }

        return $out;
    }

    /**
     * Send a live document as an e-mail attachment via the configured {@see Mailer}
     * (Phase 6). The bytes come from `BlobStorage` (a variant may be selected); the
     * sender is the installation default (`config/mail`). Authorising the caller is the
     * controller's job — this only enforces the document policy.
     *
     * @param list<string> $recipients
     *
     * @throws NotFoundException   when the document is unknown, deleted, or its bytes are missing
     * @throws \RuntimeException    when the kind is not mailable or mail is not configured
     */
    public function send(int $id, array $recipients, string $subject, string $body, ?string $variant = null): void
    {
        $doc = $this->get($id);
        if ($doc === null) {
            throw new NotFoundException('Document not found.');
        }

        $kind = DocumentKind::tryFrom($doc->getKind());
        if ($kind === null || !$kind->mailable()) {
            throw new \RuntimeException("Documents of kind '{$doc->getKind()}' cannot be sent as an attachment.");
        }

        $variantName = $variant ?? BlobStorage::ORIGINAL;
        if ($variantName !== BlobStorage::ORIGINAL && !array_key_exists($variantName, $doc->getVariants())) {
            throw new NotFoundException("Unknown variant '{$variantName}'.");
        }

        $bytes = $this->blob->get($doc->getId(), $variantName, $this->variantExt($doc, $variantName));
        if ($bytes === null) {
            throw new NotFoundException('Document bytes not found.');
        }

        $message = (new Message())
            ->subject($subject)
            ->text($body)
            ->attach(new Attachment($doc->getOriginalName(), $doc->getMimeType(), $bytes));
        $message->to(...$recipients);

        Mailer::create()->send($message);
    }

    /**
     * Soft-delete: mark `deletedAt`, keep the bytes (retention applies only to a hard
     * purge). A no-op for an already-deleted or unknown document.
     */
    public function delete(int $id): void
    {
        $this->authz->require('document', $id, 'manage');
        $doc = $this->get($id);
        if ($doc === null) {
            return;
        }
        $doc->setDeletedAt(gmdate('c'));
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();
        $this->invalidateMaterialized($doc); // AFTER the flush: a racing lazy fill re-gates on the new state
        ActivityLog::document(ActivityEvent::DOCUMENT_DELETED, $id, $doc->getFolderId());
    }

    /**
     * Soft-deleted documents the current principal may `manage` (the trash),
     * most-recently-deleted first. Scoped in the domain, deny-by-default (RF-4a):
     * a caller never sees deleted documents outside their effective right
     * (admin bypass = all).
     *
     * @return Document[]
     */
    public function listDeleted(): array
    {
        $out = [];
        foreach ($this->documents->findAll() as $doc) {
            if ($doc->isDeleted() && $this->authz->allows('document', (int) $doc->getId(), 'manage')) {
                $out[] = $doc;
            }
        }
        usort($out, fn(Document $a, Document $b) => strcmp((string) $b->getDeletedAt(), (string) $a->getDeletedAt()));
        return $out;
    }

    /**
     * Restore a soft-deleted document (clear `deletedAt`). Its original folder must still
     * exist — a document always lives in a folder (option A); a public one is re-materialized.
     * The folder's list of types refuses nothing here: what lay there comes back, whatever the config
     * says meanwhile (the marks tell).
     *
     * @throws NotFoundException   the document is unknown or not soft-deleted
     * @throws \RuntimeException    the original folder no longer exists
     */
    public function restore(int $id): void
    {
        $this->authz->require('document', $id, 'manage');
        $doc = $this->documents->find($id);
        if (!$doc instanceof Document || !$doc->isDeleted()) {
            throw new NotFoundException('Deleted document not found.');
        }
        $folderId = $doc->getFolderId();
        if ($folderId === null || !$this->folders->find($folderId) instanceof Folder) {
            throw new \RuntimeException('Der ursprüngliche Ordner existiert nicht mehr. Wiederherstellen nicht möglich.');
        }

        $doc->setDeletedAt(null);
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush(); // a public one refills lazily on its next hit
        ActivityLog::document(ActivityEvent::DOCUMENT_RESTORED, $id, $folderId);
    }

    /**
     * Hard-purge a soft-deleted document: remove the metadata record AND all blob bytes.
     * Respects retention — a document whose `retentionUntil` lies in the future cannot be
     * purged. Only a soft-deleted document may be purged (delete first).
     *
     * @throws NotFoundException   the document is unknown or not soft-deleted
     * @throws \RuntimeException    retention is still active
     */
    public function purge(int $id, bool $withBundles = true): void
    {
        $this->authz->require('document', $id, 'manage');
        $doc = $this->documents->find($id);
        if (!$doc instanceof Document || !$doc->isDeleted()) {
            throw new NotFoundException('Deleted document not found.');
        }
        $until = $doc->getRetentionUntil();
        if ($doc->isRetained()) {
            throw new \RuntimeException("Aufbewahrungsfrist läuft noch (bis {$until}): endgültiges Löschen gesperrt.");
        }

        $this->invalidateMaterialized($doc); // normally gone since the soft-delete; cheap safety
        $this->blob->delete($id);   // all variants
        $this->em->remove($doc);    // metadata record
        ActivityLog::document(ActivityEvent::DOCUMENT_PURGED, $id, $doc->getFolderId()); // it is gone, whatever the bundles do

        // A ZIP bundle's manifest names the document, and a purge leaves no trace (DMS-ZIP-001).
        // That reads every bundle's head, so a caller purging many says `withBundles: false` and
        // hands the ids over per batch (`ZipBundleTrait::zipNotePurged()`, the trash does).
        if ($withBundles) {
            ZipBundleService::create()->deleteForDocuments([$id]);
        }
    }

    /**
     * Move a document to another folder (metadata only, layout B). The target folder
     * must exist and the principal needs `write` on it (a manage-holder of a document
     * must not push it into a folder they cannot write to — RF-4a hardening). Out of a sealed
     * area only ADMIN / SUPER_USER ({@see assertMayLeaveSeal}).
     *
     * An image moved into a folder whose list does not have its type (or out of a list) is recomputed
     * in the same request (§15 Q3). `$recompute` false leaves that to the caller — a move of several
     * documents recomputes one request per document ({@see recomputeImage()}); until then the
     * document carries the mark «Typ passt nicht zum Ordner».
     *
     * A folder with a list takes only what the list takes ({@see SaveService::moveRefusal()}). A display
     * video keeps its files and its type wherever it goes: nothing can be recomputed. Kept stock
     * ({@see Document::isKept()}) goes as it is and stays kept.
     *
     * @throws NotFoundException on an unknown document or target folder
     * @throws \RuntimeException when a non-admin would take it out of a sealed area, or the target
     *                           folder's list does not take the document
     */
    public function move(int $id, ?int $folderId, bool $recompute = true): void
    {
        $this->authz->require('document', $id, 'manage');
        $doc = $this->get($id);
        if ($doc === null) {
            throw new NotFoundException('Document not found.');
        }

        // A document always lives in a folder (roots are folders, ADR-020).
        if ($folderId === null) {
            throw new \InvalidArgumentException('A document must live in a folder.');
        }
        $folder = $this->folders->find($folderId);
        if (!$folder instanceof Folder) {
            throw new NotFoundException('Target folder not found.');
        }
        // The drive root organizes partitions, it stores nothing (ADR-021 rule 2 — a
        // document there would never be publicly addressable).
        if ($folder->getParentId() === null) {
            throw new \InvalidArgumentException('Dokumente können nicht direkt im Drive-Root liegen.');
        }
        $this->authz->require('folder', $folderId, 'write');
        $this->assertMayLeaveSeal($doc->getDeliveryMode(), $doc->getFolderId(), $folderId);

        $from = $doc->getFolderId();
        if ($from !== $folderId && ($refusal = $this->saveService->moveRefusal($doc, $folderId)) !== null) {
            throw new \RuntimeException($refusal);
        }
        // What the target passes through is of that type from now on; what was passed through and meets image
        // types there is a picture without a type, which the recomputation gives one. Kept stock goes as it is.
        if ($from !== $folderId && !$doc->isKept() && !$this->saveService->passInto($doc, $folderId)
            && $this->passTypeOf($doc) !== null && $this->saveService->folderRules()->of($folderId)->list !== null) {
            $doc->setProfile(null);
        }

        $this->relocate($doc, $folderId, $this->saveService->folderRules()->of($folderId)->slugIgnoresExt());
        if ($recompute && $this->needsImageRecompute($doc)) {
            // One document moved into (or out of) an image type: recomputed AT ONCE, in this
            // request (§15 Q3). Whatever fails stays marked «Typ passt nicht zum Ordner» and is
            // recomputed by «Neu berechnen» or the rebuild; the move itself stands.
            try {
                $this->recomputeDocument($doc);
            } catch (\Throwable $e) {
                error_log("[dms] document {$id} moved, its image variants not recomputed: " . $e->getMessage());
            }
        }
    }

    /** The move itself: static copies, slug, folder, order, activity. No right is asked, nothing recomputed. */
    private function relocate(Document $doc, int $folderId, bool $slugIgnoresExt): void
    {
        $from = $doc->getFolderId();
        $this->invalidateMaterialized($doc); // at the OLD path — before the folder changes
        if ($from !== $folderId) {
            // The slug rule of an upload into the target (owner 2026-12-28, §15 Q8 addendum):
            // `foto` → `foto-2` when the name is taken there — regardless of the extension in
            // a folder with a list. The address changes with the move anyway.
            $doc->setSlug($this->freeSlugIn($doc, $folderId, $slugIgnoresExt));
        }
        $doc->setFolderId($folderId);
        $doc->setSortKey($this->documents->nextSortKey($folderId)); // manual order: append at the end of the target
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();
        if ($from !== $folderId) { // into its own folder it only goes to the end of the list
            ActivityLog::document(ActivityEvent::DOCUMENT_MOVED, (int) $doc->getId(), $folderId, $from);
        }
    }

    /**
     * Take a stored document over into a folder AS IT IS: moved, nothing recomputed, marked as kept stock
     * ({@see Document::isKept()}). The trusted system path of {@see ContentAreas::adopt()}, which judges
     * document and target: no person's right is asked, and the folder's list of types refuses nothing.
     * One that lies there already is not moved; it is marked only when it does not follow the folder, so
     * a picture a person has chosen since is never marked again. Nothing to do = nothing written.
     *
     * The slug is free regardless of the extension in every folder: a kept picture may carry the sizes
     * of a type, and two of them would share the address `foto.t1100.webp`.
     */
    public function keepIn(Document $doc, int $folderId): void
    {
        $there = $doc->getFolderId() === $folderId;
        if ($there && ($doc->isKept() || !$this->needsImageRecompute($doc))) {
            return;
        }
        $doc->setKept(gmdate('c')); // before the move: one write, the document is never there unmarked
        if (!$there) {
            $this->relocate($doc, $folderId, true);

            return;
        }
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();
    }

    /**
     * After a folder moved: in every folder of the subtree where a slug is unique regardless of the
     * extension ({@see \Z77\Module\Dms\Types\FolderRule::slugIgnoresExt()}), a document whose slug
     * an earlier document of that folder already has (any extension) gets the next free one, the
     * rule of an upload there (owner 2026-12-28, §15 Q8 addendum). The earlier document — by the
     * folder's order — keeps its address. Its static copies go before the slug changes.
     *
     * @return list<int> the renamed documents
     */
    public function resolveSlugCollisionsIn(int $folderId): array
    {
        $index   = $this->folderIndex();
        $renamed = [];
        foreach ($index as $id => $folder) {
            if (!$this->isInside((int) $id, $folderId, $index)) {
                continue;
            }
            if (!$this->saveService->folderRules()->of((int) $id)->slugIgnoresExt()) {
                continue;
            }
            $docs  = $this->listByFolder((int) $id);
            $taken = array_fill_keys(array_map(static fn (Document $d): string => $d->getSlug(), $docs), true);
            $kept  = [];
            foreach ($docs as $doc) {
                if (!isset($kept[$doc->getSlug()])) {
                    $kept[$doc->getSlug()] = true;
                    continue;
                }
                $slug = $this->nextSlug($doc->getSlug(), $taken);
                $this->invalidateMaterialized($doc);
                $doc->setSlug($slug);
                $doc->setUpdatedAt(gmdate('c'));
                $this->em->persist($doc);
                $taken[$slug] = $kept[$slug] = true;
                $renamed[]    = (int) $doc->getId();
            }
        }
        if ($renamed !== []) {
            $this->em->flush();
        }

        return $renamed;
    }

    /**
     * The slug a document gets when it moves into a folder: its own when that is free there, else
     * the next free `<slug>-<n>` — among every live document of the folder where the extension does not
     * count ($anyExt, {@see \Z77\Module\Dms\Types\FolderRule::slugIgnoresExt()}), among those of its
     * extension elsewhere (as {@see SaveService} at upload).
     */
    private function freeSlugIn(Document $doc, int $folderId, bool $anyExt): string
    {
        $taken = [];
        foreach ($this->listByFolder($folderId) as $sibling) {
            if ($sibling->getId() !== $doc->getId() && ($anyExt || $sibling->getExt() === $doc->getExt())) {
                $taken[$sibling->getSlug()] = true;
            }
        }

        return isset($taken[$doc->getSlug()]) ? $this->nextSlug($doc->getSlug(), $taken) : $doc->getSlug();
    }

    /** @param array<string, true> $taken */
    private function nextSlug(string $slug, array $taken): string
    {
        $n = 2;
        while (isset($taken[$slug . '-' . $n])) {
            $n++;
        }

        return $slug . '-' . $n;
    }

    /** Whether folder $id is $ancestor or lies below it (bounded walk, fails closed). @param array<int, Folder> $index */
    private function isInside(int $id, int $ancestor, array $index): bool
    {
        for ($cur = $id, $guard = Folder::MAX_CHAIN; $cur !== null && $guard-- > 0; $cur = $index[$cur]->getParentId()) {
            if ($cur === $ancestor) {
                return true;
            }
            if (!isset($index[$cur])) {
                return false;
            }
        }

        return false;
    }

    /**
     * Recompute the image variants of ONE document by the rules of its folder as they stand now —
     * the Drive's progress loop after a move of several documents, a folder move or a folder's
     * profile change sends one such request per document (§8, §15 Q3; the loop itself is stage 5).
     * Gated `manage` (like {@see setImageText()}). Under the installation's computation lock; the
     * document is read again from the store after the wait. Static copies go before the variants
     * map changes. A legacy folder's document follows the byte comparison of the rebuild.
     *
     * @return array{status: string, reason: string, marks: array<string, string>}
     * @throws NotFoundException unknown document or no `manage`
     * @throws \Z77\Module\Dms\Images\ComputationBusy another computation held the lock too long
     * @throws \RuntimeException the computation failed (the document keeps what it had)
     */
    public function recomputeImage(int $id): array
    {
        $this->authz->require('document', $id, 'manage');
        if ($this->get($id) === null) {
            throw new NotFoundException('Document not found.');
        }

        return $this->saveService->underImageLock(function () use ($id): array {
            $doc = $this->documents->find($id); // read again: the one holding the lock may have changed it
            if (!$doc instanceof Document || $doc->isDeleted()) {
                throw new NotFoundException('Document not found.');
            }
            $row = $this->recomputeDocument($doc);

            return ['status' => $row['status'], 'reason' => $row['reason'], 'marks' => $this->imageMarks($doc)];
        });
    }

    /**
     * The type a person's choice computes a kept picture to: the one its folder's list gives its shape.
     * Null = there is nothing to compute: not kept, a folder without a list, or a list that takes no such file.
     */
    public function keptType(Document $doc): ?ImageProfile
    {
        $rule = $doc->isKept() ? $this->folderRuleOf($doc) : null;

        return $rule?->list !== null ? $rule->imageProfileFor($doc) : null;
    }

    /**
     * Whether a pass-through type of its folder names a kept picture, by its record alone: the choice then
     * gives it that type. Beside image types the content decides ({@see computeKept()}).
     */
    public function keptPasses(Document $doc): bool
    {
        return $doc->isKept() && $this->folderRuleOf($doc)->list?->passTypeNaming($doc->getExt()) !== null;
    }

    /**
     * A person chose a kept picture in the picker of its folder (owner 2026-12-30: «erst bei auswahl mit
     * dem picker soll die neue berechnung durchgeführt werden»): computed as the type of the folder, like
     * an upload there, and the mark goes. `write` on the folder is enough — the folder belongs to one
     * element of the website and a team works on it; the picture itself belongs to nobody. Everywhere
     * else a change of the variants takes `manage` ({@see recomputeImage()}, {@see ImageAdjustService}).
     * One that is not kept (any more: two clicks at once) is handed back as it is. A file that a pass-through
     * type of the folder takes (an animated GIF) is not computed: it gets that type, and the mark goes.
     *
     * @param int $folderId the folder the picker is bound to; the document must lie in it
     * @throws NotFoundException  no such document in the folder, or no `write` on it
     * @throws ImageAdjustRefused the picture cannot be computed as a type of the folder; it stays kept
     * @throws \Z77\Module\Dms\Images\ComputationBusy another computation held the lock too long
     * @throws \RuntimeException  the computation failed; it stays kept
     */
    public function computeKept(int $id, int $folderId): Document
    {
        $this->authz->require('folder', $folderId, 'write');

        return $this->saveService->underImageLock(function () use ($id, $folderId): Document {
            $doc = $this->documents->find($id); // read under the lock: another click may have been first
            if (!$doc instanceof Document || $doc->isDeleted() || $doc->getFolderId() !== $folderId) {
                throw new NotFoundException('Document not found.');
            }
            if (!$doc->isKept()) {
                return $doc;
            }
            unset($this->folderRules[$folderId]);
            $list = $this->folderRuleOf($doc)->list;
            if ($list === null) {
                return $doc;
            }
            try {
                $passes = $this->saveService->passInto($doc, $folderId);
            } catch (\RuntimeException $e) {
                throw new ImageAdjustRefused($e->getMessage());
            }
            if ($passes) {
                $doc->setKept(null);
                $doc->setShowOriginal(false);
                $doc->setUpdatedAt(gmdate('c'));
                $this->em->persist($doc);
                $this->em->flush();

                return $doc;
            }
            if (($refusal = $this->saveService->moveRefusal($doc, $folderId)) !== null) {
                throw new ImageAdjustRefused($refusal); // a GIF, an animated picture, a list of films
            }

            // «Originalbild unverändert ausliefern» does not exist in a folder with types: an upload ignores it.
            $before = [$doc->getKept(), $doc->showOriginal()];
            $doc->setKept(null);
            $doc->setShowOriginal(false);
            $status = null;
            try {
                $status = $this->recomputeDocument($doc)['status'];
            } finally {
                if (!in_array($status, [SaveService::REBUILD_CHANGED, SaveService::REBUILD_UNCHANGED], true)) {
                    $doc->setKept($before[0]);
                    $doc->setShowOriginal($before[1]);
                }
            }
            if ($doc->isKept()) {
                throw new ImageAdjustRefused(match ($status) {
                    SaveService::REBUILD_COLLISION   => 'Ein anderes Bild in diesem Ordner hat dieselbe Adresse. Bitte eines der beiden umbenennen.',
                    SaveService::REBUILD_NO_ORIGINAL => 'Das Original dieses Bildes fehlt.',
                    default                          => 'Dieses Bild lässt sich nicht als Bildtyp dieses Ordners rechnen: Es ist zu gross, oder es hat Transparenz und der Typ ist JPG.',
                });
            }
            if ($status === SaveService::REBUILD_UNCHANGED) { // the sizes were right already: only the mark goes
                $doc->setUpdatedAt(gmdate('c'));
                $this->em->persist($doc);
                $this->em->flush();
            }

            return $doc;
        });
    }

    /**
     * The marks of an image-type document for the Drive ({@see ImageMarks}), derived against the
     * type its folder gives it now. The folder is resolved once per instance — a list of many
     * rows asks per row.
     *
     * @return array<string, string> mark => German label
     */
    public function imageMarks(Document $doc): array
    {
        if ($doc->getKind() !== DocumentKind::Image->value) {
            return [];
        }

        return ImageMarks::of($doc, $this->folderRuleOf($doc)->imageProfileFor($doc));
    }

    /**
     * The marks of a display video for the Drive ({@see VideoMarks}), derived against the list of its
     * folder now; empty for every other document.
     *
     * @return array<string, string> mark => German label
     */
    public function videoMarks(Document $doc): array
    {
        return $doc->isDisplayVideo() ? VideoMarks::of($doc, $this->folderRuleOf($doc)->videoTypeFor($doc)) : [];
    }

    /**
     * The marks of a passed-through document for the Drive ({@see PassMarks}), derived against the list of its
     * folder now; empty for every other document.
     *
     * @return array<string, string> mark => German label
     */
    public function passMarks(Document $doc): array
    {
        $type = $this->passTypeOf($doc);

        return $type === null ? [] : PassMarks::of($doc, $type, $this->folderRuleOf($doc)->list);
    }

    /**
     * What a document was passed through as, unchanged ({@see PassTypeRegistry::of()}), in the partition it lies
     * in; null = it was not. The config is read with the first document that records a type.
     */
    public function passTypeOf(Document $doc): ?PassType
    {
        $name = $doc->getProfile();
        if ($name === null || $doc->getFolderId() === null || $doc->getImage() !== [] || $doc->isDisplayVideo()
            || !($this->passes ??= PassTypeRegistry::fromConfig())->knows($name)) {
            return null; // told without the config or a walk through the folders
        }
        $ident = $this->partitionIdentOf($doc->getFolderId());

        return $ident === null ? null : $this->passes->of($ident, $doc);
    }

    private function folderRuleOf(Document $doc): \Z77\Module\Dms\Types\FolderRule
    {
        return $this->folderRules[(int) $doc->getFolderId()] ??= $this->saveService->folderRules()->of($doc->getFolderId());
    }

    /**
     * Whether a folder may be renamed, moved or (a partition) get another key: no folder of its subtree
     * that holds documents gets another list of types by it ({@see \Z77\Module\Dms\Types\FolderRules::changeRefusal()}),
     * and it is not the folder of a content area, empty or not ({@see ContentAreas::claims()}).
     * Asked by {@see FolderService::rename()}, {@see FolderService::move()} and {@see FolderService::setKey()}.
     *
     * @param Folder $changed the folder as it would be afterwards
     * @throws FolderChangeRefused the reason, naming the folder and one document
     */
    public function assertFolderMayChange(Folder $changed): void
    {
        $stored = $this->folderClaim !== null ? $this->folders->find((int) $changed->getId()) : null;
        if ($stored instanceof Folder
            && [$stored->getName(), $stored->getSlug(), $stored->getParentId()] !== [$changed->getName(), $changed->getSlug(), $changed->getParentId()]
            && ($claim = ($this->folderClaim)($stored)) !== null) {
            throw new FolderChangeRefused($claim);
        }
        if (($refusal = $this->saveService->folderRules()->changeRefusal($changed)) !== null) {
            throw new FolderChangeRefused($refusal);
        }
    }

    /**
     * Whether «Neu rechnen» applies to a document (stage 5): its variants no longer follow its
     * folder ({@see needsImageRecompute()}, «Typ passt nicht zum Ordner») or sizes of its type
     * are missing («Fassungen fehlen»), and the person may `manage` it. The Drive's progress loop
     * and its waiting bar are built from this. Kept stock never waits.
     */
    public function waitsForImages(Document $doc): bool
    {
        if ($doc->getKind() !== DocumentKind::Image->value || $doc->isDeleted()) {
            return false;
        }
        $waits = $this->needsImageRecompute($doc) || isset($this->imageMarks($doc)[ImageMarks::MISSING]);

        return $waits && $this->authz->allows('document', (int) $doc->getId(), 'manage');
    }

    /**
     * The documents of a folder AND its subfolders that wait for «Neu rechnen» ({@see waitsForImages()})
     * — after a folder move or a change of a folder's profile, which recompute nothing themselves.
     *
     * @return list<int> in the order of the folders' documents
     */
    public function waitingForImagesIn(int $folderId): array
    {
        $index = $this->folderIndex();
        $ids = [];
        foreach ($this->listAll() as $doc) {
            if ($doc->getFolderId() !== null && $this->isInside($doc->getFolderId(), $folderId, $index) && $this->waitsForImages($doc)) {
                $ids[] = (int) $doc->getId();
            }
        }

        return $ids;
    }

    /**
     * Whether a document's variants no longer follow its folder: an image whose recorded profile
     * is not the one the folder gives it, where either side is an image type (a move between two
     * legacy profiles keeps its variants, as before). Never where the list takes no picture at all:
     * one that lies there anyway keeps its sizes instead of being recomputed to the Drive's ladder.
     * Never kept stock ({@see Document::isKept()}).
     */
    private function needsImageRecompute(Document $doc): bool
    {
        if ($doc->getKind() !== DocumentKind::Image->value || $doc->isKept()) {
            return false;
        }
        $rule    = $this->saveService->folderRules()->of($doc->getFolderId());
        $profile = $rule->imageProfileFor($doc);

        return $doc->getProfile() !== $profile?->name
            && (($profile?->isImageType() ?? false) || $doc->getImage() !== [])
            && ($rule->list === null || $rule->list->imageTypes !== []);
    }

    /** @return array{status: string, reason: string} */
    private function recomputeDocument(Document $doc): array
    {
        unset($this->folderRules[(int) $doc->getFolderId()]);
        $row = $this->saveService->rebuildVariants($doc, true, fn (Document $d) => $this->invalidateMaterialized($d));

        return ['status' => $row['status'], 'reason' => $row['reason']];
    }

    /**
     * Manual order (the Drive's drag & drop): move a live document to the 0-based
     * `$newIndex` among its folder siblings, then renumber the group densely `0..n`.
     * Gated on `write` of the FOLDER — order is a property of the folder's content, and the
     * renumbering touches the siblings too. Only changed rows are persisted. Metadata-only:
     * no path, gate or bytes change, so the materialized copy is untouched.
     *
     * @throws NotFoundException when the document is unknown/deleted or access is denied
     *                           (the domain never distinguishes the two)
     */
    public function reorder(int $id, int $newIndex): void
    {
        $doc      = $this->get($id);
        $folderId = $doc?->getFolderId();
        if ($doc === null || $folderId === null) {
            throw new NotFoundException('Document not found.');
        }
        $this->authz->require('folder', $folderId, 'write');

        $group = array_values(array_filter(
            $this->listByFolder($folderId),
            static fn(Document $d) => (int) $d->getId() !== $id
        ));
        array_splice($group, max(0, min($newIndex, count($group))), 0, [$doc]);

        foreach ($group as $pos => $sibling) {
            if ($sibling->getSortKey() !== $pos) {
                $sibling->setSortKey($pos);
                $this->em->persist($sibling);
            }
        }
        $this->em->flush();
    }

    /**
     * Toggle a document's `active` output gate (ADR-017). An inactive document (or one
     * under an inactive ancestor folder) is never served. A no-op for an unknown document.
     *
     * @throws NotFoundException when the document is unknown or soft-deleted
     */
    public function setActive(int $id, bool $active): void
    {
        $this->authz->require('document', $id, 'manage');
        $doc = $this->get($id);
        if ($doc === null) {
            throw new NotFoundException('Document not found.');
        }

        $doc->setActive($active);
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();
        $this->invalidateMaterialized($doc); // AFTER the flush (path unchanged): a racing lazy fill re-gates on the new state
    }

    /**
     * Set a document's own delivery mode (ADR-017 §3): `null` = inherit, else
     * `sealed|protected|public` (invalid values are coerced to `null` by the entity).
     * Opening beyond a `sealed` ancestor is rejected — the vault can never be opened.
     *
     * @throws NotFoundException on an unknown document
     * @throws \InvalidArgumentException when trying to open under a sealed ancestor
     */
    public function setDeliveryMode(int $id, ?string $mode): void
    {
        $this->authz->require('document', $id, 'manage');
        $doc = $this->get($id);
        if ($doc === null) {
            throw new NotFoundException('Document not found.');
        }
        $this->assertOpenable($mode, $doc->getFolderId());

        $doc->setDeliveryMode($mode);
        $doc->setUpdatedAt(gmdate('c'));
        $this->em->persist($doc);
        $this->em->flush();
        $this->invalidateMaterialized($doc); // AFTER the flush (path unchanged): a racing lazy fill re-gates on the new state
    }

    /**
     * Set a folder's own delivery mode (inherited by its subtree). Same rules as
     * {@see setDeliveryMode}; the ancestor cap walks the folder's parent chain.
     *
     * @throws NotFoundException on an unknown folder
     * @throws \InvalidArgumentException when trying to open under a sealed ancestor
     */
    public function setFolderDeliveryMode(int $folderId, ?string $mode): void
    {
        $this->authz->require('folder', $folderId, 'manage');
        $folder = $this->folders->find($folderId);
        if (!$folder instanceof Folder) {
            throw new NotFoundException('Folder not found.');
        }
        // The drive root's mode is fixed at `null` (ADR-021 rule 1): `sealed` would cap
        // every partition forever; an explicit mode would silently re-default the world.
        if ($folder->getParentId() === null) {
            throw new \RuntimeException('Der Modus des Drive-Root ist fest (Vererbungs-Standard).');
        }
        $this->assertOpenable($mode, $folder->getParentId());

        $folder->setDeliveryMode($mode);
        $this->em->persist($folder);
        $this->em->flush();
        $this->invalidateMaterializedFolder($folderId); // AFTER the flush: the inherited gate spans the subtree
    }

    /**
     * Toggle a folder's `active` output gate (ADR-017). Like {@see setActive} for documents:
     * an inactive folder hides its whole subtree from public delivery (its materialized
     * subtree is removed, the fallback refuses it). A no-op for an unknown folder.
     *
     * @throws NotFoundException when the folder is unknown
     */
    public function setFolderActive(int $folderId, bool $active): void
    {
        $this->authz->require('folder', $folderId, 'manage');
        $folder = $this->folders->find($folderId);
        if (!$folder instanceof Folder) {
            throw new NotFoundException('Folder not found.');
        }
        // The drive root is always active (ADR-021 rule 1) — deactivating it would gate
        // the whole DMS off (`isActiveChain` walks through it).
        if ($folder->getParentId() === null) {
            throw new \RuntimeException('Der Drive-Root ist immer aktiv.');
        }
        $folder->setActive($active);
        $this->em->persist($folder);
        $this->em->flush();
        $this->invalidateMaterializedFolder($folderId); // AFTER the flush: the inherited gate spans the subtree
    }

    /**
     * The structural `sealed` cap: a resource must not declare a mode more open than a
     * `sealed` ancestor. `$ancestorStartId` is where the ancestor walk begins (a document →
     * its folder; a folder → its parent). `sealed` / `null` (inherit) are always allowed.
     */
    private function assertOpenable(?string $mode, ?int $ancestorStartId): void
    {
        if (($mode === 'protected' || $mode === 'public')
            && $this->resolveEffective(null, $ancestorStartId) === 'sealed') {
            throw new \InvalidArgumentException('Unter einem versiegelten Ordner kann kein offenerer Modus gesetzt werden.');
        }
    }

    /**
     * The seal on a move (X1, owner decision 2026-12-11): a resource whose effective mode is
     * `sealed` where it stands and would no longer be `sealed` where it goes leaves the vault —
     * only ADMIN and SUPER_USER may do that (also straight into a `public` folder); everyone
     * else is refused, whatever their ACL right. A move within sealed ground, or into it, is
     * unaffected. `$ownMode` travels with the resource; the start ids are where the ancestor
     * walk begins (a document → its folder; a folder → its parent). Used by {@see move} and
     * `FolderService::move()`.
     *
     * @throws \RuntimeException when a non-admin would take the resource out of a sealed area
     */
    public function assertMayLeaveSeal(?string $ownMode, ?int $fromStartId, ?int $toStartId): void
    {
        if ($this->resolveEffective($ownMode, $fromStartId) === 'sealed'
            && $this->resolveEffective($ownMode, $toStartId) !== 'sealed'
            && !$this->authz->isAdmin()) {
            throw new \RuntimeException('Aus einem versiegelten Bereich können nur Administratoren verschieben.');
        }
    }

    /**
     * Grant a right on a resource to a subject (ADR-017 ACL). Idempotent per
     * `(resource, subject)`: an existing ACE is raised/lowered to `$rights` rather than
     * duplicated. ACEs are only consulted for `deliveryMode = protected` — the union /
     * ancestor walk / owner-admin bypass is `AclService` policy, not stored here.
     *
     * @param 'folder'|'document' $resourceType
     * @param 'user'|'role'       $subjectType  `user` → `$subjectId` is a user id; `role` → a role name
     * @param 'read'|'write'|'manage' $rights
     *
     * @throws \InvalidArgumentException on an invalid type/right or an empty subject id
     */
    public function grant(string $resourceType, int $resourceId, string $subjectType, string $subjectId, string $rights, ?int $createdBy = null): AccessControlEntry
    {
        $this->requireGrantLevel($resourceType, $resourceId);
        $this->assertResourceType($resourceType);
        if (!in_array($subjectType, ['user', 'role'], true)) {
            throw new \InvalidArgumentException("Invalid ACL subject type '{$subjectType}'.");
        }
        if (!in_array($rights, ['read', 'write', 'manage'], true)) {
            throw new \InvalidArgumentException("Invalid ACL right '{$rights}'.");
        }
        $subjectId = trim($subjectId);
        if ($subjectId === '') {
            throw new \InvalidArgumentException('ACL subject id must not be empty.');
        }

        $ace = $this->findAce($resourceType, $resourceId, $subjectType, $subjectId);
        if ($ace === null) {
            $ace = new AccessControlEntry();
            $ace->setResourceType($resourceType);
            $ace->setResourceId($resourceId);
            $ace->setSubjectType($subjectType);
            $ace->setSubjectId($subjectId);
            $ace->setCreatedBy($createdBy);
            $ace->setCreatedAt(gmdate('c'));
        }

        $ace->setRights($rights);
        $this->em->persist($ace);
        $this->em->flush();

        return $ace;
    }

    /**
     * Revoke the ACE granting a subject access on a resource. Returns the number removed
     * (0 when there was none — a no-op). Removes any duplicates defensively.
     *
     * @param 'folder'|'document' $resourceType
     * @param 'user'|'role'       $subjectType
     */
    public function revoke(string $resourceType, int $resourceId, string $subjectType, string $subjectId): int
    {
        $this->requireGrantLevel($resourceType, $resourceId);
        $this->assertResourceType($resourceType);

        $removed = 0;
        foreach ($this->aces->findByResource($resourceType, $resourceId) as $ace) {
            if ($ace->getSubjectType() === $subjectType && $ace->getSubjectId() === trim($subjectId)) {
                $this->em->remove($ace);
                $removed++;
            }
        }
        if ($removed > 0) {
            $this->em->flush();
        }

        return $removed;
    }

    /**
     * The single ACE for a `(resource, subject)` pair, or null. Defensive on duplicates
     * (returns the first); `grant()` keeps the pair unique going forward.
     */
    private function findAce(string $resourceType, int $resourceId, string $subjectType, string $subjectId): ?AccessControlEntry
    {
        foreach ($this->aces->findByResource($resourceType, $resourceId) as $ace) {
            if ($ace->getSubjectType() === $subjectType && $ace->getSubjectId() === $subjectId) {
                return $ace;
            }
        }
        return null;
    }

    /**
     * Direct ACEs stored on a resource (for the management panel). Does NOT resolve the
     * effective permission (owner/admin bypass + ancestor union — that is `AclService`).
     *
     * @param 'folder'|'document' $resourceType
     * @return AccessControlEntry[]
     */
    public function acesFor(string $resourceType, int $resourceId): array
    {
        $this->assertResourceType($resourceType);
        return $this->aces->findByResource($resourceType, $resourceId);
    }

    /**
     * Whether a `sealed` ancestor caps this resource (so opener modes must be blocked in
     * the UI). A document walks from its folder; a folder from its parent.
     *
     * @param 'folder'|'document' $resourceType
     */
    public function hasSealedAncestor(string $resourceType, int $resourceId): bool
    {
        $this->assertResourceType($resourceType);
        if ($resourceType === 'document') {
            $doc = $this->documents->find($resourceId);
            return $doc instanceof Document
                && $this->resolveEffective(null, $doc->getFolderId()) === 'sealed';
        }
        $folder = $this->folders->find($resourceId);
        return $folder instanceof Folder
            && $this->resolveEffective(null, $folder->getParentId()) === 'sealed';
    }

    private function assertResourceType(string $resourceType): void
    {
        if (!in_array($resourceType, ['folder', 'document'], true)) {
            throw new \InvalidArgumentException("Invalid ACL resource type '{$resourceType}'.");
        }
    }

    /**
     * The authorization gate for grant/revoke (ADR-021 / D5): on the drive root or a
     * partition (root-level folders) only a SUPER_USER may manage ACEs — a delegated
     * `manage` is NOT enough there (it would let an area admin widen their own
     * partition). Below a partition (subfolders, documents) the normal `manage` right
     * applies, so a SUPER_USER-granted area admin can delegate further.
     */
    private function requireGrantLevel(string $resourceType, int $resourceId): void
    {
        if ($resourceType === 'folder') {
            $folder = $this->folders->find($resourceId);
            if ($folder instanceof Folder && $this->isRootLevel($folder)) {
                $this->authz->requireSuperUser();
                return;
            }
        }
        $this->authz->require($resourceType, $resourceId, 'manage');
    }

    /** Whether the folder is the drive root or a partition (a direct child of it). */
    private function isRootLevel(Folder $folder): bool
    {
        if ($folder->getParentId() === null) {
            return true; // the drive root
        }
        $parent = $this->folderIndex()[$folder->getParentId()] ?? null;

        return $parent instanceof Folder && $parent->getParentId() === null;
    }

    // ── public materialization (ADR-017 §2 / R6 — lazy fill, rev. 2026-09-07) ───

    /**
     * The static public copy under `public/media` is a LAZILY filled cache, not an eagerly
     * rebuilt mirror (ADR-017 rev. 2026-09-07). A `/media` request the web server cannot
     * serve statically reaches the `OutputController`, which — after the public + active-chain
     * gate — writes exactly the requested variant here, so the next request is static again.
     * Mutations never WRITE the copy; they only REMOVE what they made stale
     * ({@see invalidateMaterialized} for one document, {@see invalidateMaterializedFolder}
     * for a subtree). The copy stays a pure projection of blob + metadata with no own state:
     * the copies may be wiped at any time and refill on demand. `public/media` may also hold a
     * project's hand-placed files beside the partitions: the framework touches only partitions.
     *
     * Re-gates internally (public + active chain) so a misuse can never place a
     * protected/sealed byte in the docroot. A no-op for an unknown variant, a missing blob,
     * or a document without a resolvable public path. Written via temp file + rename so a
     * concurrent first hit never serves a half-written file. The copy of an image's ORIGINAL is
     * its public copy ({@see publicOriginalPath()}); without one nothing is written.
     *
     * @throws \RuntimeException when the media directory cannot be created or written
     */
    public function materialize(Document $doc, string $variant = BlobStorage::ORIGINAL): void
    {
        if ($doc->isDeleted()
            // F4: the web server would choose the content type by extension — such a file
            // always goes through serve() as an attachment (Range-capable PHP stream).
            || DocumentKind::tryFrom($doc->getKind())?->alwaysDownload()
            // DMS-MEDIA-PHP-001: a copy under the docroot would RUN — also for a document
            // stored before uploads of such extensions were refused.
            || UploadTypes::isExecutable($this->variantExt($doc, $variant))
            // DMS-ACTIVE-001: the web server types a copy by EXTENSION, unseen by FileResponse
            // and without a login. Both must be safe (a JPEG polyglot may be named `.html`); SVG,
            // HTML, XML, JS and text stay on the PHP path, where DeliveryPolicy answers every hit.
            || !UploadTypes::isStaticSafe($this->variantExt($doc, $variant))
            || !DeliveryPolicy::isInlineBinary($this->variantMime($doc, $variant))
            || !$this->isPubliclyDelivered($doc)
        ) {
            return;
        }
        if ($variant !== BlobStorage::ORIGINAL && !array_key_exists($variant, $doc->getVariants())) {
            return;
        }
        $dir = $this->materializedDir($doc);
        if ($dir === null) {
            return; // no public address (S5: corrupt chain / unslugged) — never a write into the base
        }
        // A copy behind a link could not be removed again: the invalidation does not follow links.
        // No copy there, PHP answers every hit behind its gate.
        if (!$this->mediaPathIsOwn($this->folderSlugPath($doc))) {
            return;
        }
        $source = $variant === BlobStorage::ORIGINAL
            ? $this->publicOriginalPath($doc)
            : $this->blob->path($doc->getId(), $variant, $this->variantExt($doc, $variant));
        if ($source === null) {
            return;
        }
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Materialization: cannot create directory '{$dir}'.");
        }
        self::ensureMediaGuard($this->mediaBase());
        $this->guardPartition(explode('/', $this->folderSlugPath($doc))[0]);
        $file = $dir . '/' . $this->materializedName($doc, $variant);
        $tmp  = $file . '.' . uniqid('', true) . '.tmp';
        if (!copy($source, $tmp) || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("Materialization: cannot write '{$file}'.");
        }
    }

    /**
     * Remove the document's materialized files (original + every variant) at its CURRENT
     * folder path. Ordering rule: a mutation that changes the PATH (folderId, slug) or the
     * BYTES (replace: variants, checksum) MUST call it BEFORE the change — afterwards the old
     * location is no longer derivable; a mutation that only changes the GATE (delete, active,
     * deliveryMode) calls it AFTER the flush, so a lazy fill racing the write re-gates on the
     * committed state instead of re-creating the file. Cheap (a handful of unlinks), so every
     * public-relevant document mutation calls it unconditionally; the next public hit refills.
     */
    public function invalidateMaterialized(Document $doc): void
    {
        $dir = $this->materializedDir($doc);
        if ($dir === null || !is_dir($dir)) {
            return;
        }
        $stuck = [];
        foreach (array_merge([BlobStorage::ORIGINAL], array_keys($doc->getVariants())) as $variant) {
            $file = $dir . '/' . $this->materializedName($doc, $variant);
            if (is_file($file) && !$this->removeCopy($file)) {
                $stuck[] = $file;
            }
        }
        $this->reportStuckCopies($stuck);
    }

    /**
     * Remove the copies of a folder and its subfolders from `public/media/<chain>`, for
     * folder-level changes whose effect spans descendants: slug/parent change (paths move),
     * delete, `deliveryMode`/`active` (inherited gate). Same ordering rule as
     * {@see invalidateMaterialized}: BEFORE a path change, AFTER the flush of a gate change,
     * because the list of copies is derived from the folders' slugs and documents as they stand.
     *
     * Only copies go ({@see isCopyOf}): the directory may hold a project's hand-placed files, they
     * stay, and so does the partition guard that keeps them inert. A link is never followed, also
     * not as the folder's own directory; {@see materialize} writes no copy behind one. Directories
     * left empty are removed. With $pathGoesAway (rename, move, delete) a partition directory
     * holding nothing but its own guard goes too: nothing is left to protect there.
     *
     * Wipe guard (S5): the drive root or a broken chain yields no path → nothing is removed;
     * `public/media` itself is never a target and the path is never data-driven beyond slugs.
     */
    public function invalidateMaterializedFolder(int $folderId, bool $pathGoesAway = false): void
    {
        $relPath = $this->folderSlugPathFor($folderId);
        if ($relPath === '' || str_contains($relPath, '..')) {
            return;
        }
        if (!$this->mediaPathIsOwn($relPath)) {
            error_log("[dms] media: '{$relPath}' is a link, not followed; any copy there stays until removed by hand.");
            return;
        }
        $dir = $this->mediaBase() . '/' . $relPath;
        if (!is_dir($dir)) {
            return;
        }
        $stuck = $this->removeCopies($folderId, $dir);
        $this->reportStuckCopies($stuck);
        $this->pruneEmptyDirectories($dir);
        if ($pathGoesAway && !str_contains($relPath, '/')) {
            $this->removeBareGuard($dir);
        }
    }

    /** Is every existing segment of a `/media` path a real directory? False at the first link, an NTFS junction too. */
    private function mediaPathIsOwn(string $relPath): bool
    {
        $current = realpath($this->mediaBase());
        if ($current === false) {
            return true; // no base yet: nothing there to be a link
        }
        foreach (explode('/', $relPath) as $segment) {
            $next = $current . DIRECTORY_SEPARATOR . $segment;
            if (!file_exists($next) && !is_link($next)) {
                return true; // nothing further exists
            }
            if (is_link($next) || realpath($next) !== $next) {
                return false;
            }
            $current = $next;
        }

        return true;
    }

    /**
     * The folder's copies in $dir, then its subfolders' in their directories. Never through a link.
     *
     * @return list<string> the copies that could not be removed
     */
    private function removeCopies(int $folderId, string $dir): array
    {
        $stuck = [];
        $docs  = $this->documents->findByFolder($folderId); // the trash too: its copies must not stay either
        foreach (@scandir($dir) ?: [] as $entry) {
            $path = $dir . '/' . $entry;
            // A link to a file goes like a file, only the link.
            if ($entry !== '.' && $entry !== '..' && !is_dir($path) && $this->isCopyOf($entry, $docs) && !$this->removeCopy($path)) {
                $stuck[] = $path;
            }
        }
        foreach ($this->folders->findAll() as $child) {
            if ($child->getParentId() !== $folderId || $child->getSlug() === '') {
                continue;
            }
            $childDir = $dir . '/' . $child->getSlug();
            if (is_dir($childDir) && !is_link($childDir) && realpath($childDir) === realpath($dir) . DIRECTORY_SEPARATOR . $child->getSlug()) {
                $stuck = array_merge($stuck, $this->removeCopies((int) $child->getId(), $childDir));
            }
        }

        return $stuck;
    }

    /**
     * Deletes one copy. A read-only file is made writable first: on Windows that alone refuses the
     * delete. Nothing stronger is tried: emptying the file would leave a broken image that the web
     * server keeps serving and no later hit repairs, and the directory's rights are the host's.
     */
    private function removeCopy(string $path): bool
    {
        if (@unlink($path)) {
            return true;
        }
        @chmod($path, 0644);
        clearstatcache(true, $path);

        return @unlink($path) || (!file_exists($path) && !is_link($path));
    }

    /**
     * A copy left behind is served by the web server, past every gate: the change happened in the
     * store, but the document may still be reachable. So it is never a plain success: a log line
     * per path, and a message that stays until closed in the answer of the action, beside its own
     * success. The answer is the action's, it keeps its status: the store did change, a repeat
     * cannot help, and only someone with access to the server can.
     *
     * @param list<string> $paths
     */
    private function reportStuckCopies(array $paths): void
    {
        if ($paths === []) {
            return;
        }
        $urls = [];
        foreach ($paths as $path) {
            error_log("[dms] media: cannot remove the copy '{$path}'; the web server may keep serving it. Delete it on the server.");
            $urls[] = '/media/' . substr($path, strlen($this->mediaBase()) + 1);
        }
        $shown = implode(', ', array_slice($urls, 0, 5)) . (count($urls) > 5 ? ' und ' . (count($urls) - 5) . ' weitere' : '');
        try {
            DI::getMessageService()->pushMessage('error', (count($urls) === 1
                ? 'Eine öffentliche Kopie konnte nicht entfernt werden und ist möglicherweise noch erreichbar: '
                : count($urls) . ' öffentliche Kopien konnten nicht entfernt werden und sind möglicherweise noch erreichbar: ')
                . $shown . '. Bitte auf dem Server löschen oder die Rechte prüfen.');
        } catch (\Throwable) {
            // No request behind this call (a job, a harness): the log line stands.
        }
    }

    /**
     * Is this file name a copy of one of the folder's documents? Its exact name as a copy of the
     * original or a current variant, whatever the extension: a copy made under older rules counts.
     * Or `<slug>.<ext>` / `<slug>.<word>.<ext>` on a safe extension: a variant the document no
     * longer lists or an earlier format would otherwise be served for good. A hand-placed file
     * named like that beside the document goes with it (documents.md DMS-INVALIDATE-001).
     *
     * @param Document[] $docs
     */
    private function isCopyOf(string $entry, array $docs): bool
    {
        foreach ($docs as $doc) {
            $slug = $doc->getSlug();
            if ($slug === '') {
                continue;
            }
            if ($entry === $this->materializedName($doc, BlobStorage::ORIGINAL)) {
                return true;
            }
            foreach (array_keys($doc->getVariants()) as $variant) {
                if ($entry === $this->materializedName($doc, $variant)) {
                    return true;
                }
            }
            if (str_starts_with($entry, $slug . '.')
                && UploadTypes::isStaticSafe(pathinfo($entry, PATHINFO_EXTENSION))
                && substr_count(substr($entry, strlen($slug) + 1), '.') <= 1
            ) {
                return true;
            }
        }

        return false;
    }

    /** Removes empty real directories below and at $dir, deepest first. Never through a link. */
    private function pruneEmptyDirectories(string $dir): void
    {
        $canonical = realpath($dir);
        foreach (@scandir($dir) ?: [] as $entry) {
            $path = $dir . '/' . $entry;
            if ($entry !== '.' && $entry !== '..' && is_dir($path) && !is_link($path)
                && realpath($path) === $canonical . DIRECTORY_SEPARATOR . $entry
            ) {
                $this->pruneEmptyDirectories($path);
            }
        }
        if (array_values(array_diff(@scandir($dir) ?: ['x'], ['.', '..'])) === []) {
            @rmdir($dir);
        }
    }

    /** A partition directory whose only content is the guard this code wrote: remove both. */
    private function removeBareGuard(string $dir): void
    {
        if (is_dir($dir)
            && array_values(array_diff(@scandir($dir) ?: [], ['.', '..'])) === ['.htaccess']
            && @file_get_contents($dir . '/.htaccess') === self::partitionGuardBody()
        ) {
            @unlink($dir . '/.htaccess');
            @rmdir($dir);
        }
    }

    /**
     * The base guard (DMS-MEDIA-PHP-001): the `.htaccess` in the media base takes the script
     * handler away from executable extensions, so even a file placed there by hand is delivered
     * as text, never run. Handler level ONLY: `public/media` may hold a project's hand-placed
     * files beside the DMS partitions (`<script src="/media/demo/…">`), and this file must not
     * change how those are served. FileInfo directives (the level the project's own
     * `public/.htaccess` already needs for `AddHandler`); NOT a deny file — public/media IS
     * shared/media, a deny would block every image. Compared with its expected body: the
     * directory is shared across releases, so an installation would otherwise keep an old rule
     * for ever. Best-effort: an unwritable base logs and must not break delivery.
     */
    private static function ensureMediaGuard(string $base): void
    {
        if (is_dir($base)) {
            self::writeGuard($base . '/.htaccess', self::mediaGuardBody());
        }
    }

    /**
     * Writes a guard atomically when it differs from `$body` or is missing.
     *
     * @return bool whether it was written just now: unchanged and unwritable both answer false
     */
    private static function writeGuard(string $file, string $body): bool
    {
        if (@file_get_contents($file) === $body) {
            return false;
        }
        $tmp = $file . '.' . uniqid('', true) . '.tmp';
        if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            error_log("[dms] cannot write the media guard '{$file}'.");
            return false;
        }

        return true;
    }

    /** The block of DMS-MEDIA-PHP-001, in the form verified on a real host: do not reword it. */
    private static function executableGuardBlock(): string
    {
        $exec = implode('|', UploadTypes::EXECUTABLE);

        return "<FilesMatch \"\\.({$exec})\$\">\n"
             . "    SetHandler none\n"
             . "    ForceType text/plain\n"
             . "</FilesMatch>\n";
    }

    private static function mediaGuardBody(): string
    {
        return "# z77 DMS (DMS-MEDIA-PHP-001): nothing here is ever run; any other file is served as the web server would.\n"
             . "# Written by DocumentService; a changed file is replaced. Edit the framework, not this file.\n"
             . self::executableGuardBlock();
    }

    /**
     * DMS-ACTIVE-001: the executable block and nosniff, and no type at the top level. A rule
     * «everything is plain text but the safe list» took the images and PDFs along on a real host
     * (2026-11-02, `ForceType None` did not undo it). What keeps an active type out of here is
     * materialize(), which copies safe types only; PHP answers the others.
     *
     * DMS-PUBLIC-CACHE-001 (ADR-017 amendment 2026-12-12): a static copy carries the same
     * `Cache-Control` as the PHP fallback, one day, so a document taken off `public` leaves
     * browser and proxy caches within a day — never the host's or a project's default (a deploy
     * `.htaccess` may give images a year). A host's `mod_expires` adds an `Expires` of its own
     * beside it (z77.ch: seven days, 2026-12-12) — unset, so the answer carries ONE lifetime
     * (owner 2026-12-13). Changing this body replaces every partition guard and sweeps each
     * partition once (DMS-ACTIVE-001).
     */
    private static function partitionGuardBody(): string
    {
        return "# z77 DMS (DMS-ACTIVE-001): a DMS partition — static copies of safe types only, nothing here is ever run.\n"
             . "# Written by DocumentService; a changed file is replaced. Edit the framework, not this file.\n"
             . self::executableGuardBlock()
             . "<IfModule mod_headers.c>\n"
             . "    Header always set X-Content-Type-Options \"nosniff\"\n"
             . "    Header set Cache-Control \"" . self::PUBLIC_CACHE_CONTROL . "\"\n"
             . "    Header unset Expires\n"
             . "</IfModule>\n";
    }

    /**
     * The guard of one DMS partition (`public/media/<slug>`, DMS-ACTIVE-001), where that
     * directory exists. Compared per partition; when it was just written, the partition is swept
     * once, because a copy made under the old rules would still be served by the web server. A
     * partition directory that is itself a link is left alone, it leads out of the tree.
     */
    private function guardPartition(string $slug): void
    {
        $base = $this->mediaBase();
        $dir  = $base . '/' . $slug;
        if (preg_match('/^[a-z0-9_-]+$/', $slug) !== 1 || !is_dir($dir)) {
            return;
        }
        $root = realpath($dir);
        if ($root === false || $root !== realpath($base) . DIRECTORY_SEPARATOR . $slug) {
            return;
        }
        if (!self::writeGuard($dir . '/.htaccess', self::partitionGuardBody())) {
            return;
        }
        [$removed, $kept] = $this->sweepPartition($root, [$slug]);
        error_log("[dms] media guard written to '{$dir}/.htaccess': {$removed} copies with an unsafe extension removed, "
            . "{$kept} other file(s) with an unsafe extension left in place.");
    }

    /**
     * Deletes a file below a partition ONLY when its extension is unsafe AND its path resolves to
     * a document: provably a copy, and the next hit falls through to PHP and is answered safely.
     * Anything else may be a developer's and stays, inert under the guard; a nested `.htaccess`
     * too. A link is never followed: a link to a file goes like a file, only the link; a link to
     * a directory stays, untouched. A directory counts as real only when its canonical path is
     * its own path: PHP on Windows does not report an NTFS junction through is_link(), and a link
     * back up the tree must not loop.
     *
     * @param string       $dir   canonical path
     * @param list<string> $slugs the `/media` path of `$dir`
     * @return array{0: int, 1: int} copies removed, other files with an unsafe extension kept
     */
    private function sweepPartition(string $dir, array $slugs): array
    {
        $removed = 0;
        $kept    = 0;
        foreach (@scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '.htaccess') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                if (realpath($path) === $path) {
                    [$r, $k] = $this->sweepPartition($path, [...$slugs, $entry]);
                    $removed += $r;
                    $kept    += $k;
                }
            } elseif (!UploadTypes::isStaticSafe(pathinfo($entry, PATHINFO_EXTENSION))) {
                if ($this->resolve([...$slugs, $entry]) !== null && @unlink($path)) {
                    $removed++;
                } else {
                    $kept++;
                }
            }
        }

        return [$removed, $kept];
    }

    /**
     * Brings the base guard and every partition's guard up to date — called by every `/media`
     * request that reaches PHP (OutputController) and by the Drive's list action, so an
     * installation that never materializes is covered too. Never breaks delivery.
     */
    public function guardMedia(): void
    {
        if (!is_dir($this->mediaBase())) {
            return; // no media directory = nothing served from it yet
        }
        self::ensureMediaGuard($this->mediaBase());
        try {
            foreach ($this->folders->findRoots() as $partition) {
                $this->guardPartition($partition->getSlug());
            }
        } catch (\Throwable $e) {
            error_log('[dms] media guard: ' . $e->getMessage());
        }
    }

    /** Absolute base of the materialized files under the docroot. */
    private function mediaBase(): string
    {
        return ABS_BASE_PATH . '/public/media';
    }

    /** The document's materialized directory, or null when it has no public address. */
    private function materializedDir(Document $doc): ?string
    {
        $relPath = $this->folderSlugPath($doc);
        if ($relPath === '' || $doc->getSlug() === '') {
            return null;
        }

        return $this->mediaBase() . '/' . $relPath;
    }

    /** `<slug>.<ext>` for the original, `<slug>.<variant>.<ext>` for a derivative (= the `/media` leaf). */
    private function materializedName(Document $doc, string $variant): string
    {
        $ext = $this->variantExt($doc, $variant); // a derivative carries its OWN ext (a video poster is jpg)

        return $variant === BlobStorage::ORIGINAL
            ? "{$doc->getSlug()}.{$ext}"
            : "{$doc->getSlug()}.{$variant}.{$ext}";
    }

    /**
     * The document is servable openly only if it and every ancestor folder are active.
     * Public: consulted by both the lazy materialization (whether a file may be written)
     * and the `OutputController` PHP fallback (so an un-materialized public doc under an
     * inactive ancestor is not leaked) — the two must agree.
     */
    public function isActiveChain(Document $doc): bool
    {
        if (!$doc->isActive()) {
            return false;
        }
        $index = $this->folderIndex();
        $cur   = $doc->getFolderId();
        $guard = Folder::MAX_CHAIN;
        while ($cur !== null && $guard-- > 0) {
            $folder = $index[$cur] ?? null;
            if ($folder === null) {
                return true; // a dangling parent ends the chain (as ever; it has no public path, folderSlugPath)
            }
            if (!$folder->isActive()) {
                return false;
            }
            $cur = $folder->getParentId();
        }
        // Still inside the chain after the limit (too deep, or a cycle): an inactive folder
        // above the cut would go unseen, so the chain counts as inactive (DMS-DEPTH-001).
        return $cur === null;
    }

    /**
     * The document's folder-slug chain (partition → leaf, first segment = the partition
     * slug), joined for the media path. The drive root's own slug is NOT a segment
     * (ADR-021 rule 2). Empty string when the chain is broken, any segment has an empty
     * slug (S5 — the caller treats that as corrupt data), or the document sits directly
     * in the drive root (forbidden — never publicly addressable).
     */
    private function folderSlugPath(Document $doc): string
    {
        $folderId = $doc->getFolderId();

        return $folderId === null ? '' : $this->folderSlugPathFor($folderId);
    }

    /** {@see folderSlugPath} for a folder id (the folder's own chain, itself included). */
    private function folderSlugPathFor(int $folderId): string
    {
        $index = $this->folderIndex();
        $slugs = [];
        $cur   = $folderId;
        $guard = Folder::MAX_CHAIN;
        while ($cur !== null && $guard-- > 0) {
            $folder = $index[$cur] ?? null;
            if ($folder === null) {
                return ''; // dangling parent — corrupt chain
            }
            if ($folder->getParentId() === null) {
                return implode('/', $slugs); // the drive root — not a path segment (ADR-021 rule 2)
            }
            if ($folder->getSlug() === '') {
                return ''; // empty segment would corrupt the path (S5)
            }
            array_unshift($slugs, $folder->getSlug());
            $cur = $folder->getParentId();
        }
        return ''; // the chain limit without reaching the drive root: too deep or a cycle (DMS-DEPTH-001)
    }

    /** @return array<int, Folder> */
    private function folderIndex(): array
    {
        $index = [];
        foreach ($this->folders->findAll() as $folder) {
            $id = $folder->getId();
            if ($id !== null) {
                $index[$id] = $folder;
            }
        }
        return $index;
    }

    /**
     * Reduced folder index (id → {parentId, slug}) for the whole tree, cached in APCu
     * (pattern {@see AclService::folderIndex}). Entity-free so it survives serialisation;
     * feeds {@see publicPathIndex}. Dropped on any Folder/Document write (`invalidatesCache`).
     *
     * @return array<int, array{parentId: ?int, slug: string}>
     */
    private function folderSlugIndex(): array
    {
        $cached = $this->cache->get(self::CACHE_NS, ['folders']);
        if ($cached !== null) {
            return $cached;
        }

        $index = [];
        foreach ($this->folders->findAll() as $folder) {
            $id = $folder->getId();
            if ($id !== null) {
                $index[$id] = ['parentId' => $folder->getParentId(), 'slug' => $folder->getSlug()];
            }
        }
        $this->cache->set(self::CACHE_NS, ['folders'], $index, cachePersist: true);

        return $index;
    }

    /**
     * The template-facing public-URL index: structural path (`"<folder-slug-chain>/<slug>.<ext>"`,
     * the SAME string a caller passes to {@see \mediaUrl()} / {@see urlForPath}) → the minimal
     * fields to build the URL. Cached in APCu; built once from the folder-slug index + every live
     * document, so a page-render resolving many images pays one folders + one documents load, then
     * O(1) lookups (instead of N× file decodes through the uncached repositories).
     *
     * Ambiguity is resolved like {@see resolve()}: if two live documents map to the same path
     * (same slug+ext in the same folder) the entry is dropped — never serve a guess. Soft-deleted
     * documents are excluded ({@see listAll}).
     *
     * The cache key carries a version: an entry of an older shape (before `kind`) is never read.
     *
     * @return array<string, array{relPath: string, slug: string, ext: string, checksum: string, kind: string, variants: array, alt: array, caption: array, width: ?int, height: ?int}>
     */
    private function publicPathIndex(): array
    {
        $cached = $this->cache->get(self::CACHE_NS, ['publicPaths', 'v3']);
        if ($cached !== null) {
            return $cached;
        }

        $folders   = $this->folderSlugIndex();
        $index     = [];
        $ambiguous = [];
        foreach ($this->listAll() as $doc) {
            $slug = $doc->getSlug();
            if ($slug === '') {
                continue;
            }
            $relPath = self::slugPathForFolder($doc->getFolderId(), $folders);
            if ($relPath === '') {
                continue; // no folder chain / corrupt / drive-root-only → not addressable
            }
            $key = $relPath . '/' . $slug . '.' . $doc->getExt();
            if (isset($index[$key])) {
                $ambiguous[$key] = true;
                continue;
            }
            $index[$key] = [
                'relPath'  => $relPath,
                'slug'     => $slug,
                'ext'      => $doc->getExt(),
                'checksum' => $doc->getChecksum(),
                'kind'     => $doc->getKind(),
                'mime'     => $doc->getMimeType(),
                'variants' => $doc->getVariants(),
                'alt'      => $doc->getAltMap(),
                'caption'  => $doc->getCaptionMap(),
                'width'    => $doc->getWidth(),
                'height'   => $doc->getHeight(),
            ];
        }
        foreach (array_keys($ambiguous) as $key) {
            unset($index[$key]);
        }
        $this->cache->set(self::CACHE_NS, ['publicPaths', 'v3'], $index, cachePersist: true);

        return $index;
    }

    /**
     * Folder-slug chain for a folder id over the reduced index — the entity-free twin of
     * {@see folderSlugPath()}, same rules: the drive root (parentId null) is NOT a path segment
     * (ADR-021), an empty slug or a dangling parent yields '' so a corrupt chain is never turned
     * into a path.
     *
     * @param array<int, array{parentId: ?int, slug: string}> $folders
     */
    private static function slugPathForFolder(?int $folderId, array $folders): string
    {
        if ($folderId === null) {
            return '';
        }
        $slugs = [];
        $cur   = $folderId;
        $guard = Folder::MAX_CHAIN;
        while ($cur !== null && $guard-- > 0) {
            $folder = $folders[$cur] ?? null;
            if ($folder === null) {
                return '';
            }
            if ($folder['parentId'] === null) {
                return implode('/', $slugs); // drive root — not a path segment
            }
            if ($folder['slug'] === '') {
                return '';
            }
            array_unshift($slugs, $folder['slug']);
            $cur = $folder['parentId'];
        }

        return ''; // the chain limit without reaching the drive root (DMS-DEPTH-001)
    }


    /**
     * Keep only live documents.
     *
     * @param Document[] $docs
     * @return Document[]
     */
    private function live(array $docs): array
    {
        return array_values(array_filter($docs, fn(Document $d) => !$d->isDeleted()));
    }
}

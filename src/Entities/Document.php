<?php

namespace Z77\Module\Dms\Entities;

use Z77\Shared\Attributes\Clean;
use Z77\Shared\Attributes\Entity;
use Z77\Shared\Traits\ArrayMappable;

/**
 * A stored document — metadata only; the bytes live in `BlobStorage` keyed by this
 * entity's `id` (layout B, ADR-016). Collection-mode entity so the auto-increment `id`
 * is available as the blob key.
 *
 * Most fields are **server-controlled** (no `#[Clean]`): they come from the upload/save
 * pipeline (sniffed MIME, classified kind, size, checksum, source) or from controlled
 * operations (delivery mode / ACL, move, soft-delete), never from a crafted edit form.
 * The only user-editable fields are `displayName` (rename), `showOriginal` (the
 * "serve the original untouched" toggle, OPEN-8), and the localized image texts `alt` /
 * `caption` (per-language maps, set via the Drive edit modal through the gated
 * `DocumentService::setImageText()`) — all still validated server-side.
 * There is NO `area` field (ADR-020): a document's scope IS its position in the folder
 * tree — the root its `folderId` chain leads to, derived, never stored.
 *
 * Access & delivery follow the ownership + ACL model (ADR-017): `ownerId`, `active`, and
 * the `deliveryMode` ladder (`sealed|protected|public`). The pre-R5 `visibility`/`publicPath`
 * fields are gone — public access is a delivery mode, not a per-document flag.
 *
 * Image fields (`profile`, `variants`, `showOriginal`) are only meaningful for
 * `kind = image`. Timestamps and retention/delete markers are ISO-8601 strings
 * (Doctrine-portable). The blob key is the `id` itself — there is no separate
 * `storageKey` (it would only ever duplicate `id`).
 */
#[Entity('file', 'documents/documents.json', invalidatesCache: true)]
class Document
{
    use ArrayMappable;

    public function __construct(array $data = [])
    {
        if ($data) {
            $this->mapFromArray($data);
        }
    }

    private ?int $id = null;

    /** Containing folder — a document ALWAYS lives in a folder (ADR-020; roots are folders). */
    private ?int $folderId = null;

    #[Clean('text')]
    private string $displayName = '';

    /** Original filename as uploaded (sanitised server-side). */
    private string $originalName = '';

    private string $ext = '';
    private string $mimeType = '';

    /** {@see \Z77\Module\Dms\Images\DocumentKind} value (the allowlisted type). */
    private string $kind = '';

    private int $sizeBytes = 0;

    /** sha256 of the original bytes (integrity — layout B has none built in). */
    private string $checksum = '';

    /** `uploaded` | `generated`. */
    private string $source = 'uploaded';

    /** Legal retention deadline (ISO date); a purge must respect it (OPEN-3). */
    private ?string $retentionUntil = null;

    /** Soft-delete marker (ISO datetime); null = live (OPEN-3). */
    private ?string $deletedAt = null;

    /** The legacy image profile applied (OPEN-8), or the image or video type of the entry; null for any other file / admin-only. */
    private ?string $profile = null;

    /** Serve the original untouched instead of GD derivatives (OPEN-8). */
    #[Clean('bool')]
    private bool $showOriginal = false;

    /** Generated derivatives: `{ name: {w, h, bytes} }`, for srcset. */
    private array $variants = [];

    /**
     * The image-type record (DMS-IMAGE-OUT-001, image-tool-bauplan §7) — server-controlled, no
     * `#[Clean]`; empty = not computed as an image type (every legacy document, and a file an
     * image-type folder does not compute: GIF, SVG, animated, a video's poster). Shape:
     * `crop` (`{x, y, w, h}` in display orientation, null = whole picture), `cropAuto` (the
     * centre crop of the normal upload, mark «Ausschnitt automatisch»), `choice` (a person's
     * deviations only, {@see \Z77\Module\Dms\Images\ImageChoice}), `engine` / `engineVersion` /
     * `pipeline` (what the stored variants were made with — absent while «Fassungen fehlen»),
     * `colour` (false = colours not converted, GD), `by` / `at` (who set crop or choice last; the
     * stale-edit stamp). Written by `SaveService` only; the marks are derived on display
     * ({@see \Z77\Module\Dms\Images\ImageMarks}).
     */
    private array $image = [];

    /**
     * The record of a display video (DMS-VIDEO-TYPE-001, video-type-bauplan §6) — server-controlled, no
     * `#[Clean]`; empty = no display video (every other document, a plain video included). Shape:
     * `leading` (the configured size the ORIGINAL fills; it has no variant row), `names` (size =>
     * file name as uploaded, one entry per stored size), `posterAt` (second the frames were taken
     * at, null = none), `by` / `at` (who changed the set last; the stale-edit stamp). `profile` holds the
     * type's name, `width` / `height` the original's display size. Written by `SaveService` only, read
     * through {@see \Z77\Module\Dms\Videos\VideoSet} and nowhere else.
     */
    private array $video = [];

    /**
     * Whether a pixel of the original is transparent (DMS-FOLDER-KEY-001) — server-set at every save of
     * its bytes, for a JPEG, PNG or WebP; null = unknown: another format, animated, not readable here,
     * or stored before the field existed (`bin/dms-rebuild-variants.php --apply` fills it).
     */
    private ?bool $transparent = null;

    /**
     * Kept stock (CONTENT-AREA-FOLDER-001): since when (ISO datetime) this document stands as a project's
     * script took it over ({@see \Z77\Module\Dms\Content\ContentAreas::adopt()}), whatever its folder says;
     * null = an ordinary document. While it is set nothing recomputes the variants unasked
     * ({@see \Z77\Module\Dms\Services\SaveService::rebuildVariants()}). It ends when a person chooses or
     * adjusts the picture or its file is replaced. Server-controlled, no `#[Clean]`.
     */
    private ?string $kept = null;

    /** Module-specific free data (e.g. invoice number) — avoids schema churn. */
    private array $meta = [];

    /** Localized alt text (images): `{ lang: text }`. User-editable via the Drive edit modal. */
    private array $alt = [];

    /** Localized caption / figcaption (images): `{ lang: text }`. User-editable via the Drive edit modal. */
    private array $caption = [];

    // ── DMS ownership + ACL + delivery (ADR-017) ───────────────────────────────

    /** Owning principal (user id) — implicit full access (ADR-017). Server-controlled. */
    private ?int $ownerId = null;

    /** Output gate: a deleted-or-inactive document is never served. Server-validated. */
    private bool $active = true;

    /** URL-safe identifier within the folder; basis of the materialization path (R4). */
    private string $slug = '';

    /** Dimensions in px: an image's original, a display video's leading file, a plain video's poster; null otherwise. Server-controlled. */
    private ?int $width = null;
    private ?int $height = null;

    /** `sealed|protected|public`; null = inherit from the folder chain (ADR-017). */
    private ?string $deliveryMode = null;

    /**
     * Manual order among the LIVE documents of one folder (lower first, id as the stable
     * tie-breaker) — the order the Drive shows and `DocumentService::listByFolder()` returns,
     * so a consumer (a slider, a gallery) renders what the editor arranged. Server-controlled
     * (no `#[Clean]`): appended on save/move, changed only via `DocumentService::reorder()`.
     * Rows persisted before the field existed read as `0` → they keep their id order.
     */
    private int $sortKey = 0;

    private ?int $createdBy = null;
    private ?string $createdAt = null;
    private ?string $updatedAt = null;

    public function getId(): ?int { return $this->id; }
    public function getFolderId(): ?int { return $this->folderId; }
    public function getDisplayName(): string { return $this->displayName; }
    public function getOriginalName(): string { return $this->originalName; }
    public function getExt(): string { return $this->ext; }
    public function getMimeType(): string { return $this->mimeType; }
    public function getKind(): string { return $this->kind; }
    public function getSizeBytes(): int { return $this->sizeBytes; }
    public function getChecksum(): string { return $this->checksum; }
    public function getSource(): string { return $this->source; }
    public function getRetentionUntil(): ?string { return $this->retentionUntil; }

    /**
     * Whether the legal retention still runs. A DATE deadline («2036-12-31») covers that whole day —
     * the record may go on the day after (RECEIPT-RETAIN-002, owner 2026-11-15); a timestamp is compared as is.
     */
    public function isRetained(?int $now = null): bool
    {
        if ($this->retentionUntil === null) {
            return false;
        }
        $until = strlen($this->retentionUntil) === 10 ? strtotime($this->retentionUntil . ' +1 day') : strtotime($this->retentionUntil);

        return $until !== false && $until > ($now ?? time());
    }
    public function getDeletedAt(): ?string { return $this->deletedAt; }
    public function isDeleted(): bool { return $this->deletedAt !== null; }
    public function getProfile(): ?string { return $this->profile; }
    public function showOriginal(): bool { return $this->showOriginal; }
    public function getVariants(): array { return $this->variants; }
    public function getImage(): array { return $this->image; }
    public function getVideo(): array { return $this->video; }
    public function isDisplayVideo(): bool { return $this->video !== []; }
    public function getTransparent(): ?bool { return $this->transparent; }
    public function getKept(): ?string { return $this->kept; }
    public function isKept(): bool { return $this->kept !== null; }
    public function getMeta(): array { return $this->meta; }
    public function getAltMap(): array { return $this->alt; }
    public function getCaptionMap(): array { return $this->caption; }
    public function getOwnerId(): ?int { return $this->ownerId; }
    public function isActive(): bool { return $this->active; }
    public function getSlug(): string { return $this->slug; }
    public function getWidth(): ?int { return $this->width; }
    public function getHeight(): ?int { return $this->height; }
    public function getDeliveryMode(): ?string { return $this->deliveryMode; }
    public function getSortKey(): int { return $this->sortKey; }
    public function getCreatedBy(): ?int { return $this->createdBy; }
    public function getCreatedAt(): ?string { return $this->createdAt; }
    public function getUpdatedAt(): ?string { return $this->updatedAt; }

    public function setFolderId(?int $folderId): void
    {
        $this->folderId = ($folderId !== null && $folderId > 0) ? $folderId : null;
    }
    public function setDisplayName(string $displayName): void { $this->displayName = $displayName; }
    public function setOriginalName(string $originalName): void
    {
        // Sanitise server-side: strip any path component (a client filename must never carry
        // directories) and remove control characters (CR/LF/NUL/…) — the value flows into a
        // `Content-Disposition` filename on download and into the tool UI. Multibyte (UTF-8)
        // characters are preserved (control-byte class only). Empty input stays empty.
        $name = basename(str_replace('\\', '/', $originalName));
        $this->originalName = preg_replace('/[\x00-\x1F\x7F]/', '', $name) ?? '';
    }
    public function setExt(string $ext): void { $this->ext = strtolower(ltrim($ext, '.')); }
    public function setMimeType(string $mimeType): void { $this->mimeType = $mimeType; }
    public function setKind(string $kind): void { $this->kind = $kind; }
    public function setSizeBytes(int $sizeBytes): void { $this->sizeBytes = max(0, $sizeBytes); }
    public function setChecksum(string $checksum): void { $this->checksum = $checksum; }
    public function setSource(string $source): void { $this->source = $source; }
    public function setRetentionUntil(?string $retentionUntil): void { $this->retentionUntil = $retentionUntil ?: null; }
    public function setDeletedAt(?string $deletedAt): void { $this->deletedAt = $deletedAt ?: null; }
    public function setProfile(?string $profile): void { $this->profile = $profile ?: null; }
    public function setShowOriginal(bool $showOriginal): void { $this->showOriginal = $showOriginal; }
    public function setVariants(mixed $variants): void { $this->variants = is_array($variants) ? $variants : []; }
    public function setImage(mixed $image): void { $this->image = is_array($image) ? $image : []; }
    public function setVideo(mixed $video): void { $this->video = is_array($video) ? $video : []; }
    public function setTransparent(?bool $transparent): void { $this->transparent = $transparent; }
    public function setKept(?string $kept): void { $this->kept = $kept ?: null; }
    public function setMeta(mixed $meta): void { $this->meta = is_array($meta) ? $meta : []; }
    public function setAlt(mixed $alt): void { $this->alt = is_array($alt) ? $alt : []; }
    public function setCaption(mixed $caption): void { $this->caption = is_array($caption) ? $caption : []; }
    public function setOwnerId(?int $ownerId): void
    {
        $this->ownerId = ($ownerId !== null && $ownerId > 0) ? $ownerId : null;
    }
    public function setActive(bool $active): void { $this->active = $active; }
    public function setSlug(string $slug): void { $this->slug = $slug; }
    public function setWidth(?int $width): void { $this->width = ($width !== null && $width > 0) ? $width : null; }
    public function setHeight(?int $height): void { $this->height = ($height !== null && $height > 0) ? $height : null; }
    public function setDeliveryMode(?string $deliveryMode): void
    {
        $this->deliveryMode = in_array($deliveryMode, ['sealed', 'protected', 'public'], true) ? $deliveryMode : null;
    }
    public function setSortKey(int $sortKey): void { $this->sortKey = max(0, $sortKey); }
    public function setCreatedBy(?int $createdBy): void
    {
        $this->createdBy = ($createdBy !== null && $createdBy > 0) ? $createdBy : null;
    }
    public function setCreatedAt(?string $createdAt): void { $this->createdAt = $createdAt ?: null; }
    public function setUpdatedAt(?string $updatedAt): void { $this->updatedAt = $updatedAt ?: null; }
}

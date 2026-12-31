<?php

namespace Z77\Module\Dms\Services;

/**
 * The source-independent input to {@see SaveService::save()} — everything about a new
 * document except its bytes. Built by `UploadService` (from an `UploadedFile`) or by a
 * module that generates a file (e.g. an invoice PDF). `mimeType` is the server-side
 * sniff (the trusted type). The location IS the `folderId` (ADR-020) — there is no
 * `area` label; a module obtains its partition via `DocumentService::rootFolder($key)`
 * and saves into (a subfolder of) it.
 */
final class SaveRequest
{
    public function __construct(
        public readonly string $originalName,
        public readonly string $mimeType,
        public readonly ?int $folderId = null,
        public readonly string $displayName = '',
        public readonly string $source = 'uploaded',
        public readonly ?string $profile = null,
        public readonly bool $showOriginal = false,
        public readonly ?int $createdBy = null,
        public readonly ?string $retentionUntil = null,
        public readonly array $meta = [],
        // DMS ownership + delivery (ADR-017). `ownerId` null → SaveService falls back to
        // `createdBy` (the acting user is the owner at creation). `active` defaults live
        // (the "publish-on-approval" option is deferred — ADR-017 open point). The
        // `deliveryMode` is not set at save time — it inherits the folder chain (effective
        // default `protected`) and is changed later via the management surface (R6).
        public readonly ?int $ownerId = null,
        public readonly bool $active = true,
        // Optional browser-extracted poster (video upload, P4): ONE image the save path runs
        // through the GD/`ImageProfile` pipeline so a video document gets `s/m/l/xl` variants
        // like an image. Consumed only when the kind {@see DocumentKind::acceptsPoster()};
        // ignored otherwise. Small (a downscaled JPEG), so it is passed as bytes.
        public readonly ?string $posterBytes = null,
        // Image types (DMS-IMAGE-OUT-001, image-tool-bauplan §8). Set ONLY by server code from
        // validated input, never taken from a request as is (Rule 7); without the switch «Bilder
        // einzeln anpassen» neither is read from a request at all (the switch is stage 5).
        // `imageChoice`: a person's format / quality / sharpening for this image (level 3).
        // `adjustEach`: the switch is on — a transparent picture into a JPG type is then stored
        // with its original and previews and without the type's sizes («Fassungen fehlen», the
        // adjustment opens at once), instead of being refused (§15 Q2, board 2026-12-28).
        public readonly ?\Z77\Module\Dms\Images\ImageChoice $imageChoice = null,
        public readonly bool $adjustEach = false,
        // The picture whose original is stored again ({@see UploadService::copyFrom()}): its image
        // texts go along, `meta.copiedFrom` names it, the activity is `document.copied`.
        public readonly ?\Z77\Module\Dms\Entities\Document $copyOf = null,
        // The copy is stored as a person set it in «Bild anpassen» before it existed (DMS-DRIVE-TAKE-001):
        // its crop instead of the centre. Its type and choice are named by `profile` and `imageChoice`.
        public readonly ?\Z77\Module\Dms\Images\ImageAdjustment $adjustment = null,
    ) {}

    /**
     * The same request for a file that passes through unchanged (DMS-PASS-TYPE-001): the MIME its content
     * proved, and nothing that belongs to a computed picture.
     */
    public function passedThrough(string $mime): self
    {
        return new self(...['mimeType' => $mime, 'profile' => null, 'showOriginal' => false, 'imageChoice' => null, 'adjustEach' => false, 'adjustment' => null] + get_object_vars($this));
    }
}

<?php

namespace Z77\Module\Dms\Images;

/**
 * Result of generating one image derivative (Phase 3): the encoded bytes plus the
 * actual output dimensions and extension. The save path writes {@see $bytes} to
 * `BlobStorage` under the variant name and records `{w, h, bytes}` in
 * `Document.variants` (for the responsive `srcset`).
 */
final class ProcessedVariant
{
    public function __construct(
        public readonly string $name,
        public readonly string $bytes,
        public readonly int $width,
        public readonly int $height,
        public readonly string $ext,
        // Image types only (DMS-IMAGE-OUT-001): the quality and the sharpening step the variant
        // was MADE with — recorded on its row, shown in the Drive and compared by the rebuild.
        // Null for a legacy or `admin` variant, whose row stays exactly as before.
        public readonly ?int $quality = null,
        public readonly ?string $sharpen = null,
    ) {}

    /**
     * The `Document.variants` metadata row for this derivative. `ext` is recorded because a
     * variant's extension can DIFFER from the document's (a video's original is e.g. `mp4`
     * but its poster derivatives are `jpg`); the delivery/URL/materialization paths read it
     * to locate the right blob instead of assuming the document extension.
     *
     * `sum` is the variant's own content stamp (first 8 hex of its SHA-256): the `?v=` token
     * of the variant's public URL. The document checksum describes the ORIGINAL and stays the
     * same when only the variants are recomputed (another quality, progressive), so it cannot
     * tell a browser that these bytes changed (DMS-VARIANT-QUALITY-001).
     *
     * A variant of an image type adds `q` (lossy formats only) and `sharpen` (the step applied:
     * `none` when the output was not downscaled), image-tool-bauplan §7.
     *
     * @return array{w: int, h: int, bytes: int, ext: string, sum: string, q?: int, sharpen?: string}
     */
    public function toMeta(): array
    {
        $meta = [
            'w'     => $this->width,
            'h'     => $this->height,
            'bytes' => strlen($this->bytes),
            'ext'   => $this->ext,
            'sum'   => substr(hash('sha256', $this->bytes), 0, 8),
        ];
        if ($this->quality !== null) {
            $meta['q'] = $this->quality;
        }
        if ($this->sharpen !== null) {
            $meta['sharpen'] = $this->sharpen;
        }

        return $meta;
    }
}

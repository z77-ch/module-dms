<?php

use Z77\Module\Dms\Images\MediaSrcset;
use Z77\Module\Dms\Services\DocumentService;

if (!function_exists('mediaUrl')) {
    /**
     * Public `/media` URL for a DMS-managed document addressed by its structural slug
     * path: the partition-root slug, the folder slugs, then `<doc-slug>.<ext>`
     * (e.g. `'front/imgs/logo.png'`). Global template convenience — defined ONLY when
     * module-dms is installed (composer `autoload.files`), so `kernel/core` stays free
     * of DMS knowledge.
     *
     *   <img src="<?= e(mediaUrl('front/imgs/logo.png')) ?>" alt="…">
     *   mediaUrl('front/imgs/logo.png', 'l')   // image variant l
     *
     * Returns null when the path resolves to nothing (document not uploaded / wrong
     * slug / ambiguous) — guard it in the template. The document must be delivered as
     * `public`; this only builds the URL (with the `?v=<checksum>` cache token), it does
     * NOT gate delivery. The `DocumentService` is built once per request.
     */
    function mediaUrl(string $path, ?string $variant = null): ?string
    {
        static $svc = null;
        $svc ??= DocumentService::create();

        return $svc->urlForPath($path, $variant);
    }
}

if (!function_exists('mediaImage')) {
    /**
     * Full image bundle for a DMS-managed document addressed by its structural slug path:
     * the public URL plus the localized `alt` / `caption` (current request language, i18n
     * default fallback) and intrinsic pixel dimensions. Companion to {@see mediaUrl()} — use
     * it when a template renders `<figure><img …><figcaption></figure>`.
     *
     *   <?php if ($img = mediaImage('front/imgs/logo.png')): ?>
     *   <img src="<?= e($img['url']) ?>" alt="<?= e($img['alt']) ?>"
     *        <?= $img['width'] ? 'width="' . e((string) $img['width']) . '"' : '' ?>>
     *   <?php if ($img['caption'] !== ''): ?><figcaption><?= e($img['caption']) ?></figcaption><?php endif; ?>
     *   <?php endif; ?>
     *
     * Returns null when the path resolves to nothing — guard it. Still `e()`-escape every value.
     *
     * @return array{url: string, alt: string, caption: string, width: ?int, height: ?int}|null
     */
    function mediaImage(string $path, ?string $variant = null): ?array
    {
        static $svc = null;
        $svc ??= DocumentService::create();

        return $svc->imageForPath($path, $variant);
    }
}

if (!function_exists('mediaSrcset')) {
    /**
     * Responsive image bundle for a DMS image addressed by its structural slug path — the
     * template twin of the `media-image` content block: the SAME srcset candidates
     * ({@see \Z77\Module\Dms\Images\MediaSrcset::candidates()}). For an image-type document
     * (its folder's profile names a `format`) the type's sizes, cropped to the slot's aspect;
     * for a legacy document the variants of the original's proportions — so a template can use
     * it before its folder becomes an image type. The template writes `sizes` itself (it knows
     * its layout).
     *
     *   <?php if ($img = mediaSrcset('front/kacheln/see.jpg')): ?>
     *   <img src="<?= e($img['src']) ?>"
     *        <?php if ($img['srcset'] !== ''): ?>srcset="<?= e($img['srcset']) ?>" sizes="(max-width: 600px) 100vw, 33vw"<?php endif; ?>
     *        <?php if ($img['width']): ?>width="<?= e((string) $img['width']) ?>" height="<?= e((string) $img['height']) ?>"<?php endif; ?>
     *        alt="<?= e($img['alt']) ?>" loading="lazy" decoding="async">
     *   <?php endif; ?>
     *
     * Returns null when the path names no image that `/media` hands to anybody (not uploaded,
     * wrong slug, ambiguous, deleted, not public, inactive), and for an image-type document
     * without its sizes («Fassungen fehlen» — never its original instead). `src` is the largest
     * candidate, `width`/`height` are its own; `srcset` is '' only for an image without measured
     * sizes (an SVG). Still `e()`-escape every value. The service is built once per request.
     *
     * @return array{src: string, srcset: string, width: ?int, height: ?int, alt: string, caption: string}|null
     */
    function mediaSrcset(string $path): ?array
    {
        static $srcsets = null;
        $srcsets ??= new MediaSrcset(DocumentService::create());

        return $srcsets->forPath($path);
    }
}

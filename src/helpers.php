<?php

use Z77\Module\Dms\Images\MediaSrcset;
use Z77\Module\Dms\Passes\MediaFile;
use Z77\Module\Dms\Services\DocumentService;
use Z77\Module\Dms\Videos\MediaVideo;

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
     * Responsive image bundle for a DMS image, addressed by its document id (what a form field
     * stores, int) or its structural slug path (string) — the
     * template twin of the `media-image` content block: the SAME srcset candidates
     * ({@see \Z77\Module\Dms\Images\MediaSrcset::candidates()}). For an image-type document
     * (its folder's profile names a `format`) the type's sizes, cropped to the slot's aspect;
     * for a legacy document the variants of the original's proportions — so a template can use
     * it before its folder becomes an image type. The template writes `sizes` itself (it knows
     * its layout).
     *
     *   <?php if ($img = mediaSrcset('front/kacheln/see.jpg')): ?>   // or mediaSrcset($tileId)
     *   <img src="<?= e($img['src']) ?>"
     *        <?php if ($img['srcset'] !== ''): ?>srcset="<?= e($img['srcset']) ?>" sizes="(max-width: 600px) 100vw, 33vw"<?php endif; ?>
     *        <?php if ($img['width']): ?>width="<?= e((string) $img['width']) ?>" height="<?= e((string) $img['height']) ?>"<?php endif; ?>
     *        alt="<?= e($img['alt']) ?>" loading="lazy" decoding="async">
     *   <?php endif; ?>
     *
     * Returns null when the id or path names no image that `/media` hands to anybody (not uploaded,
     * wrong slug, ambiguous, deleted, not public, inactive), for a picture that was passed through
     * ({@see mediaFile()}), and for an image-type document
     * without its sizes («Fassungen fehlen» — never its original instead). `src` is the largest
     * candidate, `width`/`height` are its own; `srcset` is '' only for an image without measured
     * sizes (an SVG). Still `e()`-escape every value. The service is built once per request.
     *
     * @return array{src: string, srcset: string, width: ?int, height: ?int, alt: string, caption: string}|null
     */
    function mediaSrcset(int|string $document): ?array
    {
        static $srcsets = null;
        $srcsets ??= new MediaSrcset(DocumentService::create());

        return $srcsets->of($document);
    }
}

if (!function_exists('mediaVideo')) {
    /**
     * A display video (a document of a folder with a video type), addressed by its document id (int)
     * or its structural slug path (string): one source per configured size with its media condition, the poster, the size of the
     * slot and the `object-fit` the page needs ({@see \Z77\Module\Dms\Videos\MediaVideo::of()}).
     *
     *   <?php if ($v = mediaVideo('front/slider/see.mp4')): ?>   // or mediaVideo($tileId)
     *   <video width="<?= e((string) $v['width']) ?>" height="<?= e((string) $v['height']) ?>"
     *          <?php if ($v['poster']): ?>poster="<?= e($v['poster']) ?>"<?php endif; ?>
     *          <?php if ($v['fit']): ?>style="object-fit: <?= e($v['fit']) ?>"<?php endif; ?>
     *          muted autoplay loop playsinline>
     *       <?php foreach ($v['sources'] as $s): ?>
     *       <source src="<?= e($s['src']) ?>" type="<?= e($s['type']) ?>"<?php if ($s['media']): ?> media="<?= e($s['media']) ?>"<?php endif; ?>>
     *       <?php endforeach; ?>
     *   </video>
     *   <?php endif; ?>
     *
     * Print the sources in the order given: a browser takes the first one that matches. Returns null
     * when the id or path names no display video that `/media` hands to anybody (a plain video or an image
     * too). Still `e()`-escape every value. The service is built once per request.
     *
     * @return array{sources: list<array{src: string, type: string, media: ?string, width: int, height: int, poster: ?string}>, poster: ?string, width: int, height: int, fit: ?string}|null
     */
    function mediaVideo(int|string $document): ?array
    {
        static $videos = null;
        $videos ??= new MediaVideo(DocumentService::create());

        return $videos->of($document);
    }
}

if (!function_exists('mediaFile')) {
    /**
     * A document that a pass-through type took unchanged (an animated GIF, a plain MP4, a Lottie animation), addressed by its
     * document id (int) or its structural slug path (string): address, type name, MIME, size
     * ({@see \Z77\Module\Dms\Passes\MediaFile::of()}). For a field that may hold any of the three
     * families a template asks {@see mediaSrcset()}, then {@see mediaVideo()}, then this one; each answers null
     * for what is not its own.
     *
     *   <?php if (($f = mediaFile($id)) && str_starts_with($f['mime'], 'image/')): ?>
     *   <img src="<?= e($f['url']) ?>" alt="<?= e($f['alt']) ?>"
     *        <?php if ($f['width']): ?>width="<?= e((string) $f['width']) ?>" height="<?= e((string) $f['height']) ?>"<?php endif; ?>>
     *   <?php endif; ?>
     *
     * `width` / `height` are null where the file states none. Returns null when the id or path names no
     * passed-through document that `/media` hands to anybody. Still `e()`-escape every value. The service is
     * built once per request.
     *
     * @return array{url: string, type: string, mime: string, ext: string, width: ?int, height: ?int, bytes: int, alt: string, caption: string}|null
     */
    function mediaFile(int|string $document): ?array
    {
        static $files = null;
        $files ??= new MediaFile(DocumentService::create());

        return $files->of($document);
    }
}

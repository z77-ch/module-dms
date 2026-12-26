<?php
namespace Z77\Module\Dms\Ui\Controllers\Media;

use Z77\Core\Controller\AbstractBaseController,
    Z77\Core\DI,
    Z77\Core\Exception\NotFoundException,
    Z77\Core\Http\Response\FileResponse,
    Z77\Module\Dms\Blob\BlobStorage,
    Z77\Module\Dms\Services\AclService,
    Z77\Module\Dms\Services\DocumentService,
    Z77\Module\Dms\ValueObjects\Principal
;

/**
 * Authorized document delivery (DMS, ADR-017 §8 / R4c) — the GUEST endpoint behind the
 * `/media` reserved route. Replaces the former `MediaController` (module-frontend) and its
 * `publicPath`/visibility lookup with the structural-URL + `deliveryMode` + ACL model.
 *
 * URL: `/media/{root-slug}/{folder-slug…}/{file}` — captured as content slugs by the
 * reserved route (`Request::getSlugs()`, ADR-017 R3). The first slug is the partition
 * root's slug (a real folder, ADR-020), the rest are the structural document path
 * (`<slug>.<ext>` or `<slug>.<variant>.<ext>`).
 *
 * Delivery (ADR-017 §3):
 *  - `public`            → served openly (no ACL); the web server normally serves the
 *                          materialized static copy and only an un-materialized public file
 *                          reaches PHP here — which then WRITES that file (lazy fill, ADR-017
 *                          rev. 2026-09-07) so the next hit is static again. Only a safe
 *                          extension with a safe MIME gets a copy (DMS-ACTIVE-001); the rest
 *                          stays on this path, every hit. The original of an image is its
 *                          public copy without metadata, never the stored original
 *                          (`DocumentService::servePublic()`, ADR-016 addendum 2026-12-26);
 *                          an image format without one answers 404.
 *  - `protected`/`sealed` → `AclService::canRead()` (effective `READ` + the full `active`
 *                          chain) MUST pass BEFORE any byte; otherwise **404** (existence is
 *                          never leaked — same response as "not found").
 *
 * Byte transfer is always the portable PHP range-stream (`FileResponse`); web-server
 * acceleration was rejected (ADR-017).
 */
class OutputController extends AbstractBaseController
{
    /**
     * @throws NotFoundException when nothing resolves or the ACL/active gate fails
     */
    protected function serveAction(): FileResponse
    {
        $slugs   = DI::getRequest()->getSlugs();
        $service = DocumentService::create();

        // DMS-MEDIA-PHP-001, DMS-ACTIVE-001: every /media request that reaches PHP makes sure
        // the current guard is there, a 404 included — also in an installation that never
        // materializes (all protected). This is also how a deploy repairs one.
        $service->guardMedia();

        // Minimum shape: /media/<root-slug>/<file> — the root is a real folder (ADR-020).
        if (count($slugs) < 2) {
            throw new NotFoundException('Media not found.');
        }


        $resolved = $service->resolve($slugs);
        if ($resolved === null) {
            throw new NotFoundException('Media not found.');
        }

        /** @var \Z77\Module\Dms\Entities\Document $doc */
        $doc     = $resolved['document'];
        $variant = $resolved['variant'];

        if ($service->effectiveDeliveryMode($doc) === 'public') {
            // Open delivery — no ACL. The full active chain (doc + all ancestor folders) and a
            // publicly deliverable format must hold — the predicate the materialization uses, so
            // this PHP fallback never serves what the static copy would not (R6).
            if (!$service->isPubliclyDelivered($doc)) {
                throw new NotFoundException('Media not found.');
            }
            // Lazy fill: put this variant at its static path so the web server serves the
            // next hit itself. Best-effort — an unwritable docroot must not break delivery,
            // the PHP stream below still answers (and the failure is logged, not hidden).
            try {
                $service->materialize($doc, $variant);
            } catch (\RuntimeException $e) {
                error_log('[dms] ' . $e->getMessage());
            }
            // One day, not a year immutable (DMS-PUBLIC-CACHE-001, ADR-017 amendment 2026-12-12):
            // a document taken off `public` must leave the caches within a day; `?v=` still
            // renews the URL when the bytes change. The static copy's guard sends the same.
            // Nothing is reported: the anonymous world is nobody's action, and a static copy
            // never reaches PHP. An image's original is its public copy, or 404.
            return $service->servePublic($doc, $variant === BlobStorage::ORIGINAL ? null : $variant);
        }

        // protected / sealed — effective READ + the full active chain, BEFORE bytes.
        $principal = Principal::fromAuthUser(DI::getAuthService()->getCurrentUser());
        if (!AclService::create()->canRead($principal, $doc)) {
            throw new NotFoundException('Media not found.');
        }

        // A gated original went to somebody: reported (DMS-ACTIVITY-001). The login path hands
        // out the original as stored, metadata included.
        $variantArg = $variant === BlobStorage::ORIGINAL ? null : $variant;

        return $service->serve($doc, $variantArg, download: false, cacheControl: 'private, no-cache', report: true);
    }
}

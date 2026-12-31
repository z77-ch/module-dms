<?php
namespace Z77\Module\Dms\Ui;

use Z77\Core\Config\AuthRole,
    Z77\Core\DI,
    Z77\Core\Exception\NotFoundException,
    Z77\Core\Http\Response\FetchResponse,
    Z77\Core\Http\Response\HtmlResponse,
    Z77\Core\Services\TemplateRenderer,
    Z77\Shared\Attributes\Fetch,
    Z77\Shared\Attributes\HttpMethod,
    Z77\Module\Dms\Entities\Document,
    Z77\Module\Dms\Entities\Folder,
    Z77\Module\Dms\Images\DocumentKind,
    Z77\Module\Dms\Images\ImageProfileRegistry,
    Z77\Module\Dms\Repositories\FolderRepository,
    Z77\Module\Dms\Services\Authz,
    Z77\Module\Dms\Services\ChunkedUploadService,
    Z77\Module\Dms\Services\DocumentService,
    Z77\Module\Dms\Services\DuplicateUploadException,
    Z77\Module\Dms\Services\FolderChangeRefused,
    Z77\Module\Dms\Services\FolderService,
    Z77\Module\Dms\Services\NameConflictException,
    Z77\Module\Dms\Services\UploadService,
    Z77\Module\Dms\Types\FolderRules,
    Z77\Shared\Tree\TreeService,
    Z77\Shared\Upload\UploadPolicy
;

/**
 * The DMS Drive — a three-pane document surface (R6b): left folder hierarchy,
 * middle document list (thumbnails / kind icons), right preview. Rendered as the
 * embedded `.dms` fragment (ADR-018): a host controller (`extends {Host}AbstractController`,
 * `use DriveControllerTrait`) mounts it under the host's route + auth + shell, while all
 * templates/JS/CSS resolve from `module-dms` ({@see DMS_NS}).
 *
 * Scope is the tree + ACL (ADR-020, decision (b)): the Drive shows every partition root
 * the session principal can `read` (admin bypass = all) — there is no host-fixed area.
 * Every per-id request (pane, modal, bytes) is READ-gated deny-by-default (RF-4a); the
 * tree/list filtering on top is presentation, never the protection.
 *
 * Data comes from {@see DocumentService} (host-independent). URLs are built host-relative
 * from the current route ({@see groupBase()}); delivery-mode is shown per document via
 * {@see DocumentService::effectiveDeliveryMode}. Image thumbnails/preview reuse the
 * sibling `document/preview` byte-delivery endpoint (DocumentDeliveryTrait — domain-gated).
 *
 * Large files: the chunked-upload endpoints ({@see ChunkedUploadTrait}, F3) are mounted
 * here, so every Drive host offers `drive/chunk-*`; the upload modal hands a file bigger
 * than one chunk to them (`documents/chunk-upload.js`, transport `dms-chunk`). A document
 * from `dmsConfig['chunkedDownloadFrom']` on comes DOWN in pieces too (DMS-CHUNK-DL-001):
 * its «Download» (and «Öffnen», unless it is a video/audio) carries `data-dms-chunk-*`, and
 * drive.js hands it to `documents/chunk-download.js` — the bytes still come from the
 * domain-gated `document/download` endpoint, one explicit Range per piece.
 *
 * The using class MUST provide (via its host base): `html()`, `fetch()`, `fetchError()`,
 * `json()`, `em()`, `$layoutManager`, `$messageService`.
 */
trait DriveControllerTrait
{
    use ChunkedUploadTrait;
    use ZipBundleTrait;
    use ImageAdjustTrait;
    use VideoAssignTrait;

    /** Namespace that owns the fragment's templates/JS/CSS (ADR-018). */
    private const DMS_NS = 'Z77\\Module\\Dms';

    /** Session slot holding the Drive's presentation-scope root id (option A / delivery (b)). */
    private const DRIVE_SCOPE_SESSION_KEY = 'dmsDriveRoot';

    /**
     * The hint on a public image whose original `/media` does not hand out (a format without a
     * public copy, or a malformed file — ADR-016 addendum 2026-12-26). Minimal on purpose; the
     * Drive's help (`list.help`, «Öffentlich, geschützt, versiegelt») explains it.
     */
    private const PUBLIC_WITHHELD_HINT = 'Original nicht öffentlich abrufbar';

    private bool $mountRootResolved = false;
    private ?int $mountRootId = null;

    /**
     * Presentation scope (option A, session-sticky (b)): the folder id this Drive is rooted at,
     * or null for the full readable forest (the default). The tree top, breadcrumb home, default
     * selection, and upload/move target selects are confined to that subtree.
     *
     * The scope is a SESSION slot driven by a `?key=<root-key>` SWITCH TRIGGER — a nav entry
     * carries `?key=front` ({@see \Z77\Shared\Entities\Navigation::$param}); the first request
     * stores the resolved root, every following pane/modal request reads the session (no URL
     * threading). An explicit blank `?key=` (present but empty) resets to the full view; `?key`
     * absent leaves the stored scope. The value is resolved by module key first, else by root
     * SLUG (`findRootByKey ?? findRootBySlug`, both find-only) — so a human-created root (`key =
     * null`, e.g. `front`) is addressable by its slug without a code key. NEVER `rootFolder`
     * (get-or-create) — a crafted `?key=` can NOT create a partition (S2 root-squatting); and a
     * root `key` is deliberately code-only, there is NO UI action to set it.
     *
     * Presentation ONLY: access is unchanged — an admin still bypasses ACL and a crafted
     * `?folder=` outside the subtree is still served (per-id reads stay ACL-gated, RF-4a; the
     * tree/breadcrumb filtering is presentation, never the gate). Memoized per request. A host
     * MAY override this to hard-pin a mount to one root.
     */
    protected function mountRoot(): ?int
    {
        if ($this->mountRootResolved) {
            return $this->mountRootId;
        }
        $this->mountRootResolved = true;

        $session = DI::getSessionManager();
        $key     = DI::getRequest()->getGetParameter('key');

        if ($key !== null) { // present (even blank) = switch trigger
            $key  = trim((string) $key);
            // Resolve by module key first, else by root slug — a human-created root (key = null)
            // is addressable by its slug (set via the normal create/rename flow); the key stays
            // code-only (S2). Both are find-only — never `rootFolder` (get-or-create).
            $root = $key !== ''
                ? ($this->folderRepo()->findRootByKey($key) ?? $this->folderRepo()->findRootBySlug($key))
                : null;
            $this->mountRootId = $root instanceof Folder ? (int) $root->getId() : null;
            $session->set(self::DRIVE_SCOPE_SESSION_KEY, $this->mountRootId);
            return $this->mountRootId;
        }

        $stored = $session->get(self::DRIVE_SCOPE_SESSION_KEY);
        $id     = is_int($stored) ? $stored : null;
        // A stored scope must still resolve (a re-seed can retire the id) — a stale id
        // would mount the Drive on nothing and render an empty tree. Fall back to the
        // full view and clear the slot.
        if ($id !== null && !$this->folderRepo()->find($id) instanceof Folder) {
            $id = null;
            $session->set(self::DRIVE_SCOPE_SESSION_KEY, null);
        }
        $this->mountRootId = $id;
        return $this->mountRootId;
    }

    /**
     * A live document the session principal may `read`, or null (RF-4a — the requested
     * resource is denied, not just unlinked; a denial is indistinguishable from a miss).
     */
    private function readableDoc(int $id): ?Document
    {
        $doc = $id > 0 ? $this->docService()->get($id) : null;

        return ($doc instanceof Document && Authz::create()->allows('document', $id, 'read'))
            ? $doc
            : null;
    }

    /** A folder the session principal may `read`, or null (RF-4a). */
    private function readableFolder(int $id): ?Folder
    {
        $folder = $id > 0 ? $this->folderRepo()->find($id) : null;

        return ($folder instanceof Folder && Authz::create()->allows('folder', $id, 'read'))
            ? $folder
            : null;
    }

    /** Base URL of the host mount (`/{module}/{group}`), for host-relative action/sibling URLs. */
    private function groupBase(): string
    {
        $req = DI::getRequest();
        return '/' . $req->getModule() . '/' . $req->getGroup();
    }

    /** kind → [thumb modifier, icon sprite id] for the list/preview UI. */
    /**
     * Media extensions the current browsers (Firefox, Chrome, Safari) can play in a
     * `<video>` / `<audio>` element — by container; a codec inside may still fail, the
     * player then shows its own error. Everything else (wmv, avi, mkv, flv, wma, …) gets
     * no player in the player dialog, only the hint and the download.
     */
    private const BROWSER_PLAYABLE = [
        'mp4', 'm4v', 'webm', 'ogv', 'mov',
        'mp3', 'm4a', 'aac', 'wav', 'ogg', 'oga', 'opus', 'flac', 'weba',
    ];

    private const KIND_UI = [
        'image'   => ['image',    'i-image'],
        'pdf'     => ['document', 'i-doc'],
        'word'    => ['document', 'i-doc'],
        'excel'   => ['document', 'i-doc'],
        'text'    => ['text',     'i-text'],
        'json'    => ['text',     'i-text'],
        'html'    => ['text',     'i-text'],
        'archive' => ['archive',  'i-archive'],
        'audio'   => ['audio',    'i-audio'],
        'video'   => ['video',    'i-video'],
        'file'    => ['document', 'i-doc'],   // allowed by extension (dmsConfig extraUploadTypes)
    ];

    private function folderRepo(): FolderRepository
    {
        return $this->em()->getRepository(Folder::class);
    }

    protected function listAction(): HtmlResponse
    {
        // DMS-ACTIVE-001: opening the Drive repairs an installation with an old media guard.
        $this->docService()->guardMedia();

        // The Drive's help closes its toolbar (HELP-003).
        $this->help->attach('Documents/DriveController/list.help', self::DMS_NS, [], 'Hilfe: Dokumentablage', toolbar: true);
        $response = $this->html($this->buildViewModel(
            $this->folderParam(),
            $this->docParam(),
        ) + ['activeSection' => 'backend-main']);
        // Page-specific: load the embedded `.dms` bundle + the Drive interaction
        // script only on the Drive (ADR-018: the host decides; scoped to this action
        // rather than the whole backend). `drive.js` turns the server-rendered
        // folder/file links into in-place fetch-pane updates (it intercepts the
        // `<a href>` and posts to {@see paneAction}); without JS the `href` is a
        // full-reload fallback — CSS/server-first (conventions.md#javascript).
        $this->layoutManager->addCss('dms', 'Z77\\Module\\Dms');
        $this->layoutManager->addJs('documents/drive', self::DMS_NS);
        // Large files come down in pieces (DMS-CHUNK-DL-001); its service worker is
        // registered on the first such download, not on page load.
        $this->layoutManager->addJs('documents/chunk-download', self::DMS_NS);
        return $response;
    }

    /**
     * In-place pane refresh (Fetch GET): re-renders the four Drive panes for the
     * selected folder/document and returns them as `replace-html` commands, so a
     * folder/file click updates the columns without a full page reload. Same view
     * model as {@see listAction} — the panes are the exact R6b partials.
     */
    #[Fetch, HttpMethod('GET')]
    protected function paneAction(): FetchResponse
    {
        return $this->panes($this->buildViewModel($this->folderParam(), $this->docParam()));
    }

    /**
     * Builds a Fetch envelope that replaces the four Drive panes with the given view
     * model (`replace-html`). Shared by the click-driven {@see paneAction} and the
     * post-action {@see paneRefresh} — the single place that knows the pane targets.
     */
    private function panes(array $vm): FetchResponse
    {
        $response = $this->fetch();
        foreach ($this->paneCommands($vm) as $command) {
            $action = $command['action'];
            unset($command['action']);
            $response->addCommand($action, $command);
        }

        return $response;
    }

    /**
     * The four pane replacements as envelope commands — for {@see panes} and for the
     * chunked upload's JSON finish ({@see chunkUploadCommands}), which carries them bare.
     *
     * @return list<array<string, string>>
     */
    private function paneCommands(array $vm): array
    {
        return [
            ['action' => 'replace-html', 'target' => '.dms-drive__tree',       'html' => $this->renderPane('_tree', $vm)],
            ['action' => 'replace-html', 'target' => '.dms-drive__breadcrumb', 'html' => $this->renderPane('_breadcrumb', $vm)],
            ['action' => 'replace-html', 'target' => '.dms-drive__list',       'html' => $this->renderPane('_list', $vm)],
            ['action' => 'replace-html', 'target' => '.dms-drive__preview',    'html' => $this->renderPane('_preview', $vm)],
        ];
    }

    /**
     * A chunked upload that finished answers what {@see uploadAction} answers on success:
     * the panes for the file's folder with the file selected, and the modal closed. The
     * upload component runs them once, after the last file of the run.
     */
    protected function chunkUploadCommands(Document $doc): array
    {
        $commands   = $this->paneCommands($this->buildViewModel($doc->getFolderId(), (int) $doc->getId()));
        $commands[] = ['action' => 'close-modal'];
        if (($adjust = $this->adjustCommand($doc)) !== null) {
            $commands[] = $adjust;
        }

        return $commands;
    }

    /** A staged MP4 opens «Video zuordnen» once the run is over ({@see VideoAssignTrait}); `doc` = it was dropped into the window of a stored video. */
    protected function chunkStageCommands(array $file): array
    {
        $request = DI::getRequest();

        return [$this->videoCommand($file['id'], $this->videoUrl(
            (int) $request->getPostParameter('doc') ?: null,
            $file['folderId'],
            self::adjustRegion($request->getPostParameter('region')),
        ))];
    }

    /**
     * «Bilder einzeln anpassen» was on and the picture is an image type (stage 5): the upload
     * answer asks to open «Bild anpassen» — `documents/image-adjust.js` collects the ids of the
     * run and opens ONE dialog for all of them once the run is over («2 von 10»). Null otherwise.
     * `$region` names the fetch region the dialog refreshes after «Übernehmen» instead of the
     * Drive's panes — the media picker's grid ({@see ImageAdjustTrait::adjustRegion()}).
     *
     * @return array{action: string, id: int, url: string}|null
     */
    private function adjustCommand(Document $doc, ?string $region = null): ?array
    {
        $id = (int) $doc->getId();
        if (!\Z77\Module\Dms\Services\SaveService::adjustRequested($id) || !\Z77\Module\Dms\Services\ImageAdjustService::create()->offers($doc)) {
            return null;
        }
        $url = $this->groupBase() . '/drive/adjust' . ($region !== null ? '?region=' . rawurlencode($region) : '');

        return ['action' => 'dms-adjust', 'id' => $id, 'url' => $url];
    }

    /**
     * $response with the upload's «Bild anpassen» request ({@see adjustCommand()}) when there is
     * one — the success answer of the Drive's upload and of the media picker's upload alike.
     */
    private function withAdjustCommand(FetchResponse $response, Document $doc, ?string $region = null): FetchResponse
    {
        $adjust = $this->adjustCommand($doc, $region);
        if ($adjust !== null) {
            $action = $adjust['action'];
            unset($adjust['action']);
            $response->addCommand($action, $adjust);
        }

        return $response;
    }

    /**
     * After a move of several documents, a folder move or a folder's profile change (stage 5, §15 Q3;
     * the last two find something only under a partition whose `default` is an image type, a list of
     * types never changes by them): the documents that wait for «Neu rechnen» are recomputed by the Drive ONE request
     * per document in turn (`drive/recompute-image`), in a progress window «12 von 200»; ×
     * stops, the rest keeps its mark. Null when nothing waits.
     *
     * @param list<int> $ids
     * @return array{action: string, ids: list<int>, url: string, pane: string}|null
     */
    private function recomputeCommand(array $ids, ?int $folderId, ?int $docId = null): ?array
    {
        if ($ids === []) {
            return null;
        }

        return [
            'action' => 'dms-recompute',
            'ids'    => array_values($ids),
            'url'    => $this->groupBase() . '/drive/recompute-image',
            'pane'   => $this->groupBase() . '/drive/pane?folder=' . ($folderId ?? '') . ($docId !== null ? '&doc=' . $docId : ''),
        ];
    }

    /**
     * Whether the Drive offers and starts the recomputation of waiting pictures by itself
     * (`dmsConfig['recomputeWaitingImages']`, absent = on): the list's bar with «Neu rechnen» and
     * {@see withFolderRecompute()}. A move of documents and {@see recomputeImageAction()}, which its
     * loop needs, do not ask it.
     */
    private function recomputesWaitingImages(): bool
    {
        return DI::getConfigManager()->getArrayConfig('App/Config/dmsConfig', self::DMS_NS)->get('recomputeWaitingImages', true) === true;
    }

    /**
     * $response with the recompute loop for every picture that waits in the folder and below, after
     * a folder move or a change of its profile; unchanged when none waits or the project switched
     * it off ({@see recomputesWaitingImages()}) — the pictures then keep their marks.
     */
    private function withFolderRecompute(FetchResponse $response, int $folderId): FetchResponse
    {
        $loop = $this->recomputesWaitingImages()
            ? $this->recomputeCommand($this->docService()->waitingForImagesIn($folderId), $folderId)
            : null;
        if ($loop !== null) {
            unset($loop['action']);
            $response->addCommand('dms-recompute', $loop);
        }

        return $response;
    }

    /**
     * Closes the modal and refreshes the Drive panes for the given folder/document —
     * the success response of an in-place document action (rename/move/delete). No page
     * reload, so the open folder + selection are preserved.
     */
    private function paneRefresh(?int $folderId, ?int $docId): FetchResponse
    {
        return $this->panes($this->buildViewModel($folderId, $docId))->addCommand('close-modal');
    }

    private function docService(): DocumentService
    {
        return DocumentService::create();
    }

    private function folderService(): FolderService
    {
        return FolderService::create();
    }

    // ── upload ──────────────────────────────────────────────────────────────────

    /**
     * What the Drive lets in — the ONE source for the client's gate and the server's check
     * (UPLOAD-001). Two caps, and they are not the same thing: EVERY file is bounded by
     * what PHP accepts over the wire, an `image/*` additionally by what GD can decode into
     * memory. A video is only moved, so the transport cap is its only limit.
     *
     * `ask` on a name conflict: the Drive has always put that question to the operator, and
     * the component's prompt is that question (the row waits, the other files go on).
     */
    private function driveUploadPolicy(?int $chunkedMax = null): UploadPolicy
    {
        return new UploadPolicy(
            endpoint:    $this->groupBase() . '/drive/upload',
            field:       'files[]',
            multiple:    true,
            maxBytes:    UploadService::serverMaxBytes(),
            onConflict:  UploadPolicy::CONFLICT_ASK,
            label:       'Dateien hierher ziehen',
            hint:        $this->chunkedHint($chunkedMax),
            maxBytesPer: ['image/*' => UploadService::effectiveMaxUploadBytes()],
        );
    }

    /**
     * The upload hint where the chunked transport stands behind it (F3): with the script a big file is
     * not bounded by the transport cap — only by `maxUploadBytes` and the disk.
     */
    private function chunkedHint(?int $chunkedMax): string
    {
        return 'mehrere · grosse Dateien werden in Teilen übertragen'
            . ($chunkedMax !== null ? ' · bis ' . UploadPolicy::formatBytes($chunkedMax) : '');
    }

    /**
     * What the `dms-chunk` transport of the upload modal needs (F3): the endpoint base of
     * {@see ChunkedUploadTrait} on this host, the effective chunk size (a file bigger than
     * one chunk goes chunked) and the total cap (0 = none). The server is the source; the
     * script carries no default of its own.
     *
     * @return array{base: string, chunkBytes: int, max: int}
     */
    private function driveChunkTransport(ChunkedUploadService $chunks): array
    {
        return [
            'base'       => $this->groupBase() . '/drive',
            'chunkBytes' => $chunks->chunkBytes(),
            'max'        => $chunks->maxBytes() ?? 0,
        ];
    }

    /**
     * The Drive's upload modal: THE upload component (UPLOAD-001) plus what is the Drive's
     * own — the target-folder select (defaulting to the folder currently open), the
     * «Original ausliefern» switch, and the video poster provider. The component itself is
     * loaded with every backend page; only the poster script is lazy-loaded here.
     */
    protected function addAction(): HtmlResponse
    {
        // Effective delivery of the PRE-SELECTED target: a folder inside a `public`
        // partition inherits `public`, so the file is world-readable the moment it lands
        // — the one consequence the upload dialog never stated (DMS-DELIVERY-VIS-001).
        $target         = $this->folderParam();
        $targetFolder   = $target !== null ? $this->readableFolder($target) : null;
        $targetDelivery = $targetFolder !== null
            ? $this->docService()->effectiveFolderDeliveryMode($targetFolder)
            : null;

        $chunks   = ChunkedUploadService::create();
        $options  = $this->uploadFolderOptions();
        // The folder the picker shows first — the one open, else the first offered (folderField's rule).
        $shown    = in_array($target, array_column($options, 'id'), true) ? $target : ($options[0]['id'] ?? null);
        $shownRow = $shown !== null ? $options[array_search($shown, array_column($options, 'id'), true)] : null;
        $response = $this->html([
            'uploadPolicy'   => $this->driveUploadPolicy($chunks->maxBytes()),
            'chunkTransport' => $this->driveChunkTransport($chunks) + $this->videoTransport($options),
            'folderId'       => $target,
            'folderOptions'  => $options,
            'targetDelivery' => $targetDelivery,
            // The types of the folder shown first; drive.js follows a change.
            'targetImages'   => json_decode($shownRow['attrs']['data-dms-image-type'] ?? '[]', true),
            'targetVideos'   => json_decode($shownRow['attrs']['data-dms-video-type'] ?? '[]', true),
            'targetPasses'   => json_decode($shownRow['attrs']['data-dms-pass-type'] ?? '[]', true),
            'base'           => $this->groupBase(),
        ]);
        $this->layoutManager->addPartials('_upload', 'Documents/DriveController', self::DMS_NS);
        // The poster provider registers itself on load; `bind-upload` then binds the
        // component inside the popup body, which arrived after the page's own bind ran.
        $response->addCommand('load-script', [
            'src'   => $this->layoutManager->resolveJsPath('documents/upload-poster', self::DMS_NS),
            'scope' => '[data-z77-popup-body]',
        ]);
        // The chunked transport (F3) registers itself the same way; the component looks it
        // up per file at send time, so the load order against `bind-upload` does not matter.
        $response->addCommand('load-script', [
            'src'   => $this->layoutManager->resolveJsPath('documents/chunk-upload', self::DMS_NS),
            'scope' => '[data-z77-popup-body]',
        ]);
        // «Bilder einzeln anpassen»: the upload's `dms-adjust` commands are collected by the
        // «Bild anpassen» script (stage 5) — loaded now, so it stands when the run ends.
        $response->addCommand('load-script', [
            'src' => $this->layoutManager->resolveJsPath('documents/image-adjust', self::DMS_NS),
        ]);
        // «Video zuordnen» for the MP4 files of a folder with a video type (`dms-video`), loaded for the same reason.
        $response->addCommand('load-script', [
            'src' => $this->layoutManager->resolveJsPath('documents/video-assign', self::DMS_NS),
        ]);
        $response->addCommand('bind-upload', ['selector' => '[data-z77-popup-body]']);

        return $response;
    }

    /**
     * The upload dialog's target folders: {@see folderOptions()}, and for a folder that names types
     * ({@see folderTypeLines()}) their lines on its option, a JSON list per kind (`data-dms-image-type`,
     * `data-dms-video-type`, `data-dms-pass-type`), with an image type also the upload hint (`data-upload-image`,
     * UPLOAD-IMAGE-001 — the component checks size and transparency before sending). The server
     * judges the folder and the switch again on every file (Rule 7).
     *
     * @return list<array{id:int, parent:?int, name:string, attrs?: array<string, string>}>
     */
    private function uploadFolderOptions(): array
    {
        $rules   = FolderRules::create();
        $options = $this->folderOptions();
        $json    = static fn (array $lines): string => (string) json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ($options as $i => $option) {
            $types = $this->folderTypeLines($rules->of($option['id']));
            $attrs = [];
            if ($types['hint'] !== null) {
                $attrs += ['data-upload-image' => $types['hint']->attribute(), 'data-dms-image-type' => $json($types['image'])];
            }
            if ($types['video'] !== []) {
                $attrs['data-dms-video-type'] = $json($types['video']);
            }
            if ($types['pass'] !== []) {
                $attrs['data-dms-pass-type'] = $json($types['pass']);
            }
            if ($attrs !== []) {
                $options[$i]['attrs'] = $attrs;
            }
        }

        return $options;
    }

    /**
     * Per-file multipart upload endpoint (ONE file per POST, under `files[]`). The client is
     * THE upload component (`Z77\Shared` `upload.js`, UPLOAD-001, since 2026-10-09 — it
     * replaced the Drive's own uploader): it runs three requests at a time and shows a row
     * per file, so this endpoint saves exactly one file and returns a PER-FILE result — it
     * MUST NOT redirect or aggregate. The pane-refresh commands it attaches on success are
     * executed once, after the last file.
     *
     * Bytes go through {@see UploadService} (allowlist + finfo sniff, `write` gate on the
     * target folder); the folder chain's effective `deliveryMode` applies (default `protected`).
     *
     * Envelope (never a redirect):
     *  - `success`   `{ id, name }`       — saved.
     *  - `duplicate` `{ name }`           — identical bytes already present (checksum dedupe).
     *  - `conflict`  `{ name }`           — same name, different bytes, no overwrite consent;
     *                                       the client asks and retries this file with `overwrite=1`.
     *  - `error`     `{ name, message }`  — validation / size / memory / type / other.
     */
    #[Fetch, HttpMethod('POST')]
    protected function uploadAction(): FetchResponse
    {
        $files = DI::getRequest()->getUploadedFiles('files');
        if ($files === []) {
            return $this->fetchError('Keine Datei empfangen.');
        }
        $file = $files[0]; // per-file endpoint: exactly one file per request (P1)

        // Documents always live in a folder (roots are folders, ADR-020).
        $folderId = (int) DI::getRequest()->getPostParameter('folder_id') ?: null;
        if ($folderId === null) {
            return $this->fetchError('Bitte einen Ziel-Ordner wählen.');
        }
        if ($this->readableFolder($folderId) === null) {
            return $this->fetchError('Ziel-Ordner nicht gefunden.');
        }

        // The panes of the Drive, and the modal closed — the same success response an
        // in-place document action gives. The component collects these commands and
        // runs them ONCE, after the last file of the run, and only when no file
        // failed: a run with a refusal keeps its modal and its rows (UPLOAD-001).
        return $this->storeUpload(
            $file,
            $folderId,
            (bool) DI::getRequest()->getPostParameter('show_original'),
            fn (Document $doc): FetchResponse => $this->withAdjustCommand($this->paneRefresh($folderId, (int) $doc->getId()), $doc),
            DI::getRequest()->getUploadedFile('poster'), // videos only (P4); else null
            // «Bilder einzeln anpassen» (stage 5): only means something in an image-type folder;
            // the server decides (a transparent picture into a JPG type is then stored, not refused).
            (bool) DI::getRequest()->getPostParameter('adjust_each'),
        );
    }

    /**
     * ONE uploaded file through the USER path — {@see UploadService::save()}: the session's
     * `write` on the folder (domain gate, R-authz-1), the allowlist on the sniffed bytes, the
     * duplicate / name conflict / guarded overwrite, `createdBy` = the session's backend user (null for another realm) — and the
     * component's per-file envelope (`success {id, name}` · `duplicate` · `conflict` · `error
     * {name, message}`). `$success` builds the answer of the endpoint (its commands) for the
     * saved document. Shared by the Drive's {@see uploadAction} and the media picker's upload.
     *
     * `$duplicate` (the picker of one folder) judges the document that is already there: a response = the
     * person may use it, the answer names its id and carries the commands; a string = why not, shown in the
     * row (`reason`); null, or no closure (the Drive), = `duplicate {name}` alone.
     *
     * @param \Closure(Document): FetchResponse              $success
     * @param (\Closure(int): (FetchResponse|string|null))|null $duplicate
     */
    private function storeUpload(
        \Z77\Shared\ValueObjects\UploadedFile $file,
        int $folderId,
        bool $showOriginal,
        \Closure $success,
        ?\Z77\Shared\ValueObjects\UploadedFile $poster = null,
        bool $adjustEach = false,
        ?\Closure $duplicate = null,
    ): FetchResponse {
        $overwrite = (bool) DI::getRequest()->getPostParameter('overwrite');
        // createdBy/owner are backend ids (Principal::fromAuthUser) — a member's id is another
        // id space and must not land there; derived as ChunkedUploadService::create() does
        // (EXT-DMS-02, DMS-UPLOAD-OWNER-001).
        $user      = DI::getAuthService()->getCurrentUser();
        $createdBy = $user !== null && $user->isBackendRealm() && is_int($user->getId()) ? $user->getId() : null;
        $name      = $file->originalName;

        try {
            // The domain gates `write` on the target folder (UploadService, R-authz-1).
            $doc = UploadService::create()->save(
                file: $file,
                folderId: $folderId,
                profile: null, // null = AUTO: folder-assigned/inherited profile ?? partition 'default' (SaveService)
                showOriginal: $showOriginal,
                createdBy: $createdBy,
                overwrite: $overwrite,
                poster: $poster,
                adjustEach: $adjustEach,
            );

            $data = ['id' => (int) $doc->getId(), 'name' => $name];
            // Saved, but the image type's sizes are missing (DMS-IMAGE-OUT-001): the row says why.
            $warning = \Z77\Module\Dms\Services\SaveService::imageFailure((int) $doc->getId());
            if ($warning !== null) {
                $data['warning'] = $warning;
            }

            return $success($doc)
                ->setStatus('success')
                ->setData($data);
        } catch (DuplicateUploadException $e) {
            $answer = $duplicate !== null ? $duplicate($e->documentId) : null;
            if ($answer instanceof FetchResponse) {
                return $answer->setStatus('duplicate')->setData(['id' => $e->documentId, 'name' => $name]);
            }

            return $this->fetch()->setStatus('duplicate')->setData(['name' => $name] + ($answer !== null ? ['reason' => $answer] : []));
        } catch (NameConflictException) {
            return $this->fetch()->setStatus('conflict')->setData(['name' => $name]);
        } catch (\RuntimeException $e) {
            return $this->fetch()->setStatus('error')->setData(['name' => $name, 'message' => $e->getMessage()]);
        }
    }

    // ── document actions (rename / move / delete) ────────────────────────────────
    // Reuse the legacy `documents` modals (edit/move/confirmDelete templates) and the
    // DocumentService; only the success path differs — an in-place pane refresh instead
    // of a full reload, so the open folder + selection stay put.

    /** Combined edit modal for a document (name / delivery mode / ACL) — see {@see combinedEdit}. */
    protected function editAction(): HtmlResponse|FetchResponse
    {
        return $this->combinedEdit('document');
    }

    /**
     * The combined edit surface (2026-07-03, replaces the separate rename/mode/ACL
     * modals): ONE modal with the form fields (name; folder: + `key` when editable;
     * delivery mode) and the embedded ACL section. Opening requires effective `manage`
     * (denial reads like a miss, RF-4a); every operation stays domain-gated on top
     * (partition lifecycle / root-partition grants / `setKey` = SUPER_USER, ADR-021 —
     * a crafted POST hits the domain wall, the field rendering is presentation).
     *
     * POST ops (source-url): `save` (default — name/key/mode; only CHANGED values are
     * applied, so locked-but-unchanged fields never trip a domain lock), `grant`/`revoke`
     * (ACL rows — the response re-renders this modal in place, like the old ACL panel,
     * so rules are managed without closing).
     */
    private function combinedEdit(string $type): HtmlResponse|FetchResponse
    {
        $id      = (int) DI::getRequest()->getGetParameter('id');
        $missing = ($type === 'folder' ? 'Ordner' : 'Dokument') . ' nicht gefunden';
        $exists  = $type === 'folder'
            ? $this->folderRepo()->find($id) instanceof Folder
            : $this->docService()->get($id) instanceof Document;
        if ($id <= 0 || !$exists || !Authz::create()->allows($type, $id, 'manage')) {
            return $this->fetchError($missing);
        }

        if (DI::getRequest()->isPost()) {
            $body = DI::getRequest()->getJsonBody();
            if (!DI::getCsrfService()->validateEntityToken(trim($body['entity_csrf'] ?? ''), $type, $id)) {
                return $this->fetchError('Invalid token');
            }
            $op = $body['op'] ?? 'save';
            if ($op === 'grant' || $op === 'revoke') {
                $this->applyAclOp($type, $id, $body); // pushes its own flash; fall through to re-render
            } else {
                $oldProfile = $type === 'folder' ? $this->folderRepo()->find($id)?->getProfile() : null;
                try {
                    $this->applyEditSave($type, $id, $body);
                } catch (FolderChangeRefused $e) {
                    // The name is saved before the key: still another one = the name is what was refused.
                    $renames = $this->folderRepo()->find($id)?->getName() !== trim((string) ($body['name'] ?? ''));
                    return $this->fetch()->setStatus('error')->setField($renames ? 'name' : 'key', false, $e->getMessage());
                } catch (\InvalidArgumentException | \RuntimeException | NotFoundException $e) {
                    return $this->fetchError($e->getMessage());
                }
                $this->messageService->pushFlash('success', ($type === 'folder' ? 'Ordner' : 'Dokument') . ' gespeichert');
                $folderId = $type === 'folder' ? $id : $this->docService()->get($id)?->getFolderId();
                $response = $this->paneRefresh($folderId, $type === 'document' ? $id : null);
                // Another profile where the partition's `default` is an image type: the pictures of the
                // folder (and those below) wait for «Neu rechnen». A list of types never changes here.
                if ($type === 'folder' && $this->folderRepo()->find($id)?->getProfile() !== $oldProfile) {
                    $response = $this->withFolderRecompute($response, $id);
                }

                return $response;
            }
        }

        $response = $this->html($this->editVm($type, $id));
        $this->layoutManager->addPartials('_edit', 'Documents/DriveController', self::DMS_NS);
        return $response;
    }

    /** Apply the `save` op of the combined edit — only values that actually changed. */
    private function applyEditSave(string $type, int $id, array $body): void
    {
        $svc = $this->docService();

        if ($type === 'document') {
            $doc  = $svc->get($id);
            $name = trim($body['display_name'] ?? '');
            if ($name === '') {
                throw new \InvalidArgumentException('Bitte einen Namen angeben.');
            }
            if ($doc !== null && $name !== $doc->getDisplayName()) {
                $svc->rename($id, $name);
            }
            $mode = $this->modeParam($body);
            if ($doc !== null && $mode !== $doc->getDeliveryMode()) {
                $svc->setDeliveryMode($id, $mode);
            }
            if ($doc !== null && $doc->getKind() === 'image') {
                $alt = $caption = [];
                foreach (DI::getI18n()->getLanguages() as $lang) {
                    if (($v = trim((string) ($body['alt_' . $lang] ?? ''))) !== '') {
                        $alt[$lang] = $v;
                    }
                    if (($v = trim((string) ($body['caption_' . $lang] ?? ''))) !== '') {
                        $caption[$lang] = $v;
                    }
                }
                if ($alt !== $doc->getAltMap() || $caption !== $doc->getCaptionMap()) {
                    $svc->setImageText($id, $alt, $caption);
                }
            }
            return;
        }

        $folder = $this->folderRepo()->find($id);
        if (!$folder instanceof Folder) {
            throw new NotFoundException('Ordner nicht gefunden');
        }
        if ($folder->getParentId() === null) {
            return; // drive root: name/key/mode are fixed (ADR-021) — only the ACL section applies
        }
        $name = trim($body['name'] ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('Bitte einen Ordnernamen angeben.');
        }
        if ($name !== $folder->getName()) {
            $this->folderService()->rename($id, $name);
        }
        if (array_key_exists('key', $body)) { // field is only rendered when editable; the domain re-gates
            $key = trim((string) $body['key']);
            $key = $key === '' ? null : $key;
            if ($key !== $folder->getKey()) {
                $this->folderService()->setKey($id, $key);
            }
        }
        $mode = $this->modeParam($body);
        if ($mode !== $folder->getDeliveryMode()) {
            $svc->setFolderDeliveryMode($id, $mode);
        }
        if (array_key_exists('profile', $body)) { // field is only rendered when the partition has profiles
            $profile = trim((string) $body['profile']);
            $profile = $profile === '' ? null : $profile;
            if ($profile !== $folder->getProfile()) {
                $this->folderService()->setProfile($id, $profile);
            }
        }
    }

    /**
     * View model of the combined edit modal. The lock flags are PRESENTATION (the domain
     * gates are authoritative): the drive root fixes name/key/mode; a partition's name is
     * SUPER_USER lifecycle (locked for a delegated manage-holder) and a module (`system`)
     * partition locks name+key entirely (S4 — slug/address stability).
     *
     * @return array<string, mixed>
     */
    private function editVm(string $type, int $id): array
    {
        $svc  = $this->docService();
        $csrf = DI::getCsrfService()->generateEntityToken($type, $id);

        if ($type === 'document') {
            $doc = $svc->get($id);
            return [
                'type'          => 'document',
                'id'            => $id,
                'name'          => $doc->getDisplayName(),
                'originalName'  => $doc->getOriginalName(),
                'ownMode'       => $doc->getDeliveryMode(),
                'effectiveMode' => $svc->effectiveDeliveryMode($doc),
                'sealedAbove'   => $svc->hasSealedAncestor('document', $id),
                'nameLocked'    => false,
                'modeLocked'    => false,
                'keyEditable'   => false,
                'key'           => null,
                'isImage'       => $doc->getKind() === 'image',
                'languages'     => DI::getI18n()->getLanguages(),
                'altMap'        => $doc->getAltMap(),
                'captionMap'    => $doc->getCaptionMap(),
                'aces'          => $this->aceRows('document', $id),
                'entityCsrf'    => $csrf,
            ];
        }

        $folder      = $this->folderRepo()->find($id);
        $isDriveRoot = $folder->getParentId() === null;
        $isPartition = !$isDriveRoot
            && $this->folderRepo()->find($folder->getParentId())?->getParentId() === null;
        $isSuper     = Authz::create()->isSuperUser();

        // What the folder takes: the types the config gives its path are shown, not chosen
        // (DMS-FOLDER-KEY-001). Without a list the folder-assigned profile (inherited down) is offered,
        // when the partition has one without `format` at all — no dead dropdown.
        $rule           = FolderRules::create()->of($id);
        $profileOptions = [];
        if ($rule->list === null && $rule->ident !== null) {
            $profiles       = ImageProfileRegistry::fromConfig();
            $profileOptions = array_values(array_filter(
                $profiles->names($rule->ident),
                static fn (string $name): bool => !($profiles->get($rule->ident, $name)?->isImageType() ?? true),
            ));
        }

        return [
            'type'             => 'folder',
            'id'               => $id,
            'name'             => $folder->getName(),
            'originalName'     => null,
            'ownMode'          => $folder->getDeliveryMode(),
            'effectiveMode'    => $svc->effectiveFolderDeliveryMode($folder),
            'sealedAbove'      => $svc->hasSealedAncestor('folder', $id),
            'nameLocked'       => $isDriveRoot || ($isPartition && ($folder->isSystem() || !$isSuper)),
            'modeLocked'       => $isDriveRoot,
            'keyEditable'      => $isSuper && $isPartition && !$folder->isSystem(),
            'key'              => $folder->getKey(),
            'ownProfile'       => $folder->getProfile(),
            'effectiveProfile' => $rule->profile?->name,
            'types'            => $rule->list,
            'profileOptions'   => $profileOptions,
            'aces'             => $this->aceRows('folder', $id),
            'entityCsrf'       => $csrf,
        ];
    }

    /** Move modal (GET) + handler (POST). The move form posts to this endpoint (explicit URL). */
    protected function moveAction(): HtmlResponse|FetchResponse
    {
        if (DI::getRequest()->isPost()) {
            $body = DI::getRequest()->getJsonBody();
            $id   = (int) ($body['id'] ?? 0);
            $doc  = $this->readableDoc($id);
            if ($doc === null) {
                return $this->fetchError('Dokument nicht gefunden');
            }
            if (!DI::getCsrfService()->validateEntityToken(trim($body['entity_csrf'] ?? ''), 'document', $id)) {
                return $this->fetchError('Invalid token');
            }
            $target = (int) ($body['folder_id'] ?? 0) ?: null;
            try {
                $this->docService()->move($id, $target); // domain-gated: manage on doc + write on target + the seal (X1)
            } catch (\InvalidArgumentException | NotFoundException | \RuntimeException $e) {
                return $this->fetchError($e->getMessage());
            }
            $this->messageService->pushFlash('success', 'Dokument verschoben');
            return $this->paneRefresh($target, $id); // follow the document into its new folder
        }

        $id  = (int) DI::getRequest()->getGetParameter('id');
        $doc = $this->readableDoc($id);
        if ($doc === null) {
            return $this->fetchError('Dokument nicht gefunden');
        }
        $response = $this->html([
            'doc'           => $doc,
            'folderOptions' => $this->folderOptions(),
            'entityCsrf'    => DI::getCsrfService()->generateEntityToken('document', $id),
            'postUrl'       => $this->groupBase() . '/drive/move',
            'base'          => $this->groupBase(),
        ]);
        $this->layoutManager->addPartials('move', 'Documents/DocumentController', self::DMS_NS);
        return $response;
    }

    /** Delete confirmation modal (GET). The remove form posts to {@see removeAction}. */
    protected function confirmDeleteAction(): HtmlResponse
    {
        $id  = (int) DI::getRequest()->getGetParameter('id');
        $doc = $this->readableDoc($id);

        $response = $this->html([
            'doc'        => $doc,
            'entityCsrf' => $doc ? DI::getCsrfService()->generateEntityToken('document', $id) : '',
            'removeUrl'  => $this->groupBase() . '/drive/remove',
            'base'       => $this->groupBase(),
        ]);
        $this->layoutManager->addPartials('confirmDelete', 'Documents/DocumentController', self::DMS_NS);
        return $response;
    }

    /** Soft-delete handler (POST). Keeps the bytes; refreshes the panes without the document. */
    #[Fetch, HttpMethod('POST')]
    protected function removeAction(): FetchResponse
    {
        $body = DI::getRequest()->getJsonBody();
        $id   = (int) ($body['id'] ?? 0);
        if ($id <= 0) {
            return $this->fetchError('Missing id');
        }
        if (!DI::getCsrfService()->validateEntityToken(trim($body['entity_csrf'] ?? ''), 'document', $id)) {
            return $this->fetchError('Invalid token');
        }
        $doc = $this->readableDoc($id);
        if ($doc === null) {
            return $this->fetchError('Dokument nicht gefunden');
        }
        $folderId = $doc->getFolderId();
        $this->docService()->delete($id); // soft-delete (keeps the bytes); domain-gated manage
        $this->messageService->pushFlash('success', 'Dokument gelöscht');
        return $this->paneRefresh($folderId, null);
    }

    /**
     * Manual order (drag & drop in the list pane): move document `id` to the 0-based
     * `new_index` among its folder siblings. `#[Fetch]` (global CSRF) PLUS the per-entity
     * token (DMS-SEC-001 rule for a mutating POST). The domain gates `write` on the folder
     * and renumbers the group ({@see DocumentService::reorder}). No pane refresh in the
     * response: drive.js relocates the row it just dropped — the server has already
     * renumbered, so the next pane render shows the same order.
     */
    #[Fetch, HttpMethod('POST')]
    protected function sortAction(): FetchResponse
    {
        $body     = DI::getRequest()->getJsonBody();
        $id       = (int) ($body['id'] ?? 0);
        $newIndex = max(0, (int) ($body['new_index'] ?? 0));
        if ($id <= 0) {
            return $this->fetchError('Missing id');
        }
        if (!DI::getCsrfService()->validateEntityToken(trim($body['entity_csrf'] ?? ''), 'document', $id)) {
            return $this->fetchError('Invalid token');
        }
        if ($this->readableDoc($id) === null) {
            return $this->fetchError('Dokument nicht gefunden');
        }
        try {
            $this->docService()->reorder($id, $newIndex);
        } catch (NotFoundException) {
            return $this->fetchError('Sortieren nicht möglich (keine Schreibrechte im Ordner).');
        }

        return $this->fetch()->setStatus('success');
    }

    /**
     * Recompute the image variants of ONE document by the rules of its folder now (DMS-IMAGE-OUT-001,
     * image-tool-bauplan §8, §15 Q3) — the request the Drive's progress loop sends per document after
     * a move of several documents, a folder move or a folder's profile change («12 von 200», the loop
     * is stage 5). `#[Fetch]` = the global CSRF gate (a loop over many documents carries no
     * per-entity token, the bulk rule of DMS-SEC-001); the domain gates `manage`
     * ({@see DocumentService::recomputeImage()}). No pane refresh: the loop refreshes once at its end.
     *
     * Answers `success {id, name, status, reason, marks}` (`status` = the rebuild outcome, `name` =
     * the file name the window's row shows, `marks` = the marks left; `kept` = kept stock, nothing done), `busy {id, message}` when another computation held the lock too long (the loop
     * tries the document again), or an error.
     */
    #[Fetch, HttpMethod('POST')]
    protected function recomputeImageAction(): FetchResponse
    {
        $body = DI::getRequest()->getJsonBody();
        $id   = (int) ($body['id'] ?? 0);
        $doc  = $id > 0 ? $this->readableDoc($id) : null;
        if ($doc === null) {
            return $this->fetchError('Dokument nicht gefunden');
        }
        try {
            $result = $this->docService()->recomputeImage($id);
        } catch (\Z77\Module\Dms\Images\ComputationBusy $e) {
            return $this->fetch()->setStatus('busy')->setData(['id' => $id, 'message' => $e->getMessage()]);
        } catch (NotFoundException) {
            return $this->fetchError('Neu berechnen nicht möglich (keine Verwaltungsrechte).');
        } catch (\RuntimeException $e) {
            error_log("[dms] recompute of document {$id}: " . $e->getMessage());
            return $this->fetchError('Neu berechnen fehlgeschlagen.');
        }

        return $this->fetch()->setStatus('success')->setData(['id' => $id, 'name' => $doc->getOriginalName()] + $result);
    }

    // ── bulk actions (v1: documents only — delete / move) ────────────────────────
    // The list pane's selection bar collects checked row ids client-side and opens these
    // modals with `?ids=<id,id,…>` (the modal base URL is server-built, drive.js only
    // appends the selection). The POSTs carry no per-entity token (n documents), so both
    // actions are `#[Fetch]` — the global AccessGuard CSRF gate is the authority
    // (DMS-SEC-001 rule, pattern {@see folderAddAction}). Authorization stays in the
    // domain: the loop calls the EXISTING gated per-document service methods; a denied
    // or missing id is counted as skipped, never an error (partial success is reported
    // in ONE flash).

    /** Cap per bulk request — bounds the ids CSV and the per-request service loop. */
    private const BULK_MAX = 500;

    /**
     * The readable documents behind an `ids` CSV (`"33,35,…"` — GET query or POST body),
     * de-duplicated, capped at {@see BULK_MAX}, each gated through {@see readableDoc}
     * (RF-4a: an unreadable id is dropped like a miss).
     *
     * @return array<int, Document> keyed by id
     */
    private function bulkDocs(string $csv): array
    {
        $ids = array_filter(array_map('intval', explode(',', $csv)), fn (int $v) => $v > 0);
        $docs = [];
        foreach (array_slice(array_values(array_unique($ids)), 0, self::BULK_MAX) as $id) {
            $doc = $this->readableDoc($id);
            if ($doc !== null) {
                $docs[$id] = $doc;
            }
        }
        return $docs;
    }

    /** "N Dokumente" / "1 Dokument" for the bulk flash/modal texts. */
    private function bulkLabel(int $n): string
    {
        return $n === 1 ? '1 Dokument' : $n . ' Dokumente';
    }

    /**
     * Bulk move modal (GET, `?ids=`) + handler (POST). The selection travels as ONE
     * hidden CSV field (`ids`) — the fetch form serializer collapses repeated hidden
     * fields, only checkbox groups become arrays. Each move is domain-gated per document
     * (`manage` on the doc + `write` on the target); denials are skipped and reported.
     */
    #[Fetch]
    protected function bulkMoveAction(): HtmlResponse|FetchResponse
    {
        if (DI::getRequest()->isPost()) {
            $body = DI::getRequest()->getJsonBody();
            $docs = $this->bulkDocs((string) ($body['ids'] ?? ''));
            if ($docs === []) {
                return $this->fetchError('Keine Dokumente ausgewählt.');
            }
            $target = (int) ($body['folder_id'] ?? 0) ?: null;
            if ($target === null || $this->readableFolder($target) === null) {
                return $this->fetchError('Ziel-Ordner nicht gefunden.');
            }

            $moved = 0;
            $done  = [];
            $one   = count($docs) === 1; // one document: recomputed in this request, as a single move
            foreach (array_keys($docs) as $id) {
                try {
                    // Image variants are recomputed one request per document (recomputeImageAction,
                    // §15 Q3), never all in this one request; until then they stay marked.
                    $this->docService()->move($id, $target, recompute: $one);
                    $moved++;
                    $done[] = $id;
                } catch (NotFoundException | \InvalidArgumentException | \RuntimeException) {
                    // denied / vanished / invalid target for THIS doc → skipped, loop on
                }
            }
            $svc     = $this->docService();
            $waiting = array_values(array_filter($done, fn (int $id): bool => ($d = $svc->get($id)) !== null && $svc->waitsForImages($d)));
            $skipped = count($docs) - $moved;
            $this->messageService->pushFlash(
                $moved > 0 ? 'success' : 'error',
                $this->bulkLabel($moved) . ' verschoben' . ($skipped > 0 ? ', ' . $skipped . ' übersprungen' : ''),
            );
            $response = $this->paneRefresh($target, null); // follow the selection into its new folder
            if (!$one && ($loop = $this->recomputeCommand($waiting, $target)) !== null) {
                unset($loop['action']);
                $response->addCommand('dms-recompute', $loop);
            }

            return $response;
        }

        $docs = $this->bulkDocs((string) DI::getRequest()->getGetParameter('ids'));
        if ($docs === []) {
            return $this->fetchError('Keine Dokumente ausgewählt.');
        }
        $response = $this->html([
            'count'         => count($docs),
            'countLabel'    => $this->bulkLabel(count($docs)),
            'names'         => array_map(fn (Document $d) => $d->getDisplayName(), array_values($docs)),
            'idsCsv'        => implode(',', array_keys($docs)),
            'currentFolder' => $this->folderParam(),
            'folderOptions' => $this->folderOptions(),
            'postUrl'       => $this->groupBase() . '/drive/bulk-move',
            'base'          => $this->groupBase(),
        ]);
        $this->layoutManager->addPartials('_bulkMove', 'Documents/DriveController', self::DMS_NS);
        return $response;
    }

    /** Bulk delete confirmation modal (GET, `?ids=`). The form posts to {@see bulkRemoveAction}. */
    #[Fetch, HttpMethod('GET')]
    protected function bulkConfirmDeleteAction(): HtmlResponse|FetchResponse
    {
        $docs = $this->bulkDocs((string) DI::getRequest()->getGetParameter('ids'));
        if ($docs === []) {
            return $this->fetchError('Keine Dokumente ausgewählt.');
        }
        $response = $this->html([
            'count'      => count($docs),
            'countLabel' => $this->bulkLabel(count($docs)),
            'names'      => array_map(fn (Document $d) => $d->getDisplayName(), array_values($docs)),
            'idsCsv'     => implode(',', array_keys($docs)),
            'folderId'   => $this->folderParam(),
            'removeUrl'  => $this->groupBase() . '/drive/bulk-remove',
            'base'       => $this->groupBase(),
        ]);
        $this->layoutManager->addPartials('_bulkConfirmDelete', 'Documents/DriveController', self::DMS_NS);
        return $response;
    }

    /**
     * Bulk soft-delete handler (POST). Each delete is the existing domain-gated
     * {@see DocumentService::delete} (manage per document, bytes kept — trash).
     */
    #[Fetch, HttpMethod('POST')]
    protected function bulkRemoveAction(): FetchResponse
    {
        $body = DI::getRequest()->getJsonBody();
        $docs = $this->bulkDocs((string) ($body['ids'] ?? ''));
        if ($docs === []) {
            return $this->fetchError('Keine Dokumente ausgewählt.');
        }

        $deleted = 0;
        foreach (array_keys($docs) as $id) {
            try {
                $this->docService()->delete($id);
                $deleted++;
            } catch (NotFoundException | \RuntimeException) {
                // denied / vanished → skipped, loop on
            }
        }
        $skipped = count($docs) - $deleted;
        $this->messageService->pushFlash(
            $deleted > 0 ? 'success' : 'error',
            $this->bulkLabel($deleted) . ' gelöscht' . ($skipped > 0 ? ', ' . $skipped . ' übersprungen' : ''),
        );
        return $this->paneRefresh((int) ($body['folder'] ?? 0) ?: null, null);
    }

    // ── folder actions (new / rename / move / delete) ────────────────────────────
    // The controller keeps the surface concerns (CSRF, modal render, flash, pane refresh);
    // the folder domain logic (slug uniqueness, delete/cycle guards, materialization) lives
    // in {@see FolderService} (ADR-019). Actions call the service and surface its exceptions.

    /**
     * New folder modal (GET, optional `?parent=`) + create handler (POST, source-url).
     *
     * `#[Fetch]` (both verbs): this action is only ever reached via the fetch layer (the
     * modal is loaded with `data-fetch-get`, the form posts with `data-fetch-post`), and the
     * create POST carries no per-entity token (a new folder has no id yet). Requiring Fetch
     * mode makes the global CSRF gate (AccessGuard, Fetch-POST only) the authoritative check
     * — otherwise a cross-site Page-mode POST would skip CSRF entirely.
     */
    #[Fetch]
    protected function folderAddAction(): HtmlResponse|FetchResponse
    {
        $parentId = (int) DI::getRequest()->getGetParameter('parent') ?: null;
        $parent   = $parentId !== null ? $this->readableFolder($parentId) : null;
        if ($parentId !== null && $parent === null) {
            return $this->fetchError('Ziel-Ordner nicht gefunden.');
        }

        if (DI::getRequest()->isPost()) {
            $name = trim(DI::getRequest()->getJsonBody()['name'] ?? '');
            try {
                // Domain-gated: top-level = admin (a new partition), else write on parent.
                $folder = $this->folderService()->add($parentId, $name);
            } catch (\InvalidArgumentException $e) {
                return $this->fetchError($e->getMessage());
            }
            $this->messageService->pushFlash('success', 'Ordner «' . $folder->getName() . '» angelegt');
            return $this->paneRefresh((int) $folder->getId(), null);
        }

        $response = $this->html([
            'folder'     => new Folder(),
            'parent'     => $parent,
            'entityCsrf' => '',
        ]);
        $this->layoutManager->addPartials('edit', 'Documents/FolderController', self::DMS_NS);
        return $response;
    }

    /** Combined edit modal for a folder (name / key / delivery mode / ACL) — see {@see combinedEdit}. */
    protected function folderEditAction(): HtmlResponse|FetchResponse
    {
        return $this->combinedEdit('folder');
    }

    /** Move folder modal (GET, own `_folderMove` partial) + handler (POST). */
    protected function folderMoveAction(): HtmlResponse|FetchResponse
    {
        if (DI::getRequest()->isPost()) {
            $body = DI::getRequest()->getJsonBody();
            $id   = (int) ($body['id'] ?? 0);
            if (!DI::getCsrfService()->validateEntityToken(trim($body['entity_csrf'] ?? ''), 'folder', $id)) {
                return $this->fetchError('Invalid token');
            }
            $target = (int) ($body['folder_id'] ?? 0) ?: null;
            try {
                $this->folderService()->move($id, $target);
            } catch (FolderChangeRefused $e) {
                return $this->fetch()->setStatus('error')->setField('folder_id', false, $e->getMessage());
            } catch (\InvalidArgumentException | NotFoundException | \RuntimeException $e) {
                return $this->fetchError($e->getMessage());
            }
            $this->messageService->pushFlash('success', 'Ordner verschoben');

            return $this->withFolderRecompute($this->paneRefresh($id, null), $id);
        }

        $id     = (int) DI::getRequest()->getGetParameter('id');
        $folder = $this->readableFolder($id);
        if ($folder === null) {
            return $this->fetchError('Ordner nicht gefunden');
        }
        $response = $this->html([
            'folder'        => $folder,
            'folderOptions' => $this->folderOptions($id), // self + descendants excluded
            'entityCsrf'    => DI::getCsrfService()->generateEntityToken('folder', $id),
            'base'          => $this->groupBase(),
        ]);
        $this->layoutManager->addPartials('_folderMove', 'Documents/DriveController', self::DMS_NS);
        return $response;
    }

    /** Delete-confirmation modal for a folder (GET). Reuses the FolderController partial. */
    protected function folderConfirmDeleteAction(): HtmlResponse
    {
        $id     = (int) DI::getRequest()->getGetParameter('id');
        $folder = $this->readableFolder($id);
        $response = $this->html([
            'folder'      => $folder,
            'entityCsrf'  => $folder ? DI::getCsrfService()->generateEntityToken('folder', $id) : '',
            'blockReason' => $folder ? $this->folderService()->blockReason($folder) : null,
            'removeUrl'   => $this->groupBase() . '/drive/folder-remove',
            'base'        => $this->groupBase(),
        ]);
        $this->layoutManager->addPartials('confirmDelete', 'Documents/FolderController', self::DMS_NS);
        return $response;
    }

    /** Delete a folder (POST). Only when empty and not a system folder; refreshes the panes. */
    #[Fetch, HttpMethod('POST')]
    protected function folderRemoveAction(): FetchResponse
    {
        $body = DI::getRequest()->getJsonBody();
        $id   = (int) ($body['id'] ?? 0);
        if ($id <= 0) {
            return $this->fetchError('Missing id');
        }
        if (!DI::getCsrfService()->validateEntityToken(trim($body['entity_csrf'] ?? ''), 'folder', $id)) {
            return $this->fetchError('Invalid token');
        }
        $folder = $this->readableFolder($id);
        $name   = $folder instanceof Folder ? $folder->getName() : '';
        try {
            $parentId = $this->folderService()->delete($id);
        } catch (NotFoundException | \RuntimeException $e) {
            return $this->fetchError($e->getMessage());
        }
        $this->messageService->pushFlash('success', 'Ordner «' . $name . '» gelöscht');
        return $this->paneRefresh($parentId, null);
    }

    /** Delivery-mode radio from a request body: '' → null (inherit). */
    private function modeParam(array $body): ?string
    {
        $mode = trim($body['mode'] ?? '');
        return $mode === '' ? null : $mode;
    }

    // ── action hub (per-row ⋮ menu) ──────────────────────────────────────────────

    /**
     * The per-row action hub for a document or folder (`?type=&id=`). The `⋮` in the tree /
     * list opens it; it launches the specific modals (rename/move/mode/acl/delete via
     * `data-fetch-get`) and carries the inline `active` switch. The switch posts via
     * `data-fetch-toggle` (`{value}`, `&op=active`) — a plain success envelope, no re-render
     * (the browser already moved the switch; the tree strikethrough updates on next nav).
     *
     * `#[Fetch]` (both verbs): the hub is opened with `data-fetch-get` and the active toggle
     * posts with `data-fetch-toggle`, so this action is only ever a fetch request. The toggle
     * POST carries no per-entity token (the toggle body is just `{value}`), so requiring Fetch
     * mode makes the global CSRF gate (AccessGuard) authoritative — otherwise a cross-site
     * Page-mode POST would flip the `active` output gate of any resource without any CSRF check.
     */
    #[Fetch]
    protected function actionsAction(): HtmlResponse|FetchResponse
    {
        $type = DI::getRequest()->getGetParameter('type') === 'folder' ? 'folder' : 'document';
        $id   = (int) DI::getRequest()->getGetParameter('id');

        [$name, $isActive, $isDriveRoot, $delivery] = $this->actionsResource($type, $id);
        if ($name === null) {
            return $this->fetchError(($type === 'folder' ? 'Ordner' : 'Dokument') . ' nicht gefunden');
        }

        if (DI::getRequest()->isPost()) { // the active toggle
            $active = (bool) (DI::getRequest()->getJsonBody()['value'] ?? false);
            try {
                if ($type === 'folder') {
                    $this->docService()->setFolderActive($id, $active);
                } else {
                    $this->docService()->setActive($id, $active);
                }
            } catch (NotFoundException | \RuntimeException) {
                return $this->fetch()->setStatus('error');
            }
            // Refresh the CURRENT drive view (folder/doc carried through the hub) so the
            // strikethrough updates in place — like a rename. The modal stays open; the
            // `data-fetch-toggle` handler dispatches these `replace-html` commands.
            return $this->panes($this->buildViewModel($this->folderParam(), $this->docParam()));
        }

        $response = $this->html([
            'type'     => $type,
            'id'       => $id,
            'name'     => $name,
            'isActive' => $isActive,
            // The drive root is lifecycle-locked (ADR-021): no move, no delete, it stores
            // no documents and is always active. The domain throws on all four — the hub
            // must not offer them (DMS-ROOT-001).
            'isDriveRoot' => $isDriveRoot,
            // Effective delivery of the resource, INHERITED down the chain — the one
            // property nothing in the Drive showed, although it decides whether the
            // content is world-readable (DMS-DELIVERY-VIS-001).
            'delivery' => $delivery,
            // A public document's path, copied with one click from the menu (owner 2026-10-23).
            'publicUrl' => $type === 'document' && $delivery === 'public' ? $this->publicPath($id) : null,
            // A large document's Download / Öffnen go through the chunked download.
            'chunk'    => $type === 'document' ? $this->chunkedDownload($this->readableDoc($id)) : null,
            // «Bild anpassen …» (stage 5): an image of an image-type folder, with `manage`.
            'adjustUrl' => $type === 'document' ? $this->adjustUrlOf($this->readableDoc($id)) : null,
            // «Video anpassen …»: a display video, with `manage`.
            'videoUrl'  => $type === 'document' ? $this->videoUrlOf($this->readableDoc($id)) : null,
            // Current drive selection, so the inline active switch refreshes that view.
            'folder'   => $this->folderParam(),
            'doc'      => $this->docParam(),
            'base'     => $this->groupBase(),
        ]);
        $this->layoutManager->addPartials('_actions', 'Documents/DriveController', self::DMS_NS);
        return $response;
    }

    /**
     * Resolve the hub resource: `[name, isActive, isDriveRoot, effectiveDelivery]`, or
     * `[null, …]` when it does not exist or the principal may not read it (RF-4a).
     *
     * @return array{0: ?string, 1: bool, 2: bool, 3: string}
     */
    /** The `/media` PATH of a document — no host, no `?v=` cache key (owner 2026-10-23: the path is what gets pasted). */
    private function publicPath(int $id): ?string
    {
        $doc = $this->readableDoc($id);
        $url = $doc !== null ? $this->docService()->publicUrl($doc) : null;

        return $url !== null ? strtok($url, '?') : null;
    }

    private function actionsResource(string $type, int $id): array
    {
        if ($type === 'folder') {
            $folder = $this->readableFolder($id);
            if ($folder === null) {
                return [null, false, false, 'protected'];
            }
            $isRoot = $folder->getKey() === Folder::DRIVE_KEY;
            return [
                $folder->getName(),
                $folder->isActive(),
                $isRoot,
                // The root delivers nothing itself (it stores no documents) — reporting
                // its `protected` fallback there would be a claim about a thing that
                // cannot happen, so it is reported as the neutral 'none'.
                $isRoot ? 'none' : $this->docService()->effectiveFolderDeliveryMode($folder),
            ];
        }
        $doc = $this->readableDoc($id);
        return $doc !== null
            ? [$doc->getDisplayName(), $doc->isActive(), false, $this->docService()->effectiveDeliveryMode($doc)]
            : [null, false, false, 'protected'];
    }

    // ── trash (soft-delete recovery, ADR-017) ────────────────────────────────────

    /**
     * «Papierkorb»: the soft-deleted documents (domain-scoped) as a STANDARD LIST in its own
     * window (mask `dms-trash`, {@see TrashListing}, owner 2026-12-20; a popup until then) —
     * search and sort per column, 50 per page, reloaded alone in its fetch region. A row's ⋮
     * ({@see trashActionsAction}) restores or deletes for good; the POST answers with the window's
     * content in the SAME list state (`text/html`, so the window stays open) AND carries
     * pane-refresh commands in the embedded envelope, so a restored document reappears in the list
     * behind without a full reload. The current Drive selection travels in the trash URL
     * (`?folder=&doc=`, server-built on the breadcrumb pane — same mechanism as the ⋮ action hub).
     * Purge respects `retentionUntil`; restore needs the original folder to still exist.
     *
     * `#[Fetch]` (both verbs): the window is fetched and its forms post with `data-fetch-post`.
     * The row ops (restore/purge) keep their per-entity token; the `purgeAll` op («Papierkorb
     * leeren», 2026-07-16) spans n documents and carries none — requiring Fetch mode makes the
     * global AccessGuard CSRF gate the authority (DMS-SEC-001 rule, pattern {@see folderAddAction}).
     * `purgeAll` always means the WHOLE trash, never the search: its confirm step counts all
     * entries and says so, and the list comes back without a search.
     */
    #[Fetch]
    protected function trashAction(): HtmlResponse|FetchResponse
    {
        $mutated    = false;
        $definition = TrashListing::definition();
        $state      = $definition->readRequest(DI::getRequest());
        if (DI::getRequest()->isPost()) {
            $body = DI::getRequest()->getJsonBody();
            if (($body['op'] ?? '') === 'purgeAll') {
                $state = $definition->read([]); // the whole trash was meant, not a search
                // Empty the whole trash: loop the principal-scoped listDeleted() through
                // the EXISTING gated purge() (manage + retention per document, bulk rule).
                // A retention-blocked document is skipped and stays in the trash.
                $purged  = 0;
                $skipped = 0;
                foreach ($this->docService()->listDeleted() as $doc) {
                    try {
                        $this->docService()->purge((int) $doc->getId(), withBundles: false);
                        // One scan per batch, not one per document (DMS-ZIP-001).
                        $this->zipNotePurged((int) $doc->getId());
                        $purged++;
                    } catch (NotFoundException | \RuntimeException) {
                        $skipped++;
                    }
                }
                $this->zipFlushPurged();
                $this->messageService->pushFlash(
                    $purged > 0 || $skipped === 0 ? 'success' : 'error',
                    $this->bulkLabel($purged) . ' endgültig gelöscht'
                    . ($skipped > 0 ? ', ' . $skipped . ' übersprungen (Aufbewahrungsfrist)' : ''),
                );
                $mutated = $purged > 0;
            } else {
                $id = (int) ($body['id'] ?? 0);
                if (!DI::getCsrfService()->validateEntityToken(trim($body['entity_csrf'] ?? ''), 'document', $id)) {
                    return $this->fetchError('Invalid token');
                }
                try {
                    if (($body['op'] ?? '') === 'restore') {
                        $this->docService()->restore($id);
                        $this->messageService->pushFlash('success', 'Dokument wiederhergestellt');
                        $mutated = true;
                    } elseif (($body['op'] ?? '') === 'purge') {
                        $this->docService()->purge($id);
                        $this->messageService->pushFlash('success', 'Dokument endgültig gelöscht');
                        $mutated = true;
                    }
                } catch (NotFoundException | \RuntimeException $e) {
                    $this->messageService->pushFlash('error', $e->getMessage());
                }
            }
        }

        // The list's own address (DMS-FORM-ACTIONS-001): every link and form carries the Drive
        // selection beside the list state, whichever URL this request came through.
        $trashUrl = $this->groupBase() . '/drive/trash';
        $keep     = $this->trashKeep();
        $rows     = $this->trashRows();
        $found    = TrashListing::apply($rows, $state);
        $paging   = $state->paging(count($found));
        $vm       = [
            'definition' => $definition,
            'state'      => $state,
            'paging'     => $paging,
            'total'      => count($rows),
            'trashUrl'   => $trashUrl,
            'keep'       => $keep,
        ];

        // «Papierkorb leeren …» opens a confirm step first (GET only — the POST of that step
        // carries `op=purgeAll` and lands in the branch above). An empty trash has nothing
        // to confirm: the list again.
        if (!DI::getRequest()->isPost() && DI::getRequest()->getGetParameter('confirm') === 'purge-all' && $rows !== []) {
            $response = $this->html($vm);
            $this->layoutManager->addPartials('_trashConfirmPurge', 'Documents/DriveController', self::DMS_NS);
            return $response;
        }

        $response = $this->html($vm + [
            'items' => array_map(
                fn(array $row): array => $row + ['size' => $this->humanSize($row['bytes'])],
                array_slice($found, $paging->offset(), $paging->pageSize),
            ),
            'actionsUrl' => $this->groupBase() . '/drive/trash-actions',
        ]);
        $this->layoutManager->addPartials('_trash', 'Documents/DriveController', self::DMS_NS);

        if ($mutated) {
            // Refresh the Drive panes behind the open window (a restore puts the document
            // back into the list). Selection comes from the trash URL's query params.
            $vm = $this->buildViewModel($this->folderParam(), $this->docParam());
            foreach (['_tree' => '.dms-drive__tree', '_breadcrumb' => '.dms-drive__breadcrumb',
                      '_list' => '.dms-drive__list', '_preview' => '.dms-drive__preview'] as $partial => $target) {
                $response->addCommand('replace-html', ['target' => $target, 'html' => $this->renderPane($partial, $vm)]);
            }
        }

        return $response;
    }

    /**
     * The ⋮ of one trash row (GET, `?id=` beside the list state): «Wiederherstellen» and
     * «Endgültig löschen», each a small form that posts to {@see trashAction} with the document's
     * own token. Only a document the trash lists for this principal gets a menu (RF-4a).
     */
    #[Fetch]
    protected function trashActionsAction(): HtmlResponse|FetchResponse
    {
        $id  = (int) DI::getRequest()->getGetParameter('id');
        $doc = null;
        foreach ($this->docService()->listDeleted() as $candidate) {
            if ((int) $candidate->getId() === $id) {
                $doc = $candidate;
                break;
            }
        }
        if ($doc === null) {
            return $this->fetchError('Dokument nicht gefunden');
        }
        $state    = TrashListing::definition()->readRequest(DI::getRequest());
        $query    = trim(http_build_query($this->trashKeep()) . '&' . $state->query(['page' => $state->page]), '&');
        $response = $this->html([
            'id'         => $id,
            'name'       => $doc->getDisplayName(),
            'entityCsrf' => DI::getCsrfService()->generateEntityToken('document', $id),
            'postUrl'    => $this->groupBase() . '/drive/trash' . ($query !== '' ? '?' . $query : ''),
        ]);
        $this->layoutManager->addPartials('_trashActions', 'Documents/DriveController', self::DMS_NS);

        return $response;
    }

    /**
     * The Drive selection the trash carries along, so its answers refresh that view.
     *
     * @return array<string, int>
     */
    private function trashKeep(): array
    {
        return array_filter([
            'folder' => (int) DI::getRequest()->getGetParameter('folder'),
            'doc'    => (int) DI::getRequest()->getGetParameter('doc'),
        ], static fn(int $id): bool => $id > 0);
    }

    /**
     * Soft-deleted documents as flat rows for {@see TrashListing}. Scoping happens in the domain
     * ({@see DocumentService::listDeleted} — only what the principal may manage). The folder is
     * named by its path below the drive root, and only when the principal may read it: a name that
     * is not shown cannot be searched for either.
     *
     * @return list<array{id:int, name:string, folder:string, deletedAt:?\DateTimeImmutable, bytes:int}>
     */
    private function trashRows(): array
    {
        $index = [];
        foreach ($this->folderRepo()->findAll() as $folder) {
            $index[(int) $folder->getId()] = $folder;
        }
        $authz = Authz::create();
        $paths = [];
        $path  = static function (int $id) use ($index, $authz, &$paths): string {
            if (isset($paths[$id])) {
                return $paths[$id];
            }
            $names = [];
            // Upwards as far as the principal may read; the drive root itself (no parent) is not
            // named — every path would start with it.
            for ($cur = $id, $guard = 50; $guard-- > 0; $cur = (int) $index[$cur]->getParentId()) {
                if (!isset($index[$cur]) || $index[$cur]->getParentId() === null || !$authz->allows('folder', $cur, 'read')) {
                    break;
                }
                array_unshift($names, $index[$cur]->getName());
            }

            return $paths[$id] = $names !== [] ? implode(' › ', $names) : TrashListing::NO_FOLDER;
        };

        $zone = new \DateTimeZone(date_default_timezone_get());
        $rows = [];
        foreach ($this->docService()->listDeleted() as $doc) {
            $deleted = $doc->getDeletedAt() !== null ? date_create_immutable($doc->getDeletedAt()) : false;
            $rows[]  = [
                'id'        => (int) $doc->getId(),
                'name'      => $doc->getDisplayName(),
                'folder'    => $path((int) $doc->getFolderId()),
                'deletedAt' => $deleted !== false ? $deleted->setTimezone($zone) : null, // stored in UTC
                'bytes'     => $doc->getSizeBytes(),
            ];
        }
        return $rows;
    }

    // ── access control (ADR-017 ACL) ─────────────────────────────────────────────
    // The panel lives INSIDE the combined edit modal ({@see combinedEdit} — `_edit`
    // partial); grant/revoke posts carry `op=` back to the edit source URL.

    /** Apply a grant/revoke from the panel form; validates the subject and pushes a flash. */
    private function applyAclOp(string $type, int $id, array $body): void
    {
        $subjectType = ($body['subject_type'] ?? '') === 'user' ? 'user' : 'role';
        $subject     = trim($body['subject'] ?? '');

        if (($body['op'] ?? '') === 'revoke') {
            $this->docService()->revoke($type, $id, $subjectType, $subject);
            $this->messageService->pushFlash('success', 'Regel entfernt');
            return;
        }

        // grant
        if ($subjectType === 'role' && !in_array($subject, [AuthRole::MEMBER, AuthRole::VISITOR], true)) {
            $this->messageService->pushFlash('error', 'Unbekannte Rolle (erlaubt: member, visitor).');
            return;
        }
        if ($subjectType === 'user' && (!ctype_digit($subject) || (int) $subject <= 0)) {
            $this->messageService->pushFlash('error', 'Benutzer-ID muss eine positive Zahl sein.');
            return;
        }
        try {
            $this->docService()->grant(
                $type, $id, $subjectType, $subject,
                (string) ($body['rights'] ?? ''),
                DI::getAuthService()->getCurrentUser()?->getId(),
            );
            $this->messageService->pushFlash('success', 'Regel gespeichert');
        } catch (\InvalidArgumentException $e) {
            $this->messageService->pushFlash('error', $e->getMessage());
        }
    }

    /**
     * Direct ACEs on a resource as flat rows for the panel.
     *
     * @return list<array{subjectType:string, subjectId:string, rights:string}>
     */
    private function aceRows(string $type, int $id): array
    {
        $rows = [];
        foreach ($this->docService()->acesFor($type, $id) as $ace) {
            $rows[] = [
                'subjectType' => $ace->getSubjectType(),
                'subjectId'   => $ace->getSubjectId(),
                'rights'      => $ace->getRights(),
            ];
        }
        return $rows;
    }

    private ?TreeService $folderTreeSvc = null;

    private function folderTree(): TreeService
    {
        // One tree, no scope partitions (ADR-020) — the roots ARE the partitions.
        return $this->folderTreeSvc ??= new TreeService(fn(Folder $f) => null);
    }

    private function folderParam(): ?int
    {
        $id = (int) DI::getRequest()->getGetParameter('folder') ?: null;
        // On a rooted mount, "no folder" means the mount root (its documents show on entry),
        // never the true tree top — this mount does not present the top. Null in the full view.
        return $id ?? $this->mountRoot();
    }

    /**
     * The folders the upload / move dialogs offer as a target, as the tree picker's nodes
     * (`partials/folderField`): tree order, a parent before its children — only the folders the
     * principal may `read` (RF-4a; write is enforced in the domain on use).
     * When `$excludeId` is given, that folder AND its whole subtree are skipped (so a
     * folder can never be moved into itself or a descendant).
     *
     * @return list<array{id:int, parent:?int, name:string}>
     */
    private function folderOptions(?int $excludeId = null): array
    {
        $folders = $this->folderRepo()->findAll();
        $tree    = $this->folderTree();
        $authz   = Authz::create();

        $options = [];
        $walk = function (?int $parentId, ?int $parentNode) use (&$walk, $folders, $tree, &$options, $excludeId, $authz): void {
            foreach ($tree->children($folders, $parentId, null) as $folder) {
                $fid = (int) $folder->getId();
                if ($excludeId !== null && $fid === $excludeId) {
                    continue; // skip the folder itself and — by not recursing — its subtree
                }
                if (!$authz->allows('folder', $fid, 'read')) {
                    continue; // unreadable subtree is not offered (children inherit the miss)
                }
                $options[] = ['id' => $fid, 'parent' => $parentNode, 'name' => $folder->getName()];
                $walk($fid, $fid);
            }
        };

        // Rooted mount (option A): offer only the mount root + its subtree, so upload/move
        // targets stay inside the presented partition. Full view: the readable partitions
        // (the drive root itself is never a target — it stores no documents, ADR-021; the
        // walk starts at its children so an unreadable root does not hide granted subtrees).
        $mountRootId = $this->mountRoot();
        if ($mountRootId !== null) {
            $root = $this->folderRepo()->find($mountRootId);
            if ($root !== null && $mountRootId !== $excludeId && $authz->allows('folder', $mountRootId, 'read')) {
                $options[] = ['id' => $mountRootId, 'parent' => null, 'name' => $root->getName()];
                $walk($mountRootId, $mountRootId);
            }
        } else {
            $drive = $this->folderRepo()->findDriveRoot();
            $walk($drive?->getId(), null); // the top level: no node above it
        }
        return $options;
    }

    private function docParam(): ?int
    {
        return (int) DI::getRequest()->getGetParameter('doc') ?: null;
    }

    /** Renders one Drive pane partial to a string for a `replace-html` command. */
    private function renderPane(string $partial, array $vm): string
    {
        return (new TemplateRenderer(self::DMS_NS))
            ->partial('Documents/DriveController/' . $partial, $vm);
    }

    /**
     * Builds the full Drive view model (folder tree + counts + active path/breadcrumb,
     * the selected folder's file rows, and the selected document's preview). Shared by
     * the full-page {@see listAction} and the in-place {@see paneAction}.
     *
     * Scope = tree + ACL (ADR-020 (b)): the tree contains only folders the principal may
     * `read` — plus unreadable ANCESTORS of readable folders (path nodes, so a grant deep
     * in a partition stays reachable; their counts are masked and their content is never
     * listed). The requested selection is denied when unreadable (RF-4a): files/preview
     * stay empty — the filter above is presentation, THIS is the gate for pane content.
     *
     * @return array<string, mixed>
     */
    private function buildViewModel(?int $selectedFolderId, ?int $selectedDoc): array
    {
        $svc     = DocumentService::create();
        $folders = $this->folderRepo()->findAll();
        $authz   = Authz::create();
        $mountRootId = $this->mountRoot(); // presentation scope (option A); null = full view

        $readable = [];
        foreach ($folders as $f) {
            if ($f->getId() !== null) {
                $readable[$f->getId()] = $authz->allows('folder', (int) $f->getId(), 'read');
            }
        }

        // Live document counts per folder id (only for readable folders — masked otherwise).
        $countByFolder = [];
        foreach ($svc->listAll() as $doc) {
            $key = $doc->getFolderId() ?? 0;
            if ($readable[$key] ?? false) {
                $countByFolder[$key] = ($countByFolder[$key] ?? 0) + 1;
            }
        }

        // The id chain from the selected folder up to the root drives the active path
        // (so ancestor folders render open + highlighted) and the breadcrumb.
        $index = [];
        foreach ($folders as $f) {
            if ($f->getId() !== null) {
                $index[$f->getId()] = $f;
            }
        }

        // The breadcrumb HOME is always a single anchor (ADR-021 — one root, never two):
        // the mount root on a rooted mount, else the drive root itself. The crumb walk
        // stops there, so the home label never repeats as a crumb ("drive › Drive › …").
        $driveRootId      = $this->folderRepo()->findDriveRoot()?->getId();
        $breadcrumbRootId = $mountRootId ?? $driveRootId;

        $activePath = [];
        $crumbs     = [];
        $cur        = $selectedFolderId;
        $guard      = 50;
        while ($cur !== null && isset($index[$cur]) && $guard-- > 0) {
            $activePath[$cur] = true;
            if ($cur === $breadcrumbRootId) {
                break; // the breadcrumb home, not a crumb — never climb above it
            }
            array_unshift($crumbs, ['id' => $cur, 'name' => $index[$cur]->getName()]);
            $cur = $index[$cur]->getParentId();
        }

        // The tree top: the full readable forest, or — on a rooted mount (option A) — the
        // single mount-root subtree, so the Drive presents one partition as its top.
        $roots = $this->folderNodes($folders, $readable, $mountRootId, $selectedFolderId, $countByFolder, $activePath);

        // Documents of the selected folder → list view-model. Content only for a
        // READABLE selection (deny-by-default; a probe of an unreadable id gets nothing).
        $files   = [];
        $preview = null;
        $waiting = [];
        $showBar = $this->recomputesWaitingImages();
        if ($selectedFolderId !== null && ($readable[$selectedFolderId] ?? false)) {
            foreach ($svc->listByFolder($selectedFolderId) as $doc) {
                $files[] = $this->fileVm($doc, $svc, $selectedDoc);
                if ($selectedDoc !== null && (int) $doc->getId() === $selectedDoc) {
                    $preview = $this->previewVm($doc, $svc);
                }
                // «Typ passt nicht zum Ordner» / «Fassungen fehlen»: the bar «Neu rechnen» (stage 5).
                if ($showBar && $svc->waitsForImages($doc)) {
                    $waiting[] = (int) $doc->getId();
                }
            }
        }

        return [
            'roots'            => $roots,
            'rootCount'        => 0, // the drive root stores no documents (ADR-021)
            'rootActive'       => $selectedFolderId !== null && $selectedFolderId === $breadcrumbRootId,
            'rootLabel'        => ($breadcrumbRootId !== null && isset($index[$breadcrumbRootId])) ? $index[$breadcrumbRootId]->getName() : 'drive',
            'rootFolderId'     => $breadcrumbRootId,
            'crumbs'           => $crumbs,
            'selectedFolderId' => $selectedFolderId,
            'selectedDoc'      => $selectedDoc,
            'files'            => $files,
            'preview'          => $preview,
            'recompute'        => $this->recomputeCommand($waiting, $selectedFolderId, $selectedDoc),
            'base'             => $this->groupBase(),
            'tplNs'            => self::DMS_NS,
        ];
    }

    /**
     * The folder tree as nested nodes (`id, name, count, active, onPath, inactive, children`):
     * the whole tree from the top when `$topId` is null, else the ONE subtree of `$topId` as the
     * single top node. A folder that is not readable and has no readable descendant is left out
     * (RF-4); an unreadable ANCESTOR of a readable one stays as a path node with a masked count.
     * Shared by the Drive ({@see buildViewModel}) and the media picker ({@see MediaPickerTrait}).
     *
     * @param list<Folder>     $folders
     * @param array<int, bool> $readable       folder id → the principal may `read` it
     * @param array<int, int>  $countByFolder  folder id → live documents (readable folders only)
     * @param array<int, true> $activePath     the selected folder and its ancestors
     * @return list<array<string, mixed>>
     */
    private function folderNodes(array $folders, array $readable, ?int $topId, ?int $selectedFolderId, array $countByFolder, array $activePath): array
    {
        $tree = $this->folderTree();

        // Build one folder node (recursing into children), or null when it is invisible
        // (not readable and no readable descendant — RF-4). Split out from $build so a
        // rooted mount can build its single top node (the mount root) the same way.
        $makeNode = function (Folder $folder) use (&$build, $countByFolder, $activePath, $selectedFolderId, $readable): ?array {
            $id       = (int) $folder->getId();
            $children = $build($id);
            $isRead   = $readable[$id] ?? false;
            if (!$isRead && $children === []) {
                return null; // invisible: not readable and no readable descendant (RF-4)
            }
            return [
                'id'       => $id,
                'name'     => $folder->getName(),
                'count'    => $isRead ? ($countByFolder[$id] ?? 0) : 0,
                'active'   => $id === $selectedFolderId,
                'onPath'   => isset($activePath[$id]),
                'inactive' => !$folder->isActive(),
                'children' => $children,
            ];
        };
        $build = function (?int $parentId) use (&$makeNode, $folders, $tree): array {
            $nodes = [];
            foreach ($tree->children($folders, $parentId, null) as $folder) {
                $node = $makeNode($folder);
                if ($node !== null) {
                    $nodes[] = $node;
                }
            }
            return $nodes;
        };

        if ($topId === null) {
            return $build(null);
        }
        foreach ($folders as $folder) {
            if ((int) $folder->getId() === $topId) {
                $node = $makeNode($folder);
                return $node !== null ? [$node] : [];
            }
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function fileVm(Document $doc, DocumentService $svc, ?int $selectedDoc): array
    {
        $kind     = $doc->getKind();
        [$thumb, $icon] = self::KIND_UI[$kind] ?? ['text', 'i-text'];
        $id       = (int) $doc->getId();
        // Variant-presence, not kind: a video with a browser-extracted poster now has an `s`
        // variant → it shows a thumbnail; a video without one stays on its icon (P4).
        $hasThumb = array_key_exists('s', $doc->getVariants());

        return [
            'id'           => $id,
            'displayName'  => $doc->getDisplayName(),
            'ext'          => strtoupper($doc->getExt()),
            'size'         => $this->humanSize($doc->getSizeBytes()),
            'thumbClass'   => $thumb,
            'icon'         => $icon,
            'thumbUrl'     => $hasThumb ? $this->groupBase() . '/document/preview?id=' . $id . '&variant=s' : null,
            'deliveryMode' => $svc->effectiveDeliveryMode($doc),
            'active'       => $doc->isActive(),
            'dimensions'   => ($doc->getWidth() && $doc->getHeight()) ? $doc->getWidth() . '×' . $doc->getHeight() : null,
            // A public image whose format has no public copy: `/media` withholds its original
            // (ADR-016 addendum 2026-12-26). The row checks the format only and makes no copy.
            'publicHint'   => $svc->publicOriginalWithheld($doc, build: false) ? self::PUBLIC_WITHHELD_HINT : null,
            // The marks of a picture or a display video: derived from the record and what the folder
            // takes now, never stored; empty for every other file.
            'marks'        => array_values($svc->imageMarks($doc) + $svc->videoMarks($doc) + $svc->passMarks($doc)),
            'isActive'     => $id === $selectedDoc,
            'sortToken'    => DI::getCsrfService()->generateEntityToken('document', $id), // drag & drop → sortAction
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function previewVm(Document $doc, DocumentService $svc): array
    {
        $kind     = $doc->getKind();
        [, $icon] = self::KIND_UI[$kind] ?? ['text', 'i-text'];
        $id       = (int) $doc->getId();
        // Show the largest available derivative regardless of kind — a video with a poster
        // has usable variants too (P4); no variant → the icon fallback stays.
        $variant  = null;
        foreach (['xl', 'l', 'm', 's'] as $v) {
            if (array_key_exists($v, $doc->getVariants())) { $variant = $v; break; }
        }
        $imageUrl = $variant !== null
            ? $this->groupBase() . '/document/preview?id=' . $id . '&variant=' . $variant
            : null;
        // The image type the document's variants follow: only for a picture the type computes
        // (a GIF, an SVG, «Original ausliefern» in such a folder have none, kept stock has other sizes).
        $profile = !$doc->isKept() && $kind === DocumentKind::Image->value && !$doc->showOriginal() && \Z77\Module\Dms\Images\ImageTypeRenderer::isEligibleMime($doc->getMimeType())
            ? \Z77\Module\Dms\Services\SaveService::create()->folderRules()->of($doc->getFolderId())->imageProfileFor($doc)
            : null;
        $type    = $profile !== null && $profile->isImageType() ? $profile : null;

        return [
            'id'           => $id,
            'displayName'  => $doc->getDisplayName(),
            'icon'         => $icon,
            'imageUrl'     => $imageUrl,
            'kind'         => $kind,
            'ext'          => strtoupper($doc->getExt()),
            'size'         => $this->humanSize($doc->getSizeBytes()),
            'dimensions'   => ($doc->getWidth() && $doc->getHeight()) ? $doc->getWidth() . ' × ' . $doc->getHeight() . ' px' : null,
            'deliveryMode' => $svc->effectiveDeliveryMode($doc),
            'active'       => $doc->isActive(),
            // The preview also names a file the stripper judged malformed (it makes the public
            // copy when missing, as the first public hit would).
            'publicHint'   => $svc->publicOriginalWithheld($doc) ? self::PUBLIC_WITHHELD_HINT : null,
            'marks'        => array_values($svc->imageMarks($doc) + $svc->videoMarks($doc) + $svc->passMarks($doc)),
            // The image type and what was computed («Bildtyp» · «Fassungen»); a display video: videoDetails().
            'imageType'    => $type !== null ? $this->imageTypeLine($type) : null,
            'imageOutput'  => $type !== null ? $this->imageOutputLine($doc, $type) : null,
            'adjustUrl'    => $this->adjustUrlOf($doc),
            'videoUrl'     => $this->videoUrlOf($doc),
            'previewUrl'   => $this->groupBase() . '/document/preview?id=' . $id,
            'downloadUrl'  => $this->groupBase() . '/document/download?id=' . $id,
            'chunk'        => $this->chunkedDownload($doc),
        ] + $this->videoDetails($doc);
    }

    /** The «Bild anpassen …» dialog of a document, or null where it is not offered. */
    private function adjustUrlOf(?Document $doc): ?string
    {
        return $doc !== null && \Z77\Module\Dms\Services\ImageAdjustService::create()->offers($doc)
            ? $this->groupBase() . '/drive/adjust?ids=' . (int) $doc->getId()
            : null;
    }

    /**
     * How a LARGE document comes down (DMS-CHUNK-DL-001): null below
     * `dmsConfig['chunkedDownloadFrom']` — the plain links stay, exactly as before. From that
     * size on, the host's body cap (cyon: 500 MB) would refuse the one-answer download, so
     * the links carry the chunked download's data: the download URL (the same domain-gated
     * endpoint — every piece is one explicit Range on it), the name and the piece size.
     * `open`: «Öffnen» uses it too — except for video/audio, whose player asks ranges itself
     * (every range answer is capped at `FileResponse::RANGE_MAX_BYTES`, 256 MiB).
     *
     * @return array{url: string, name: string, bytes: int, open: bool}|null
     */
    private function chunkedDownload(?Document $doc): ?array
    {
        if ($doc === null) {
            return null;
        }
        $config = DI::getConfigManager()->getArrayConfig('App/Config/dmsConfig', self::DMS_NS);
        $from   = (int) $config->get('chunkedDownloadFrom', 256 * 1024 * 1024);
        if ($from <= 0 || $doc->getSizeBytes() < $from) {
            return null;
        }
        $kind = DocumentKind::tryFrom($doc->getKind());

        return [
            'url'   => $this->groupBase() . '/document/download?id=' . (int) $doc->getId(),
            'name'  => $doc->getOriginalName(),
            'bytes' => max(1024 * 1024, (int) $config->get('downloadChunkBytes', 32 * 1024 * 1024)),
            'open'  => $kind !== DocumentKind::Video && $kind !== DocumentKind::Audio,
            // «Öffnen» of a large video / audio = the player dialog (a new tab asks no Range → 413).
            'play'  => $kind === DocumentKind::Video || $kind === DocumentKind::Audio
                ? $this->groupBase() . '/drive/player?id=' . (int) $doc->getId()
                : null,
        ];
    }

    /**
     * Player dialog for a large video / audio (GET, DMS-CHUNK-DL-001): the browser's player
     * fetches the gated preview URL in ranges, each capped by `FileResponse::RANGE_MAX_BYTES`.
     * Read gate as for the preview itself; any other kind or no access → «nicht gefunden».
     */
    protected function playerAction(): HtmlResponse
    {
        $id   = (int) DI::getRequest()->getGetParameter('id');
        $doc  = $this->readableDoc($id);
        $kind = $doc !== null ? DocumentKind::tryFrom($doc->getKind()) : null;

        $response = $this->html([
            'player' => $kind === DocumentKind::Video || $kind === DocumentKind::Audio
                ? [
                    'name'     => $doc->getDisplayName(),
                    'src'      => $this->groupBase() . '/document/preview?id=' . $id,
                    'kind'     => $kind->value,
                    // A format no browser plays (WMV, AVI, …) gets the hint and the download
                    // instead of a player stuck at 0:00 (owner 2026-10-31).
                    'playable' => in_array($doc->getExt(), self::BROWSER_PLAYABLE, true),
                    'chunk'    => $this->chunkedDownload($doc),
                ]
                : null,
        ]);
        $this->layoutManager->addPartials('_player', 'Documents/DriveController', self::DMS_NS);
        return $response;
    }

    private function humanSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $n = (float) $bytes;
        while ($n >= 1024 && $i < count($units) - 1) { $n /= 1024; $i++; }
        return ($i === 0 ? (string) $bytes : number_format($n, 1)) . ' ' . $units[$i];
    }
}

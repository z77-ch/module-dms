<?php
namespace Z77\Module\Dms\Ui;

use Z77\Core\DI,
    Z77\Core\Http\RequestMode,
    Z77\Core\Http\Response\FetchResponse,
    Z77\Core\Http\Response\HtmlResponse,
    Z77\Core\Http\Response\RedirectResponse,
    Z77\Core\Http\WindowOrigin,
    Z77\Core\Services\TemplateRenderer,
    Z77\Shared\Attributes\Csrf,
    Z77\Shared\Attributes\Fetch,
    Z77\Shared\Attributes\HttpMethod,
    Z77\Shared\Listing\Column,
    Z77\Shared\Listing\ListDefinition,
    Z77\Shared\Listing\ListState,
    Z77\Shared\Listing\Parsers,
    Z77\Shared\Upload\ImageHint,
    Z77\Shared\Upload\UploadPolicy,
    Z77\Module\Dms\Content\AreaPlace,
    Z77\Module\Dms\Entities\Document,
    Z77\Module\Dms\Entities\Folder,
    Z77\Module\Dms\Services\Authz,
    Z77\Module\Dms\Services\ImageAdjustService,
    Z77\Module\Dms\Services\UploadService,
    Z77\Module\Dms\Types\FolderRules,
    Z77\Module\Dms\Types\FolderTypeList
;

/**
 * The media picker (bauplan `media-picker-bauplan.md` P1, decisions 2–4): the window behind a
 * media field's «Auswählen …» ({@see MediaField}, `partials/mediaField`). Mounted NEXT TO
 * {@see DriveControllerTrait} in the same host controller (it uses the Drive's readable-folder,
 * tree and upload helpers) — the backend's `Documents/DriveController`, so the actions live at
 * `/backend/documents/drive/pick` and `/pick-upload`.
 *
 *   - GET  `pick` — the window (fetched; mask `dms-pick`, entity `media-field:<target>`), else a
 *          page: the folder tree below `root`, the shown folder's grid (`accept`), the upload
 *          into the shown folder. Parameters: `target` (the field's DOM id), `root` (a folder id
 *          or a partition key / slug — FIND-only), `accept` (`image` | `video` | ''), `public` (1 = only
 *          documents delivered openly may be chosen), `folder` (the shown folder), `f_name` (a
 *          part of the file name — the SHOWN folder only) and `page` (owner 2026-12-20);
 *   - POST `pick` `doc=<id>` — the choice, judged again (readable, `accept`, inside `root`,
 *          `public`). Fetched: `close-modal` (this window) and the commands that fill the field
 *          `#<target>` in the ORIGIN the picker was opened from (ADR-047 part 2);
 *   - POST `pick-upload` — one file of the upload component, through the USER path
 *          ({@see UploadService::save()}: session `write`, sniffed allowlist, `createdBy`), never
 *          `saveGenerated`. With `public=1` only into a folder that delivers publicly — a pick
 *          never switches a folder public (decision 4).
 *
 * The upload is equipped like the Drive's (owner 2026-12-28, DMS-IMAGE-OUT-001): when the shown
 * folder resolves to an image type, the line «Bildtyp: …», the component's `ImageHint` (it warns of
 * a smaller picture and refuses a transparent one into a JPG type before sending) and the switch
 * «Bilder einzeln anpassen» (`partials/uploadImageType`, shared with the Drive) — the switch goes to
 * `SaveRequest::adjustEach` through the same `storeUpload()`, and its `dms-adjust` commands open
 * «Bild anpassen» ({@see ImageAdjustTrait}) over this window for the run's pictures; each
 * «Übernehmen» reloads this grid, and the last one closes only the dialog, so the person chooses
 * the picture here. «Originalbild unverändert ausliefern» is not offered in the picker at all.
 *
 * With `slot` (a folder id the host names) or `area` / `area_slot` (page and slot of a content area, which
 * the server turns into its folder on every request) the window is another one, bound to that folder and
 * its list of types: {@see MediaSlotTrait}. `root` and `folder` are then not read, `accept` narrows the
 * folder. Without it everything here is as described above. Films for its folder: {@see MediaVideoTrait}.
 *
 * Every read is gated in the domain as everywhere in the Drive (RF-4a): a folder or document the
 * session may not `read` is not listed, and a crafted id gets «nicht gefunden». The `root` is
 * PRESENTATION (like the Drive's `mountRoot`), applied again on the choice and the upload so the
 * picker answers only for what it shows — the protection is the ACL, and the host's save judges
 * the stored id again.
 */
trait MediaPickerTrait
{
    use MediaSlotTrait;
    use MediaVideoTrait;

    /** Tiles per page of the picker's grid — a list's page (owner 2026-12-20). */
    private const PICK_LIMIT = 50;

    /**
     * The picker window, and (POST) the choice.
     */
    #[Csrf]
    protected function pickAction(): HtmlResponse|FetchResponse|RedirectResponse
    {
        $request = DI::getRequest();
        $fetch   = $request->getMode() === RequestMode::Fetch;
        $origin  = WindowOrigin::of($request);
        $state   = $this->pickState();
        if ($state === null) {
            return $this->pickRefuse($fetch, 'Unbekannte Auswahl (accept).', null);
        }
        $rootId = $this->pickRootId($state['root']);
        if ($rootId === false) {
            return $this->pickRefuse($fetch, 'Ablageort nicht gefunden.', null);
        }
        $pickUrl = $this->pickUrl();
        $keep    = $this->pickKeep($state, $origin);
        if ($state['slot'] !== null && !$request->isPost()) {
            return $this->pickSlotWindow($state, $fetch, $origin, $keep);
        }

        if ($request->isPost()) {
            return $this->pickChoose($fetch, $state, $rootId, $origin, $pickUrl, $keep);
        }

        $vm       = $this->pickVm($state, $rootId, $fetch, $pickUrl, $keep);
        $response = $this->html($vm + ['origin' => $origin, 'activeSection' => 'backend-main']);
        $this->layoutManager->removeSection('main');
        $this->layoutManager->addPartials('_pick', 'Documents/DriveController', MediaField::NS);
        // «Bilder einzeln anpassen»: the upload's `dms-adjust` commands are collected by the
        // «Bild anpassen» script — loaded with the window, so it stands when the run ends.
        if ($vm['imageType'] !== null) {
            $response->addCommand('load-script', ['src' => $this->layoutManager->resolveJsPath('documents/image-adjust', MediaField::NS)]);
        }
        // The window's content arrived after the page's own bind ran: bind its upload (UPLOAD-001).
        $response->addCommand('bind-upload', ['selector' => '#' . $this->pickDomId($state['target'])]);

        return $response;
    }

    /**
     * One file of the picker's upload (THE upload component, one request per file). Same per-file
     * envelope as the Drive's {@see DriveControllerTrait::uploadAction()} — through the same
     * {@see DriveControllerTrait::storeUpload()}, i.e. {@see UploadService::save()} with the
     * session's backend user as `createdBy` (null for another realm) — and on success the grid of
     * the folder without a search, on the page that holds the new document, the document marked
     * (the component runs it once, after the last file). With «Bilder einzeln anpassen» on, in an
     * image-type folder, also the `dms-adjust` command whose dialog refreshes this grid
     * ({@see DriveControllerTrait::withAdjustCommand()}). A picture that is already in the folder of a
     * slot is chosen instead of stored again ({@see MediaSlotTrait::pickExisting()}).
     */
    #[Fetch, HttpMethod('POST')]
    protected function pickUploadAction(): FetchResponse
    {
        $request = DI::getRequest();
        $files   = $request->getUploadedFiles('files');
        if ($files === []) {
            return $this->fetchError('Keine Datei empfangen.');
        }
        $file    = $files[0]; // per-file endpoint: exactly one file per request
        $refuse  = fn(string $message): FetchResponse
            => $this->fetch()->setStatus('error')->setData(['name' => $file->originalName, 'message' => $message]);

        $state = $this->pickState();
        if ($state === null) {
            return $refuse('Unbekannte Auswahl (accept).');
        }
        $rootId   = $this->pickRootId($state['root']);
        if ($state['slot'] !== null) {
            $folder = $this->pickSlotFolder($state); // the slot is the target, whatever else the request names
            if (is_string($folder)) {
                return $refuse($folder);
            }
        } else {
            $folder = $this->readableFolder((int) $request->getPostParameter('folder_id'));
            if ($rootId === false || $folder === null || !$this->pickWithin((int) $folder->getId(), $rootId)) {
                return $refuse('Zielordner nicht gefunden.');
            }
        }
        $why = $this->pickUploadRefusal($folder, $state['public']);
        if ($why !== null) {
            return $refuse($why);
        }
        $message = $this->pickUploadPolicy($state['accept'])->check($file);
        if ($message !== null) {
            return $refuse($message);
        }
        $folder = $this->pickMakeFolder($state, $folder);
        if (is_string($folder)) {
            return $refuse($folder);
        }
        $folderId = (int) $folder->getId();

        // «Bilder einzeln anpassen»: as in the Drive — the save path decides whether it applies.
        $adjustEach = (bool) $request->getPostParameter('adjust_each');
        /** The grid on the page that holds document $id, that one marked. */
        $shown = function (int $id) use ($state, $folder): FetchResponse {
            $keep = $this->pickKeep($state, WindowOrigin::of(DI::getRequest()));
            $grid = (new TemplateRenderer(MediaField::NS))->partial(
                'Documents/DriveController/_pickGrid',
                $this->pickGrid($state, $folder, $keep, null, $id),
            );
            $scope = '#' . $this->pickDomId($state['target']);

            return $this->fetch()
                ->addCommand('replace-html', ['target' => $scope . ' [data-dms-pick-grid]', 'html' => $grid])
                ->addCommand('scroll-to', ['target' => $scope . ' [data-dms-pick-fresh]']);
        };

        return $this->storeUpload(
            $file,
            $folderId,
            false,
            function (Document $doc) use ($state, $shown): FetchResponse {
                $response = $shown((int) $doc->getId());

                return $this->withAdjustCommand(
                    $state['slot'] !== null ? $this->withFreshCommand($response, $state['target'], $doc) : $response,
                    $doc,
                    $this->pickRegion($state['target']),
                );
            },
            null,
            $adjustEach,
            $state['slot'] !== null ? fn (int $id): FetchResponse|string|null => $this->pickExisting($id, $state, $adjustEach, $shown) : null,
        );
    }

    // ── the choice ──────────────────────────────────────────────────────────────

    /**
     * @param array{target: string, root: string, accept: string, public: bool, slot: ?int, label: string, value: ?int} $state
     * @param array<string, string> $keep
     * @param int|null $id the document; null = the one the request names
     */
    private function pickChoose(bool $fetch, array $state, ?int $rootId, string $origin, string $pickUrl, array $keep, ?int $id = null): FetchResponse|RedirectResponse
    {
        $request = DI::getRequest();
        $id    ??= (int) $request->getPostParameter('doc');
        $doc     = $this->readableDoc($id);
        $back    = MediaField::url($pickUrl, $keep + ['folder' => (int) $request->getPostParameter('folder')]);

        if ($doc === null || !MediaField::accepts($state['accept'], $doc->getKind()) || !$this->pickWithin($doc->getFolderId(), $rootId)) {
            return $this->pickRefuse($fetch, 'Dieses Dokument gibt es hier nicht (mehr). Bitte neu wählen.', $back);
        }
        if ($state['slot'] !== null) {
            $why = is_string($slot = $this->pickSlotFolder($state)) ? $slot : MediaField::refusal($id, ['slot' => $state['slot'], 'accept' => $state['accept'], 'public' => $state['public']]);
            if ($why !== null) {
                return $this->pickRefuse($fetch, $why, $back);
            }
        } elseif ($state['public'] && ($why = MediaField::publicRefusal($doc, $this->docService())) !== null) {
            return $this->pickRefuse($fetch, $why . '. Hier sind nur öffentlich ausgelieferte Dokumente wählbar.', $back);
        }
        if ($state['slot'] !== null && $doc->isKept()) {
            $doc = $this->pickKept($doc, $state['slot']);
            if (is_string($doc)) {
                return $this->pickRefuse($fetch, $doc, $back);
            }
            // Computed just now: «Bild anpassen» first, as for a copy; its «Übernehmen» sends this choice again.
            if (!$doc->isKept() && $fetch && $state['target'] !== '' && ImageAdjustService::create()->offers($doc)) {
                return $this->pickAdjustFirst($doc, $state['target'], true);
            }
        }
        if (!$fetch) {
            // Without the script the form behind cannot be filled from here: the number is shown.
            $this->messageService->pushFlashAfterRedirect('success', '«' . $doc->getDisplayName() . '» hat die Nummer ' . $id . '.');

            return $this->redirect($back, 303);
        }
        if ($state['target'] === '') {
            return $this->fetchError('Kein Feld zum Füllen: Die Auswahl wurde ohne Feld geöffnet.');
        }

        // This window closes first (its context), then the field in the ORIGIN takes the value —
        // `set-value` fires `change`, so the host's form sees the choice as an input —, its
        // thumbnail (the field's own partial), and the focus goes back to «Auswählen …».
        $field = '#' . $state['target'];
        $thumb = (new TemplateRenderer(MediaField::NS))->partial('partials/mediaFieldThumb', [
            'thumb' => MediaField::thumb($id, $this->groupBase()),
        ]);

        return $this->fetch()
            ->setStatus('success')
            ->setData(['id' => $id, 'name' => $doc->getDisplayName()])
            ->addCommand('close-modal')
            ->addCommand('set-value', ['target' => $field . ' [data-media-field-input]', 'value' => (string) $id, 'origin' => $origin])
            ->addCommand('replace-html', ['target' => $field . ' [data-media-field-thumb]', 'html' => $thumb, 'origin' => $origin])
            ->addCommand('focus', ['target' => $field . ' [data-media-field-pick]', 'origin' => $origin]);
    }

    /** A refusal: a flash in the fetch answer, else back to the picker page with it. */
    private function pickRefuse(bool $fetch, string $message, ?string $back): FetchResponse|RedirectResponse
    {
        if ($fetch || $back === null) {
            return $this->fetchError($message);
        }
        $this->messageService->pushFlashAfterRedirect('error', $message);

        return $this->redirect($back, 303);
    }

    // ── the window's view model ─────────────────────────────────────────────────

    /**
     * @param array{target: string, root: string, accept: string, public: bool} $state
     * @param array<string, string> $keep
     * @return array<string, mixed>
     */
    private function pickVm(array $state, ?int $rootId, bool $window, string $pickUrl, array $keep): array
    {
        $folders  = $this->folderRepo()->findAll();
        $authz    = Authz::create();
        $readable = [];
        $index    = [];
        foreach ($folders as $f) {
            if ($f->getId() !== null) {
                $readable[(int) $f->getId()] = $authz->allows('folder', (int) $f->getId(), 'read');
                $index[(int) $f->getId()]    = $f;
            }
        }

        // The shown folder: the requested one when readable and inside the root, else the root.
        $asked    = (int) DI::getRequest()->getGetParameter('folder');
        $selected = null;
        foreach ([$asked, $rootId ?? 0] as $candidate) {
            if ($candidate > 0 && ($readable[$candidate] ?? false) && $this->pickWithin($candidate, $rootId)) {
                $selected = $candidate;
                break;
            }
        }

        $activePath = [];
        $cur        = $selected;
        $guard      = 50;
        while ($cur !== null && isset($index[$cur]) && $guard-- > 0) {
            $activePath[$cur] = true;
            if ($cur === $rootId) {
                break;
            }
            $cur = $index[$cur]->getParentId();
        }

        $folder       = $selected !== null ? $index[$selected] : null;
        $uploadNote   = $folder !== null ? $this->pickUploadRefusal($folder, $state['public']) : null;
        $upload       = $folder !== null && $uploadNote === null;
        // The shown folder's image type: the upload's line, hint and switch (as in the Drive).
        $imageType    = $upload ? $this->folderImageType((int) $folder->getId()) : null;
        $uploadPolicy = $upload ? $this->pickUploadPolicy($state['accept'], $imageType !== null ? $this->imageHintOf(FolderRules::create()->of((int) $folder->getId())->list, $imageType) : null) : null;

        return [
            'target'       => $state['target'],
            'keep'         => $keep,
            'pickUrl'      => $pickUrl,
            'rootDomId'    => $this->pickDomId($state['target']),
            'formId'       => $this->pickFormId($state['target']),
            'window'       => $window,
            'title'        => (['image' => 'Bild', 'video' => 'Video'][$state['accept']] ?? 'Dokument') . ' auswählen',
            'nodes'        => $this->folderNodes($folders, $readable, $rootId, $selected, [], $activePath),
            'folder'       => $folder !== null ? [
                'id'   => (int) $folder->getId(),
                'name' => $folder->getName(),
                'mode' => $this->docService()->effectiveFolderDeliveryMode($folder),
            ] : null,
            'grid'         => $folder !== null
                ? $this->pickGrid($state, $folder, $keep, $this->pickDefinition()->readRequest(DI::getRequest()))
                : null,
            'uploadPolicy' => $uploadPolicy,
            'uploadNote'   => $uploadNote,
            'imageType'    => $imageType !== null ? $this->imageTypeLine($imageType) : null,
            'public'       => $state['public'],
            'accept'       => $state['accept'],
            'treeNote'     => null,
        ];
    }

    /**
     * The grid's search and paging, read like every list's (listing.md): `f_name` — a part of the
     * file name — and `page`. No column is shown and no sort offered: the tiles keep the editor's
     * order (DMS-SORT-001), which the one sort key stands for.
     */
    private function pickDefinition(): ListDefinition
    {
        return new ListDefinition('dms-pick-find', [
            Column::search('f_name', 'Dateiname', '1fr', 'order', Parsers::text()),
        ], 'order', self::PICK_LIMIT);
    }

    /**
     * What {@see _pickGrid.tpl.php} renders: the search, the page of the SHOWN folder (its
     * sub-folders have their own place in the tree) and the pager. With `$fresh` — the answer of an
     * upload — no search and the page that holds that document. A content area without a folder yet is empty.
     *
     * @param array{target: string, root: string, accept: string, public: bool} $state
     * @param array<string, string> $keep
     * @return array<string, mixed>
     */
    private function pickGrid(array $state, Folder|AreaPlace $folder, array $keep, ?ListState $list, ?int $fresh = null): array
    {
        $docs = $folder instanceof AreaPlace ? [] : $this->pickDocuments($folder, $state['accept']);
        $all  = count($docs);
        if ($list === null) {
            $at   = array_search($fresh, array_map(static fn(Document $d): int => (int) $d->getId(), $docs), true);
            $list = $this->pickDefinition()->read(['page' => intdiv((int) $at, self::PICK_LIMIT) + 1]);
        }
        $name = mb_strtolower(trim((string) $list->parsed('f_name')));
        if ($name !== '') {
            $docs = array_values(array_filter($docs, static fn(Document $d): bool => str_contains(mb_strtolower($d->getDisplayName()), $name)));
        }
        $paging = $list->paging(count($docs));
        $types  = $state['slot'] !== null ? $this->pickSlotRule($folder)->list : null;
        $keep   = $state['area'] !== null ? $keep : $keep + ['folder' => (string) $folder->getId()];

        $page = array_slice($docs, $paging->offset(), $paging->pageSize);

        return [
            'items'   => $this->pickItems($page, $state['public'], $state['slot'] !== null, $types),
            'list'    => $list,
            'paging'  => $paging,
            'all'     => $all,
            'domId'   => $this->pickDomId($state['target']),
            'formId'  => $this->pickFormId($state['target']),
            'pickUrl' => $this->pickUrl(),
            'keep'    => $keep,
            // The address of what the grid shows now: `refresh-region` reloads it by this one
            // (after «Bild anpassen», {@see ImageAdjustTrait::adjustApplyAction()}).
            'src'     => MediaField::url($this->pickUrl(), $keep + ['f_name' => $list->value('f_name'), 'page' => $paging->page > 1 ? $paging->page : null]),
            'accept'  => $state['accept'],
            'fresh'   => $fresh,
            'slot'    => $state['slot'] !== null,
            'typed'   => $types !== null,
            'current' => $state['value'],
        ];
    }

    /**
     * The documents of one folder that can stand in the grid: live, in the editor's order, readable
     * for the session and passing `accept`.
     *
     * @return list<Document>
     */
    private function pickDocuments(Folder $folder, string $accept): array
    {
        $authz = Authz::create();

        return array_values(array_filter(
            $this->docService()->listByFolder((int) $folder->getId()),
            static fn(Document $doc): bool => MediaField::accepts($accept, $doc->getKind())
                && $authz->allows('document', (int) $doc->getId(), 'read'),
        ));
    }

    /**
     * The tiles of one page; with `public` the documents not delivered openly are disabled with
     * the reason. `$slot`: the picker of one folder; has it a `$list`, a document without one of its types is
     * disabled too, and a kept picture ({@see Document::isKept()}) says in `note` that the click computes it.
     *
     * @param list<Document> $page
     * @return list<array<string, mixed>>
     */
    private function pickItems(array $page, bool $public, bool $slot = false, ?FolderTypeList $list = null): array
    {
        $docs  = $this->docService();
        $base  = $this->groupBase();
        $items = [];
        foreach ($page as $doc) {
            $reason  = MediaField::typeRefusal($doc, $list);
            $reason ??= $public ? MediaField::publicRefusal($doc, $docs) : null;
            $kept     = $list !== null && $doc->isKept() && MediaField::accepts('image', $doc->getKind());
            $reason ??= $kept ? $this->pickKeptRefusal($doc) : null;
            $items[] = [
                'id'        => (int) $doc->getId(),
                'name'      => $doc->getDisplayName(),
                'ext'       => strtoupper($doc->getExt()),
                'thumbUrl'  => MediaField::thumbUrl($doc, $base),
                'dims'      => ($doc->getWidth() && $doc->getHeight()) ? $doc->getWidth() . ($slot ? ' × ' : '×') . $doc->getHeight() : null,
                'choosable' => $reason === null,
                'reason'    => $reason,
                'note'      => match (true) {
                    !$kept || $reason !== null => null,
                    $docs->keptPasses($doc)    => 'Alter Stand',
                    default                    => 'Alter Stand: wird beim Wählen neu berechnet',
                },
            ];
        }

        return $items;
    }

    /**
     * Why there is no upload into $folder here, or null. Public is shown and enforced, never
     * switched (decision 4): with `public` only a folder that delivers openly takes an upload.
     */
    private function pickUploadRefusal(Folder|AreaPlace $folder, bool $public): ?string
    {
        if ($folder instanceof Folder) {
            if ($folder->getParentId() === null) {
                return 'In den obersten Ordner kann nichts hochgeladen werden. Bitte einen Unterordner wählen.';
            }
            if (!Authz::create()->allows('folder', (int) $folder->getId(), 'write')) {
                return 'In diesen Ordner darfst du nichts hochladen.';
            }
        } // a place to come is handed out only to a person who may make it ({@see MediaSlotTrait::pickSlotFolder()})
        $mode = $folder instanceof AreaPlace ? $folder->deliveryMode : null;
        if ($public && ($mode ?? $this->docService()->effectiveFolderDeliveryMode($folder)) !== 'public') {
            return 'Dieser Ordner liefert nicht öffentlich aus. Hochladen nur in einen öffentlichen Ordner. '
                . 'Einen Ordner öffentlich stellen geht im Drive (Bearbeiten → Auslieferung).';
        }

        return null;
    }

    /**
     * What the picker's upload lets in — the client's gate AND the server's check (UPLOAD-001):
     * `accept` sniffed on the server, the transport cap for every file, the memory cap for images
     * (GD decodes them), «überschreiben?» asked as in the Drive. `$image`: the shown folder's
     * image type asks it of a picture (UPLOAD-IMAGE-001) — the client's courtesy; the save path
     * re-reads the picture and decides. `$hint`: the zone's own words instead of the default.
     */
    private function pickUploadPolicy(string $accept, ?ImageHint $image = null, string $hint = ''): UploadPolicy
    {
        $imageMax = min(UploadService::serverMaxBytes(), UploadService::effectiveMaxUploadBytes());

        return new UploadPolicy(
            endpoint:    $this->groupBase() . '/drive/pick-upload',
            field:       'files[]',
            multiple:    true,
            accept:      MediaField::uploadAccept($accept),
            maxBytes:    UploadService::serverMaxBytes(),
            onConflict:  UploadPolicy::CONFLICT_ASK,
            shape:       'drop',
            label:       (['image' => 'Bilder', 'video' => 'Videos'][$accept] ?? 'Dateien') . ' hierher ziehen',
            // The component's own hint would read «IMAGE/*»: what a user cannot guess, in words.
            hint:        match (true) {
                $accept === 'image'                  => 'Bilder · bis ' . UploadPolicy::formatBytes($imageMax) . ' · mehrere',
                $accept === 'video' && $hint === '' => 'Videos · bis ' . UploadPolicy::formatBytes(UploadService::serverMaxBytes()) . ' · mehrere',
                default                              => $hint,
            },
            maxBytesPer: ['image/*' => UploadService::effectiveMaxUploadBytes()],
            image:       $image,
        );
    }

    // ── the request's state ─────────────────────────────────────────────────────

    /**
     * `target`, `root`, `accept`, `public` of the request — the POST first (the forms carry them
     * back), then the address; with a `slot` also the field's `label` and `value`, and no `root`.
     * Null when `accept` is one the picker does not know.
     *
     * With an `area` the `slot` is the folder the server finds by it, 0 while there is none; a folder the
     * request names beside it is not read.
     *
     * @param bool $area the way in for a content area: without the name it is an area nobody declared
     * @return array{target: string, root: string, accept: string, public: bool, area: array{slug: string, slot: string, place: AreaPlace|string}|null, slot: ?int, label: string, value: ?int}|null
     */
    private function pickState(bool $area = false): ?array
    {
        $request = DI::getRequest();
        $read    = static function (string $name) use ($request): mixed {
            $posted = $request->isPost() ? $request->getPostParameter($name) : null;

            return $posted ?? $request->getGetParameter($name);
        };
        $accept = MediaField::accept($read('accept') ?? '');
        if ($accept === null) {
            return null;
        }
        $named = $area || $read('area') !== null ? $this->pickArea($read('area'), $read('area_slot')) : null;
        $slot  = $named === null
            ? MediaField::slot($read('slot'))
            : ($named['place'] instanceof AreaPlace ? (int) $named['place']->folder?->getId() : 0);

        return [
            'target' => MediaField::target($read('target')),
            'root'   => $slot !== null ? '' : MediaField::root($read('root')),
            'accept' => $accept,
            'public' => (string) ($read('public') ?? '') === '1',
            'area'   => $named,
            'slot'   => $slot,
            'label'  => $slot !== null && is_string($label = $read('label')) ? mb_substr(trim($label), 0, 60) : '',
            'value'  => $slot !== null ? (MediaField::slot($read('value')) ?: null) : null,
        ];
    }

    private function pickUrl(): string
    {
        return $this->groupBase() . '/drive/pick';
    }

    /**
     * What every link and form of the picker carries (defaults left out).
     *
     * @param array{target: string, root: string, accept: string, public: bool} $state
     * @return array<string, string>
     */
    private function pickKeep(array $state, string $origin): array
    {
        return array_filter([
            'target'    => $state['target'],
            'root'      => $state['root'],
            'accept'    => $state['accept'],
            'public'    => $state['public'] ? '1' : '',
            'area'      => $state['area']['slug'] ?? '',
            'area_slot' => $state['area']['slot'] ?? '',
            'slot'      => $state['area'] === null ? (string) $state['slot'] : '',
            'label'     => $state['label'],
            'value'     => (string) $state['value'],
            '_origin'   => $origin === WindowOrigin::PAGE ? '' : $origin,
        ], static fn(string $v): bool => $v !== '');
    }

    /**
     * The root folder id: null = the whole tree, false = named but not found. FIND-only — a
     * folder id, else a partition by key, else by slug; never `rootFolder()`, which would CREATE
     * a partition for a crafted name (S2).
     */
    private function pickRootId(string $root): int|false|null
    {
        if ($root === '') {
            return null;
        }
        $folder = ctype_digit($root)
            ? $this->folderRepo()->find((int) $root)
            : ($this->folderRepo()->findRootByKey($root) ?? $this->folderRepo()->findRootBySlug($root));

        return $folder instanceof Folder ? (int) $folder->getId() : false;
    }

    /** Whether folder $folderId is $rootId or lies below it (always true without a root). */
    private function pickWithin(?int $folderId, ?int $rootId): bool
    {
        if ($rootId === null) {
            return $folderId !== null;
        }
        $cur   = $folderId;
        $guard = 50;
        while ($cur !== null && $guard-- > 0) {
            if ($cur === $rootId) {
                return true;
            }
            $cur = $this->folderRepo()->find($cur)?->getParentId();
        }

        return false;
    }

    /** Id of the picker content's root — the upload's bind scope and the grid's address. */
    private function pickDomId(string $target): string
    {
        return 'dms-pick-' . ($target !== '' ? $target : 'browse');
    }

    /** Name of the grid's fetch region (`_pickGrid`) — what «Bild anpassen» refreshes. */
    private function pickRegion(string $target): string
    {
        return $this->pickDomId($target) . '-list';
    }

    private function pickFormId(string $target): string
    {
        return $this->pickDomId($target) . '-choose';
    }
}

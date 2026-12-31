<?php
namespace Z77\Module\Dms\Ui;

use Z77\Core\DI,
    Z77\Core\Exception\NotFoundException,
    Z77\Core\Http\RequestMode,
    Z77\Core\Http\Response\FetchResponse,
    Z77\Core\Http\Response\HtmlResponse,
    Z77\Core\Http\Response\RedirectResponse,
    Z77\Core\Http\WindowOrigin,
    Z77\Shared\Attributes\Csrf,
    Z77\Shared\Attributes\HttpMethod,
    Z77\Shared\Listing\Column,
    Z77\Shared\Listing\ListDefinition,
    Z77\Shared\Listing\Parsers,
    Z77\Module\Dms\Content\AreaPlace,
    Z77\Module\Dms\Content\AreaRefused,
    Z77\Module\Dms\Content\ContentAreas,
    Z77\Module\Dms\Entities\Document,
    Z77\Module\Dms\Entities\Folder,
    Z77\Module\Dms\Images\ComputationBusy,
    Z77\Module\Dms\Services\Authz,
    Z77\Module\Dms\Services\ChunkedUploadService,
    Z77\Module\Dms\Services\ImageAdjustRefused,
    Z77\Module\Dms\Services\ImageAdjustService,
    Z77\Module\Dms\Services\UploadService,
    Z77\Module\Dms\Types\FolderRule,
    Z77\Module\Dms\Types\FolderRules,
    Z77\Module\Dms\Types\FolderTypeList
;

/**
 * The media picker bound to ONE folder (DMS-FOLDER-KEY-001, folder-key-bauplan §4) — the half of
 * {@see MediaPickerTrait} a field with a `slot` or an `area` opens. The host names the folder of its
 * element, or the area of the content whose folder the server finds ({@see pickAreaAction()}); the
 * folder's list says what fits, a folder without one is plain storage; `accept` narrows either. The
 * window has no tree and offers no other target: the request names no type, and the folder it names is
 * judged again every time ({@see pickSlotFolder()}).
 *
 * Two tabs, each a load of the same window:
 *   - «Hochladen» — the folder's elements (a click chooses, as in the picker without a slot)
 *     and the upload into it, films through {@see MediaVideoTrait};
 *   - «Aus dem Drive» (`view=drive`) — the pictures of the whole readable Drive that fit
 *     ({@see MediaSources}), as tiles with an enlargement; only its «Übernehmen» takes one. Not there,
 *     neither tab nor request, where no picture can be taken ({@see pickNoPictures()}).
 *
 * A media field holds ONE file: what has come in, by either tab, is chosen and the picker closes.
 *
 *   POST `pick-copy` `doc=<id>` — «Übernehmen». The switch «Bilder einzeln anpassen» stands on both tabs and
 *   means the same (owner 2026-12-31): off, {@see UploadService::copyFrom()} into the slot, computed as the
 *   type its shape gives, and chosen. On, «Bild anpassen» opens over the picker for the SOURCE
 *   ({@see pickTaking()}, `take=1` of the {@see ImageAdjustTrait} actions) and nothing is stored: the copy is
 *   made by the dialog's «Übernehmen», with its crop; closed without it there is no copy (DMS-DRIVE-TAKE-001).
 *   Applied, `media-pick.js` sends the picker's own choice form for the copy, so the choice is judged like
 *   any other ({@see MediaPickerTrait::pickChoose()}). The same picture already in the folder is taken
 *   itself, as for an upload.
 *
 * A file uploaded again (same name, same bytes) is not stored twice: the one that is there is chosen
 * like a fresh one, with «Bilder einzeln anpassen» after «Bild anpassen» for it (owner 2026-12-30: «es
 * sollte ja überschrieben werden können») — if the person may ({@see pickExistingRefusal()}).
 *
 * A picture a project took over into the folder as it was ({@see Document::isKept()}) is computed by the
 * click that chooses it, as an upload would be ({@see pickKept()}, owner 2026-12-30).
 *
 * `value` (the id the field holds) only marks a tile, `label` only names the window.
 */
trait MediaSlotTrait
{
    /** Tiles per page of «Aus dem Drive» (board 2026-12-29). */
    private const PICK_SOURCE_LIMIT = 200;

    private const PICK_VIEW_DRIVE = 'drive';

    /**
     * The way in for a content area (CONTENT-AREA-FOLDER-001): `area` = the page slug, `area_slot` = the
     * slot key (none for a content document without a blueprint), beside the field's `target`, `accept`,
     * `public`, `label`, `value`. The window carries both names, never a folder id: every later request
     * judges them again against what is declared and finds the folder by them ({@see pickArea()}).
     *
     * Makes nothing. The folder comes with the first file: the upload, «Übernehmen» of «Aus dem Drive» or
     * the first piece of a film ({@see pickMakeFolder()}).
     */
    #[HttpMethod('GET')]
    protected function pickAreaAction(): HtmlResponse|FetchResponse|RedirectResponse
    {
        $request = DI::getRequest();
        $fetch   = $request->getMode() === RequestMode::Fetch;
        $origin  = WindowOrigin::of($request);
        $state   = $this->pickState(true);
        if ($state === null) {
            return $this->pickRefuse($fetch, 'Unbekannte Auswahl (accept).', null);
        }

        return $this->pickSlotWindow($state, $fetch, $origin, $this->pickKeep($state, $origin));
    }

    /**
     * The area a request names: the two names as it sent them, and where it stands or why it is none.
     * Makes nothing.
     *
     * @return array{slug: string, slot: string, place: AreaPlace|string}
     */
    private function pickArea(mixed $slug, mixed $slot): array
    {
        $slug = is_string($slug) ? $slug : '';
        $slot = is_string($slot) ? $slot : '';
        try {
            $place = ContentAreas::create()->look($slug, $slot !== '' ? $slot : null);
        } catch (AreaRefused $e) {
            $place = $e->getMessage();
        }

        return ['slug' => $slug, 'slot' => $slot, 'place' => $place];
    }

    /**
     * The folder a file goes into, made now when it is a content area's that has none yet; `$state` then
     * stands on it. Called by a POST only, after every check that can refuse the request.
     *
     * @param array<string, mixed> $state
     * @return Folder|string why there is none
     */
    private function pickMakeFolder(array &$state, Folder|AreaPlace $folder): Folder|string
    {
        if ($folder instanceof AreaPlace) {
            $area = $state['area'];
            try {
                $folder = ContentAreas::create()->open($area['slug'], $area['slot'] !== '' ? $area['slot'] : null);
            } catch (AreaRefused $e) {
                return $e->getMessage();
            }
            if ($folder === null) {
                return self::pickNoFolderYet();
            }
            $state['slot'] = (int) $folder->getId();
        }

        return $folder;
    }

    private static function pickNoFolderYet(): string
    {
        return 'Für diesen Bereich gibt es noch keine Dateien. Du darfst hier nichts hochladen.';
    }

    /** «Übernehmen» of the enlargement: the picture's original as a new element of the slot. */
    #[Csrf, HttpMethod('POST')]
    protected function pickCopyAction(): FetchResponse|RedirectResponse
    {
        $request = DI::getRequest();
        $fetch   = $request->getMode() === RequestMode::Fetch;
        $origin  = WindowOrigin::of($request);
        $state   = $this->pickState();
        $folder  = $state === null || $state['slot'] === null ? 'Ablageort nicht gefunden.' : $this->pickSlotFolder($state);
        if (is_string($folder)) {
            return $this->pickRefuse($fetch, $folder, null);
        }
        $keep = $this->pickKeep($state, $origin);
        $back = MediaField::url($this->pickUrl(), $keep + ['view' => self::PICK_VIEW_DRIVE]);
        $why  = $this->pickUploadRefusal($folder, $state['public']);
        $rule = $this->pickSlotRule($folder);
        $why ??= $this->pickNoPictures($state, $rule->list);
        if ($why !== null) {
            return $this->pickRefuse($fetch, $why, $back);
        }

        $adjust = $fetch && (bool) $request->getPostParameter('adjust_each'); // the dialog needs the script
        $source = $this->readableDoc((int) $request->getPostParameter('doc'));
        if (($folder instanceof AreaPlace || $adjust) && ($why = $this->pickTakeRefusal($source, $rule->list)) !== null) {
            return $this->pickRefuse($fetch, $why, $back); // no folder and no dialog for a picture that will not come
        }
        $user = DI::getAuthService()->getCurrentUser();
        $by   = $user !== null && $user->isBackendRealm() && is_int($user->getId()) ? $user->getId() : null;
        if ($adjust && ($folder instanceof AreaPlace || UploadService::create()->copyIn($source, (int) $folder->getId()) === null)
            && $this->pickMayAdjustCopy($folder, $by) && ImageAdjustService::create()->forCopyInto($rule)->isAdjustable($source)) {
            return $this->pickAdjustTake($source, $state, $keep);
        }
        $folder = $this->pickMakeFolder($state, $folder);
        if (is_string($folder)) {
            return $this->pickRefuse($fetch, $folder, $back);
        }
        try {
            $before = $source !== null ? UploadService::create()->copyIn($source, (int) $folder->getId()) : null;
            $copy   = UploadService::create()->copyFrom($source ?? throw new NotFoundException('Nicht gefunden.'), (int) $folder->getId(), $by);
        } catch (NotFoundException) {
            return $this->pickRefuse($fetch, 'Dieses Bild gibt es hier nicht (mehr). Bitte neu wählen.', $back);
        } catch (\RuntimeException $e) {
            return $this->pickRefuse($fetch, $e->getMessage(), $back);
        }

        // The same picture was in the folder: adjusted like an upload that is already there — unless it is kept
        // stock, which is chosen like a click on it, or this person may only use it as it is.
        if ($adjust && $before !== null && !$copy->isKept() && ImageAdjustService::create()->offers($copy)) {
            $why = $this->pickExistingRefusal((int) $copy->getId(), $state, true);

            return $why !== null ? $this->pickRefuse($fetch, $why, $back) : $this->pickAdjustFirst($copy, $state['target']);
        }

        return $this->pickChoose($fetch, $state, null, $origin, $this->pickUrl(), $keep, (int) $copy->getId());
    }

    /**
     * «Bild anpassen» over the picker for ONE element that was in the folder before; its «Übernehmen» chooses
     * it (`media-pick.js`). The dialog says that a change shows wherever it is used, and the grid behind,
     * whose tile may say «Alter Stand», is loaded again.
     */
    private function pickAdjustFirst(Document $doc, string $target): FetchResponse
    {
        $region = $this->pickRegion($target);

        return $this->fetch()
            ->setStatus('success')
            ->setData(['id' => (int) $doc->getId(), 'name' => $doc->getDisplayName()])
            ->addCommand('refresh-region', ['name' => $region])
            ->addCommand('dms-pick-fresh', ['region' => $region, 'id' => (int) $doc->getId(), 'adjust' => true])
            ->addCommand('dms-adjust', ['id' => (int) $doc->getId(), 'url' => $this->groupBase() . '/drive/adjust?region=' . rawurlencode($region), 'known' => true]);
    }

    /**
     * «Bild anpassen» over the picker for a picture that is not in the folder yet: the dialog of the source,
     * its address with the picker's state. Stores nothing.
     *
     * @param array<string, mixed>  $state
     * @param array<string, string> $keep
     */
    private function pickAdjustTake(Document $source, array $state, array $keep): FetchResponse
    {
        $id     = (int) $source->getId();
        $region = $this->pickRegion($state['target']);

        return $this->fetch()
            ->setStatus('success')
            ->addCommand('dms-pick-fresh', ['region' => $region, 'id' => $id, 'adjust' => true, 'take' => true])
            ->addCommand('dms-adjust', ['id' => $id, 'url' => MediaField::url($this->groupBase() . '/drive/adjust', ['region' => $region, 'take' => '1'] + $keep)]);
    }

    /**
     * A request of «Bild anpassen» with `take=1` ({@see ImageAdjustTrait::adjustTaking()}): the picker's state
     * in its address, judged again as «Übernehmen» of the picker judges it. It names no document as «fresh»
     * and claims nothing else; what it may do is copy a picture this person may copy.
     *
     * @return array{service: ImageAdjustService, query: string, notice: ?string, folderId: \Closure(): int}
     *         `folderId` makes a content area's missing folder: called by the POST that stores the copy only
     * @throws ImageAdjustRefused
     */
    private function pickTaking(int $id): array
    {
        $state  = $this->pickState();
        $folder = $state === null || $state['slot'] === null ? 'Ablageort nicht gefunden.' : $this->pickSlotFolder($state);
        if (is_string($folder)) {
            throw new ImageAdjustRefused($folder);
        }
        $rule   = $this->pickSlotRule($folder);
        $source = $this->readableDoc($id);
        $why    = $this->pickUploadRefusal($folder, $state['public']) ?? $this->pickNoPictures($state, $rule->list) ?? $this->pickTakeRefusal($source, $rule->list);
        if ($why !== null) {
            throw new ImageAdjustRefused($why);
        }

        return [
            'service'  => ImageAdjustService::create()->forCopyInto($rule),
            'query'    => http_build_query(['take' => '1'] + $this->pickKeep($state, WindowOrigin::of(DI::getRequest()))),
            'notice'   => MediaField::takeNotice($source, $folder instanceof AreaPlace ? $folder->deliveryMode : $this->docService()->effectiveFolderDeliveryMode($folder)),
            'folderId' => function () use (&$state, $folder): int {
                $made = $this->pickMakeFolder($state, $folder);

                return $made instanceof Folder ? (int) $made->getId() : throw new ImageAdjustRefused($made);
            },
        ];
    }

    /** Whether a copy this person makes will be his to adjust: his own as a backend user, else by `manage` on the folder. */
    private function pickMayAdjustCopy(Folder|AreaPlace $folder, ?int $by): bool
    {
        return $by !== null || ($folder instanceof Folder && Authz::create()->allows('folder', (int) $folder->getId(), 'manage'));
    }

    /**
     * The choice of a kept picture: computed as the type of the folder ({@see DocumentService::computeKept()}).
     * In a folder without a list there is nothing to compute; it stays as it is, and kept.
     *
     * @return Document|string why it cannot be chosen; the picture is then as it was
     */
    private function pickKept(Document $doc, int $folderId): Document|string
    {
        if (FolderRules::create()->of($folderId)->list === null) {
            return $doc;
        }
        if (($why = $this->pickKeptRefusal($doc)) !== null) {
            return 'Das Bild ist hier nicht wählbar: ' . $why . '.';
        }
        try {
            return $this->docService()->computeKept((int) $doc->getId(), $folderId);
        } catch (NotFoundException) {
            return 'Dieses Dokument gibt es hier nicht (mehr). Bitte neu wählen.';
        } catch (ImageAdjustRefused | ComputationBusy $e) {
            return $e->getMessage();
        } catch (\RuntimeException $e) {
            error_log("[dms] kept document {$doc->getId()} not computed: " . $e->getMessage());

            return 'Fassungen konnten nicht gerechnet werden. Das Bild bleibt, wie es war.';
        }
    }

    /** Why a kept picture of a folder with a list is no choice for this person, or null. */
    private function pickKeptRefusal(Document $doc): ?string
    {
        return match (true) {
            $this->docService()->keptType($doc) === null && !$this->docService()->keptPasses($doc) => 'Kein Typ dieses Ordners',
            !Authz::create()->allows('folder', (int) $doc->getFolderId(), 'write')                 => 'Alter Stand, neu berechnen braucht das Schreibrecht in diesem Ordner',
            default                                                                                => null,
        };
    }

    /**
     * Why «Aus dem Drive», which offers pictures alone, has nothing for this picker whatever the Drive
     * holds; null = it may have.
     *
     * @param array<string, mixed> $state
     */
    private function pickNoPictures(array $state, ?FolderTypeList $list): ?string
    {
        return match (true) {
            !MediaField::accepts($state['accept'], 'image')  => 'Dieses Feld nimmt nur Videos.',
            $list !== null && $list->imageTypes === []       => $list->passTypes === [] ? 'Dieser Ordner nimmt nur Videos.' : 'Dieser Ordner nimmt nichts aus dem Drive.',
            default                                          => null,
        };
    }

    /** Why a picture cannot be taken over into a folder of this list, or null: what `copyFrom()` will ask of it. */
    private function pickTakeRefusal(?Document $source, ?FolderTypeList $list): ?string
    {
        $docs = $this->docService();

        return match (true) {
            $source === null => 'Dieses Bild gibt es hier nicht (mehr). Bitte neu wählen.',
            UploadService::isCopySource($source, $list) && $docs->passTypeOf($source) === null && $docs->isActiveChain($source) && $docs->effectiveDeliveryMode($source) !== 'sealed' => null,
            default          => 'Dieses Bild passt nicht in diesen Ordner oder lässt sich nicht übernehmen.',
        };
    }

    /**
     * The folder of the slot, or why there is none: unknown and unreadable read alike. One without a list
     * is a plain folder: it takes what the field's `accept` lets through. A content area nobody has stored
     * anything in answers with its place, for a person who may make the folder.
     *
     * @param array<string, mixed> $state
     */
    private function pickSlotFolder(array $state): Folder|AreaPlace|string
    {
        $place = $state['area']['place'] ?? null;
        if (is_string($place)) {
            return $place;
        }
        if ($place !== null && $place->folder === null && $state['slot'] === 0) {
            return match (true) {
                !$place->mayRead => 'Ablageort nicht gefunden.',
                !$place->mayMake => self::pickNoFolderYet(),
                default          => $place,
            };
        }

        return $this->readableFolder((int) $state['slot']) ?? 'Ablageort nicht gefunden.';
    }

    private function pickSlotRule(Folder|AreaPlace $folder): FolderRule
    {
        return $folder instanceof AreaPlace
            ? FolderRules::create()->ofMissing($folder->partition, $folder->path, $folder->nearest?->getId())
            : FolderRules::create()->of((int) $folder->getId());
    }

    /**
     * From the partition down to the folder — only the end of the way the session may read.
     *
     * @return list<Folder>
     */
    private function pickSlotChain(Folder $folder): array
    {
        $chain = [];
        $guard = Folder::MAX_CHAIN;
        while ($folder !== null && $folder->getParentId() !== null && $guard-- > 0) {
            array_unshift($chain, $folder);
            $folder = $this->readableFolder((int) $folder->getParentId());
        }

        return $chain;
    }

    /**
     * The window of a slot, either tab.
     *
     * @param array<string, mixed>  $state
     * @param array<string, string> $keep
     */
    private function pickSlotWindow(array $state, bool $window, string $origin, array $keep): HtmlResponse
    {
        $folder  = $this->pickSlotFolder($state);
        $refusal = is_string($folder) ? $folder : null;
        $list    = $refusal === null ? $this->pickSlotRule($folder)->list : null;
        $drive   = $refusal === null && DI::getRequest()->getGetParameter('view') === self::PICK_VIEW_DRIVE;
        $noDrive = $refusal === null ? $this->pickNoPictures($state, $list) : null;
        $label   = $state['label'] !== '' ? $state['label'] : match (true) {
            $refusal !== null            => '',
            $folder instanceof AreaPlace => $folder->path[count($folder->path) - 1],
            default                      => $folder->getName(),
        };
        if ($drive && $noDrive !== null) {
            $refusal = $noDrive;
        }

        $vm = [
            'target'     => $state['target'],
            'keep'       => $keep,
            'pickUrl'    => $this->pickUrl(),
            'rootDomId'  => $this->pickDomId($state['target']),
            'region'     => $this->pickRegion($state['target']),
            'formId'     => $this->pickFormId($state['target']),
            'window'     => $window,
            'title'      => $label !== '' ? $label . ' auswählen' : 'Auswählen',
            'refusal'    => $refusal,
            'drive'      => $drive,
            'sourceTab'  => $noDrive === null,
            'uploadNote' => $refusal === null ? $this->pickUploadRefusal($folder, $state['public']) : null,
            // «Bilder einzeln anpassen» as it stood on the other tab; a picker that opens starts without it.
            'adjustEach' => DI::getRequest()->getGetParameter('adjust_each') === '1',
        ];
        if ($refusal === null) {
            $vm += $drive
                ? [
                    'imageLine' => $this->folderTypeLines($this->pickSlotRule($folder), $state['accept'])['image'],
                    'sources'   => $vm['uploadNote'] === null ? $this->pickSourceGrid($state, $list, $keep) : null,
                ]
                : $this->pickSlotVm($state, $folder, $keep, $vm['uploadNote'] === null);
            $this->help->attach('Documents/DriveController/pick.help', MediaField::NS, [], 'Hilfe: Bild oder Video auswählen');
        }

        $response = $this->html($vm + ['origin' => $origin, 'activeSection' => 'backend-main']);
        $this->layoutManager->removeSection('main');
        $this->layoutManager->addPartials('_pickSlot', 'Documents/DriveController', MediaField::NS);
        if ($refusal === null) {
            // The films' two only where the folder takes one: the transport and the window of a run.
            $scripts = ['documents/image-adjust', 'documents/media-pick', ...(($vm['videoTransport'] ?? null) !== null ? ['documents/chunk-upload', 'documents/video-assign'] : [])];
            foreach ($scripts as $script) {
                $response->addCommand('load-script', ['src' => $this->layoutManager->resolveJsPath($script, MediaField::NS)]);
            }
            $response->addCommand('bind-upload', ['selector' => '#' . $this->pickDomId($state['target'])]);
        }

        return $response;
    }

    /**
     * The tab «Hochladen».
     *
     * @param array<string, mixed>  $state
     * @param array<string, string> $keep
     * @return array<string, mixed>
     */
    private function pickSlotVm(array $state, Folder|AreaPlace $folder, array $keep, bool $upload): array
    {
        $coming = $folder instanceof AreaPlace;
        $there  = $coming ? $folder->nearest : $folder;
        $names  = array_map(static fn (Folder $f): string => $f->getName(), $there !== null ? $this->pickSlotChain($there) : []);
        $names  = $coming ? [...$names, ...$folder->missing] : $names;
        $types  = $this->folderTypeLines($this->pickSlotRule($folder), $state['accept']);
        $videos = $upload && $types['video'] !== [];
        $video  = $videos && !$coming ? $this->pickFieldVideo($state, $folder) : null;

        return [
            'folder'       => [
                'name' => $coming ? (string) end($names) : $folder->getName(),
                'up'   => array_slice($names, 0, -1),
                'mode' => $coming ? $folder->deliveryMode : $this->docService()->effectiveFolderDeliveryMode($folder),
            ],
            'imageLine'    => $types['image'],
            'videoLine'    => $types['video'],
            'passLine'     => $types['pass'],
            // What an MP4 does while the field holds a video: it adds to that one, or why it cannot.
            'videoNote'    => $video instanceof Document
                ? ($types['image'] !== [] ? 'Neue Videos' : 'Neue Dateien') . ' ergänzen «' . $video->getDisplayName() . '».'
                : $video,
            'uploadPolicy' => $upload
                ? $this->pickUploadPolicy($state['accept'], $types['hint'], $videos ? $this->chunkedHint(ChunkedUploadService::create()->maxBytes()) : '')
                : null,
            'videoTransport' => $videos ? $this->pickVideoTransport($state) : null,
            'grid'         => $this->pickGrid($state, $folder, $keep, $this->pickDefinition()->readRequest(DI::getRequest())),
        ];
    }

    /**
     * What `_pickSource` renders: the filter, the page and the pager of «Aus dem Drive».
     *
     * @param array<string, mixed>  $state
     * @param array<string, string> $keep
     * @return array<string, mixed>
     */
    private function pickSourceGrid(array $state, ?FolderTypeList $list, array $keep): array
    {
        $sources = new MediaSources($this->folderRepo()->findAll(), $list, $this->docService(), Authz::create());
        $nodes   = $sources->nodes();
        $find    = (new ListDefinition('dms-pick-source', [
            Column::search('f_name', 'Dateiname', '1fr', 'newest', Parsers::text()),
        ], 'newest', self::PICK_SOURCE_LIMIT))->readRequest(DI::getRequest());
        // A folder the filter does not offer is no filter: it is neither named nor told apart.
        $in      = (int) DI::getRequest()->getGetParameter('in');
        $in      = in_array($in, array_column($nodes, 'id'), true) ? $in : null;
        $found   = $sources->find($in, (string) $find->parsed('f_name'));
        $paging  = $find->paging(count($found));
        $base    = $this->groupBase();

        return [
            'items'   => array_map(static fn (Document $doc): array => [
                'id'        => (int) $doc->getId(),
                'name'      => $doc->getDisplayName(),
                'ext'       => strtoupper($doc->getExt()),
                'thumbUrl'  => MediaField::thumbUrl($doc, $base),
                'largeUrl'  => isset($doc->getVariants()['m']) ? MediaField::previewUrl($doc, $base, 'm') : MediaField::thumbUrl($doc, $base),
                'dims'      => $doc->getWidth() . ' × ' . $doc->getHeight(),
                'path'      => $sources->path((int) $doc->getFolderId()),
                'protected' => $sources->isProtected($doc),
            ], array_slice($found, $paging->offset(), $paging->pageSize)),
            'nodes'   => $nodes,
            'in'      => $in,
            'list'    => $find,
            'paging'  => $paging,
            'domId'   => $this->pickDomId($state['target']),
            'formId'  => $this->pickDomId($state['target']) . '-copy',
            'pickUrl' => $this->pickUrl(),
            'keep'    => $keep + ['view' => self::PICK_VIEW_DRIVE],
        ];
    }

    /**
     * The answer of an upload into a slot, on top of the picker's own: `media-pick.js` learns the new
     * element. The only one of its run is the choice — at once, or after its «Bild anpassen».
     */
    private function withFreshCommand(FetchResponse $response, string $target, Document $doc): FetchResponse
    {
        $region = $this->pickRegion($target);

        return $response->addCommand('dms-pick-fresh', [
            'region' => $region,
            'id'     => (int) $doc->getId(),
            'adjust' => $this->adjustCommand($doc, $region) !== null,
        ]);
    }

    /**
     * The answer for a file that is already in the slot — a picture, or one that passes through unchanged: the
     * commands of a fresh upload, or why the person cannot use it here; null = a film, which has its own window. The mark
     * `known` lets «Bild anpassen» say that a change shows wherever the picture is used.
     * Not {@see DriveControllerTrait::adjustCommand()}: that one asks what the SAVE noted, and nothing was saved.
     *
     * @param array<string, mixed>          $state
     * @param \Closure(int): FetchResponse $shown the grid with that document marked
     */
    private function pickExisting(int $id, array $state, bool $adjustEach, \Closure $shown): FetchResponse|string|null
    {
        $why = $this->pickExistingRefusal($id, $state, $adjustEach);
        if ($why !== null) {
            return $why;
        }
        $doc = $this->readableDoc($id);
        if ($doc === null || $doc->isDisplayVideo()) {
            return null;
        }
        $region   = $this->pickRegion($state['target']);
        $adjust   = $adjustEach && ImageAdjustService::create()->offers($doc);
        $response = $shown($id)->addCommand('dms-pick-fresh', ['region' => $region, 'id' => $id, 'adjust' => $adjust]);

        return $adjust
            ? $response->addCommand('dms-adjust', ['id' => $id, 'url' => $this->groupBase() . '/drive/adjust?region=' . rawurlencode($region), 'known' => true])
            : $response;
    }

    /**
     * Why the document that is already in the slot is not chosen for this person, or null. The same
     * judgement as a click on its tile ({@see MediaField::refusal()}: readable, in the slot, one of its
     * types, delivered as the field asks) and, for the switch, the right «Bild anpassen» demands. The
     * sentence names neither number nor name of a document the person may not read.
     *
     * @param array<string, mixed> $state
     */
    private function pickExistingRefusal(int $id, array $state, bool $adjustEach): ?string
    {
        $doc = $this->readableDoc($id);
        if ($doc === null) {
            return 'Die vorhandene Datei darfst du nicht verwenden.';
        }
        if ($doc->isDisplayVideo()) {
            return null;
        }
        if (MediaField::refusal($id, ['slot' => $state['slot'], 'accept' => $state['accept'] ?? '', 'public' => $state['public']]) !== null) {
            $why = MediaField::typeRefusal($doc, FolderRules::create()->of((int) $state['slot'])->list)
                ?? ($state['public'] ? MediaField::publicRefusal($doc, $this->docService()) : null);

            return (MediaField::accepts('image', $doc->getKind()) ? 'Das vorhandene Bild' : 'Die vorhandene Datei') . ' ist hier nicht wählbar' . ($why !== null ? ': ' . $why : '') . '.';
        }
        $service = ImageAdjustService::create();

        return $adjustEach && $service->isAdjustable($doc) && !$service->offers($doc)
            ? 'Das vorhandene Bild darfst du nicht anpassen. Ein Klick darauf wählt es, wie es ist.'
            : null;
    }
}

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
    Z77\Module\Dms\Entities\Document,
    Z77\Module\Dms\Entities\Folder,
    Z77\Module\Dms\Services\Authz,
    Z77\Module\Dms\Services\ChunkedUploadService,
    Z77\Module\Dms\Services\ImageAdjustService,
    Z77\Module\Dms\Services\UploadService,
    Z77\Module\Dms\Types\FolderRules,
    Z77\Module\Dms\Types\FolderTypeList
;

/**
 * The media picker bound to ONE folder (DMS-FOLDER-KEY-001, folder-key-bauplan §4) — the half of
 * {@see MediaPickerTrait} a field with a `slot` opens. The host names the folder of its element; the
 * folder's list says what fits. The window has no tree and offers no other target: the request names
 * no type, and the folder it names is judged again every time ({@see pickSlotFolder()}).
 *
 * Two tabs, each a load of the same window:
 *   - «In diesem Ordner» — the folder's elements (a click chooses, as in the picker without a slot)
 *     and the upload into it, films through {@see MediaVideoTrait};
 *   - «Aus dem Drive» (`view=drive`) — the pictures of the whole readable Drive that fit
 *     ({@see MediaSources}), as tiles with an enlargement; only its «Übernehmen» takes one.
 *
 *   POST `pick-copy` `doc=<id>` — «Übernehmen»: {@see UploadService::copyFrom()} into the slot, then
 *   «Bild anpassen» over the picker. Applied there, `media-pick.js` sends the picker's own choice
 *   form for the copy, so the choice is judged like any other ({@see MediaPickerTrait::pickChoose()});
 *   closed without it, the copy stays in the folder and the field as it was.
 *
 * A picture uploaded again (same name, same bytes) is not stored twice: the one that is there is chosen
 * like a fresh one, with «Bilder einzeln anpassen» after «Bild anpassen» for it (owner 2026-12-30: «es
 * sollte ja überschrieben werden können») — if the person may ({@see pickExistingRefusal()}).
 *
 * `value` (the id the field holds) only marks a tile, `label` only names the window.
 */
trait MediaSlotTrait
{
    /** Tiles per page of «Aus dem Drive» (board 2026-12-29). */
    private const PICK_SOURCE_LIMIT = 200;

    private const PICK_VIEW_DRIVE = 'drive';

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
        if ($why !== null) {
            return $this->pickRefuse($fetch, $why, $back);
        }

        $source = $this->readableDoc((int) $request->getPostParameter('doc'));
        $user   = DI::getAuthService()->getCurrentUser();
        try {
            $copy = UploadService::create()->copyFrom(
                $source ?? throw new NotFoundException('Nicht gefunden.'),
                (int) $folder->getId(),
                $user !== null && $user->isBackendRealm() && is_int($user->getId()) ? $user->getId() : null,
            );
        } catch (NotFoundException) {
            return $this->pickRefuse($fetch, 'Dieses Bild gibt es hier nicht (mehr). Bitte neu wählen.', $back);
        } catch (\RuntimeException $e) {
            return $this->pickRefuse($fetch, $e->getMessage(), $back);
        }

        // Without the script the crop is the centre, and the choice only names the number.
        if (!$fetch || !ImageAdjustService::create()->offers($copy)) {
            return $this->pickChoose($fetch, $state, null, $origin, $this->pickUrl(), $keep, (int) $copy->getId());
        }
        $region = $this->pickRegion($state['target']);

        return $this->fetch()
            ->setStatus('success')
            ->setData(['id' => (int) $copy->getId(), 'name' => $copy->getDisplayName()])
            ->addCommand('dms-pick-fresh', ['region' => $region, 'id' => (int) $copy->getId(), 'adjust' => true])
            ->addCommand('dms-adjust', ['id' => (int) $copy->getId(), 'url' => $this->groupBase() . '/drive/adjust?region=' . rawurlencode($region)]);
    }

    /**
     * The folder of the slot, or why there is none: unknown and unreadable read alike; a folder
     * without a list is refused loudly — its path drifted from `folderTypesConfig`, or was never in it.
     *
     * @param array<string, mixed> $state
     */
    private function pickSlotFolder(array $state): Folder|string
    {
        $folder = $this->readableFolder((int) $state['slot']);
        if ($folder === null) {
            return 'Ablageort nicht gefunden.';
        }
        if ($this->pickSlotList($folder) === null) {
            $path = implode('/', array_map(static fn (Folder $f): string => $f->getSlug(), $this->pickSlotChain($folder)));

            return ($path !== '' ? "Für «{$path}»" : 'Für diesen Ordner') . ' ist kein Typ konfiguriert.';
        }

        return $folder;
    }

    private function pickSlotList(Folder $folder): ?FolderTypeList
    {
        return FolderRules::create()->of((int) $folder->getId())->list;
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
        $drive   = $refusal === null && DI::getRequest()->getGetParameter('view') === self::PICK_VIEW_DRIVE;
        $label   = $state['label'] !== '' ? $state['label'] : ($refusal === null ? $folder->getName() : '');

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
            'uploadNote' => $refusal === null ? $this->pickUploadRefusal($folder, $state['public']) : null,
        ];
        if ($refusal === null) {
            $list = $this->pickSlotList($folder);
            $vm  += $drive
                ? ['sources' => $vm['uploadNote'] === null ? $this->pickSourceGrid($state, $list, $keep) : null]
                : $this->pickSlotVm($state, $folder, $list, $keep, $vm['uploadNote'] === null);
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
     * The tab «In diesem Ordner».
     *
     * @param array<string, mixed>  $state
     * @param array<string, string> $keep
     * @return array<string, mixed>
     */
    private function pickSlotVm(array $state, Folder $folder, FolderTypeList $list, array $keep, bool $upload): array
    {
        $names  = array_map(static fn (Folder $f): string => $f->getName(), $this->pickSlotChain($folder));
        $types  = $this->folderTypeLines(FolderRules::create()->of((int) $folder->getId()));
        $videos = $upload && $list->videoTypes !== [];
        $video  = $videos ? $this->pickFieldVideo($state, $folder) : null;

        return [
            'folder'       => [
                'id'   => (int) $folder->getId(),
                'name' => $folder->getName(),
                'up'   => array_slice($names, 0, -1),
                'mode' => $this->docService()->effectiveFolderDeliveryMode($folder),
            ],
            'imageLine'    => $types['image'],
            'videoLine'    => $types['video'],
            // What an MP4 does while the field holds a video: it adds to that one, or why it cannot.
            'videoNote'    => $video instanceof Document
                ? ($types['image'] !== [] ? 'Neue Videos' : 'Neue Dateien') . ' ergänzen «' . $video->getDisplayName() . '».'
                : $video,
            'uploadPolicy' => $upload
                ? $this->pickUploadPolicy('', $types['hint'], $videos ? $this->chunkedHint(ChunkedUploadService::create()->maxBytes()) : '')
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
    private function pickSourceGrid(array $state, FolderTypeList $list, array $keep): array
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
     * The answer for a picture that is already in the slot: the commands of a fresh upload, or why the
     * person cannot use it here; null = no picture (a film has its own window), nothing to add. The mark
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
        if ($doc === null || !MediaField::accepts('image', $doc->getKind())) {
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
        if (!MediaField::accepts('image', $doc->getKind())) {
            return null;
        }
        if (MediaField::refusal($id, ['slot' => $state['slot'], 'public' => $state['public']]) !== null) {
            $why = MediaField::typeRefusal($doc, FolderRules::create()->of((int) $state['slot'])->list)
                ?? ($state['public'] ? MediaField::publicRefusal($doc, $this->docService()) : null);

            return 'Das vorhandene Bild ist hier nicht wählbar' . ($why !== null ? ': ' . $why : '') . '.';
        }
        $service = ImageAdjustService::create();

        return $adjustEach && $service->isAdjustable($doc) && !$service->offers($doc)
            ? 'Das vorhandene Bild darfst du nicht anpassen. Ein Klick darauf wählt es, wie es ist.'
            : null;
    }
}

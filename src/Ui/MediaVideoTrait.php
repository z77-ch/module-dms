<?php
namespace Z77\Module\Dms\Ui;

use Z77\Core\DI,
    Z77\Core\Exception\NotFoundException,
    Z77\Core\Http\Response\FetchResponse,
    Z77\Core\Http\Response\HtmlResponse,
    Z77\Core\Http\Response\JsonResponse,
    Z77\Shared\Attributes\Fetch,
    Z77\Shared\Attributes\HttpMethod,
    Z77\Module\Dms\Content\AreaPlace,
    Z77\Module\Dms\Entities\Document,
    Z77\Module\Dms\Entities\Folder,
    Z77\Module\Dms\Services\ChunkedUploadService,
    Z77\Module\Dms\Services\ChunkUploadException,
    Z77\Module\Dms\Services\VideoAssignRefused,
    Z77\Module\Dms\Services\VideoTypeService,
    Z77\Module\Dms\Videos\VideoSet
;

/**
 * Display videos in the media picker of one folder (DMS-FOLDER-KEY-001 stage 4, board «Picker auf einen
 * Ordner» P4, P6): an MP4 dropped into {@see MediaSlotTrait}'s upload is staged and opens «Video zuordnen»
 * over the picker. The window, the staging and the services are the Drive's ({@see VideoAssignTrait},
 * {@see ChunkedUploadTrait}); the ACTIONS are the picker's own.
 *
 * Why its own: the Drive's `chunk-*` and `video*` actions ask the domain alone and stay ADMIN. An editor
 * comes here, and every action first runs {@see pickVideoPlace()}: the slot is the only target, readable,
 * with a video type; `write` on it; publicly delivered when the field asks for it. No action reads a
 * folder id, and an upload begun for another folder is refused. For a content area whose folder does not exist
 * yet `pick-chunk-begin` makes it; the others then have nothing to work on.
 *
 * The field's video (`value`, sent by `media-field.js`) is the target when it is a display video in the
 * slot: the files ADD to it, for which `write` on the slot is enough (owner 2026-12-30; replacing or
 * removing a stored file takes `manage`: {@see VideoTypeService::inSlot()}). Anything else in the field → a new video. The browser names no other document.
 *
 * One run = one video. A new one that came alone is chosen after «Übernehmen», like a single picture:
 * `dms-pick-fresh {video}` with the staged file, `dms-adjusted {video}` with the answer, `media-pick.js`
 * puts them together and submits the picker's own choice form.
 *
 * URL (host-relative), all with the picker's state in the query (`slot` or `area` / `area_slot`, `target`, `accept`, `public`, `value`):
 * `drive/pick-chunk-begin|append|status|stage|abort` · `drive/pick-video` · `pick-video-frame|apply|discard`.
 */
trait MediaVideoTrait
{
    #[Fetch, HttpMethod('POST')]
    protected function pickChunkBeginAction(): JsonResponse
    {
        return $this->chunkAnswer(function (): array {
            $place = $this->pickChunkPlace(false);
            // Everything but a film goes through `pick-upload` and its policy, never in pieces past it.
            if (!str_ends_with(strtolower((string) DI::getRequest()->getPostParameter('name')), '.' . VideoSet::EXT)) {
                throw new ChunkUploadException('In Teilen kommen hier nur Videos (MP4) an.', 415);
            }
            $folder = $this->pickMakeFolder($place['state'], $place['folder']);
            if (is_string($folder)) {
                throw new ChunkUploadException($folder, 403);
            }

            return $this->chunkBegin((int) $folder->getId());
        });
    }

    #[Fetch, HttpMethod('POST')]
    protected function pickChunkAppendAction(): JsonResponse
    {
        return $this->chunkAnswer(function (): array {
            $this->pickChunkPlace();

            return $this->chunkAppend();
        });
    }

    #[Fetch]
    protected function pickChunkStatusAction(): JsonResponse
    {
        return $this->chunkAnswer(function (): array {
            $this->pickChunkPlace();

            return $this->chunkStatus();
        });
    }

    /** The end of a film: checked, nothing stored; the window opens once the run is over. */
    #[Fetch, HttpMethod('POST')]
    protected function pickChunkStageAction(): JsonResponse
    {
        return $this->chunkAnswer(function (): array {
            $place = $this->pickChunkPlace();

            return $this->chunkStage(function (array $file) use ($place): array {
                // `region`: the window opens only while this picker stands.
                $region   = $this->pickRegion($place['state']['target']);
                $commands = [$this->videoCommand($file['id'], $this->pickVideoMount($place['state'])->urls['window']) + ['region' => $region]];
                // Dropped into the open window: no new run of the picker.
                if (!(bool) DI::getRequest()->getGetParameter('in_window')) {
                    $commands[] = ['action' => 'dms-pick-fresh', 'region' => $region, 'video' => true];
                }

                return $commands;
            });
        });
    }

    #[Fetch, HttpMethod('POST')]
    protected function pickChunkAbortAction(): JsonResponse
    {
        return $this->chunkAnswer(function (): array {
            $this->pickChunkPlace();

            return $this->chunkAbort();
        });
    }

    /** «Video zuordnen» over the picker: for the field's video, else for a new one. */
    #[Fetch, HttpMethod('GET')]
    protected function pickVideoAction(): HtmlResponse|FetchResponse
    {
        $place = $this->pickVideoPlace();
        if (is_string($place)) {
            return $this->fetchError($place);
        }
        $response = $this->videoWindow(self::pickVideoId($place), (int) $place['folder']->getId(), $this->pickVideoMount($place['state']));
        if ($response instanceof HtmlResponse) {
            $this->help->attach('Documents/DriveController/video.help', MediaField::NS, [], 'Hilfe: Video');
        }

        return $response;
    }

    #[Fetch, HttpMethod('POST')]
    protected function pickVideoFrameAction(): FetchResponse
    {
        $request = DI::getRequest();
        $place   = $this->pickVideoPlace();
        if (is_string($place)) {
            return $this->fetchError($place);
        }
        $docId = (int) $request->getPostParameter('doc') ?: null;
        if ($docId !== null && $docId !== self::pickVideoId($place)) {
            return $this->fetchError(self::pickNotTheVideo());
        }
        if ($docId === null) {
            try {
                $this->pickUploadBegunHere((string) $request->getPostParameter('upload_id'), $place['folder']);
            } catch (ChunkUploadException $e) {
                return $this->fetch()->setStatus('error')->setData(['message' => $e->getMessage()]);
            }
        }

        return $this->videoFrame($docId, $this->pickVideoMount($place['state']));
    }

    #[Fetch, HttpMethod('POST')]
    protected function pickVideoApplyAction(): FetchResponse
    {
        $place = $this->pickVideoPlace();
        if (is_string($place)) {
            return $this->fetchError($place);
        }
        $body  = DI::getRequest()->getJsonBody();
        $docId = self::pickVideoId($place);
        if (((int) ($body['doc'] ?? 0) ?: null) !== $docId) {
            return $this->fetchError(self::pickNotTheVideo());
        }

        return $this->videoSave($docId, (int) $place['folder']->getId(), $body, $this->pickVideoMount($place['state']));
    }

    #[Fetch, HttpMethod('POST')]
    protected function pickVideoDiscardAction(): FetchResponse
    {
        $place = $this->pickVideoPlace();

        return is_string($place) ? $this->fetchError($place) : $this->videoDiscard();
    }

    // ── the gate ────────────────────────────────────────────────────────────────

    /**
     * Where a film of this request goes, or why it may not: the checks of the picker's upload
     * ({@see MediaPickerTrait::pickUploadAction()}), a video type, and the field's video.
     *
     * @param bool $first the request that may be the area's first: only there `folder` can be a place to come
     * @return array{state: array<string, mixed>, folder: Folder|AreaPlace, doc: ?Document}|string
     */
    private function pickVideoPlace(bool $first = false): array|string
    {
        $state = $this->pickState();
        if ($state === null || $state['slot'] === null) {
            return 'Ablageort nicht gefunden.';
        }
        $folder = $this->pickSlotFolder($state);
        if (is_string($folder)) {
            return $folder;
        }
        $why = $this->pickUploadRefusal($folder, $state['public']);
        if ($why !== null) {
            return $why;
        }
        if (!MediaField::accepts($state['accept'], 'video')) {
            return 'Dieses Feld nimmt nur Bilder.';
        }
        // A folder without a list has no display videos: a film goes there as a plain file, by `pick-upload`.
        $list = $this->pickSlotRule($folder)->list;
        if ($list === null) {
            $path = $folder instanceof AreaPlace
                ? implode('/', $folder->path)
                : implode('/', array_map(static fn (Folder $f): string => $f->getSlug(), $this->pickSlotChain($folder)));

            return ($path !== '' ? "Für «{$path}»" : 'Für diesen Ordner') . ' ist kein Typ konfiguriert.';
        }
        if ($list->videoTypes === []) {
            return $list->refusal();
        }
        if ($folder instanceof AreaPlace) {
            return $first ? ['state' => $state, 'folder' => $folder, 'doc' => null] : 'Ablageort nicht gefunden.';
        }
        $doc = $this->pickFieldVideo($state, $folder);

        return is_string($doc) ? $doc : ['state' => $state, 'folder' => $folder, 'doc' => $doc];
    }

    /**
     * The video new files add to: the field's, when it is a display video in the slot. Null = there is
     * none, the files become a new one; a string = there is one, and why it takes nothing.
     *
     * @param array<string, mixed> $state
     */
    private function pickFieldVideo(array $state, Folder $folder): Document|string|null
    {
        $doc = $state['value'] !== null ? $this->readableDoc($state['value']) : null;
        if ($doc === null || $doc->isDeleted() || !$doc->isDisplayVideo() || $doc->getFolderId() !== $folder->getId()) {
            return null;
        }
        $name = '«' . $doc->getDisplayName() . '»';
        try {
            VideoTypeService::inSlot((int) $folder->getId())->assertChangeable((int) $doc->getId());
        } catch (NotFoundException) {
            return $name . ' lässt sich nicht ändern. Für ein anderes Video zuerst das Feld mit «Entfernen» leeren.';
        } catch (VideoAssignRefused $e) {
            return $name . ': ' . $e->getMessage();
        }
        $why = $state['public'] ? MediaField::publicRefusal($doc, $this->docService()) : null;

        return $why !== null ? $name . ': ' . $why . '.' : $doc;
    }

    /**
     * {@see pickVideoPlace()} for the chunk endpoints, which refuse by exception.
     *
     * @param bool $begun an upload that has begun goes on; false = it begins, `folder` may be a place to come
     * @return array{state: array<string, mixed>, folder: Folder|AreaPlace, doc: ?Document}
     * @throws ChunkUploadException
     */
    private function pickChunkPlace(bool $begun = true): array
    {
        $place = $this->pickVideoPlace(!$begun);
        if (is_string($place)) {
            throw new ChunkUploadException($place, 403);
        }
        if ($begun) {
            $this->pickUploadBegunHere($this->chunkUploadId(), $place['folder']);
        }

        return $place;
    }

    /** @throws ChunkUploadException unknown, another person's, or begun for another folder */
    private function pickUploadBegunHere(string $uploadId, Folder $folder): void
    {
        if (ChunkedUploadService::create()->folderOf($uploadId) !== $folder->getId()) {
            throw new ChunkUploadException('Diese Datei wurde für einen anderen Ordner hochgeladen.', 409);
        }
    }

    /** @param array{doc: ?Document} $place */
    private static function pickVideoId(array $place): ?int
    {
        return $place['doc'] !== null ? (int) $place['doc']->getId() : null;
    }

    private static function pickNotTheVideo(): string
    {
        return 'Das ist nicht das Video dieses Feldes. Bitte das Fenster neu laden.';
    }

    // ── the window's place ──────────────────────────────────────────────────────

    /** @param array<string, mixed> $state */
    private function pickVideoMount(array $state): VideoMount
    {
        $keep   = $this->pickVideoKeep($state);
        $url    = fn (string $action): string => MediaField::url($this->pickUrl() . '-' . $action, $keep);
        $region = $this->pickRegion($state['target']);

        return new VideoMount(
            urls: [
                'window'  => $url('video'),
                'upload'  => $url('upload'),
                'frame'   => $url('video-frame'),
                'apply'   => $url('video-apply'),
                'discard' => $url('video-discard'),
            ],
            transport: $this->pickVideoTransport($state, true),
            behind: fn (Document $doc): FetchResponse => $this->fetch()
                ->addCommand('refresh-region', ['name' => $region]) // the window closes itself, see videoBehind()
                ->addCommand('dms-adjusted', ['region' => $region, 'id' => (int) $doc->getId(), 'video' => true]),
            videos: VideoTypeService::inSlot((int) $state['slot']),
        );
    }

    /**
     * The `dms-chunk` config of an upload in the picker: films alone, each staged on the picker's endpoints.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function pickVideoTransport(array $state, bool $inWindow = false): array
    {
        return $this->driveChunkTransport(ChunkedUploadService::create()) + [
            'prefix' => 'pick-',
            'query'  => http_build_query($this->pickVideoKeep($state) + ($inWindow ? ['in_window' => '1'] : [])),
            'only'   => '.' . VideoSet::EXT,
            'always' => true,
            'finish' => 'chunk-stage',
        ];
    }

    /**
     * The state the video actions need. Without label and origin: the address must be the same for every
     * file of a run, and the choice is sent by the picker's own form.
     *
     * @param array<string, mixed> $state
     * @return array<string, string>
     */
    private function pickVideoKeep(array $state): array
    {
        return array_diff_key($this->pickKeep($state, \Z77\Core\Http\WindowOrigin::PAGE), ['label' => true]);
    }
}

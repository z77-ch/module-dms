<?php
namespace Z77\Module\Dms\Ui;

use Z77\Core\DI,
    Z77\Core\Exception\NotFoundException,
    Z77\Core\Http\Response\FetchResponse,
    Z77\Core\Http\Response\HtmlResponse,
    Z77\Shared\Attributes\Fetch,
    Z77\Shared\Attributes\HttpMethod,
    Z77\Shared\Upload\UploadPolicy,
    Z77\Shared\ValueObjects\UploadedFile,
    Z77\Module\Dms\Entities\Document,
    Z77\Module\Dms\Images\ComputationBusy,
    Z77\Module\Dms\Services\Authz,
    Z77\Module\Dms\Services\ChunkedUploadService,
    Z77\Module\Dms\Services\ChunkUploadException,
    Z77\Module\Dms\Services\SaveService,
    Z77\Module\Dms\Services\UploadService,
    Z77\Module\Dms\Services\VideoAssignRefused,
    Z77\Module\Dms\Services\VideoTypeService,
    Z77\Module\Dms\Videos\VideoAssignment,
    Z77\Module\Dms\Videos\VideoSet,
    Z77\Module\Dms\Videos\VideoType
;

/**
 * «Video zuordnen» (DMS-VIDEO-TYPE-001, folder-key-bauplan stage 3c, board «Videotyp Drive» V1, V2): the
 * twin of {@see ImageAdjustTrait} for display videos. ONE window: the files of an upload run or of a
 * stored video on one side, the sizes of the video type on the other, the posters, «Übernehmen». The
 * second screen «Poster ändern» belongs to the same window. Mounted with the Drive
 * ({@see DriveControllerTrait}); it is reached by the `dms-video` command of a staged upload
 * ({@see videoCommand()}) and by «Video anpassen …» of a display video.
 *
 * The server is the one that renders: every change in the window (a size, the type, new files)
 * asks {@see videoAction()} again with `part=1` and gets the parts that depend on it. The proposal, the
 * reasons exist once, in {@see VideoAssignment} and the types.
 *
 * Gates (Rule 7): everything goes through {@see VideoTypeService} and {@see ChunkedUploadService}, which
 * judge it again at «Übernehmen» — the uploads are the caller's own and begun for the folder, `write` on
 * the folder for a new video, `manage` on a stored one (the picker: `write` on its folder, {@see VideoTypeService::inSlot()}). Every action is `#[Fetch]`; the POSTs of the window
 * carry the per-entity token besides.
 *
 * URL (host-relative): `drive/video?folder=|doc=&uploads=[&type=&assign=&shown=&fresh=&name=&part=1][&region=]`
 * · `drive/video-frame` (multipart) · `drive/video-apply` · `drive/video-discard`. `region` as in
 * {@see ImageAdjustTrait}: the fetch region that follows «Übernehmen» instead of the Drive's panes.
 * The media picker has actions of its own over the same work ({@see MediaVideoTrait}, {@see VideoMount}).
 *
 * Needs from its host: {@see ImageAdjustTrait} (`adjustRegion()`, `videoTypeLine()`), `groupBase()`, `paneRefresh()`, `humanSize()`,
 * `renderPane()`, and the host base's `html()`, `fetch()`, `fetchError()`, `$layoutManager`, `$messageService`.
 */
trait VideoAssignTrait
{
    /** More uploads than one person may hold open are never his. */
    private const VIDEO_UPLOADS_MAX = 40;

    /** The window, or with `part=1` its changing parts as commands. */
    #[Fetch, HttpMethod('GET')]
    protected function videoAction(): HtmlResponse|FetchResponse
    {
        $request = DI::getRequest();
        $docId   = (int) $request->getGetParameter('doc') ?: null;
        $folder  = (int) $request->getGetParameter('folder');

        return $this->videoWindow($docId, $folder, $this->driveVideoMount($docId, $folder, self::adjustRegion($request->getGetParameter('region'))));
    }

    /** The window for a stored video (`$docId`) or for a new one in `$folder`, at the place it was opened from. */
    private function videoWindow(?int $docId, int $folder, VideoMount $mount): HtmlResponse|FetchResponse
    {
        $request = DI::getRequest();
        $uploads = self::videoUploads($request->getGetParameter('uploads'));
        $type    = $request->getGetParameter('type');
        $type    = is_string($type) && $type !== '' ? $type : null;
        $part    = (bool) $request->getGetParameter('part');

        try {
            $service = $mount->videos;
            $state   = $docId !== null ? $service->stateOf($docId, $uploads, $type) : $service->state($folder, $uploads, $type);
        } catch (NotFoundException) {
            return $this->fetchError($docId !== null ? 'Video anpassen nicht möglich (keine Verwaltungsrechte).' : 'Video zuordnen nicht möglich (fehlendes Recht).');
        } catch (VideoAssignRefused | ChunkUploadException $e) {
            return $this->fetchError($e->getMessage());
        }

        // The person's choice counts for the type it was made in.
        $chosen = $part && $request->getGetParameter('shown') === $state['type']->name
            ? self::videoChoice($request->getGetParameter('assign'))
            : null;
        $fresh = $part ? self::videoUploads($request->getGetParameter('fresh')) : $uploads;
        $vm    = $this->videoVm($state, VideoAssignment::of($state, $chosen, $fresh), $docId);
        if ($part) {
            $name       = $request->getGetParameter('name');
            $vm['name'] = is_string($name) ? $name : $vm['name'];
            $response   = $this->fetch();
            foreach (['head', 'sizes', 'misfits'] as $piece) {
                $response->addCommand('replace-html', ['target' => '#dms-video-' . $piece, 'html' => $this->renderPane('_videoPart', ['part' => $piece, 'video' => $vm])]);
            }

            return $response;
        }

        $response = $this->html(['video' => $vm + $this->videoShell($docId, $folder, $mount) + ['uploads' => $uploads]]);
        $this->layoutManager->addPartials('_video', 'Documents/DriveController', self::DMS_NS);
        foreach (['documents/chunk-upload' => null, 'documents/image-adjust' => null, 'documents/video-assign' => 'dms-video-assign'] as $script => $init) {
            $response->addCommand('load-script', [
                'src'   => $this->layoutManager->resolveJsPath($script, self::DMS_NS),
                'scope' => '[data-z77-popup-body]',
            ] + ($init !== null ? ['init' => $init] : []));
        }
        $response->addCommand('bind-upload', ['selector' => '[data-z77-popup-body]']);

        return $response;
    }

    /**
     * One frame for a poster, one request each (multipart `frame`). With `upload_id` it lies beside the
     * staged file until «Übernehmen». With `doc` and `size` it is the new poster of a stored file, sent
     * after «Übernehmen»: `seen_at` is the stamp of the answer before, the answer carries the next one,
     * and the one marked `last` brings what follows behind the window, also when it was refused.
     */
    #[Fetch, HttpMethod('POST')]
    protected function videoFrameAction(): FetchResponse
    {
        $request = DI::getRequest();
        $docId   = (int) $request->getPostParameter('doc') ?: null;

        return $this->videoFrame($docId, $this->driveVideoMount($docId, 0, self::adjustRegion($request->getPostParameter('region'))));
    }

    private function videoFrame(?int $docId, VideoMount $mount): FetchResponse
    {
        $request = DI::getRequest();
        $frame   = $request->getUploadedFile('frame');
        if ($docId === null) {
            try {
                ChunkedUploadService::create()->frame((string) $request->getPostParameter('upload_id'), $frame ?? new UploadedFile('', '', 0, '', UPLOAD_ERR_NO_FILE));
            } catch (ChunkUploadException | NotFoundException $e) {
                // No flash: a missing poster never stops the video, it is marked in the Drive.
                return $this->fetch()->setStatus('error')->setData(['message' => $e->getMessage()]);
            } catch (\RuntimeException $e) {
                error_log('[dms] poster of a staged video: ' . $e->getMessage());

                return $this->fetch()->setStatus('error');
            }

            return $this->fetch()->setStatus('success');
        }

        if (!$this->videoToken((string) $request->getPostParameter('entity_csrf'), 'document', $docId)) {
            return $this->fetchError('Invalid token');
        }
        $doc    = null;
        $status = 'success';
        $why    = 'nicht angekommen';
        try {
            if ($frame !== null) {
                $doc = $mount->videos->poster(
                    $docId,
                    (string) $request->getPostParameter('size'),
                    $frame,
                    $request->getPostParameter('second'),
                    (string) $request->getPostParameter('seen_at'),
                    self::videoPerson(),
                );
            }
        } catch (VideoAssignRefused | ComputationBusy $e) {
            $why = $e->getMessage();
        } catch (NotFoundException) {
            $why = 'keine Verwaltungsrechte';
        } catch (\RuntimeException $e) {
            error_log("[dms] poster of document {$docId}: " . $e->getMessage());
            $why = 'nicht gespeichert';
        }
        if ($doc === null) {
            $status = 'error';
            $this->messageService->pushFlash('error', 'Poster nicht geändert: ' . $why);
        }

        $behind = (bool) $request->getPostParameter('last') ? $this->readableDoc($docId) : null;
        $answer = $behind !== null ? ($mount->behind)($behind) : $this->fetch();

        return $answer->setStatus($status)->setData($doc !== null ? ['seenAt' => VideoSet::of($doc)?->seenAt] : []);
    }

    /**
     * «Übernehmen». `success {id, seenAt}`; `conflict {message}` when a NEW video's name is taken (the window
     * asks and sends again with `overwrite`); `stale` when the video or its folder's types changed
     * meanwhile (the window loads itself again); `error` stays in the window. With `frames` = the number of
     * stored files whose posters follow the window stays open for them ({@see videoFrameAction()}).
     */
    #[Fetch, HttpMethod('POST')]
    protected function videoApplyAction(): FetchResponse
    {
        $body   = DI::getRequest()->getJsonBody();
        $docId  = (int) ($body['doc'] ?? 0) ?: null;
        $folder = (int) ($body['folder'] ?? 0);

        return $this->videoSave($docId, $folder, $body, $this->driveVideoMount($docId, $folder, self::adjustRegion($body['region'] ?? null)));
    }

    /** @param array<string, mixed> $body the posted choice; the target is the caller's */
    private function videoSave(?int $docId, int $folder, array $body, VideoMount $mount): FetchResponse
    {
        if (!$this->videoToken((string) (is_string($body['entity_csrf'] ?? null) ? $body['entity_csrf'] : ''), $docId !== null ? 'document' : 'folder', $docId ?? $folder)) {
            return $this->fetchError('Invalid token');
        }
        $text   = static fn (string $key): string => is_string($body[$key] ?? null) ? $body[$key] : '';
        $assign = is_array($body['assign'] ?? null) ? $body['assign'] : [];
        $second = $body['second'] ?? null;

        try {
            $service = $mount->videos;
            $doc     = $docId !== null
                ? $service->applyTo($docId, $text('type'), $assign, $text('seen_at'), null, $second, self::videoPerson())
                : $service->apply($folder, $text('type'), $text('name'), $assign, $second, ($body['overwrite'] ?? false) === true, self::videoPerson());
        } catch (VideoAssignRefused $e) {
            if ($e->kind === VideoAssignRefused::INVALID) {
                $this->messageService->pushFlash('error', $e->getMessage());
            }

            return $this->fetch()->setStatus($e->kind === VideoAssignRefused::INVALID ? 'error' : $e->kind)->setData(['message' => $e->getMessage()]);
        } catch (ChunkUploadException | ComputationBusy $e) {
            return $this->fetchError($e->getMessage());
        } catch (NotFoundException) {
            return $this->fetchError('Video nicht gespeichert (fehlendes Recht).');
        } catch (\RuntimeException $e) {
            error_log('[dms] video ' . ($docId !== null ? "document {$docId}" : "folder {$folder}") . ': ' . $e->getMessage());

            return $this->fetchError('Video nicht gespeichert.');
        }

        $this->messageService->pushFlash('success', 'Video «' . $doc->getDisplayName() . '» gespeichert');
        $answer = (int) ($body['frames'] ?? 0) > 0 ? $this->fetch() : ($mount->behind)($doc);

        return $answer->setStatus('success')->setData(['id' => (int) $doc->getId(), 'seenAt' => VideoSet::of($doc)?->seenAt]);
    }

    /** The window was closed: the uploads it still holds go. Another person's or a used id is passed over. */
    #[Fetch, HttpMethod('POST')]
    protected function videoDiscardAction(): FetchResponse
    {
        return $this->videoDiscard();
    }

    private function videoDiscard(): FetchResponse
    {
        $ids = DI::getRequest()->getJsonBody()['ids'] ?? null;
        VideoTypeService::create()->discard(self::videoUploads(is_array($ids) ? implode(',', array_filter($ids, 'is_string')) : ''));

        return $this->fetch()->setStatus('success');
    }

    /**
     * The command of a staged video: the browser collects the ids of the run and opens ONE window. `always`:
     * it runs for the files that arrived although another one was refused.
     *
     * @return array{action: string, id: string, url: string, always: bool}
     */
    private function videoCommand(string $uploadId, string $url): array
    {
        return ['action' => 'dms-video', 'id' => $uploadId, 'url' => $url, 'always' => true];
    }

    /** The window in the Drive: ADMIN actions, the panes (or `$region`) follow. */
    private function driveVideoMount(?int $docId, int $folderId, ?string $region): VideoMount
    {
        $base = $this->groupBase() . '/drive/';

        return new VideoMount(
            urls: [
                'window'  => $this->videoUrl($docId, $folderId, $region),
                'upload'  => $base . 'upload',
                'frame'   => $base . 'video-frame',
                'apply'   => $base . 'video-apply',
                'discard' => $base . 'video-discard',
            ],
            transport: $this->driveChunkTransport(ChunkedUploadService::create()) + ['always' => true, 'finish' => 'chunk-stage', 'doc' => $docId, 'region' => $region],
            behind: fn (Document $doc): FetchResponse => $this->videoBehind($doc, $region),
            videos: VideoTypeService::create(),
            region: $region,
        );
    }

    private function videoUrl(?int $docId, int $folderId, ?string $region = null): string
    {
        return $this->groupBase() . '/drive/video?' . ($docId !== null ? 'doc=' . $docId : 'folder=' . $folderId)
            . ($region !== null ? '&region=' . rawurlencode($region) : '');
    }

    /** «Video anpassen …» of a display video the person may manage, or null. */
    private function videoUrlOf(?Document $doc): ?string
    {
        return $doc !== null && $doc->isDisplayVideo() && Authz::create()->allows('document', (int) $doc->getId(), 'manage')
            ? $this->videoUrl((int) $doc->getId(), (int) $doc->getFolderId())
            : null;
    }

    /**
     * What the Drive's upload form tells the chunked transport: the folders whose MP4 files are staged
     * for the window, and the select that names the chosen one.
     *
     * @param list<array{id: int}> $folderOptions
     * @return array{videoFolders: list<int>, folderField: string}
     */
    private function videoTransport(array $folderOptions): array
    {
        $rules = SaveService::create()->folderRules();
        $ids   = array_column($folderOptions, 'id');

        return [
            'videoFolders' => array_values(array_filter($ids, static fn (int $id): bool => ($rules->of($id)->list?->videoTypes ?? []) !== [])),
            'folderField'  => 'dms-upload-folder',
        ];
    }

    /**
     * The details of a display video: its type while the folder lists it (else the mark says so), and its
     * files in the order of the type's sizes.
     *
     * @return array{videoType: ?string, videoSizes: list<string>}
     */
    private function videoDetails(Document $doc): array
    {
        $set = VideoSet::of($doc);
        if ($set === null) {
            return ['videoType' => null, 'videoSizes' => []];
        }
        $type  = SaveService::create()->folderRules()->of($doc->getFolderId())->videoTypeFor($doc);
        $sizes = [];
        foreach (array_replace(array_intersect_key($type?->sizes ?? [], $set->files), $set->files) as $size => $file) {
            $sizes[] = ucfirst((string) $size) . " {$file['w']} × {$file['h']} · " . $this->humanSize($file['bytes']);
        }

        return ['videoType' => $type !== null ? $this->videoTypeLine($type) : null, 'videoSizes' => $sizes];
    }

    /**
     * The parts that follow the assignment.
     *
     * @param array<string, mixed> $state {@see VideoTypeService::state()}
     * @return array<string, mixed>
     */
    private function videoVm(array $state, VideoAssignment $assignment, ?int $docId): array
    {
        $type = $assignment->type;
        $doc  = $docId !== null ? $this->readableDoc($docId) : null;
        $set  = $doc !== null ? VideoSet::of($doc) : null;
        $rows = [];
        foreach ($assignment->rows() as $row) {
            $file   = $row['file'];
            $stored = $file !== null && $file['stored'];
            $rows[] = [
                'name'     => $row['size']->name,
                'label'    => $row['size']->label(),
                'w'        => $row['size']->width,
                'h'        => $row['size']->height,
                'key'      => $row['key'],
                'options'  => $row['options'],
                'required' => $row['required'],
                'passes'   => $row['passes'],
                'facts'    => $file !== null ? "{$file['w']} × {$file['h']} · " . $this->humanSize($file['bytes']) : '',
                'hints'    => $file['hints'] ?? [],
                'missing'  => $row['missing'],
                // The stage takes the shape of the file, not of the size: the film is shown whole.
                'fileW'    => $file['w'] ?? null,
                'fileH'    => $file['h'] ?? null,
                'duration' => $file['duration'] ?? null,
                // A stored file plays from the gated preview; an upload from the person's own computer.
                'url'      => $stored ? $this->videoFileUrl((int) $docId, $set?->files[substr($file['key'], strlen(VideoTypeService::STORED))]['variant'] ?? null) : null,
                'poster'   => $file !== null && $file['poster'] !== null ? $this->videoFileUrl((int) $docId, $file['poster']) : null,
            ];
        }

        $name = $state['name'];
        if ($docId === null) { // proposed: the name of the largest file
            $files = $state['files'];
            uasort($files, static fn (array $a, array $b): int => $b['w'] * $b['h'] <=> $a['w'] * $a['h']);
            $name = $files !== [] ? pathinfo((string) reset($files)['name'], PATHINFO_FILENAME) : '';
        }

        return [
            'stored'    => $docId !== null,
            'name'      => $name,
            'type'      => $type->name,
            'typeLabel' => $type->label(),
            'typeLine'  => $this->videoTypeLine($type),
            'types'     => array_map(fn (VideoType $t): array => ['name' => $t->name, 'line' => $this->videoTypeLine($t)], $state['types']),
            'rows'      => $rows,
            'missing'   => array_values(array_filter(array_column($rows, 'missing'))),
            'misfits'   => $assignment->misfits(),
            'seenAt'    => $state['seenAt'],
            'posterAt'  => $state['posterAt'],
        ];
    }

    private function videoFileUrl(int $docId, ?string $variant): string
    {
        return $this->groupBase() . '/document/preview?id=' . $docId . ($variant !== null ? '&variant=' . rawurlencode($variant) : '');
    }

    /**
     * What stays while the window is open: addresses, the token, the upload zone.
     *
     * @return array<string, mixed>
     */
    private function videoShell(?int $docId, int $folderId, VideoMount $mount): array
    {
        $folderId = $docId !== null ? (int) $this->readableDoc($docId)?->getFolderId() : $folderId;

        return [
            'docId'      => $docId,
            'folderId'   => $folderId,
            'region'     => $mount->region,
            'entityCsrf' => DI::getCsrfService()->generateEntityToken($docId !== null ? 'document' : 'folder', $docId ?? $folderId),
            'urls'       => array_diff_key($mount->urls, ['upload' => true]),
            'frameMax'   => UploadService::serverMaxBytes(),
            // THE upload component with the chunked transport for every file: nothing is stored by it.
            'uploadPolicy' => new UploadPolicy(
                endpoint: $mount->urls['upload'],
                field:    'files[]',
                multiple: true,
                maxBytes: UploadService::serverMaxBytes(),
                accept:   ['.' . VideoSet::EXT],
                label:    'Dateien hierher ziehen',
                hint:     $this->chunkedHint(ChunkedUploadService::create()->maxBytes()),
            ),
            'transport'  => $mount->transport,
        ];
    }

    /**
     * What follows behind the window: the Drive's panes, or the region it was opened for. Over a region the
     * window closes itself on the answer (`video-assign.js`): `close-modal` would close the popup in front,
     * which is the form below once the person has closed the window.
     */
    private function videoBehind(Document $doc, ?string $region): FetchResponse
    {
        return $region === null
            ? $this->paneRefresh($doc->getFolderId(), (int) $doc->getId())
            : $this->fetch()->addCommand('refresh-region', ['name' => $region]);
    }

    private function videoToken(string $token, string $entity, int $id): bool
    {
        return DI::getCsrfService()->validateEntityToken(trim($token), $entity, $id);
    }

    private static function videoPerson(): ?int
    {
        $user = DI::getAuthService()->getCurrentUser();

        return $user !== null && $user->isBackendRealm() && is_int($user->getId()) ? $user->getId() : null;
    }

    /** @return list<string> the upload ids of a CSV, each once */
    private static function videoUploads(mixed $csv): array
    {
        $ids = is_string($csv) ? explode(',', $csv) : [];

        return array_slice(array_values(array_unique(array_filter($ids, static fn (string $id): bool => preg_match('/^[0-9a-f]{32}$/D', $id) === 1))), 0, self::VIDEO_UPLOADS_MAX);
    }

    /** @return array<string, string> size => key from «mobile:<upload id>,desktop:stored:desktop», the first mention wins */
    private static function videoChoice(mixed $csv): array
    {
        $chosen = [];
        foreach (is_string($csv) && $csv !== '' ? explode(',', $csv) : [] as $pair) {
            [$size, $key] = explode(':', $pair, 2) + [1 => ''];
            if ($size !== '' && $key !== '') {
                $chosen[$size] ??= $key;
            }
        }

        return $chosen;
    }
}

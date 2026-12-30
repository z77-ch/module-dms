<?php
namespace Z77\Module\Dms\Ui;

use Z77\Core\DI,
    Z77\Core\Exception\NotFoundException,
    Z77\Core\Http\Response\JsonResponse,
    Z77\Shared\Attributes\Fetch,
    Z77\Shared\Attributes\HttpMethod,
    Z77\Module\Dms\Entities\Document,
    Z77\Module\Dms\Services\ChunkedUploadService,
    Z77\Module\Dms\Services\ChunkUploadException,
    Z77\Module\Dms\Services\DuplicateUploadException,
    Z77\Module\Dms\Services\NameConflictException
;

/**
 * The endpoints of the chunked upload (F3) — mount them in ANY controller with
 * `use ChunkedUploadTrait;`. The Drive does (through {@see DriveControllerTrait}); a project
 * page that lets members upload into the DMS does the same in its own controller. The
 * browser side is `documents/chunk-upload.js` (`Z77ChunkUpload.upload(file, {base, …})`,
 * `base` = this controller's URL).
 *
 * **Protection is the domain's, not this trait's.** Every action ends in
 * {@see ChunkedUploadService}, which gates `write` on the target folder for the SESSION
 * principal (Authz) and answers «not found» to anyone but the identity that began the
 * upload. The host controller only decides the URL and the coarse role (who reaches the
 * page at all). For a member that means: the member session must be the identity that
 * holds folder `write` — through a role ACE on the folder for a role the project names in
 * `dmsConfig['principalRolesHook']` (F1; `Principal::fromAuthUser` + `PrincipalRoles`).
 * All actions are `#[Fetch]`: a POST then passes the global CSRF gate (`X-CSRF-Token`
 * header, DMS-SEC-001 rule), which `chunk-upload.js` sends from `meta[name=csrf-token]`.
 *
 * Actions (URL = host controller URL + kebab action), all answer JSON:
 *
 *   POST chunk-begin   folder_id, name, size, [overwrite=1], [show_original=1], [adjust_each=1]
 *                      → {ok:true, uploadId, chunkBytes}
 *   POST chunk-append  upload_id, index, chunk (multipart file, exactly chunkBytes; the last the rest)
 *                      → {ok:true, received:<count>}
 *   GET|POST chunk-status  upload_id → {ok:true, name, size, chunkBytes, chunks, received:[indices]}
 *   POST chunk-finish  upload_id, [overwrite=1], [poster] (multipart image, videos only)
 *                      → {ok:true,  status:"success",   data:{id, name}, commands?}
 *                      → {ok:false, status:"duplicate", data:{message}, error}   (200, identical bytes there)
 *                      → {ok:false, status:"conflict",  data:{message}, error}   (409, upload kept —
 *                        finish again with overwrite=1, no bytes re-sent)
 *   POST chunk-stage   upload_id — the end of a file for a VIDEO TYPE instead of chunk-finish: checked,
 *                      nothing stored, it waits for the window «Video zuordnen» ({@see VideoAssignTrait})
 *                      → {ok:true,  status:"success",   data:{id:<upload_id>, name}, commands?}; may be repeated
 *   POST chunk-abort   upload_id → {ok:true}
 *
 *   Any refusal: {ok:false, status:"error", error:"<German message>", data:{message}} with
 *   400 / 403 / 404 / 409 / 413 / 415 / 429 / 500 / 507 — never a stack trace.
 *
 * A host may add envelope commands to a successful finish by overriding
 * {@see chunkUploadCommands()} (the Drive refreshes its panes and closes the modal), and to a staged
 * video by overriding {@see chunkStageCommands()} (the Drive opens the window).
 *
 * The using class MUST provide `json()` (AbstractBaseController).
 */
trait ChunkedUploadTrait
{
    #[Fetch, HttpMethod('POST')]
    protected function chunkBeginAction(): JsonResponse
    {
        return $this->chunkAnswer(function (): array {
            $request  = DI::getRequest();
            $folderId = (int) $request->getPostParameter('folder_id');
            if ($folderId <= 0) {
                throw new ChunkUploadException(t('dms.upload.chooseFolder'), 400);
            }

            return $this->chunkBegin(
                $folderId,
                (bool) $request->getPostParameter('overwrite'),
                (bool) $request->getPostParameter('show_original'),
                (bool) $request->getPostParameter('adjust_each'), // «Bilder einzeln anpassen» (stage 5)
            );
        });
    }

    #[Fetch, HttpMethod('POST')]
    protected function chunkAppendAction(): JsonResponse
    {
        return $this->chunkAnswer($this->chunkAppend(...));
    }

    #[Fetch]
    protected function chunkStatusAction(): JsonResponse
    {
        return $this->chunkAnswer($this->chunkStatus(...));
    }

    #[Fetch, HttpMethod('POST')]
    protected function chunkFinishAction(): JsonResponse
    {
        return $this->chunkAnswer(function (): array {
            $request   = DI::getRequest();
            $overwrite = $request->getPostParameter('overwrite');
            $doc       = ChunkedUploadService::create()->finish(
                $this->chunkUploadId(),
                $overwrite === null ? null : (bool) $overwrite,
                $request->getUploadedFile('poster'),
            );

            $answer   = ['ok' => true, 'status' => 'success', 'data' => ['id' => (int) $doc->getId(), 'name' => $doc->getOriginalName()]];
            // Saved, but the image type's sizes are missing (DMS-IMAGE-OUT-001): the row says why.
            $warning = \Z77\Module\Dms\Services\SaveService::imageFailure((int) $doc->getId());
            if ($warning !== null) {
                $answer['data']['warning'] = $warning;
            }
            $commands = $this->chunkUploadCommands($doc);
            if ($commands !== []) {
                $answer['commands'] = $commands;
            }

            return $answer;
        });
    }

    #[Fetch, HttpMethod('POST')]
    protected function chunkStageAction(): JsonResponse
    {
        return $this->chunkAnswer(fn (): array => $this->chunkStage($this->chunkStageCommands(...)));
    }

    #[Fetch, HttpMethod('POST')]
    protected function chunkAbortAction(): JsonResponse
    {
        return $this->chunkAnswer($this->chunkAbort(...));
    }

    // The work behind the actions, for a host that asks more before it (the media picker's own
    // actions, {@see MediaVideoTrait}): the same request fields, the same answers.

    /** The upload of the posted `name` and `size` into $folderId, which the caller names. */
    private function chunkBegin(int $folderId, bool $overwrite = false, bool $showOriginal = false, bool $adjustEach = false): array
    {
        $request = DI::getRequest();
        $size    = (string) $request->getPostParameter('size');
        if (!ctype_digit($size) || strlen($size) > 18) {
            throw new ChunkUploadException(t('dms.upload.invalidSize'), 400);
        }

        $service  = ChunkedUploadService::create();
        $uploadId = $service->begin($folderId, (string) $request->getPostParameter('name'), (int) $size, $overwrite, $showOriginal, $adjustEach);

        return ['ok' => true, 'uploadId' => $uploadId, 'chunkBytes' => $service->chunkBytes()];
    }

    private function chunkAppend(): array
    {
        $request = DI::getRequest();
        $index   = (string) $request->getPostParameter('index');
        $chunk   = $request->getUploadedFile('chunk');
        if (!ctype_digit($index) || strlen($index) > 9) {
            throw new ChunkUploadException(t('dms.upload.invalidIndex'), 400);
        }
        if ($chunk === null || !$chunk->isOk()) {
            throw new ChunkUploadException(t('dms.upload.chunkMissing'), 400);
        }

        $received = ChunkedUploadService::create()->append(
            $this->chunkUploadId(),
            (int) $index,
            $chunk,
            (string) $request->getPostParameter('sha256'), // the browser's hash of this chunk
        );

        return ['ok' => true, 'received' => $received];
    }

    private function chunkStatus(): array
    {
        return ['ok' => true] + ChunkedUploadService::create()->status($this->chunkUploadId());
    }

    /** @param \Closure(array<string, mixed>): list<array<string, mixed>> $commands as {@see chunkStageCommands()} */
    private function chunkStage(\Closure $commands): array
    {
        $file     = ChunkedUploadService::create()->stage($this->chunkUploadId());
        $answer   = ['ok' => true, 'status' => 'success', 'data' => ['id' => $file['id'], 'name' => $file['name']]];
        $commands = $commands($file);

        return $commands !== [] ? $answer + ['commands' => $commands] : $answer;
    }

    private function chunkAbort(): array
    {
        ChunkedUploadService::create()->abort($this->chunkUploadId());

        return ['ok' => true];
    }

    /**
     * Envelope commands a successful finish carries (`[['action' => …, …], …]`, the
     * {@see \Z77\Core\Http\Response\EnvelopeFields::addCommand} shape). None by default;
     * the host overrides it.
     *
     * @return list<array<string, mixed>>
     */
    protected function chunkUploadCommands(Document $doc): array
    {
        return [];
    }

    /**
     * Envelope commands a staged video carries; none by default, the host with the window overrides it.
     *
     * @param array{id: string, folderId: int, name: string, bytes: int, info: \Z77\Module\Dms\Videos\VideoInfo, frame: bool} $file
     * @return list<array<string, mixed>>
     */
    protected function chunkStageCommands(array $file): array
    {
        return [];
    }

    /** The upload id from the query (status via GET) or the body; validated by the service. */
    private function chunkUploadId(): string
    {
        $request = DI::getRequest();

        return (string) ($request->getPostParameter('upload_id') ?? $request->getGetParameter('upload_id') ?? '');
    }

    /** Runs one action and turns every failure into the JSON refusal of the contract. */
    private function chunkAnswer(\Closure $work): JsonResponse
    {
        try {
            return $this->json($work());
        } catch (ChunkUploadException $e) {
            $code = $e->getCode();
            return $this->chunkRefusal($e->getMessage(), is_int($code) && $code >= 400 && $code < 600 ? $code : 400, $e->retry);
        } catch (NotFoundException) {
            // Authz never says whether a folder exists (DMS model) — neither does this.
            return $this->chunkRefusal(t('dms.upload.folderNotFound'), 404);
        } catch (DuplicateUploadException $e) {
            return $this->json(['ok' => false, 'status' => 'duplicate', 'error' => $e->getMessage(),
                                'data' => ['message' => $e->getMessage()]]);
        } catch (NameConflictException $e) {
            return $this->json(['ok' => false, 'status' => 'conflict', 'error' => $e->getMessage(),
                                'data' => ['message' => $e->getMessage()]], 409);
        } catch (\RuntimeException $e) {
            // The domain's own refusals for the user are in the reader's language (sealed, retention); the
            // technical ones carry their class as a prefix («UploadService: …») — those are
            // logged and answered in words a user can act on.
            $message = $e->getMessage();
            if (preg_match('/^[A-Za-z]+: /', $message) !== 1) {
                return $this->chunkRefusal($message, 422);
            }
            error_log('[dms] chunked upload: ' . $message);
            return $this->chunkRefusal(match (true) {
                str_contains($message, 'is not allowed') => t('dms.upload.typeNotAllowed'),
                str_contains($message, 'memory')         => t('dms.upload.imageTooLarge'),
                default                                  => t('dms.upload.notSaved'),
            }, str_contains($message, 'is not allowed') ? 415 : 500);
        } catch (\Throwable $e) {
            error_log('[dms] chunked upload: ' . $e);
            return $this->chunkRefusal(t('dms.upload.notSaved'), 500);
        }
    }

    /** `retry: true` = the client may send the same chunk again (hash mismatch). */
    private function chunkRefusal(string $message, int $status, bool $retry = false): JsonResponse
    {
        $body = ['ok' => false, 'status' => 'error', 'error' => $message, 'data' => ['message' => $message]];
        if ($retry) {
            $body['retry'] = true;
        }

        return $this->json($body, $status);
    }
}

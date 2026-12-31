<?php
namespace Z77\Module\Dms\Ui;

use Z77\Core\DI,
    Z77\Core\Exception\NotFoundException,
    Z77\Core\Http\Response\BytesResponse,
    Z77\Core\Http\Response\FetchResponse,
    Z77\Core\Http\Response\HtmlResponse,
    Z77\Shared\Attributes\Fetch,
    Z77\Shared\Attributes\HttpMethod,
    Z77\Shared\Upload\ImageHint,
    Z77\Module\Dms\Entities\Document,
    Z77\Module\Dms\Images\ComputationBusy,
    Z77\Module\Dms\Images\DocumentKind,
    Z77\Module\Dms\Images\ImageProfile,
    Z77\Module\Dms\Passes\PassType,
    Z77\Module\Dms\Services\ImageAdjustRefused,
    Z77\Module\Dms\Services\ImageAdjustService,
    Z77\Module\Dms\Types\FolderRule,
    Z77\Module\Dms\Types\FolderTypeList,
    Z77\Module\Dms\Videos\VideoType
;

/**
 * «Bild anpassen» in the Drive (DMS-IMAGE-OUT-001 stage 5, image-tool-bauplan §8, §10, board
 * «Bildwerkzeug Drive» 3a / 3b): the dialog with its two steps — «Ausschnitt wählen» on a large
 * picture of its own, then «Vorschau», the comparison of the cropped original with our version —
 * and the requests behind it. Reached after an upload with «Bilder einzeln anpassen» on (the
 * upload answer's `dms-adjust` command, one queue for the run: «2 von 10») and later from a
 * document's details and ⋮ menu. Mounted with the Drive ({@see DriveControllerTrait}).
 *
 * Gates: every action needs `manage` on the document ({@see ImageAdjustService}, a denial reads
 * as not found). The dialog is fetched (`#[Fetch]`); its POSTs carry the per-entity token AND
 * pass the global CSRF gate (`#[Fetch]`, DMS-SEC-001). The two picture addresses (`adjust-stage`,
 * `adjust-file`) are plain GETs an `<img>` can load — no state changes there besides the cache
 * of the stage — and serve only files of the document's own preview directory by a name the
 * service wrote.
 *
 * In a folder whose list has several image types, step 1 carries the select «Bildtyp»
 * (DMS-FOLDER-KEY-001): a change fetches the dialog again with `type=<name>`, the server draws the
 * frame of that type, and `image_type` rides along with preview and «Übernehmen». The service takes
 * only a name of the folder's list.
 *
 * `known` names the pictures of the queue that were in the folder before the upload (the picker takes the
 * existing one instead of a second copy, owner 2026-12-30): the dialog then says that a change shows
 * wherever the picture is used. It is only that sentence; no gate asks it.
 *
 * `take=1` (the picker's «Aus dem Drive», DMS-DRIVE-TAKE-001): the picture is not in the folder yet, the
 * dialog works on its source and «Übernehmen» makes the copy. Every request then carries the picker's state in
 * its address, and {@see MediaSlotTrait::pickTaking()} judges folder and source anew; the source needs `read`,
 * the folder `write`. Closed without «Übernehmen» nothing was stored.
 *
 * URL (host-relative): `drive/adjust?ids=&pos=&region=&known=&type=` · `drive/adjust-apply` · `drive/adjust-preview`
 * · `drive/adjust-stage?id=` · `drive/adjust-file?id=&f=` · `drive/adjust-discard`.
 *
 * Behind the dialog: the Drive's panes follow every «Übernehmen». A queue opened with `region`
 * (the media picker's upload, owner 2026-12-28: the picker's upload is equipped like the Drive's)
 * refreshes THAT fetch region instead (`refresh-region` — the picker's grid reloads by its own
 * address, which the picker judges again), and at the end only the dialog closes: the picker
 * window below stays, so the person goes on and chooses the picture. The name is only a DOM name
 * ({@see adjustRegion()}); the gates are the same for every caller.
 */
trait ImageAdjustTrait
{
    /** The longest queue one upload run hands over (the upload component's own cap is far below). */
    private const ADJUST_QUEUE_MAX = 200;

    /** The dialog for picture `pos` of the queue `ids` (one id from a document, many after an upload). */
    #[Fetch, HttpMethod('GET')]
    protected function adjustAction(): HtmlResponse|FetchResponse
    {
        $request = DI::getRequest();
        $asked   = (string) ($request->getGetParameter('ids') ?? $request->getGetParameter('id') ?? '');

        try {
            $take = $this->adjustTaking((int) $asked);
            $ids  = $take !== null ? [(int) $asked] : $this->adjustQueue($asked); // one picture is taken at a time
            if ($ids === []) {
                return $this->fetchError('Kein Bild zum Anpassen gefunden.');
            }
            $pos = max(0, min(count($ids) - 1, (int) $request->getGetParameter('pos')));

            return $this->adjustDialog($ids, $pos, self::adjustRegion($request->getGetParameter('region')), self::adjustType($request->getGetParameter('type')), self::adjustKnown($request->getGetParameter('known'), $ids), $take);
        } catch (NotFoundException) {
            return $this->fetchError('Kein Bild zum Anpassen gefunden.');
        } catch (ImageAdjustRefused $e) {
            return $this->fetchError($e->getMessage());
        }
    }

    /**
     * «Übernehmen»: crop and values validated and computed ({@see ImageAdjustService::apply()}).
     * Answers `dms-adjust-next` for the next picture of the queue (the dialog stays, the panes behind refresh) or, at
     * the end of the queue, the panes and the dialog closed — with `region`, that region instead
     * of the panes ({@see adjustBehind()}). A refusal stays in the dialog.
     */
    #[Fetch, HttpMethod('POST')]
    protected function adjustApplyAction(): FetchResponse
    {
        $body = DI::getRequest()->getJsonBody();
        $id   = (int) ($body['id'] ?? 0);
        $doc  = $this->readableDoc($id);
        if ($doc === null) {
            return $this->fetchError('Dokument nicht gefunden');
        }
        if (!DI::getCsrfService()->validateEntityToken(trim((string) ($body['entity_csrf'] ?? '')), 'document', $id)) {
            return $this->fetchError('Invalid token');
        }
        $user = DI::getAuthService()->getCurrentUser();
        $by   = $user !== null && $user->isBackendRealm() && is_int($user->getId()) ? $user->getId() : null;

        $take   = null;
        $values = [
            $id,
            $this->adjustCrop($body),
            (string) ($body['format'] ?? ''),
            (string) ($body['quality'] ?? ''),
            (string) ($body['sharpen'] ?? ''),
            (string) ($body['seen_at'] ?? ''),
            $by,
            self::adjustType($body['image_type'] ?? null),
        ];
        try {
            $take = $this->adjustTaking($id);
            $doc  = $take !== null ? $take['service']->copy(...[...$values, $take['folderId']]) : ImageAdjustService::create()->apply(...$values);
        } catch (ImageAdjustRefused $e) {
            // The dialog stays open with what the person set; the reason in the flash.
            $this->messageService->pushFlash('error', $e->getMessage());
            return $this->fetch()->setStatus($e->kind === ImageAdjustRefused::STALE ? 'stale' : 'error')->setData(['message' => $e->getMessage()]);
        } catch (ComputationBusy $e) {
            return $this->fetchError($e->getMessage());
        } catch (NotFoundException) {
            return $this->fetchError($take !== null ? 'Dieses Bild gibt es hier nicht (mehr). Bitte neu wählen.' : 'Bild anpassen nicht möglich (keine Verwaltungsrechte).');
        } catch (\RuntimeException $e) {
            error_log("[dms] adjust of document {$id}: " . $e->getMessage());
            return $this->fetchError($take !== null ? $e->getMessage() : 'Fassungen konnten nicht gerechnet werden. Das Bild bleibt, wie es war.');
        }
        if ($take !== null) {
            return $this->adjustTaken($id, $doc, self::adjustRegion($body['region'] ?? null));
        }

        $this->messageService->pushFlash('success', 'Bild «' . $doc->getDisplayName() . '» angepasst');
        $ids    = $this->adjustQueue((string) ($body['ids'] ?? ''));
        $region = self::adjustRegion($body['region'] ?? null);
        $next   = array_search($id, $ids, true);
        if ($next !== false && $next + 1 < count($ids)) {
            // Not the dialog itself: HTML goes into the popup in front, and that is another form when the
            // person has closed this dialog meanwhile. The script asks for it and knows where it may stand.
            $response = $this->fetch();
            foreach ($this->adjustBehind($doc, $region) as $command) {
                $action = $command['action'];
                unset($command['action']);
                $response->addCommand($action, $command);
            }

            return $response->addCommand('dms-adjust-next', ['id' => $id, 'url' => $this->adjustUrl($ids, $region, self::adjustKnown($body['known'] ?? null, $ids)) . ($next + 1)]);
        }
        if ($region === null) {
            return $this->paneRefresh($doc->getFolderId(), $id);
        }

        // Only the dialog of THIS picture closes, the picker stays for the choice. Not `close-modal`: the
        // person may have closed the dialog meanwhile, and the popup in front is then the form below.
        return $this->fetch()
            ->addCommand('refresh-region', ['name' => $region])
            ->addCommand('dms-adjust-close', ['id' => $id])
            ->addCommand('dms-adjusted', ['region' => $region, 'id' => $id]);
    }

    /**
     * What a `take=1` request works with, null = the document of the request itself is adjusted.
     *
     * @return array{service: ImageAdjustService, query: string, notice: ?string, folderId: \Closure(): int}|null
     * @throws ImageAdjustRefused
     */
    private function adjustTaking(int $id): ?array
    {
        if (DI::getRequest()->getGetParameter('take') !== '1') {
            return null;
        }

        // A host may mount the Drive without the picker: nothing is taken there.
        return method_exists($this, 'pickTaking') ? $this->pickTaking($id) : throw new ImageAdjustRefused('Ablageort nicht gefunden.');
    }

    /** The answer once a source was copied: its dialog closes, the picker hears of the copy (`take` = the source). */
    private function adjustTaken(int $sourceId, Document $copy, ?string $region): FetchResponse
    {
        $id      = (int) $copy->getId();
        $failure = \Z77\Module\Dms\Services\SaveService::imageFailure($id);
        $this->messageService->pushFlash($failure === null ? 'success' : 'error', 'Bild «' . $copy->getDisplayName() . '» übernommen' . ($failure !== null ? '. ' . $failure : ''));

        return $this->fetch()
            ->setStatus('success')
            ->setData(['id' => $id, 'name' => $copy->getDisplayName()])
            ->addCommand('refresh-region', ['name' => (string) $region])
            ->addCommand('dms-adjust-close', ['id' => $sourceId])
            ->addCommand('dms-adjusted', ['region' => (string) $region, 'id' => $id, 'take' => $sourceId]);
    }

    /**
     * The comparison for the dialog's values (step «Vorschau»): `success {original, ours}` with
     * the two pictures' addresses and weights, `throttled {message}` when the person asked too
     * often, an error otherwise. Nothing is stored on the document.
     */
    #[Fetch, HttpMethod('POST')]
    protected function adjustPreviewAction(): FetchResponse
    {
        $body = DI::getRequest()->getJsonBody();
        $id   = (int) ($body['id'] ?? 0);
        if ($this->readableDoc($id) === null) {
            return $this->fetchError('Dokument nicht gefunden');
        }
        if (!DI::getCsrfService()->validateEntityToken(trim((string) ($body['entity_csrf'] ?? '')), 'document', $id)) {
            return $this->fetchError('Invalid token');
        }

        try {
            $take = $this->adjustTaking($id);
            $out  = ($take['service'] ?? ImageAdjustService::create())->preview(
                $id,
                $this->adjustCrop($body),
                (string) ($body['format'] ?? ''),
                (string) ($body['quality'] ?? ''),
                (string) ($body['sharpen'] ?? ''),
                self::adjustType($body['image_type'] ?? null),
            );
        } catch (ImageAdjustRefused $e) {
            return $this->fetch()->setStatus($e->kind === ImageAdjustRefused::THROTTLED ? 'throttled' : 'error')->setData(['message' => $e->getMessage()]);
        } catch (ComputationBusy $e) {
            return $this->fetch()->setStatus('busy')->setData(['message' => $e->getMessage()]);
        } catch (NotFoundException) {
            return $this->fetchError('Bild anpassen nicht möglich (keine Verwaltungsrechte).');
        } catch (\RuntimeException $e) {
            error_log("[dms] adjust preview of document {$id}: " . $e->getMessage());
            return $this->fetch()->setStatus('error')->setData(['message' => 'Die Vorschau liess sich nicht rechnen.']);
        }

        $file = $this->groupBase() . '/drive/adjust-file?id=' . $id . ($take !== null ? '&' . $take['query'] : '') . '&f=';
        $out['original']['url'] = $file . rawurlencode($out['original']['name']);
        $out['ours']['url']     = $file . rawurlencode($out['ours']['name']);
        unset($out['original']['name'], $out['ours']['name']);

        return $this->fetch()->setStatus('success')->setData($out);
    }

    /** The picture of step 1 (whole picture, large box), computed once and kept with the preview files. */
    #[HttpMethod('GET')]
    protected function adjustStageAction(): BytesResponse
    {
        $id = (int) DI::getRequest()->getGetParameter('id');
        if ($this->readableDoc($id) === null) {
            throw new NotFoundException('Nicht gefunden.');
        }
        try {
            $file = ($this->adjustTaking($id)['service'] ?? ImageAdjustService::create())->stage($id);
        } catch (ImageAdjustRefused | ComputationBusy $e) {
            throw new NotFoundException($e->getMessage());
        }

        return $this->bytes((string) file_get_contents($file['path']), 'ausschnitt', $file['mime']);
    }

    /** One file of the comparison, by the name the preview answer gave. */
    #[HttpMethod('GET')]
    protected function adjustFileAction(): BytesResponse
    {
        $id   = (int) DI::getRequest()->getGetParameter('id');
        $name = (string) DI::getRequest()->getGetParameter('f');
        if ($this->readableDoc($id) === null) {
            throw new NotFoundException('Nicht gefunden.');
        }
        try {
            $file = ($this->adjustTaking($id)['service'] ?? ImageAdjustService::create())->file($id, $name); // gated, the name checked
        } catch (ImageAdjustRefused $e) {
            throw new NotFoundException($e->getMessage());
        }

        return $this->bytes((string) file_get_contents($file['path']), 'vorschau', $file['mime']);
    }

    /** The dialog was closed or moved on without «Übernehmen»: its preview files go. */
    #[Fetch, HttpMethod('POST')]
    protected function adjustDiscardAction(): FetchResponse
    {
        $body = DI::getRequest()->getJsonBody();
        $id   = (int) ($body['id'] ?? 0);
        if ($this->readableDoc($id) === null) {
            return $this->fetchError('Dokument nicht gefunden');
        }
        if (!DI::getCsrfService()->validateEntityToken(trim((string) ($body['entity_csrf'] ?? '')), 'document', $id)) {
            return $this->fetchError('Invalid token');
        }
        try {
            ($this->adjustTaking($id)['service'] ?? ImageAdjustService::create())->discard($id);
        } catch (NotFoundException | ImageAdjustRefused) {
            return $this->fetchError('Dokument nicht gefunden');
        }

        return $this->fetch()->setStatus('success');
    }

    /**
     * The dialog of one picture of the queue. `$region`: the fetch region it refreshes after
     * «Übernehmen» (carried by its form and by «Nächstes Bild»), null = the Drive's panes. `$typeName`:
     * the type the person chose in the select «Bildtyp», null = the picture's own.
     *
     * @param list<int> $ids
     * @param list<int> $known the pictures of the queue that were already in the folder
     * @param array{service: ImageAdjustService, query: string, notice: ?string, folderId: \Closure(): int}|null $take
     * @throws NotFoundException|ImageAdjustRefused
     */
    private function adjustDialog(array $ids, int $pos, ?string $region = null, ?string $typeName = null, array $known = [], ?array $take = null): HtmlResponse
    {
        $id    = $ids[$pos];
        $state = ($take['service'] ?? ImageAdjustService::create())->state($id, $typeName);
        $query = $take['query'] ?? '';
        $url   = $this->adjustUrl($ids, $region, $known, $query);
        $post  = $query !== '' ? '?' . $query : '';
        /** @var Document $doc */
        $doc   = $state['doc'];
        /** @var ImageProfile $type */
        $type  = $state['type'];

        $response = $this->html([
            'adjust' => $state + [
                'typeLabel'  => $this->imageTypeName($type),
                'typeLine'   => $this->imageTypeLine($type),
                'counter'    => count($ids) > 1 ? ($pos + 1) . ' von ' . count($ids) : '',
                'file'       => $doc->getDisplayName() . ', ' . $doc->getWidth() . ' × ' . $doc->getHeight() . ' Pixel, ' . $this->humanSize($doc->getSizeBytes()),
                'idsCsv'     => implode(',', $ids),
                'pos'        => $pos,
                'nextUrl'    => $pos + 1 < count($ids) ? $url . ($pos + 1) : null,
                // The select «Bildtyp»: name => «Kachel quer · 1600 × 1100»; [] = one type, no select.
                'typeOptions' => count($state['types']) > 1
                    ? array_combine(
                        array_map(static fn (ImageProfile $t): string => $t->name, $state['types']),
                        array_map(fn (ImageProfile $t): string => $this->imageTypeLine($t, false), $state['types']),
                    )
                    : [],
                'typeChosen' => $typeName !== null,
                'typeUrl'    => $url . $pos . '&type=',
                'region'     => $region,
                'known'      => implode(',', $known),
                'notice'     => implode(' ', array_filter([
                    in_array($id, $known, true) ? 'Dieses Bild war schon im Ordner. Was du hier änderst, gilt überall, wo es verwendet wird.' : null,
                    $take !== null ? $take['notice'] : ($region !== null ? MediaField::copyNotice($doc) : null),
                ])) ?: null,
                'stageUrl'   => $this->groupBase() . '/drive/adjust-stage?id=' . $id . ($query !== '' ? '&' . $query : ''),
                'applyUrl'   => $this->groupBase() . '/drive/adjust-apply' . $post,
                'previewUrl' => $this->groupBase() . '/drive/adjust-preview' . $post,
                'discardUrl' => $this->groupBase() . '/drive/adjust-discard' . $post,
                'entityCsrf' => DI::getCsrfService()->generateEntityToken('document', $id),
                'qualities'  => ImageAdjustService::QUALITY_STEPS,
            ],
        ]);
        $this->layoutManager->addPartials('_adjust', 'Documents/DriveController', self::DMS_NS);
        $response->addCommand('load-script', [
            'src'   => $this->layoutManager->resolveJsPath('documents/image-adjust', self::DMS_NS),
            'init'  => 'dms-image-adjust',
            'scope' => '[data-z77-popup-body]',
        ]);

        return $response;
    }

    /**
     * The address of the queue's dialogs, up to the position.
     *
     * @param list<int> $ids
     * @param list<int> $known
     * @param string    $query the state of a `take=1` queue, '' = none
     */
    private function adjustUrl(array $ids, ?string $region, array $known = [], string $query = ''): string
    {
        return $this->groupBase() . '/drive/adjust?ids=' . implode(',', $ids) . ($region !== null ? '&region=' . rawurlencode($region) : '')
            . ($known !== [] ? '&known=' . implode(',', $known) : '') . ($query !== '' ? '&' . $query : '') . '&pos=';
    }

    /**
     * The `known` CSV of a request, only pictures of the queue.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private static function adjustKnown(mixed $value, array $ids): array
    {
        return is_string($value) ? array_values(array_intersect($ids, array_map('intval', explode(',', $value)))) : [];
    }

    /**
     * The adjustable documents behind an `ids` CSV, in its order, de-duplicated and capped —
     * readable, an image of an image-type folder, `manage` ({@see ImageAdjustService::offers()}).
     *
     * @return list<int>
     */
    private function adjustQueue(string $csv): array
    {
        $service = ImageAdjustService::create();
        $ids     = [];
        foreach (array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', $csv)), static fn (int $v): bool => $v > 0))), 0, self::ADJUST_QUEUE_MAX) as $id) {
            $doc = $this->readableDoc($id);
            if ($doc !== null && $service->offers($doc)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * What follows behind the dialog after «Übernehmen» while the queue goes on: the Drive's panes
     * for the picture's folder, or the region the queue was opened for.
     *
     * @return list<array<string, mixed>>
     */
    private function adjustBehind(Document $doc, ?string $region): array
    {
        if ($region !== null) {
            return [['action' => 'refresh-region', 'name' => $region]];
        }

        return $this->paneCommands($this->buildViewModel($doc->getFolderId(), (int) $doc->getId()));
    }

    /**
     * The fetch region a queue refreshes instead of the Drive's panes — a plain DOM name
     * (`dms-pick-<field>-list`), else null. It only names what the page reloads by its own
     * address, so nothing else is trusted; the pattern keeps it a valid attribute value for the
     * selector `refresh-region` builds.
     */
    private static function adjustRegion(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,127}$/', $value) === 1 ? $value : null;
    }

    /** The type name of a request, null for none — whether the folder has it is the service's question. */
    private static function adjustType(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return array<string, string>|null the posted crop fields, null when none came */
    private function adjustCrop(array $body): ?array
    {
        $crop = [];
        foreach (['x', 'y', 'w', 'h'] as $key) {
            $value = $body['crop_' . $key] ?? null;
            if ($value !== null && $value !== '') {
                $crop[$key] = is_scalar($value) ? (string) $value : '';
            }
        }

        return $crop === [] ? null : $crop + ['x' => '', 'y' => '', 'w' => '', 'h' => ''];
    }

    /**
     * What the upload dialog and the details say about an image type: «Kachel · 1100 × 1600 ·
     * WebP», «Galerie · 3300 px breit · JPG» — the largest size, which is what a picture needs;
     * without `$format` as the select «Bildtyp» names it. The name is the type's `label` of the config,
     * without one its name as words.
     */
    private function imageTypeLine(ImageProfile $type, bool $format = true): string
    {
        $largest = null;
        foreach ($type->variants as $spec) {
            if ($largest === null || $spec->width > $largest->width) {
                $largest = $spec;
            }
        }
        $size = $largest === null ? '' : ($type->aspect() !== null && $largest->height !== null
            ? $largest->width . ' × ' . $largest->height
            : $largest->width . ' px breit');

        return implode(' · ', array_filter([$this->imageTypeName($type), $size, $format ? self::FORMAT_LABELS[$type->format] ?? '' : ''], static fn (string $s): bool => $s !== ''));
    }

    private function imageTypeName(ImageProfile $type): string
    {
        return $type->label();
    }

    /** The same for a video type: «Slider · 1920 × 800, 768 × 1024 · MP4», every size in the order of the config. */
    private function videoTypeLine(VideoType $type): string
    {
        return $type->label() . ' · ' . implode(', ', array_map(static fn ($size): string => $size->width . ' × ' . $size->height, $type->sizes)) . ' · MP4';
    }

    /**
     * What an upload into a folder names BEFORE a file is chosen: a line per type of its list — without
     * a list the partition's `default` where that is an image type — and the hint the component checks a
     * picture against. All lists empty = the folder names no type.
     *
     * @param string $accept what the field takes ({@see MediaField::accept()}): only the types it lets through
     * @return array{image: list<string>, video: list<string>, pass: list<string>, hint: ?ImageHint}
     */
    private function folderTypeLines(FolderRule $rule, string $accept = ''): array
    {
        $images = $rule->list !== null
            ? array_values($rule->list->imageTypes)
            : (($rule->profile?->isImageType() ?? false) ? [$rule->profile] : []);
        $images = MediaField::accepts($accept, DocumentKind::Image->value) ? $images : [];
        $videos = MediaField::accepts($accept, DocumentKind::Video->value) ? array_values($rule->list?->videoTypes ?? []) : [];
        $passes = array_values(array_filter($rule->list?->passTypes ?? [], static fn (PassType $type): bool => array_filter(
            $type->kinds,
            static fn (string $kind): bool => MediaField::accepts($accept, (string) DocumentKind::fromMime(PassType::KINDS[$kind], $kind)?->value),
        ) !== []));

        return [
            'image' => array_map(fn (ImageProfile $type): string => $this->imageTypeLine($type), $images),
            'video' => array_map(fn (VideoType $type): string => $this->videoTypeLine($type), $videos),
            'pass'  => array_map(static fn (PassType $type): string => $type->line(), $passes),
            'hint'  => $images !== [] ? $this->imageHintOf($rule->list, ...$images) : null,
        ];
    }

    /**
     * The FIRST image type of a folder, for the media picker's shown folder (its upload names one type);
     * null = none. Everything a folder takes: {@see folderTypeLines()}.
     */
    private function folderImageType(int $folderId, ?\Z77\Module\Dms\Services\SaveService $save = null): ?ImageProfile
    {
        $rule = ($save ?? \Z77\Module\Dms\Services\SaveService::create())->folderRules()->of($folderId);
        $type = $rule->list !== null ? array_values($rule->list->imageTypes)[0] ?? null : $rule->profile;

        return $type !== null && $type->isImageType() ? $type : null;
    }

    /**
     * The upload component's hint for a target folder of these types (UPLOAD-IMAGE-001). With several
     * it says only what ALL of them ask for — the smallest width, the smallest height, JPG only —, since
     * the server picks the type by the picture: no picture is warned of or held back wrongly. It is not
     * asked of the kinds a pass-through type of the list names: such a file may never meet an image type.
     */
    private function imageHintOf(?FolderTypeList $list, ImageProfile ...$types): ImageHint
    {
        $widths  = [];
        $heights = [];
        $opaque  = true;
        foreach ($types as $type) {
            $largest = null;
            foreach ($type->variants as $spec) {
                if ($largest === null || $spec->width > $largest->width) {
                    $largest = $spec;
                }
            }
            $widths[]  = $largest?->width;
            $heights[] = $type->aspect() !== null ? $largest?->height : null;
            $opaque    = $opaque && $type->format === 'jpg';
        }
        $least = static fn (array $sizes): ?int => in_array(null, $sizes, true) ? null : min($sizes);

        return new ImageHint($least($widths), $least($heights), $opaque, array_merge(...array_map(static fn (PassType $type): array => $type->kinds, array_values($list?->passTypes ?? []))));
    }

    /**
     * «Fassungen WebP 75 · Schärfe stark»: what the computed sizes of a picture are, read from its
     * largest row (null when there is none).
     */
    private function imageOutputLine(Document $doc, ImageProfile $type): ?string
    {
        $row = null;
        foreach ($type->variants as $name => $spec) {
            $candidate = $doc->getVariants()[$name] ?? null;
            if (is_array($candidate) && ($candidate['ext'] ?? null) !== null && ($row === null || (int) ($candidate['w'] ?? 0) > (int) ($row['w'] ?? 0))) {
                $row = $candidate;
            }
        }
        if ($row === null) {
            return null;
        }
        $format = (string) $row['ext'];
        $line   = (self::FORMAT_LABELS[$format] ?? strtoupper($format)) . (isset($row['q']) ? ' ' . (int) $row['q'] : '');
        $steps  = $type->variants;
        $sharp  = null;
        foreach (array_keys($steps) as $name) {
            $s = $doc->getVariants()[$name]['sharpen'] ?? null;
            if (is_string($s) && $s !== 'none') {
                $sharp = $s;
            }
        }

        return $line . ' · Schärfe ' . (self::SHARPEN_LABELS[$sharp ?? 'none'] ?? 'keine');
    }

    /** The format names on screen. */
    private const FORMAT_LABELS = ['jpg' => 'JPG', 'webp' => 'WebP', 'png' => 'PNG'];

    /** The sharpening steps on screen (owner 2026-12-28: steps, no slider). */
    private const SHARPEN_LABELS = ['none' => 'keine', 'light' => 'leicht', 'medium' => 'mittel', 'strong' => 'stark'];
}

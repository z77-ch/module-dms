<?php

namespace Z77\Module\Dms\Services;

use Z77\Core\Exception\NotFoundException;
use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Types\FolderTypeList;
use Z77\Module\Dms\Videos\Mp4Probe;
use Z77\Module\Dms\Videos\VideoFile;
use Z77\Module\Dms\Videos\VideoInfo;
use Z77\Module\Dms\Videos\VideoSet;
use Z77\Module\Dms\Videos\VideoSize;
use Z77\Module\Dms\Videos\VideoType;
use Z77\Shared\ValueObjects\UploadedFile;

/**
 * Display videos (DMS-VIDEO-TYPE-001, video-type-bauplan §8): the files of ONE video assigned to the
 * sizes of a video type its folder lists, checked, and stored as one document. The service behind the
 * window «Video zuordnen»; HTTP-agnostic.
 *
 *   state(folder, uploads)             what the window shows after an upload
 *   stateOf(document, uploads)         the same for a stored video
 *   apply(folder, …)        → Document  «Übernehmen» for a new video, or one that overwrites
 *   applyTo(document, …)    → Document  «Übernehmen» for a stored one
 *   poster(document, size, jpeg, …)    another poster for ONE stored file
 *   discard(uploads)                   the window was closed
 *   store(folder, name, files, …)      trusted code (an importer, a module): no window, no session gate
 *
 * **Nothing is stored before «Übernehmen».** The files wait in the staging area of
 * {@see ChunkedUploadService}; a refusal leaves them there.
 *
 * **Everything is judged again** (Rule 7): a request names upload ids, sizes, a display name and a
 * second — never a dimension. The upload ids are staged, the caller's own and begun for this
 * folder; `write` on the folder is asked again (a stored video: `manage` on the document); the
 * folder's list still has the type the window showed; every size exists in it, no file is named twice;
 * every file passes the check of ITS size from what the server's probe read.
 *
 * **In the picker of one folder** ({@see inSlot()}) `write` on that folder is enough for the stored videos
 * in it (owner 2026-12-30: a team works on one element of the website): it adds a file to a free size and
 * changes a poster, which can be taken from the film again. A stored file never goes that way: it is
 * deleted for good, no version and no trash keeps it. Replacing or removing one takes `manage`, as everywhere.
 *
 * Two people on one video: the window carries the record's stamp (`video.at`); it is compared under
 * the lock and a stale one is refused — never a silent overwrite.
 *
 * Lock order everywhere: the staged manifests first, then the computation lock.
 */
final class VideoTypeService
{
    /** In an assignment: a file the document already has, `stored:<size>`; anything else is an upload id. */
    public const STORED = 'stored:';

    private const NAME_MAX = 255;

    public function __construct(
        private DocumentService $docs,
        private SaveService $save,
        private ChunkedUploadService $chunks,
        private Authz $authz,
        private ?int $slotFolderId = null,
    ) {
    }

    public static function create(): self
    {
        return new self(DocumentService::create(), SaveService::create(), ChunkedUploadService::create(), Authz::create());
    }

    /** The service for the media picker opened on this folder, which has judged the slot and the field's video. */
    public static function inSlot(int $folderId): self
    {
        return new self(DocumentService::create(), SaveService::create(), ChunkedUploadService::create(), Authz::create(), $folderId);
    }

    /**
     * What the window shows for freshly uploaded files. `types` are the candidates of the select
     * «Videotyp»: the types of the folder's list that speak for the files equally well
     * ({@see FolderTypeList::videoTypesFor()}), all its video types when no file fits any; one = no
     * select. `type` is the first of them, or the one asked for with `$typeName` — how the window
     * changes the type: it asks again, sizes and proposals are the other type's then. `fits` is the verdict per size (null = passes,
     * else the reason), `proposed` the size its dimensions speak for, filled or not (null = it fits none),
     * `assigned` the proposal for the whole set, `name` the first file's name.
     *
     * @param list<string> $uploadIds staged uploads, in the order they were chosen
     * @param string|null  $typeName  a video type of the folder's list
     * @return array{type: VideoType, types: list<VideoType>, name: string, seenAt: string, leading: ?string, posterAt: ?float, assigned: array<string, string>,
     *               files: array<string, array{key: string, name: string, bytes: int, w: int, h: int, duration: ?float,
     *               hints: list<string>, stored: bool, poster: ?string, frame: bool, fits: array<string, ?string>, proposed: ?string}>}
     * @throws NotFoundException|VideoAssignRefused|ChunkUploadException
     */
    public function state(int $folderId, array $uploadIds, ?string $typeName = null): array
    {
        $this->authz->require('folder', $folderId, 'write');
        $list   = $this->listOf($folderId);
        $staged = $this->staged($folderId, $uploadIds);
        $infos  = array_column($staged, 'info', 'id');
        [$type, $types] = self::choose($list, $infos, $typeName);
        $files  = self::uploadRows($type, $staged);

        return [
            'type'     => $type,
            'types'    => $types,
            'name'     => $files !== [] ? reset($files)['name'] : '',
            'seenAt'   => '',
            'leading'  => null,
            'posterAt' => null,
            'assigned' => $type->suggest($infos),
            'files'    => $files,
        ];
    }

    /**
     * The same for a stored video: its files are listed as `stored:<size>` and keep their sizes; new
     * uploads are proposed for the sizes that are free. Its type is the only candidate while the
     * folder's list has it. This is how a size is added later: the caller
     * names the DOCUMENT, never a file name (owner 2026-12-29), and the uploads were begun for its
     * folder. A video whose type the list does not have (it was moved here, or the config changed): the
     * stored files are proposed for the sizes they pass. `keep` = the caller may not replace or remove a
     * stored file: a size that has one takes no upload, with the reason.
     *
     * @param list<string> $uploadIds
     * @return array<string, mixed> as {@see state()}, and `keep`
     * @throws NotFoundException|VideoAssignRefused|ChunkUploadException
     */
    public function stateOf(int $documentId, array $uploadIds = [], ?string $typeName = null): array
    {
        [$doc, $set] = $this->target($documentId);
        $folderId    = (int) $doc->getFolderId();
        $list        = $this->listOf($folderId);
        $staged      = $this->staged($folderId, $uploadIds);
        $infos       = array_column($staged, 'info', 'id');
        foreach ($set->files as $size => $file) {
            $infos[self::STORED . $size] = VideoInfo::accepted($file['w'], $file['h'], $file['w'], $file['h'], 0, null, '', 0, 0, []);
        }
        [$type, $types] = self::choose($list, $infos, $typeName, $doc->getProfile());
        $kept        = $doc->getProfile() === $type->name;

        $files    = [];
        $assigned = [];
        foreach ($set->files as $size => $file) {
            $key  = self::STORED . $size;
            $fits = [];
            foreach ($type->sizes as $name => $wanted) {
                $fits[$name] = $kept && $name === $size ? null : $wanted->judgeDimensions($file['w'], $file['h']);
            }
            $files[$key] = [
                'key'      => $key,
                'name'     => $file['name'],
                'bytes'    => $file['bytes'],
                'w'        => $file['w'],
                'h'        => $file['h'],
                'duration' => null,
                'hints'    => [],
                'stored'   => true,
                'poster'   => $file['poster'],
                'frame'    => false,
                'fits'     => $fits,
                'proposed' => $kept && isset($type->sizes[$size]) ? $size : $type->sizeFor($file['w'], $file['h']),
            ];
            if ($kept && isset($type->sizes[$size])) {
                $assigned[$size] = $key;
            }
        }
        $files += self::uploadRows($type, $staged);

        // From the largest file down, stored ones first: the leading file must keep a place.
        $open = array_filter(array_keys($files), static fn (string $key): bool => !in_array($key, $assigned, true));
        usort($open, static fn (string $a, string $b): int => [$files[$b]['stored'], $files[$b]['w'] * $files[$b]['h']] <=> [$files[$a]['stored'], $files[$a]['w'] * $files[$a]['h']]);
        foreach ($open as $key) {
            $size = $type->sizeFor($files[$key]['w'], $files[$key]['h'], $assigned);
            if ($size !== null) {
                $assigned[$size] = $key;
            }
        }
        $keep = !$this->mayReplace($documentId);
        foreach ($keep ? array_keys($staged) : [] as $id) {
            foreach ($assigned as $size => $key) {
                if (str_starts_with($key, self::STORED)) {
                    $files[$id]['fits'][$size] ??= self::keptFile();
                }
            }
            if ($files[$id]['proposed'] !== null && $files[$id]['fits'][$files[$id]['proposed']] !== null) {
                $files[$id]['proposed'] = null;
            }
        }

        return [
            'type'     => $type,
            'types'    => $types,
            'keep'     => $keep,
            'name'     => $doc->getDisplayName(),
            'seenAt'   => $set->seenAt,
            // The size of the stored original, which may be replaced but not removed; null = its size is not
            // in this type, then the largest new file may take its place.
            'leading'  => $kept && isset($type->sizes[$set->leading]) ? $set->leading : null,
            'posterAt' => $set->posterAt,
            'assigned' => $assigned,
            'files'    => $files,
        ];
    }

    /**
     * Whether the caller may change this display video at all — asked before files are sent for it.
     *
     * @throws NotFoundException the right is missing, or no display video
     * @throws VideoAssignRefused sealed, or under retention
     */
    public function assertChangeable(int $documentId): void
    {
        $this->target($documentId);
    }

    /**
     * «Übernehmen» for the files of an upload: a new document, or — when a display video of this
     * name lies in the folder and the person agreed — the whole set of that one replaced (id, slug,
     * address and access stay; `manage`, not sealed, no retention).
     *
     * @param string $typeName the type the window showed
     * @param array<array-key, mixed> $assignment size => upload id; '' or null = the size stays empty
     * @param mixed $second the second the frames were taken at, as posted
     * @throws NotFoundException|VideoAssignRefused|ChunkUploadException|\Z77\Module\Dms\Images\ComputationBusy
     */
    public function apply(int $folderId, string $typeName, string $name, array $assignment, mixed $second = null, bool $overwrite = false, ?int $by = null): Document
    {
        $this->authz->require('folder', $folderId, 'write');
        $type   = $this->typeOf($folderId, $typeName);
        $wanted = $this->wanted($type, $assignment, null);

        $doc = $this->chunks->withStaged(array_values($wanted), function (array $staged) use ($folderId, $type, $name, $wanted, $second, $overwrite, $by): Document {
            $files = [];
            foreach ($wanted as $size => $id) {
                $files[$size] = $this->judged($type, $size, $folderId, $staged[$id]);
            }

            return $this->put($folderId, $type, $name, $files, $second, $overwrite, $by, 'uploaded', gated: true);
        });
        $this->docs->ensurePublicVideo($doc);

        return $doc;
    }

    /**
     * «Übernehmen» for a stored video: afterwards its files are exactly the assignment. A stored file
     * may fill another size it passes; a size without a file loses the one it had. The leading file
     * can be replaced, not removed (§6) — where its size is not in the folder's type (the video was
     * moved here, or the config changed) it may also give way to the largest new file.
     *
     * @param string $typeName the type the window showed
     * @param array<array-key, mixed> $assignment size => `stored:<size>` or upload id; '' or null = empty
     * @param string $seenAt the stamp the window was opened with
     * @param string|null $name a new display name; null = as it is
     * @throws NotFoundException|VideoAssignRefused|ChunkUploadException|\Z77\Module\Dms\Images\ComputationBusy
     */
    public function applyTo(int $documentId, string $typeName, array $assignment, string $seenAt, ?string $name = null, mixed $second = null, ?int $by = null): Document
    {
        [$doc, $set] = $this->target($documentId);
        $folderId    = (int) $doc->getFolderId();
        $type        = $this->typeOf($folderId, $typeName);
        $uploads     = array_values(array_filter($this->wanted($type, $assignment, $set), static fn (string $source): bool => !str_starts_with($source, self::STORED)));

        $doc = $this->chunks->withStaged($uploads, function (array $staged) use ($documentId, $folderId, $type, $assignment, $seenAt, $name, $second, $by): Document {
            return $this->save->underImageLock(function () use ($staged, $documentId, $folderId, $type, $assignment, $seenAt, $name, $second, $by): Document {
                [$doc, $set] = $this->unchanged($documentId, $folderId, $seenAt);
                $sameType    = $doc->getProfile() === $type->name;
                $sources     = [];
                foreach ($this->wanted($type, $assignment, $set) as $size => $source) {
                    if (!str_starts_with($source, self::STORED)) {
                        $sources[$size] = $this->judged($type, $size, $folderId, $staged[$source]);
                        continue;
                    }
                    $from = substr($source, strlen(self::STORED));
                    // A file that stays in its size stays whatever the config says now (its mark names it).
                    if (!($sameType && $from === $size)) {
                        $this->pass($type->sizes[$size], $type->sizes[$size]->judgeDimensions($set->files[$from]['w'], $set->files[$from]['h']));
                    }
                    $sources[$size] = $from;
                }
                if (array_diff(array_map('strval', array_keys($set->files)), array_filter($sources, 'is_string')) !== [] && !$this->mayReplace($documentId)) {
                    throw new VideoAssignRefused('Eine gespeicherte Datei ersetzen oder entfernen darf nur, wer das Video verwalten darf.');
                }
                $leading = $this->leading($type, $set, $sources, $sameType);
                if ($name !== null && ($clean = self::cleanName($name)) !== '') {
                    $doc->setDisplayName($clean);
                }
                $lead = $sources[$leading];
                $this->save->changeVideoSet(
                    $doc, $type, $sources, $leading, self::second($second, is_object($lead) ? $lead->info->duration : null), $by,
                    fn (Document $d) => $this->docs->invalidateMaterialized($d),
                );

                return $doc;
            });
        });
        $this->docs->ensurePublicVideo($doc);

        return $doc;
    }

    /**
     * Another poster for one stored file, whose frame the window took from the stored video: one
     * request per frame, each answered with the document and its new stamp.
     *
     * @throws NotFoundException|VideoAssignRefused|\Z77\Module\Dms\Images\ComputationBusy
     */
    public function poster(int $documentId, string $size, UploadedFile $frame, mixed $second, string $seenAt, ?int $by = null): Document
    {
        [$doc]    = $this->target($documentId);
        $folderId = (int) $doc->getFolderId();
        $type     = $this->listOf($folderId)->videoTypes[(string) $doc->getProfile()] ?? throw new VideoAssignRefused('Diese Grösse gibt es nicht.');
        $bytes    = $frame->isOk() ? $frame->bytes() : null;
        if ($bytes === null) {
            throw new VideoAssignRefused('Das Poster ist nicht angekommen.');
        }

        $doc = $this->save->underImageLock(function () use ($documentId, $folderId, $type, $size, $bytes, $second, $seenAt, $by): Document {
            [$doc, $set] = $this->unchanged($documentId, $folderId, $seenAt);
            $file        = $set->files[$size] ?? null;
            if ($file === null || !isset($type->sizes[$size]) || $doc->getProfile() !== $type->name) {
                throw new VideoAssignRefused('Diese Grösse gibt es nicht.');
            }
            $refusal = VideoFile::frameRefusal(@getimagesizefromstring($bytes), $file['w'], $file['h']);
            if ($refusal !== null) {
                throw new VideoAssignRefused($refusal);
            }
            $done = $this->save->replaceVideoPoster($doc, $type, $size, $bytes, self::second($second, null), $by, fn (Document $d) => $this->docs->invalidateMaterialized($d));
            if (!$done) {
                throw new VideoAssignRefused('Das Poster liess sich nicht berechnen.');
            }

            return $doc;
        });
        $this->docs->ensurePublicVideo($doc);

        return $doc;
    }

    /** The window was closed: its uploads go. An id that is gone already, or another person's, is passed over. */
    public function discard(array $uploadIds): void
    {
        foreach ($uploadIds as $id) {
            try {
                $this->chunks->abort(is_string($id) ? $id : '');
            } catch (ChunkUploadException) {
                // expired, applied or not his: nothing to do here
            }
        }
    }

    /**
     * Store a display video from files on this server — for TRUSTED code (an importer, a module), as
     * {@see DocumentService::saveGenerated()}: it asks no session for a right, everything else is checked as in
     * {@see apply()}. The type is the one of the folder's list that has every size named; of several, the
     * one that speaks for the files. The files are MOVED into the store.
     *
     * @param array<string, UploadedFile> $files size => the file; its `originalName` is recorded
     * @param array<string, string> $posters size => the bytes of a JPEG frame of that file; a bad one is left out
     * @throws VideoAssignRefused|\Z77\Module\Dms\Images\ComputationBusy
     */
    public function store(int $folderId, string $name, array $files, array $posters = [], ?float $posterAt = null, ?int $createdBy = null, bool $overwrite = false): Document
    {
        if ($files === []) {
            throw self::noFile();
        }
        $list  = $this->listOf($folderId);
        $types = $list->videoTypes;
        foreach (array_keys($files) as $size) {
            $types = array_filter($types, static fn (VideoType $type): bool => isset($type->sizes[$size]));
            if ($types === []) {
                throw new VideoAssignRefused("Die Grösse «{$size}» gibt es im Videotyp nicht.");
            }
        }
        $infos = array_map(static fn (UploadedFile $file): VideoInfo => Mp4Probe::probe($file->tmpPath), $files);
        $type  = (new FolderTypeList($list->path, array_values($types)))->videoTypeFor($infos) ?? reset($types);
        $ready = [];
        foreach ($files as $size => $file) {
            $size = (string) $size;
            $info = $infos[$size];
            $this->pass($type->sizes[$size], $type->sizes[$size]->judge($info));
            $poster = $posters[$size] ?? null;
            if ($poster !== null && VideoFile::frameRefusal(@getimagesizefromstring($poster), $info->width, $info->height) !== null) {
                $poster = null;
            }
            $ready[$size] = VideoFile::of($file, $info, null, $poster);
        }
        $doc = $this->put($folderId, $type, $name, $ready, $posterAt, $overwrite, $createdBy, 'generated', gated: false);
        $this->docs->ensurePublicVideo($doc);

        return $doc;
    }

    /**
     * @param array<string, VideoFile> $files judged
     * @throws VideoAssignRefused|NotFoundException
     */
    private function put(int $folderId, VideoType $type, string $name, array $files, mixed $second, bool $overwrite, ?int $by, string $source, bool $gated): Document
    {
        $leading = SaveService::leadingOf($files);
        $second  = self::second($second, $files[$leading]->info->duration);
        $name    = self::cleanName($name);
        if ($name === '') {
            $name = $files[$leading]->name;
        }

        return $this->save->underImageLock(function () use ($folderId, $type, $name, $files, $leading, $second, $overwrite, $by, $source, $gated): Document {
            // Looked up under the lock: two people applying the same name do not make two videos.
            $existing = $this->byName($folderId, $name);
            if ($existing === null) {
                return $this->save->saveVideoSet($type, $files, new SaveRequest(
                    originalName: $files[$leading]->name,
                    mimeType: VideoSet::MIME,
                    folderId: $folderId,
                    displayName: $name,
                    source: $source,
                    createdBy: $by,
                ), $second);
            }
            if (!$overwrite) {
                throw new VideoAssignRefused("«{$name}» gibt es in diesem Ordner schon. Alle Grössen und das Poster werden ersetzt.", VideoAssignRefused::CONFLICT);
            }
            if ($gated) {
                $this->authz->require('document', (int) $existing->getId(), 'manage');
            }
            $this->assertOpen($existing);
            $this->save->changeVideoSet($existing, $type, $files, $leading, $second, $by, fn (Document $d) => $this->docs->invalidateMaterialized($d));

            return $existing;
        });
    }

    /** The live display video of this name in the folder, or null. */
    private function byName(int $folderId, string $name): ?Document
    {
        foreach ($this->docs->listByFolder($folderId) as $doc) {
            if ($doc->isDisplayVideo() && $doc->getDisplayName() === $name) {
                return $doc;
            }
        }

        return null;
    }

    /**
     * A stored display video the caller may change: `manage` on it, or in the picker of its folder
     * `write` on that folder (what this right does not cover: {@see mayReplace()}).
     *
     * @return array{0: Document, 1: VideoSet}
     * @throws NotFoundException|VideoAssignRefused
     */
    private function target(int $documentId): array
    {
        $doc = $this->docs->get($documentId);
        if ($this->slotFolderId !== null && $doc?->getFolderId() === $this->slotFolderId) {
            $this->authz->require('document', $documentId, 'read');
            $this->authz->require('folder', $this->slotFolderId, 'write');
        } else {
            $this->authz->require('document', $documentId, 'manage');
        }
        $set = $doc !== null ? VideoSet::of($doc) : null;
        if ($doc === null || $set === null) {
            throw new NotFoundException('No display video.');
        }
        $this->assertOpen($doc);

        return [$doc, $set];
    }

    /** Whether a stored file may be replaced or removed: its bytes are gone then. */
    private function mayReplace(int $documentId): bool
    {
        return $this->authz->allows('document', $documentId, 'manage');
    }

    private static function keptFile(): string
    {
        return 'Diese Grösse hat schon eine Datei. Ersetzen darf sie nur, wer das Video verwalten darf.';
    }

    /**
     * The document read again under the lock: still there, in the folder it was judged for, unchanged since
     * the window was opened.
     *
     * @return array{0: Document, 1: VideoSet}
     * @throws NotFoundException|VideoAssignRefused
     */
    private function unchanged(int $documentId, int $folderId, string $seenAt): array
    {
        [$doc, $set] = $this->target($documentId);
        if ($set->seenAt !== $seenAt || (int) $doc->getFolderId() !== $folderId) {
            throw new VideoAssignRefused('Das Video wurde inzwischen geändert. Bitte das Fenster neu laden.', VideoAssignRefused::STALE);
        }

        return [$doc, $set];
    }

    /** The guards of an overwrite: a sealed document and one under retention keep their bytes. @throws VideoAssignRefused */
    private function assertOpen(Document $doc): void
    {
        if ($this->docs->effectiveDeliveryMode($doc) === 'sealed') {
            throw new VideoAssignRefused(t('dms.upload.sealed'));
        }
        if ($doc->isRetained()) {
            throw new VideoAssignRefused(t('dms.upload.retention', ['until' => $doc->getRetentionUntil()]));
        }
    }

    /** The folder's list, which must have a video type. @throws VideoAssignRefused */
    private function listOf(int $folderId): FolderTypeList
    {
        $list = $this->save->folderRules()->of($folderId)->list;

        return $list !== null && $list->videoTypes !== [] ? $list : throw new VideoAssignRefused('Dieser Ordner hat keinen Videotyp.');
    }

    /** The type the window showed, which the folder's list must still have. @throws VideoAssignRefused */
    private function typeOf(int $folderId, string $shown): VideoType
    {
        return $this->save->folderRules()->of($folderId)->list?->videoTypes[$shown] ?? throw self::typeGone();
    }

    /**
     * The type the window works with and the candidates it offers.
     *
     * @param array<string, VideoInfo> $infos  the files at hand
     * @param string|null              $wanted the type a person chose
     * @param string|null              $own    the type of a stored video
     * @return array{0: VideoType, 1: list<VideoType>}
     * @throws VideoAssignRefused the chosen type is not in the list
     */
    private static function choose(FolderTypeList $list, array $infos, ?string $wanted, ?string $own = null): array
    {
        $types = isset($list->videoTypes[(string) $own])
            ? [$list->videoTypes[(string) $own]]
            : ($list->videoTypesFor($infos) ?: array_values($list->videoTypes));
        if ($wanted === null) {
            return [$types[0], $types];
        }
        $type = $list->videoTypes[$wanted] ?? throw self::typeGone();

        // The chosen one stays on offer when the files that came since speak for another.
        return [$type, in_array($type, $types, true) ? $types : [$type, ...$types]];
    }

    /**
     * A posted assignment, reduced to the sizes that get a file.
     *
     * @param array<array-key, mixed> $assignment
     * @param VideoSet|null $set the stored files that may be named; null = none
     * @return array<string, string> size => upload id or `stored:<size>`
     * @throws VideoAssignRefused an unknown size, a file named twice, a stored file that does not exist, no file at all
     */
    private function wanted(VideoType $type, array $assignment, ?VideoSet $set): array
    {
        $wanted = [];
        foreach ($assignment as $size => $source) {
            $size = (string) $size;
            if (!isset($type->sizes[$size])) {
                throw new VideoAssignRefused('Diese Grösse gibt es im Videotyp nicht.');
            }
            if ($source === null || $source === '') {
                continue;
            }
            $stored = is_string($source) && str_starts_with($source, self::STORED);
            if (!is_string($source) || ($stored && !isset($set?->files[substr($source, strlen(self::STORED))]))) {
                throw new VideoAssignRefused('Diese Datei gibt es nicht.');
            }
            if (in_array($source, $wanted, true)) {
                throw new VideoAssignRefused('Eine Datei kann nur eine Grösse füllen.');
            }
            $wanted[$size] = $source;
        }

        return $wanted !== [] ? $wanted : throw self::noFile();
    }

    /**
     * A staged file for a size: begun for this folder and passing the size's check.
     *
     * @param array{folderId: int, file: VideoFile} $staged
     * @throws VideoAssignRefused
     */
    private function judged(VideoType $type, string $size, int $folderId, array $staged): VideoFile
    {
        if ($staged['folderId'] !== $folderId) {
            throw self::otherFolder();
        }
        $this->pass($type->sizes[$size], $type->sizes[$size]->judge($staged['file']->info));

        return $staged['file'];
    }

    /** @throws VideoAssignRefused naming the size and the reason */
    private function pass(VideoSize $size, ?string $reason): void
    {
        if ($reason !== null) {
            throw new VideoAssignRefused("{$size->label()}: {$reason}");
        }
    }

    /**
     * Which size the original fills after the change. The stored original where it is assigned; else a
     * new file in its size replaces it. Where its size is gone with another type, the largest new
     * file does.
     *
     * @param array<string, VideoFile|string> $sources size => new file or stored size
     * @throws VideoAssignRefused the leading file would be removed
     */
    private function leading(VideoType $type, VideoSet $set, array $sources, bool $sameType): string
    {
        $at = array_search($set->leading, array_map(static fn ($source): ?string => is_string($source) ? $source : null, $sources), true);
        if ($at !== false) {
            return $at;
        }
        $new = array_filter($sources, 'is_object');
        if ($sameType && isset($type->sizes[$set->leading])) {
            if (isset($new[$set->leading])) {
                return $set->leading;
            }
        } elseif ($new !== []) {
            return SaveService::leadingOf($new);
        }

        throw new VideoAssignRefused('Die führende Datei des Videos lässt sich ersetzen, aber nicht entfernen. Sonst das ganze Video löschen.');
    }

    /**
     * The staged uploads by id, all begun for this folder.
     *
     * @param list<string> $uploadIds
     * @return array<string, array<string, mixed>> as {@see ChunkedUploadService::staged()}
     * @throws VideoAssignRefused|ChunkUploadException
     */
    private function staged(int $folderId, array $uploadIds): array
    {
        $staged = $this->chunks->staged($uploadIds);
        foreach ($staged as $file) {
            if ($file['folderId'] !== $folderId) {
                throw self::otherFolder();
            }
        }

        return $staged;
    }

    /**
     * @param array<string, array<string, mixed>> $staged {@see staged()}
     * @return array<string, array<string, mixed>>
     */
    private static function uploadRows(VideoType $type, array $staged): array
    {
        $rows = [];
        foreach ($staged as $id => $file) {
            $info      = $file['info'];
            $rows[$id] = [
                'key'      => $id,
                'name'     => $file['name'],
                'bytes'    => $file['bytes'],
                'w'        => $info->width,
                'h'        => $info->height,
                'duration' => $info->duration,
                'hints'    => array_map($info->hintMessage(...), $info->hints),
                'stored'   => false,
                'poster'   => null,
                'frame'    => $file['frame'],
                'fits'     => array_map(static fn (VideoSize $size): ?string => $size->judge($info), $type->sizes),
                'proposed' => $type->sizeFor($info->width, $info->height),
            ];
        }

        return $rows;
    }

    /** A person's name for the video: one line, no control characters; '' = none given. */
    private static function cleanName(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name); // broken UTF-8 = ''

        return trim(mb_substr(trim($name), 0, self::NAME_MAX));
    }

    /** The posted second, inside the film; null when it is no number. */
    private static function second(mixed $second, ?float $duration): ?float
    {
        if (!is_numeric($second) || !is_finite((float) $second)) {
            return null;
        }
        $second = max(0.0, (float) $second);

        return round($duration !== null ? min($second, $duration) : $second, 3);
    }

    private static function typeGone(): VideoAssignRefused
    {
        return new VideoAssignRefused('Der Videotyp des Ordners wurde inzwischen geändert. Bitte das Fenster neu laden.', VideoAssignRefused::STALE);
    }

    private static function noFile(): VideoAssignRefused
    {
        return new VideoAssignRefused('Bitte mindestens einer Grösse eine Datei zuordnen.');
    }

    private static function otherFolder(): VideoAssignRefused
    {
        return new VideoAssignRefused('Diese Datei wurde für einen anderen Ordner hochgeladen.');
    }
}

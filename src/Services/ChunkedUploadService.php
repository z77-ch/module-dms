<?php

namespace Z77\Module\Dms\Services;

use Z77\Core\DI;
use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Images\UploadTypes;
use Z77\Module\Dms\Types\FolderRules;
use Z77\Module\Dms\Types\FolderTypeList;
use Z77\Module\Dms\Videos\Mp4Probe;
use Z77\Module\Dms\Videos\VideoFile;
use Z77\Module\Dms\Videos\VideoInfo;
use Z77\Module\Dms\Videos\VideoType;
use Z77\Shared\Upload\UploadPolicy;
use Z77\Shared\ValueObjects\UploadedFile;

/**
 * Chunked upload (F3, a client project 2026-10-31): a file of several GB enters the DMS in
 * pieces, because one request is capped by the host (cyon: 500 MB) and by PHP
 * (`upload_max_filesize` / `post_max_size`). HTTP-agnostic — the endpoints are
 * {@see \Z77\Module\Dms\Ui\ChunkedUploadTrait}, the browser client is
 * `documents/chunk-upload.js`.
 *
 *   begin(folderId, name, size)  → uploadId   gate: `write` on the folder (session principal)
 *   append(uploadId, index, chunk)            same principal, gate again, exact chunk size
 *   status(uploadId)             → received   resume after a disconnect
 *   finish(uploadId)             → Document   THE upload pipeline ({@see UploadService::saveAssembled})
 *   abort(uploadId)                           the owner gives up
 *
 * A folder with a video type (DMS-VIDEO-TYPE-001) ends an upload differently — nothing is stored
 * before the person has assigned the files:
 *
 *   stage(uploadId)              → facts      complete, hashed, probed; the file WAITS here
 *   frame(uploadId, jpeg)                     the frame for its poster, beside it
 *   staged(uploadIds)            → files      what the window shows
 *   withStaged(uploadIds, fn)    → result     fn takes the files over, then the uploads are gone
 *
 *   cleanup(olderThan)           → count      abandoned uploads ({@see \Z77\Module\Dms\Jobs\ChunkCleanupJob})
 *
 * **Where the bytes wait.** `data/dms/chunks/<uploadId>/` — outside the web root, never
 * under `public/`. `uploadId` is 32 random hex chars and the ONLY thing a client names; it
 * is validated before it touches a path. The directory holds `manifest.json` (folder,
 * name, size, chunk size, the owner's hash, flags, the received indices) and `data.bin`.
 *
 * **Every chunk is written straight to its offset in `data.bin`** (`index × chunkBytes`)
 * instead of into a part file of its own. Deliberate deviation from «parts, concatenated at
 * finish»: a concatenation copies every byte of a multi-GB file once more INSIDE the finish
 * request (time limit) and needs twice the disk while it runs. With offsets the file is
 * complete when the last chunk lands, in any order, and a re-sent index simply overwrites
 * its own range. `finish()` then only checks, hashes (streamed) and renames it into the blob.
 *
 * **Who may.** begin gates `write` on the target folder FIRST — the same domain gate as a
 * single-request upload; append and finish gate it again (a grant may be revoked midway),
 * and append/status/finish/abort answer «not found» to anyone but the identity that began
 * the upload (stored as a hash of realm + id, so a member and a backend user with the same
 * id never meet). The kind is decided at finish on the SNIFFED bytes by the one pipeline;
 * begin refuses only what is certain from the name alone: a server-executable extension.
 *
 * **Concurrency.** append and finish hold an exclusive `flock` on the manifest; a second
 * finish that waited finds the directory gone and answers «not found».
 *
 * Seams for the offline harness (`tests/dms-chunked-upload.php`): the write gate, the owner
 * key and the final store are closures — `create()` binds them to {@see Authz}, the session
 * identity and {@see UploadService::saveAssembled}. `Authz` is final and reads the session,
 * so it cannot stand in a CLI test; the closures keep the production wiring in ONE place.
 */
final class ChunkedUploadService
{
    /** Default chunk size when dmsConfig names none. */
    public const DEFAULT_CHUNK_BYTES = 8 * 1024 * 1024;

    /** An abandoned upload is removed after this long without a chunk (job + begin sweep). */
    public const TTL_SECONDS = 86400;

    private const MIN_CHUNK_BYTES = 64 * 1024;
    private const ID              = '/^[a-f0-9]{32}$/';
    private const MANIFEST        = 'manifest.json';
    private const DATA            = 'data.bin';
    private const FRAME           = 'frame.jpg';

    /** Disk head-room kept free beyond the bytes still expected — at begin and before every chunk. */
    private const DISK_RESERVE = 64 * 1024 * 1024;

    /** Open uploads one identity may hold at once (config: `maxOpenChunkedUploadsPerPerson`). */
    public const DEFAULT_MAX_OPEN_PER_OWNER = 10;

    /**
     * @param string        $baseDir         absolute directory holding one sub-directory per upload
     * @param int           $chunkBytes      the chunk size the client must use (already clamped)
     * @param int|null      $maxBytes        total per file; null = no cap beyond the free disk space
     * @param \Closure      $requireWrite    fn(int $folderId): void — throws unless the session principal may write
     * @param \Closure      $owner           fn(): string — stable key of the session identity, '' = nobody
     * @param \Closure      $store           fn(UploadedFile $file, int $folderId, bool $overwrite,
     *                                       bool $showOriginal, ?UploadedFile $poster, bool $adjustEach): Document
     * @param int           $maxOpenPerOwner open uploads per identity; begin refuses one more (429)
     * @param \Closure|null $freeSpace       fn(string $dir): float|false — free bytes on the disk of
     *                                       `$dir`; null = `disk_free_space()` (the harness simulates a full disk)
     * @param \Closure|null $folderTypes     fn(int $folderId): ?FolderTypeList — what the folder takes; null = no folder has a list
     */
    public function __construct(
        private string $baseDir,
        private int $chunkBytes,
        private ?int $maxBytes,
        private UploadTypes $types,
        private \Closure $requireWrite,
        private \Closure $owner,
        private \Closure $store,
        private int $maxOpenPerOwner = self::DEFAULT_MAX_OPEN_PER_OWNER,
        private ?\Closure $freeSpace = null,
        private ?\Closure $folderTypes = null,
    ) {
        $this->baseDir = rtrim($baseDir, '/\\');
        if ($this->chunkBytes < 1) {
            throw new \InvalidArgumentException('ChunkedUploadService: chunkBytes must be positive.');
        }
    }

    public static function create(): self
    {
        $config = DI::getConfigManager()->getArrayConfig('App/Config/dmsConfig', 'Z77\\Module\\Dms');
        $chunk  = (int) ($config->get('chunkBytes', self::DEFAULT_CHUNK_BYTES) ?: self::DEFAULT_CHUNK_BYTES);
        $max    = $config->get('maxUploadBytes', null);
        $open   = (int) $config->get('maxOpenChunkedUploadsPerPerson', self::DEFAULT_MAX_OPEN_PER_OWNER);
        $authz  = Authz::create();

        return new self(
            ABS_BASE_PATH . '/data/dms/chunks',
            self::effectiveChunkBytes($chunk, UploadService::serverMaxBytes()),
            is_numeric($max) && (int) $max > 0 ? (int) $max : null,
            UploadTypes::fromConfig(),
            static function (int $folderId) use ($authz): void {
                $authz->require('folder', $folderId, 'write');
            },
            static function (): string {
                $user = DI::getAuthService()->getCurrentUser();
                return $user !== null && $user->isLoggedIn() ? $user->getRealm() . ':' . $user->getId() : '';
            },
            static function (UploadedFile $file, int $folderId, bool $overwrite, bool $showOriginal, ?UploadedFile $poster, bool $adjustEach = false): Document {
                // createdBy/owner are backend ids (Principal::fromAuthUser) — a member's
                // string id is a different id space and must not land there.
                $user      = DI::getAuthService()->getCurrentUser();
                $createdBy = $user !== null && $user->isBackendRealm() && is_int($user->getId()) ? $user->getId() : null;

                return UploadService::create()->saveAssembled($file, $folderId, $showOriginal, $createdBy, $overwrite, $poster, $adjustEach);
            },
            $open > 0 ? $open : self::DEFAULT_MAX_OPEN_PER_OWNER,
            null,
            static fn (int $folderId): ?FolderTypeList => FolderRules::create()->of($folderId)->list,
        );
    }

    /**
     * The chunk size that fits through ONE request of this server: the configured one, but
     * below the PHP transport cap minus head-room for the multipart envelope and the other
     * fields (1 MB, or a quarter of a small cap), never below 64 KB.
     */
    public static function effectiveChunkBytes(int $configured, int $serverMaxBytes): int
    {
        $configured = $configured > 0 ? $configured : self::DEFAULT_CHUNK_BYTES;
        $headroom   = min(1024 * 1024, intdiv($serverMaxBytes, 4));

        return max(self::MIN_CHUNK_BYTES, min($configured, $serverMaxBytes - $headroom));
    }

    /** The chunk size every chunk but the last must have. */
    public function chunkBytes(): int
    {
        return $this->chunkBytes;
    }

    /** The total cap per file, null = none beyond the disk. */
    public function maxBytes(): ?int
    {
        return $this->maxBytes;
    }

    /**
     * Open an upload. Gate first, then the name, the size and the certain refusals.
     *
     * @return string the upload id (32 hex)
     * @throws ChunkUploadException readable refusal
     * @throws \Z77\Core\Exception\NotFoundException no `write` on the folder
     */
    public function begin(int $folderId, string $name, int $size, bool $overwrite = false, bool $showOriginal = false, bool $adjustEach = false): string
    {
        ($this->requireWrite)($folderId);

        $owner = ($this->owner)();
        if ($owner === '') {
            throw new ChunkUploadException(t('dms.loginFirst'), 403);
        }

        $name = self::cleanName($name);
        if ($name === '') {
            throw new ChunkUploadException(t('dms.upload.invalidName'), 400);
        }
        if ($size <= 0) {
            throw new ChunkUploadException(t('dms.upload.empty'), 400);
        }
        if ($this->maxBytes !== null && $size > $this->maxBytes) {
            throw new ChunkUploadException(t('dms.upload.tooLarge', ['max' => UploadPolicy::formatBytes($this->maxBytes)]), 413);
        }
        // Certain from the name alone (DMS-MEDIA-PHP-001): never accepted, whatever the bytes.
        // Everything else is decided on the sniffed bytes at finish.
        if (UploadTypes::isExecutable(strtolower(pathinfo($name, PATHINFO_EXTENSION)))) {
            throw new ChunkUploadException(t('dms.upload.typeNotAllowed'), 415);
        }
        if (!UploadTypes::isStorable(strtolower(pathinfo($name, PATHINFO_EXTENSION)))) {
            throw new ChunkUploadException(t('dms.upload.noExtension'), 415);
        }
        $list = $this->typesOf($folderId);
        if ($list !== null && !$list->takesName($name)) {
            throw new ChunkUploadException($list->refusal(), 415);
        }

        $this->ensureBaseDir();
        // Abandoned uploads go with the next begin as well — the job is the backstop for
        // an installation where nobody uploads any more.
        $this->cleanup(self::TTL_SECONDS);

        // One person cannot pile up staging uploads (EXT-DMS-01, DMS-CHUNK-SPACE-001). Two
        // begins racing may pass one over the cap; append's free-space floor bounds the disk.
        if ($this->openUploadsOf(hash('sha256', $owner)) >= $this->maxOpenPerOwner) {
            throw new ChunkUploadException(t('dms.upload.tooManyOpen', ['max' => $this->maxOpenPerOwner]), 429);
        }
        $this->assertSpaceFor($size);

        $uploadId = bin2hex(random_bytes(16));
        $dir      = $this->baseDir . '/' . $uploadId;
        if (!@mkdir($dir, 0700) && !is_dir($dir)) {
            throw new \RuntimeException("ChunkedUploadService: cannot create '{$dir}'.");
        }
        if (@file_put_contents($dir . '/' . self::DATA, '') === false) {
            throw new \RuntimeException("ChunkedUploadService: cannot create the data file in '{$dir}'.");
        }

        $manifest = [
            'version'      => 1,
            'folderId'     => $folderId,
            'name'         => $name,
            'size'         => $size,
            'chunkBytes'   => $this->chunkBytes,
            'chunks'       => intdiv($size + $this->chunkBytes - 1, $this->chunkBytes),
            'owner'        => hash('sha256', $owner),
            'created'      => gmdate('c'),
            'overwrite'    => $overwrite,
            'showOriginal' => $showOriginal,
            'adjustEach'   => $adjustEach,
            'received'     => [],
        ];
        if (@file_put_contents($dir . '/' . self::MANIFEST, json_encode($manifest, JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
            throw new \RuntimeException("ChunkedUploadService: cannot write the manifest in '{$dir}'.");
        }

        return $uploadId;
    }

    /**
     * Record one chunk: its bytes go to their offset in the data file. Every chunk but the
     * last MUST be exactly `chunkBytes`, the last exactly the rest. Re-sending an index
     * overwrites its range (idempotent).
     *
     * Integrity (owner 2026-10-31): `$sha256` is the hash the BROWSER computed over the
     * chunk it sliced from the original; the received bytes must hash to it, otherwise the
     * chunk is refused with `retry` and the client sends it again. Every chunk verified at
     * its fixed offset + the exact total size = the assembled file IS the original.
     *
     * @return int how many chunks are now received
     */
    public function append(string $uploadId, int $index, UploadedFile $chunk, string $sha256): int
    {
        $sha256 = strtolower(trim($sha256));
        if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            throw new ChunkUploadException(t('dms.upload.checksumMissing'), 400);
        }

        return $this->withManifest($uploadId, function (array $m, \Closure $save, string $dir) use ($index, $chunk, $sha256): int {
            ($this->requireWrite)((int) $m['folderId']);
            if (isset($m['video'])) {
                // Hashed and probed: another byte now would make both a lie.
                throw new ChunkUploadException('Diese Datei ist bereits vollständig geprüft.', 409);
            }

            $chunks = (int) $m['chunks'];
            if ($index < 0 || $index >= $chunks) {
                throw new ChunkUploadException(t('dms.upload.invalidIndex'), 400);
            }
            if (!$chunk->isOk()) {
                throw new ChunkUploadException(t('dms.upload.chunkMissing'), 400);
            }

            $chunkBytes = (int) $m['chunkBytes'];
            $expected   = $index < $chunks - 1 ? $chunkBytes : (int) $m['size'] - ($chunks - 1) * $chunkBytes;
            clearstatcache(true, $chunk->tmpPath);
            if (filesize($chunk->tmpPath) !== $expected) {
                throw new ChunkUploadException(t('dms.upload.chunkSize'), 400);
            }
            $got = hash_file('sha256', $chunk->tmpPath);
            if ($got === false || !hash_equals($sha256, $got)) {
                throw new ChunkUploadException(t('dms.upload.chunkDamaged'), 422, retry: true);
            }

            // Free-space floor before every write (EXT-DMS-01): begin's check alone is no bound
            // when several uploads fill the same disk at once. Still expected = the declared size
            // minus the chunks already in, this one counted as still expected.
            $remaining = (int) $m['size'];
            foreach (array_map('intval', (array) $m['received']) as $done) {
                if ($done !== $index) {
                    $remaining -= $done < $chunks - 1 ? $chunkBytes : (int) $m['size'] - ($chunks - 1) * $chunkBytes;
                }
            }
            $this->assertSpaceFor($remaining);

            $in  = @fopen($chunk->tmpPath, 'rb');
            $out = @fopen($dir . '/' . self::DATA, 'c+b');
            if ($in === false || $out === false) {
                throw new \RuntimeException('ChunkedUploadService: cannot open the chunk or the data file.');
            }
            try {
                if (fseek($out, $index * $chunkBytes) !== 0 || stream_copy_to_stream($in, $out) !== $expected) {
                    throw new \RuntimeException('ChunkedUploadService: writing the chunk failed.');
                }
                fflush($out);
            } finally {
                fclose($in);
                fclose($out);
            }

            $received   = array_map('intval', (array) $m['received']);
            $received[] = $index;
            $received   = array_values(array_unique($received));
            sort($received);
            $m['received'] = $received;
            $save($m);

            return count($received);
        });
    }

    /**
     * What the server holds for this upload — the client resumes with the missing indices.
     *
     * @return array{name: string, size: int, chunkBytes: int, chunks: int, received: list<int>}
     */
    public function status(string $uploadId): array
    {
        return $this->withManifest($uploadId, static fn (array $m): array => [
            'name'       => (string) $m['name'],
            'size'       => (int) $m['size'],
            'chunkBytes' => (int) $m['chunkBytes'],
            'chunks'     => (int) $m['chunks'],
            'received'   => array_map('intval', (array) $m['received']),
        ]);
    }

    /** The folder an upload of the caller was begun for. @throws ChunkUploadException unknown, or another person's */
    public function folderOf(string $uploadId): int
    {
        return $this->withManifest($uploadId, static fn (array $m): int => (int) $m['folderId']);
    }

    /**
     * All chunks there → the data file goes through THE upload pipeline. The upload
     * directory is removed afterwards — on success AND on a refusal (type, duplicate, …) —
     * with one exception: a NAME CONFLICT keeps it, so the user's «überschreiben» can
     * finish again with `$overwrite = true` without sending gigabytes once more (the job
     * removes it if nobody answers).
     *
     * @param bool|null $overwrite null = the flag given at begin
     * @throws DuplicateUploadException|NameConflictException as {@see UploadService::save}
     * @throws ChunkUploadException incomplete, size mismatch, unknown upload
     */
    public function finish(string $uploadId, ?bool $overwrite = null, ?UploadedFile $poster = null): Document
    {
        [$doc, $error, $discard] = $this->withManifest(
            $uploadId,
            function (array $m, \Closure $save, string $dir) use ($overwrite, $poster): array {
                ($this->requireWrite)((int) $m['folderId']);

                $data = $this->completeData($m, $dir);

                $file = new UploadedFile((string) $m['name'], $data, (int) $m['size']);
                try {
                    $doc = ($this->store)($file, (int) $m['folderId'], $overwrite ?? (bool) $m['overwrite'], (bool) $m['showOriginal'], $poster, (bool) ($m['adjustEach'] ?? false));
                    return [$doc, null, true];
                } catch (NameConflictException $e) {
                    return [null, $e, false];
                } catch (\Throwable $e) {
                    return [null, $e, true];
                }
            }
        );

        if ($discard) {
            $this->removeDir($this->baseDir . '/' . $uploadId);
        }
        if ($error !== null) {
            throw $error;
        }

        return $doc;
    }

    /**
     * The end of an upload into a folder with a video type: complete, hashed and probed, the file stays
     * in the staging area until the person has assigned it ({@see VideoTypeService}). The server writes
     * what it read into the manifest; no later request can name a dimension. Asking again answers the same.
     * A file the probe refuses is removed at once: it fits no size whatever the person chooses.
     *
     * @return array{id: string, name: string, bytes: int, info: VideoInfo}
     * @throws ChunkUploadException incomplete, no video type (any more), or the probe's reason (415)
     */
    public function stage(string $uploadId): array
    {
        $file = $this->withManifest($uploadId, function (array $m, \Closure $save, string $dir): VideoInfo {
            ($this->requireWrite)((int) $m['folderId']);
            if (($this->typesOf((int) $m['folderId'])?->videoTypes ?? []) === []) {
                throw new ChunkUploadException('Dieser Ordner hat keinen Videotyp.', 409);
            }
            if (isset($m['video'])) {
                return VideoInfo::fromFacts($m['video']['info']);
            }
            $data = $this->completeData($m, $dir);
            $info = Mp4Probe::probe($data);
            if ($info->isAccepted()) {
                $sum = hash_file('sha256', $data);
                if ($sum === false) {
                    throw new \RuntimeException('ChunkedUploadService: cannot hash the data file.');
                }
                $m['video'] = ['sha256' => $sum, 'info' => $info->facts()];
                $save($m);
            }

            return $info;
        });
        if (!$file->isAccepted()) {
            $this->removeDir($this->baseDir . '/' . $uploadId);
            throw new ChunkUploadException($file->message(), 415);
        }

        return $this->staged([$uploadId])[$uploadId];
    }

    /**
     * The frame for the poster of a staged video, one request per frame: a JPEG by content with the
     * video's aspect. A second one replaces the first. A refused frame leaves the video as it is.
     *
     * @throws ChunkUploadException not staged, or no usable frame
     */
    public function frame(string $uploadId, UploadedFile $frame): void
    {
        $this->withManifest($uploadId, function (array $m, \Closure $save, string $dir) use ($frame): void {
            ($this->requireWrite)((int) $m['folderId']);
            if (!isset($m['video'])) {
                throw self::notStaged();
            }
            if (!$frame->isOk()) {
                throw new ChunkUploadException('Das Poster ist nicht angekommen.', 400);
            }
            $refusal = VideoFile::frameRefusal(@getimagesize($frame->tmpPath), (int) $m['video']['info']['width'], (int) $m['video']['info']['height']);
            if ($refusal !== null) {
                throw new ChunkUploadException($refusal, 415);
            }
            clearstatcache(true, $frame->tmpPath);
            $this->assertSpaceFor((int) filesize($frame->tmpPath));
            if (!@copy($frame->tmpPath, $dir . '/' . self::FRAME)) {
                throw new \RuntimeException("ChunkedUploadService: cannot write the frame in '{$dir}'.");
            }
            $save($m); // the last activity of this upload
        });
    }

    /**
     * What waits in the staging area, for the window. Nothing is taken.
     *
     * @param list<string> $uploadIds
     * @return array<string, array{id: string, folderId: int, name: string, bytes: int, info: VideoInfo, frame: bool}> by upload id
     * @throws ChunkUploadException an upload is unknown, another person's, or not staged
     */
    public function staged(array $uploadIds): array
    {
        $files = [];
        foreach ($uploadIds as $uploadId) {
            $files[$uploadId] = $this->withManifest($uploadId, static function (array $m, \Closure $save, string $dir) use ($uploadId): array {
                if (!isset($m['video'])) {
                    throw self::notStaged();
                }

                return [
                    'id'       => $uploadId,
                    'folderId' => (int) $m['folderId'],
                    'name'     => (string) $m['name'],
                    'bytes'    => (int) $m['size'],
                    'info'     => VideoInfo::fromFacts($m['video']['info']),
                    'frame'    => is_file($dir . '/' . self::FRAME),
                ];
            });
        }

        return $files;
    }

    /**
     * Hand staged files to `$fn`, which takes them over by rename. All manifests are locked while it runs
     * (in one order, so two requests cannot wait for each other); id, owner, `write` on the folder and
     * the finished probe are checked for each first. When `$fn` returns, the uploads are gone; when it
     * throws, they stay — a refusal costs the person no second upload.
     *
     * @template T
     * @param list<string> $uploadIds
     * @param \Closure(array<string, array{folderId: int, file: VideoFile}>): T $fn by upload id
     * @return T
     * @throws ChunkUploadException an upload is unknown, another person's, or not staged
     */
    public function withStaged(array $uploadIds, \Closure $fn): mixed
    {
        $ids = array_values(array_unique($uploadIds));
        if (count($ids) > VideoType::MAX_SIZES) {
            throw new ChunkUploadException('Zu viele Dateien für ein Video.', 400);
        }
        sort($ids, SORT_STRING);

        $result = $this->lockStaged($ids, [], $fn);
        foreach ($ids as $id) {
            $this->removeDir($this->baseDir . '/' . $id);
        }

        return $result;
    }

    /**
     * @param list<string> $ids still to lock
     * @param array<string, array{folderId: int, file: VideoFile}> $files
     */
    private function lockStaged(array $ids, array $files, \Closure $fn): mixed
    {
        if ($ids === []) {
            return $fn($files);
        }
        $id = array_shift($ids);

        return $this->withManifest($id, function (array $m, \Closure $save, string $dir) use ($id, $ids, $files, $fn): mixed {
            ($this->requireWrite)((int) $m['folderId']);
            if (!isset($m['video'])) {
                throw self::notStaged();
            }
            $data  = $this->completeData($m, $dir);
            $frame = is_file($dir . '/' . self::FRAME) ? @file_get_contents($dir . '/' . self::FRAME) : false;

            $files[$id] = [
                'folderId' => (int) $m['folderId'],
                'file'     => new VideoFile($data, (string) $m['name'], (int) $m['size'], (string) $m['video']['sha256'], VideoInfo::fromFacts($m['video']['info']), $frame === false ? null : $frame),
            ];

            return $this->lockStaged($ids, $files, $fn);
        });
    }

    /** The data file of an upload that received everything. @throws ChunkUploadException */
    private function completeData(array $m, string $dir): string
    {
        $missing = (int) $m['chunks'] - count((array) $m['received']);
        if ($missing > 0) {
            throw new ChunkUploadException(t('dms.upload.incomplete', ['missing' => $missing]), 409);
        }
        $data = $dir . '/' . self::DATA;
        clearstatcache(true, $data);
        if (!is_file($data) || filesize($data) !== (int) $m['size']) {
            throw new ChunkUploadException(t('dms.upload.sizeMismatch'), 409);
        }

        return $data;
    }

    private function typesOf(int $folderId): ?FolderTypeList
    {
        return $this->folderTypes !== null ? ($this->folderTypes)($folderId) : null;
    }

    private static function notStaged(): ChunkUploadException
    {
        return new ChunkUploadException('Diese Datei ist noch nicht vollständig hochgeladen.', 409);
    }

    /** The owner gives up: the upload and its bytes are removed. */
    public function abort(string $uploadId): void
    {
        $this->withManifest($uploadId, static fn (): bool => true);
        $this->removeDir($this->baseDir . '/' . $uploadId);
    }

    /**
     * Remove uploads that received nothing for `$olderThanSeconds` (the manifest is
     * rewritten with every chunk, so its mtime is the last activity). An upload whose
     * manifest is locked right now (a chunk or a finish in flight) is left alone.
     *
     * @return int removed uploads
     */
    public function cleanup(int $olderThanSeconds = self::TTL_SECONDS): int
    {
        if (!is_dir($this->baseDir)) {
            return 0;
        }
        $removed = 0;
        $cutoff  = time() - max(0, $olderThanSeconds);
        foreach (scandir($this->baseDir) ?: [] as $entry) {
            $dir = $this->baseDir . '/' . $entry;
            if (preg_match(self::ID, $entry) !== 1 || !is_dir($dir)) {
                continue;
            }
            $manifest = $dir . '/' . self::MANIFEST;
            clearstatcache(true, $manifest);
            $touched = is_file($manifest) ? (int) filemtime($manifest) : (int) filemtime($dir);
            if ($touched >= $cutoff) {
                continue;
            }
            $h = is_file($manifest) ? @fopen($manifest, 'rb') : null;
            if ($h === false || ($h !== null && !flock($h, LOCK_EX | LOCK_NB))) {
                if (is_resource($h)) {
                    fclose($h);
                }
                continue; // busy right now — the next sweep takes it
            }
            if ($h !== null) {
                flock($h, LOCK_UN);
                fclose($h);
            }
            $this->removeDir($dir);
            $removed++;
        }

        return $removed;
    }

    /**
     * The file name as it will be stored: last path segment, no control characters,
     * trimmed; '' = unusable.
     */
    public static function cleanName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $pos  = strrpos($name, '/');
        if ($pos !== false) {
            $name = substr($name, $pos + 1);
        }
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name));

        return $name === '.' || $name === '..' || strlen($name) > 255 ? '' : $name;
    }

    /**
     * Run `$fn(manifest, save, dir)` under an exclusive lock on the manifest, after the id
     * and the owner were checked. Unknown id, removed upload, other owner — all «not found».
     */
    private function withManifest(string $uploadId, \Closure $fn): mixed
    {
        if (preg_match(self::ID, $uploadId) !== 1) {
            throw self::notFound();
        }
        $dir  = $this->baseDir . '/' . $uploadId;
        $path = $dir . '/' . self::MANIFEST;
        $h    = is_file($path) ? @fopen($path, 'r+b') : false;
        if ($h === false) {
            throw self::notFound();
        }

        try {
            if (!flock($h, LOCK_EX)) {
                throw new \RuntimeException('ChunkedUploadService: cannot lock the manifest.');
            }
            clearstatcache(true, $path);
            if (!is_file($path)) {
                throw self::notFound(); // removed while we waited (a finish or an abort)
            }
            $m = json_decode((string) stream_get_contents($h, -1, 0), true);
            if (!is_array($m) || !isset($m['folderId'], $m['name'], $m['size'], $m['chunkBytes'], $m['chunks'], $m['owner'])) {
                throw self::notFound();
            }
            $owner = ($this->owner)();
            if ($owner === '' || !hash_equals((string) $m['owner'], hash('sha256', $owner))) {
                throw self::notFound();
            }

            $save = static function (array $manifest) use ($h): void {
                $json = json_encode($manifest, JSON_UNESCAPED_UNICODE);
                if (!ftruncate($h, 0) || !rewind($h) || fwrite($h, (string) $json) !== strlen((string) $json)) {
                    throw new \RuntimeException('ChunkedUploadService: cannot write the manifest.');
                }
                fflush($h);
            };

            return $fn($m, $save, $dir);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** 507 unless the disk holds `$bytes` plus the reserve; an unknown free space does not refuse. */
    private function assertSpaceFor(int $bytes): void
    {
        $free = $this->freeSpace !== null ? ($this->freeSpace)($this->baseDir) : @disk_free_space($this->baseDir);
        if (is_float($free) && $free < $bytes + self::DISK_RESERVE) {
            throw new ChunkUploadException(t('dms.upload.noSpace'), 507);
        }
    }

    /** Open uploads whose manifest names this owner hash. */
    private function openUploadsOf(string $ownerHash): int
    {
        $count = 0;
        foreach (scandir($this->baseDir) ?: [] as $entry) {
            $manifest = $this->baseDir . '/' . $entry . '/' . self::MANIFEST;
            if (preg_match(self::ID, $entry) === 1 && is_file($manifest)) {
                $m      = json_decode((string) @file_get_contents($manifest), true);
                $count += is_array($m) && hash_equals((string) ($m['owner'] ?? ''), $ownerHash) ? 1 : 0;
            }
        }

        return $count;
    }

    private function ensureBaseDir(): void
    {
        if (!is_dir($this->baseDir) && !@mkdir($this->baseDir, 0700, true) && !is_dir($this->baseDir)) {
            throw new \RuntimeException("ChunkedUploadService: cannot create '{$this->baseDir}'.");
        }
    }

    /** The upload directory holds only flat files (manifest, data, frame). */
    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink($dir . '/' . $entry);
            }
        }
        @rmdir($dir);
    }

    private static function notFound(): ChunkUploadException
    {
        return new ChunkUploadException(t('dms.upload.notFound'), 404);
    }
}

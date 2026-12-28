<?php

namespace Z77\Module\Dms\Images;

/**
 * The disposable files of «Bild anpassen» (DMS-IMAGE-OUT-001 stage 5, image-tool-bauplan §8):
 * per document a directory under `var/lib/dms/preview/<id>/` with
 *
 * - `stage-<key>.<ext>` — the picture of step 1 (whole picture, upright, a large box);
 * - `master-<key>.png`  — the crop at the type's largest size, lossless and unsharpened: the
 *   left side of the comparison and the source of every preview, computed ONCE per crop;
 * - `p-<random>.<ext>`  — one encoding of the master in the dialog's values; a new one replaces
 *   the previous ones of the document.
 *
 * Nothing here is stored on the document; nothing is reachable by URL — the Drive serves a file
 * only through its gated action, by a name {@see find()} accepts. The directory goes when the
 * person applies or closes; anything older than {@see MAX_AGE} goes at the next preview call of
 * anybody ({@see sweep()}).
 */
final class ImageAdjustPreview
{
    /** Seconds a file outlives its last use. */
    public const MAX_AGE = 3600;

    /** The only names {@see find()} hands out: what this class writes, nothing a request makes up. */
    private const NAME = '/\A(?:stage-[0-9a-f]{16}\.(?:webp|jpg)|master-[0-9a-f]{16}\.png|p-[0-9a-f]{24}\.(?:jpg|webp|png))\z/';

    public function __construct(private string $base) {}

    /** Under the installation's `var/lib/dms/preview`. */
    public static function forInstallation(): self
    {
        return new self(rtrim(str_replace('\\', '/', ABS_BASE_PATH), '/') . '/var/lib/dms/preview');
    }

    /**
     * The file of a key, computed by `$make` only when it is not there yet (a stage, a master).
     * Written to a temporary name first, so a reader never sees half a file.
     *
     * @param \Closure(): string $make the file's bytes
     * @return string the file's name
     */
    public function cached(int $id, string $prefix, string $key, string $ext, \Closure $make): string
    {
        $name = $prefix . '-' . substr(hash('sha256', $key), 0, 16) . '.' . $ext;
        $path = $this->dir($id, create: true) . '/' . $name;
        if (is_file($path)) {
            @touch($path);

            return $name;
        }
        $this->write($path, $make());

        return $name;
    }

    /**
     * A new preview of the document; the earlier ones of it go (the dialog shows only the newest).
     *
     * @return string the file's name
     */
    public function put(int $id, string $ext, string $bytes): string
    {
        $dir = $this->dir($id, create: true);
        foreach (glob($dir . '/p-*') ?: [] as $old) {
            @unlink($old);
        }
        $name = 'p-' . bin2hex(random_bytes(12)) . '.' . $ext;
        $this->write($dir . '/' . $name, $bytes);

        return $name;
    }

    /** The path of a file of the document, or null (unknown name, gone). */
    public function find(int $id, string $name): ?string
    {
        if ($id < 1 || preg_match(self::NAME, $name) !== 1) {
            return null;
        }
        $path = $this->dir($id) . '/' . $name;

        return is_file($path) ? $path : null;
    }

    /** Every file of the document: applied, closed, or the document went. */
    public function discard(int $id): void
    {
        $dir = $this->dir($id);
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    /** Files older than {@see MAX_AGE}, of every document; a directory left empty goes too. */
    public function sweep(?int $now = null): void
    {
        $now ??= time();
        foreach (glob(rtrim($this->base, '/') . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (preg_match('/\A[1-9][0-9]*\z/', basename($dir)) !== 1) {
                continue;
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                $mtime = @filemtime($file);
                if ($mtime !== false && $now - $mtime > self::MAX_AGE) {
                    @unlink($file);
                }
            }
            if ((glob($dir . '/*') ?: []) === []) {
                @rmdir($dir);
            }
        }
    }

    private function dir(int $id, bool $create = false): string
    {
        $dir = rtrim($this->base, '/') . '/' . $id;
        if ($create && !is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("ImageAdjustPreview: cannot create {$dir}.");
        }

        return $dir;
    }

    private function write(string $path, string $bytes): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $bytes) !== strlen($bytes) || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("ImageAdjustPreview: cannot write {$path}.");
        }
    }
}

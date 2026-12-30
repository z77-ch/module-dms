<?php

namespace Z77\Module\Dms\Videos;

use Z77\Shared\ValueObjects\UploadedFile;

/**
 * One probed file on its way into a video set: where its bytes wait, what the probe read, and the
 * frame for its poster. Taking it over MOVES the file ({@see \Z77\Module\Dms\Services\SaveService::saveVideoSet()}).
 */
final class VideoFile
{
    /** @param string|null $poster the bytes of a checked frame ({@see frameRefusal()}), null = none */
    public function __construct(
        public readonly string $path,
        public readonly string $name,
        public readonly int $bytes,
        public readonly string $sha256,
        public readonly VideoInfo $info,
        public readonly ?string $poster = null,
        public readonly bool $isHttpUpload = false,
    ) {
    }

    /** @throws \RuntimeException the file cannot be read */
    public static function of(UploadedFile $file, VideoInfo $info, ?string $sha256 = null, ?string $poster = null, bool $isHttpUpload = false): self
    {
        $sum = $sha256 ?? $file->sha256();
        if ($sum === null) {
            throw new \RuntimeException('VideoFile: cannot read the file.');
        }

        return new self($file->tmpPath, $file->originalName, $file->size, $sum, $info, $poster, $isHttpUpload);
    }

    /**
     * Whether a picture may be the poster of a video of this size: a JPEG by content with the
     * video's aspect within 2 %. Null = it may, else the reason for the person.
     *
     * @param array<int|string, mixed>|false $size the answer of `getimagesize()` / `getimagesizefromstring()`
     */
    public static function frameRefusal(array|false $size, int $videoWidth, int $videoHeight): ?string
    {
        if ($size === false || ($size[2] ?? null) !== IMAGETYPE_JPEG || $size[0] < 1 || $size[1] < 1) {
            return 'Das Poster ist kein JPEG.';
        }
        $frame = $size[0] * $videoHeight;
        $video = $videoWidth * $size[1];

        return abs($frame - $video) * 100 <= $video * 2 ? null
            : "Das Poster hat nicht die Form des Videos ({$size[0]} × {$size[1]} zu {$videoWidth} × {$videoHeight}).";
    }
}

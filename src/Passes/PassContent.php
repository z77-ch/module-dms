<?php

namespace Z77\Module\Dms\Passes;

use Z77\Imaging\Imaging;
use Z77\Imaging\Probe;
use Z77\Imaging\UnsupportedSource;
use Z77\Module\Dms\Images\DocumentKind;
use Z77\Module\Dms\Images\Metadata\ByteSink;
use Z77\Module\Dms\Images\Metadata\ByteStream;
use Z77\Module\Dms\Images\Metadata\GifStripper;
use Z77\Module\Dms\Images\Metadata\MalformedImage;
use Z77\Module\Dms\Images\UploadTypes;
use Z77\Module\Dms\Videos\Mp4Probe;
use Z77\Module\Dms\Videos\VideoRefusal;
use Z77\Shared\Upload\UploadPolicy;

/**
 * What a file IS that a pass-through type takes, read from its content before anything is stored
 * (DMS-PASS-TYPE-001, content-area-folder-bauplan §11.5). Extension and content must agree; the MIME is
 * the server's, never the client's and never the caller's.
 */
final class PassContent
{
    /** What a video type would refuse and a pass-through type takes: the file is a film all the same. */
    private const UNCHECKED = [VideoRefusal::Codec, VideoRefusal::CodecProfile, VideoRefusal::Matrix, VideoRefusal::SeveralVideoTracks, VideoRefusal::NoDimensions];

    /** @param int|null $width of a film, where it states one, and of a Lottie animation; a picture's size is read with its orientation by the save path */
    private function __construct(
        public readonly PassType $type,
        public readonly string $mime,
        public readonly DocumentKind $kind,
        public readonly ?int $width = null,
        public readonly ?int $height = null,
    ) {
    }

    /** Whether the content is a picture without movement — a matter of the image types where a folder has some. */
    public static function isStill(string $path): bool
    {
        try {
            return !Probe::inspect($path)->animated;
        } catch (UnsupportedSource) {
            return self::gifFrames($path) === 1;
        }
    }

    /**
     * @param string $ext the extension it will be stored under; `$type` names it
     * @throws \RuntimeException why the file does not pass, as the person reads it
     */
    public static function read(PassType $type, string $ext, string $path, UploadTypes $allowed): self
    {
        $kind = (string) PassType::kindOf($ext);
        $mime = PassType::KINDS[$kind];
        // The installation's rules win: an extension it stores as an unknown file is no picture and no film here.
        $stored = $allowed->kindFor($mime, $ext);
        if ($stored === null || $stored !== DocumentKind::fromMime($mime, $ext)) {
            throw new \RuntimeException('Dieser Dateityp geht hier nicht unverändert durch.');
        }
        if ($type->maxBytes !== null && filesize($path) > $type->maxBytes) {
            throw new \RuntimeException("{$type->label()}: grösser als " . UploadPolicy::formatBytes($type->maxBytes) . '.');
        }
        if ($kind === 'mp4') {
            return self::film($type, $mime, $stored, $path);
        }
        if ($kind === 'json') {
            if (filesize($path) > LottieDocument::MAX_BYTES) {
                throw new \RuntimeException("{$type->label()}: grösser als " . UploadPolicy::formatBytes(LottieDocument::MAX_BYTES) . '.');
            }
            $lottie = LottieDocument::read($path);

            return new self($type, $mime, $stored, $lottie->width, $lottie->height);
        }
        self::assertPicture($kind, $mime, $path);

        return new self($type, $mime, $stored);
    }

    /** Not judged for codec, size or length — but a film it must be, and a readable one. */
    private static function film(PassType $type, string $mime, DocumentKind $kind, string $path): self
    {
        $info = Mp4Probe::probe($path);
        if ($info->refusal === VideoRefusal::NotMp4) {
            throw new \RuntimeException('Das ist kein MP4-Video.');
        }
        if (!$info->isAccepted() && !in_array($info->refusal, self::UNCHECKED, true)) {
            throw new \RuntimeException($info->message());
        }

        return new self($type, $mime, $kind, $info->width ?: null, $info->height ?: null);
    }

    private static function assertPicture(string $kind, string $mime, string $path): void
    {
        $size = @getimagesize($path);
        $ok   = $size !== false && $size['mime'] === $mime;
        if ($ok && $kind === 'gif') {
            $ok = self::gifFrames($path) > 0;
        } elseif ($ok) {
            try {
                Probe::inspect($path);
            } catch (UnsupportedSource) {
                $ok = false;
            }
        }
        if (!$ok) {
            throw new \RuntimeException('Das ist kein lesbares Bild im Format ' . strtoupper($kind) . '.');
        }
        if ($size[0] > Imaging::MAX_SIDE || $size[1] > Imaging::MAX_SIDE || $size[0] * $size[1] > Imaging::MAX_PIXELS) {
            throw new \RuntimeException(sprintf('Bild zu gross: %d × %d px, höchstens %d Megapixel und %d px pro Seite.', $size[0], $size[1], intdiv(Imaging::MAX_PIXELS, 1_000_000), Imaging::MAX_SIDE));
        }
    }

    /** The pictures of a GIF; 0 = none, or one whose public copy could not be made ({@see GifStripper}). */
    private static function gifFrames(string $path): int
    {
        $in  = @fopen($path, 'rb');
        $out = fopen('php://temp', 'w+b');
        if ($in === false || $out === false) {
            return 0;
        }
        try {
            return (new GifStripper())->strip(new ByteStream($in), new ByteSink($out));
        } catch (MalformedImage) {
            return 0;
        } finally {
            fclose($in);
            fclose($out);
        }
    }
}

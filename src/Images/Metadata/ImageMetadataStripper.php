<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Images\Metadata;

/**
 * Writes a copy of an image without its metadata — for delivering a PUBLIC image, while the
 * original in the drive keeps everything (owner decision 2026-12-26).
 *
 * **Lossless:** the container is rewritten, the pixel data is copied byte for byte — no decode, no
 * re-encode, the picture is identical. Dropped is «all metadata»: EXIF (GPS, camera, thumbnail),
 * XMP, IPTC (credit and copyright too), comments, text chunks, time stamps, multi-picture data and
 * anything appended after the image's end. Kept is what the picture needs to look the same: the
 * ICC colour profile and the format's colour / frame headers. What each container keeps and drops
 * in detail: {@see JpegStripper}, {@see PngStripper}, {@see WebpStripper}, {@see GifStripper}.
 *
 * **Fail closed:** the parser has no ext-exif behind it and trusts nothing it cannot read without
 * doubt — a truncated or inconsistent file is {@see StripOutcome::Malformed}, never a "cleaned"
 * copy that still carries a tail. A format without a model (HEIC, AVIF, TIFF, SVG, …) is
 * {@see StripOutcome::Unsupported}. BMP and ICO have no metadata model: they are copied as they are.
 *
 * Streams: a file of any size is read and written in pieces; only headers and single segments are
 * held in memory.
 */
final class ImageMetadataStripper
{
    /** MIME (lower case, without parameters) => container. */
    private const CONTAINERS = [
        'image/jpeg'               => 'jpeg',
        'image/png'                => 'png',
        'image/webp'               => 'webp',
        'image/gif'                => 'gif',
        'image/bmp'                => 'bmp',
        'image/x-icon'             => 'ico',
        'image/vnd.microsoft.icon' => 'ico',
    ];

    /** image/jpeg, image/png, image/webp, image/gif (also image/bmp, image/x-icon, image/vnd.microsoft.icon = pass-through copy). */
    public function supports(string $mime): bool
    {
        return isset(self::CONTAINERS[self::normalise($mime)]);
    }

    /**
     * Streams $source into $target without the metadata (see the class docblock).
     *
     * The caller passes a temp path and renames it on `Cleaned`; on anything else the target is
     * removed — also when it existed before the call (a `tempnam()` file) — so nothing half-written
     * or unchecked is left behind.
     *
     * @param int $keepOrientation 2..8: for JPEG only, write a minimal EXIF APP1 carrying ONLY the
     *                             Orientation tag (one IFD entry, no thumbnail) so a browser still
     *                             turns the picture; 1 = no EXIF at all. Ignored for other formats.
     *
     * @throws \InvalidArgumentException when $keepOrientation is not 1..8 or source and target are one file
     * @throws \RuntimeException         when the source cannot be opened or the target not written (target removed)
     */
    public function strip(string $source, string $target, string $mime, int $keepOrientation = 1): StripOutcome
    {
        if ($keepOrientation < 1 || $keepOrientation > 8) {
            throw new \InvalidArgumentException("ImageMetadataStripper: keepOrientation must be 1..8, got {$keepOrientation}.");
        }
        $container = self::CONTAINERS[self::normalise($mime)] ?? null;
        if ($container === null) {
            self::discard($target);

            return StripOutcome::Unsupported;
        }
        $sourceReal = realpath($source);
        if ($sourceReal !== false && $sourceReal === realpath($target)) {
            throw new \InvalidArgumentException('ImageMetadataStripper: source and target are the same file.');
        }

        $input = @fopen($source, 'rb');
        if ($input === false) {
            self::discard($target);
            throw new \RuntimeException("ImageMetadataStripper: the source '{$source}' cannot be opened.");
        }
        $output = @fopen($target, 'wb');
        if ($output === false) {
            fclose($input);
            self::discard($target);
            throw new \RuntimeException("ImageMetadataStripper: the target '{$target}' cannot be opened for writing.");
        }

        $outcome = null;
        $closed  = false;
        try {
            $in   = new ByteStream($input);
            $sink = new ByteSink($output);
            match ($container) {
                'jpeg' => (new JpegStripper())->strip($in, $sink, $keepOrientation),
                'png'  => (new PngStripper())->strip($in, $sink),
                'webp' => (new WebpStripper())->strip($in, $sink),
                'gif'  => (new GifStripper())->strip($in, $sink),
                'bmp'  => self::copy($in, $sink, 'BM'),
                'ico'  => self::copy($in, $sink, "\x00\x00\x01\x00"),
            };
            $sink->flush();
            $outcome = StripOutcome::Cleaned;
        } catch (MalformedImage) {
            $outcome = StripOutcome::Malformed;
        } finally {
            fclose($input);
            $closed = fclose($output);
            // A thrown error leaves $outcome null: the target goes too.
            if ($outcome !== StripOutcome::Cleaned || !$closed) {
                self::discard($target);
            }
        }
        if (!$closed) {
            throw new \RuntimeException("ImageMetadataStripper: the target '{$target}' could not be completed.");
        }

        return $outcome;
    }

    /** A container without a metadata model: checked by its magic bytes, then copied as it is. */
    private static function copy(ByteStream $in, ByteSink $out, string $magic): void
    {
        $head = $in->read(strlen($magic));
        if ($head !== $magic) {
            throw new MalformedImage('The file does not start like its format.');
        }
        $out->write($head);
        $in->passRest($out);
    }

    private static function discard(string $target): void
    {
        clearstatcache(true, $target);
        if (is_file($target)) {
            @unlink($target);
        }
    }

    private static function normalise(string $mime): string
    {
        return strtolower(trim(explode(';', $mime, 2)[0]));
    }
}

<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Images\Metadata;

/**
 * @internal The WebP part of {@see ImageMetadataStripper}: walks the RIFF chunks and copies the
 *           image and colour chunks as they are. No pixel is decoded.
 *
 * **Kept:** VP8X (with its EXIF and XMP flag bits cleared), VP8, VP8L, ALPH, ICCP, ANIM and ANMF;
 * inside an ANMF frame only ALPH, VP8 and VP8L (its size is rewritten). **Dropped:** EXIF, XMP and
 * every unknown chunk, at both levels; anything after the RIFF end. The RIFF size is rewritten;
 * an odd chunk gets its pad byte.
 *
 * **Malformed:** no «RIFF … WEBP» header; a RIFF size beyond the file; a first chunk other than
 * VP8, VP8L or VP8X; VP8X not 10 bytes or not first; an ANMF below its 16-byte header; a chunk
 * whose size overruns its parent; no VP8, VP8L or ANMF at all.
 */
final class WebpStripper
{
    /** VP8X flag bits: 0x20 ICC, 0x10 alpha, 0x08 EXIF, 0x04 XMP, 0x02 animation. */
    private const FLAG_EXIF_XMP = 0x08 | 0x04;

    private const KEEP_TOP   = ['VP8 ', 'VP8L', 'ALPH', 'ICCP', 'ANIM'];
    private const KEEP_FRAME = ['ALPH', 'VP8 ', 'VP8L'];
    private const IMAGE      = ['VP8 ', 'VP8L', 'ANMF'];

    public function strip(ByteStream $in, ByteSink $out): void
    {
        if ($in->read(4) !== 'RIFF') {
            throw new MalformedImage('No RIFF header.');
        }
        $size = $in->u32le();
        if ($in->read(4) !== 'WEBP' || $size < 4 + 8) {
            throw new MalformedImage('No WebP form, or a RIFF size too small for one chunk.');
        }

        $out->write("RIFF\x00\x00\x00\x00WEBP");
        $this->chunks($in, $out, $size - 4, true);
        $out->patch(4, pack('V', $out->position() - 8));
    }

    /**
     * The chunks of $remaining bytes: the file's top level ($top) or the frame data of an ANMF.
     * Every byte of $remaining is consumed; a chunk that overruns it is malformed.
     */
    private function chunks(ByteStream $in, ByteSink $out, int $remaining, bool $top): void
    {
        $first    = true;
        $hasImage = false;
        while ($remaining > 0) {
            if ($remaining < 8) {
                throw new MalformedImage('A WebP chunk header cut off.');
            }
            $fourcc     = $in->read(4);
            $size       = $in->u32le();
            $remaining -= 8;
            if ($size > $remaining) {
                throw new MalformedImage("The WebP chunk '{$fourcc}' overruns its parent.");
            }
            // Odd sizes are followed by one pad byte; a writer that left it off the very last
            // chunk (the parent's size then ends with the data) is accepted.
            $pad = ($size & 1) === 1 && $remaining > $size ? 1 : 0;

            if ($top && $first && !in_array($fourcc, ['VP8 ', 'VP8L', 'VP8X'], true)) {
                throw new MalformedImage('A WebP whose first chunk is no image header.');
            }
            if (in_array($fourcc, self::IMAGE, true)) {
                $hasImage = true;
            }

            if ($top && $fourcc === 'VP8X') {
                if (!$first || $size !== 10) {
                    throw new MalformedImage('VP8X not first or not 10 bytes.');
                }
                $payload = $in->read(10);
                $flags   = ord($payload[0]) & ~self::FLAG_EXIF_XMP & 0xFF;
                $out->write('VP8X' . pack('V', 10) . chr($flags) . substr($payload, 1));
            } elseif ($top && $fourcc === 'ANMF') {
                if ($size < 16) {
                    throw new MalformedImage('An ANMF frame below its 16-byte header.');
                }
                $out->write('ANMF' . "\x00\x00\x00\x00");
                $start = $out->position();
                $out->write($in->read(16));
                $this->chunks($in, $out, $size - 16, false);
                $written = $out->position() - $start;
                $out->patch($start - 4, pack('V', $written));
                if (($written & 1) === 1) {
                    $out->write("\x00");
                }
                $in->pass($pad, null);
            } elseif (in_array($fourcc, $top ? self::KEEP_TOP : self::KEEP_FRAME, true)) {
                $out->write($fourcc . pack('V', $size));
                $in->pass($size, $out);
                $in->pass($pad, null);
                if (($size & 1) === 1) {
                    $out->write("\x00");
                }
            } else {
                $in->pass($size + $pad, null); // EXIF, XMP, unknown
            }

            $remaining -= $size + $pad;
            $first      = false;
        }
        if ($top && !$hasImage) {
            throw new MalformedImage('A WebP without image data.');
        }
    }
}

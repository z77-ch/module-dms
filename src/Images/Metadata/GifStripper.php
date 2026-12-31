<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Images\Metadata;

/**
 * @internal The GIF part of {@see ImageMetadataStripper}: walks the blocks and copies what draws
 *           the picture. No pixel is decoded.
 *
 * **Kept:** header, logical screen descriptor, global and local colour tables, image descriptors
 * with their LZW data, Graphics Control Extensions, and the application extensions NETSCAPE2.0 /
 * ANIMEXTS1.0 (looping) and ICCRGBG1012 (the ICC colour profile); the trailer. **Dropped:** Comment
 * and Plain Text extensions, every other application extension (XMP «XMP DataXMP» among them — its
 * «magic trailer» lets it be skipped as ordinary sub-blocks), unknown extensions, anything after
 * the trailer.
 *
 * **Malformed:** no GIF87a / GIF89a header; a block introducer other than image, extension or
 * trailer; an LZW code size above 11; no image at all; the file ending before the trailer.
 */
final class GifStripper
{
    private const KEEP_APPLICATIONS = ['NETSCAPE2.0', 'ANIMEXTS1.0', 'ICCRGBG1012'];

    /** @return int the number of pictures: more than one = it moves */
    public function strip(ByteStream $in, ByteSink $out): int
    {
        $header = $in->read(6);
        if ($header !== 'GIF87a' && $header !== 'GIF89a') {
            throw new MalformedImage('No GIF header.');
        }
        $screen = $in->read(7);
        $out->write($header . $screen);
        $this->colourTable($in, $out, ord($screen[4]));

        $images = 0;
        while (true) {
            $introducer = $in->byte();
            if ($introducer === 0x2C) {
                $descriptor = $in->read(9);
                $out->write("\x2C" . $descriptor);
                $this->colourTable($in, $out, ord($descriptor[8]));
                $codeSize = $in->byte();
                if ($codeSize > 11) {
                    throw new MalformedImage('A GIF LZW code size above 11.');
                }
                $out->write(chr($codeSize));
                $this->subBlocks($in, $out);
                $images++;
            } elseif ($introducer === 0x21) {
                $this->extension($in, $out);
            } elseif ($introducer === 0x3B) {
                if ($images === 0) {
                    throw new MalformedImage('A GIF without an image.');
                }
                $out->write("\x3B");

                return $images; // anything after the trailer is not read
            } else {
                throw new MalformedImage(sprintf('An unknown GIF block 0x%02X.', $introducer));
            }
        }
    }

    private function extension(ByteStream $in, ByteSink $out): void
    {
        $label = $in->byte();
        if ($label === 0xF9) { // Graphics Control: delay, disposal, transparency
            $out->write("\x21\xF9");
            $this->subBlocks($in, $out);

            return;
        }
        if ($label === 0xFF) { // Application: an 11-byte identifier + authentication code first
            $length = $in->byte();
            if ($length === 0) {
                return; // an empty application extension, terminator read
            }
            $identifier = $in->read($length);
            if ($length === 11 && in_array($identifier, self::KEEP_APPLICATIONS, true)) {
                $out->write("\x21\xFF\x0B" . $identifier);
                $this->subBlocks($in, $out);

                return;
            }
        }
        // Comment (0xFE), Plain Text (0x01), other applications, unknown labels: dropped.
        $this->subBlocks($in, null);
    }

    /** A colour table after a descriptor whose packed byte has the table flag (0x80); size 2^(n+1) × 3. */
    private function colourTable(ByteStream $in, ByteSink $out, int $packed): void
    {
        if (($packed & 0x80) !== 0) {
            $in->pass(3 << (($packed & 0x07) + 1), $out);
        }
    }

    /** Data sub-blocks up to and with the zero-length terminator; $sink null drops them. */
    private function subBlocks(ByteStream $in, ?ByteSink $sink): void
    {
        while (true) {
            $length = $in->byte();
            $sink?->write(chr($length));
            if ($length === 0) {
                return;
            }
            $in->pass($length, $sink);
        }
    }
}

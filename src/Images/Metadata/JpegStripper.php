<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Images\Metadata;

/**
 * @internal The JPEG part of {@see ImageMetadataStripper}: walks the marker segments and copies
 *           only what decoding and colour need. No pixel is decoded.
 *
 * **Kept** (in their order): APP0 «JFIF» — rewritten without its embedded thumbnail; APP2
 * «ICC_PROFILE» (every chunk); APP14 «Adobe» (the colour transform); the frame and table segments
 * (SOFn, DHT, DAC, DQT, DRI, DNL, DHP, EXP); every SOS with its entropy-coded data as it is
 * (several scans in a progressive file, RSTn and stuffed bytes included); EOI.
 *
 * **Dropped:** APP1 (EXIF with GPS and thumbnail, XMP, extended XMP), APP13 (IPTC / Photoshop),
 * APP2 other than ICC (MPF of multi-picture files, FlashPix), every other APPn, COM, fill bytes
 * between segments, and anything after EOI (a motion photo appends its video there).
 *
 * **Malformed:** no SOI; a byte where a marker must stand; a segment length below 2 or beyond the
 * file; a marker no baseline / progressive / hierarchical JPEG uses outside the entropy data
 * (TEM, RSTn, a second SOI, JPG, JPGn, the reserved codes); SOS before a frame header; EOI before
 * any scan; the file ending before EOI.
 */
final class JpegStripper
{
    private const APP0  = 0xE0;
    private const APP2  = 0xE2;
    private const APP14 = 0xEE;
    private const SOS   = 0xDA;
    private const EOI   = 0xD9;

    /** Frame headers: SOF0–3, SOF5–7, SOF9–11, SOF13–15 (0xC4 DHT, 0xC8 JPG and 0xCC DAC are not). */
    private const FRAME_HEADERS = [0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF];

    /** Table and misc segments decoding needs: DHT, DAC, DQT, DNL, DRI, DHP, EXP. */
    private const TABLES = [0xC4, 0xCC, 0xDB, 0xDC, 0xDD, 0xDE, 0xDF];

    /**
     * @param int $keepOrientation 2..8 writes {@see orientationSegment()} right after SOI (after a
     *                             leading JFIF APP0, which wants to be first); 1 writes no EXIF
     */
    public function strip(ByteStream $in, ByteSink $out, int $keepOrientation): void
    {
        if ($in->read(2) !== "\xFF\xD8") {
            throw new MalformedImage('No JPEG start-of-image.');
        }
        $out->write("\xFF\xD8");

        $orientationDue = $keepOrientation >= 2;
        $first          = true;
        $frame          = false;
        $scanned        = false;
        $marker         = $this->nextMarker($in);

        while (true) {
            if ($orientationDue && !($first && $marker === self::APP0)) {
                $out->write(self::orientationSegment($keepOrientation));
                $orientationDue = false;
            }
            $first = false;

            if ($marker === self::EOI) {
                if (!$scanned) {
                    throw new MalformedImage('A JPEG without any scan.');
                }
                $out->write("\xFF\xD9");

                return; // anything after EOI is not read
            }
            if ($marker === self::SOS) {
                if (!$frame) {
                    throw new MalformedImage('A scan before the frame header.');
                }
                $this->copySegment($in, $out, $marker);
                $scanned = true;
                $marker  = $in->passEntropyData($out);
                continue;
            }

            if (in_array($marker, self::FRAME_HEADERS, true)) {
                $frame = true;
                $this->copySegment($in, $out, $marker);
            } elseif (in_array($marker, self::TABLES, true)) {
                $this->copySegment($in, $out, $marker);
            } elseif ($marker >= 0xE0 && $marker <= 0xEF) {
                $this->application($in, $out, $marker);
            } elseif ($marker === 0xFE) {
                $in->pass($this->payloadLength($in), null); // COM
            } else {
                throw new MalformedImage(sprintf('An unexpected JPEG marker 0xFF%02X.', $marker));
            }
            $marker = $this->nextMarker($in);
        }
    }

    /**
     * The APP1 segment that carries ONLY the Orientation tag: a big-endian TIFF header and one IFD
     * with exactly one entry (0x0112, SHORT, count 1), no next IFD, no thumbnail — so a browser
     * still turns the picture as the camera meant, and nothing else of the EXIF remains.
     */
    public static function orientationSegment(int $orientation): string
    {
        $tiff = "MM\x00\x2A" . pack('N', 8)
            . pack('n', 1)
            . pack('nnN', 0x0112, 3, 1) . pack('n', $orientation) . "\x00\x00"
            . pack('N', 0);
        $payload = "Exif\x00\x00" . $tiff;

        return "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
    }

    /** An APPn segment: the three that carry colour or the JFIF frame are kept, the rest dropped. */
    private function application(ByteStream $in, ByteSink $out, int $marker): void
    {
        $length  = $this->payloadLength($in);
        $payload = $in->read($length);

        if ($marker === self::APP0) {
            // JFIF: "JFIF\0", version, units, densities, thumbnail width + height, thumbnail pixels.
            // The thumbnail is a small copy of the picture as it once was (an earlier crop) — out.
            // A JFXX / AVI1 / other APP0 is dropped.
            if (strlen($payload) >= 14 && str_starts_with($payload, "JFIF\x00")) {
                $this->writeSegment($out, $marker, substr($payload, 0, 12) . "\x00\x00");
            }

            return;
        }
        if ($marker === self::APP2 && str_starts_with($payload, "ICC_PROFILE\x00")) {
            $this->writeSegment($out, $marker, $payload);

            return;
        }
        if ($marker === self::APP14 && str_starts_with($payload, 'Adobe')) {
            $this->writeSegment($out, $marker, $payload);
        }
        // APP1 (EXIF, XMP), APP13 (IPTC), APP2 MPF / FlashPix and every other APPn: dropped.
    }

    private function copySegment(ByteStream $in, ByteSink $out, int $marker): void
    {
        $length = $this->payloadLength($in);
        $out->write("\xFF" . chr($marker) . pack('n', $length + 2));
        $in->pass($length, $out);
    }

    private function writeSegment(ByteSink $out, int $marker, string $payload): void
    {
        $out->write("\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload);
    }

    /** The segment's length field minus its own two bytes. */
    private function payloadLength(ByteStream $in): int
    {
        $length = $in->u16be();
        if ($length < 2) {
            throw new MalformedImage('A JPEG segment length below 2.');
        }

        return $length - 2;
    }

    /** The next marker code: a 0xFF must stand here; further 0xFF are fill bytes and dropped. */
    private function nextMarker(ByteStream $in): int
    {
        if ($in->byte() !== 0xFF) {
            throw new MalformedImage('Bytes where a JPEG marker must stand.');
        }
        do {
            $code = $in->byte();
        } while ($code === 0xFF);

        return $code;
    }
}

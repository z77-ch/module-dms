<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Images\Metadata;

/**
 * Reads the EXIF Orientation tag (0x0112) — without ext-exif, from the head of the file only.
 *
 * Where it is looked for: JPEG — the first APP1 «Exif» segment before the first scan; PNG — an
 * eXIf chunk BEFORE the first IDAT (where the PNG spec puts it and browsers read it); WebP — the
 * EXIF chunk (its payload with or without the «Exif\0\0» prefix). Other formats have none: 1.
 *
 * **On any doubt 1** (= as stored, no turn): no tag, a file that does not parse, a TIFF block whose
 * IFD runs past its end, a tag of another type than SHORT or count 1, a value outside 1..8, the
 * tag twice in IFD0, a PNG eXIf with a wrong CRC. Never throws.
 */
final class ExifOrientation
{
    /** A PNG eXIf / WebP EXIF chunk larger than this is not read (a JPEG APP1 is ≤ 64 KB anyway). */
    private const MAX_EXIF_BYTES = 1024 * 1024;

    /** Markers / chunks looked at before giving up. */
    private const MAX_STEPS = 4096;

    /** 1..8 from the EXIF Orientation tag (JPEG APP1, PNG eXIf, WebP EXIF chunk); 1 when absent or on any doubt. Reads only the head it needs. */
    public static function read(string $path, string $mime): int
    {
        $mime   = strtolower(trim(explode(';', $mime, 2)[0]));
        $reader = match ($mime) {
            'image/jpeg' => self::jpegTiff(...),
            'image/png'  => self::pngTiff(...),
            'image/webp' => self::webpTiff(...),
            default      => null,
        };
        if ($reader === null || !is_file($path)) {
            return 1;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return 1;
        }
        try {
            $tiff = $reader($handle);

            return $tiff === null ? 1 : self::fromTiff($tiff);
        } catch (\Throwable) {
            return 1;
        } finally {
            fclose($handle);
        }
    }

    /** The orientation in a TIFF block (II or MM byte order, IFD0 only); 1 on any doubt. */
    private static function fromTiff(string $tiff): int
    {
        $length = strlen($tiff);
        if ($length < 8) {
            return 1;
        }
        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return 1;
        }
        $u16 = $order === 'II' ? 'v' : 'n';
        $u32 = $order === 'II' ? 'V' : 'N';
        if (unpack($u16, $tiff, 2)[1] !== 42) {
            return 1;
        }
        $ifd = unpack($u32, $tiff, 4)[1];
        if ($ifd < 8 || $ifd + 2 > $length) {
            return 1;
        }
        $count = unpack($u16, $tiff, $ifd)[1];
        if ($ifd + 2 + 12 * $count > $length) {
            return 1;
        }

        $found = null;
        for ($i = 0; $i < $count; $i++) {
            $entry = $ifd + 2 + 12 * $i;
            if (unpack($u16, $tiff, $entry)[1] !== 0x0112) {
                continue;
            }
            if ($found !== null) {
                return 1; // the tag twice: which one would a viewer take?
            }
            $type  = unpack($u16, $tiff, $entry + 2)[1];
            $items = unpack($u32, $tiff, $entry + 4)[1];
            if ($type !== 3 || $items !== 1) {
                return 1;
            }
            $found = unpack($u16, $tiff, $entry + 8)[1];
        }

        return $found !== null && $found >= 1 && $found <= 8 ? $found : 1;
    }

    /** @param resource $handle */
    private static function jpegTiff($handle): ?string
    {
        if (self::bytes($handle, 2) !== "\xFF\xD8") {
            return null;
        }
        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            if (self::bytes($handle, 1) !== "\xFF") {
                return null;
            }
            do {
                $byte = self::bytes($handle, 1);
                if ($byte === null) {
                    return null;
                }
                $code = ord($byte);
            } while ($code === 0xFF);

            if ($code === 0xDA || $code === 0xD9 || $code === 0x01 || ($code >= 0xD0 && $code <= 0xD8) || $code === 0x00) {
                return null; // the scan (or an end, or a marker without a length) comes before any EXIF
            }
            $field = self::bytes($handle, 2);
            if ($field === null) {
                return null;
            }
            $length = unpack('n', $field)[1] - 2;
            if ($length < 0) {
                return null;
            }
            if ($code === 0xE1) {
                $payload = self::bytes($handle, $length);
                if ($payload === null) {
                    return null;
                }
                if (str_starts_with($payload, "Exif\x00\x00")) {
                    return substr($payload, 6);
                }
                continue; // an XMP APP1: the EXIF may follow
            }
            if (fseek($handle, $length, SEEK_CUR) !== 0) {
                return null;
            }
        }

        return null;
    }

    /** @param resource $handle */
    private static function pngTiff($handle): ?string
    {
        if (self::bytes($handle, 8) !== PngStripper::SIGNATURE) {
            return null;
        }
        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $head = self::bytes($handle, 8);
            if ($head === null) {
                return null;
            }
            $length = unpack('N', $head)[1];
            $type   = substr($head, 4, 4);
            if ($length > 0x7FFFFFFF || $type === 'IDAT' || $type === 'IEND') {
                return null;
            }
            if ($type === 'eXIf') {
                if ($length > self::MAX_EXIF_BYTES) {
                    return null;
                }
                $data = self::bytes($handle, $length);
                $crc  = self::bytes($handle, 4);
                if ($data === null || $crc === null || $crc !== hash('crc32b', $type . $data, true)) {
                    return null;
                }

                return self::withoutExifPrefix($data);
            }
            if (fseek($handle, $length + 4, SEEK_CUR) !== 0) {
                return null;
            }
        }

        return null;
    }

    /** @param resource $handle */
    private static function webpTiff($handle): ?string
    {
        $head = self::bytes($handle, 12);
        if ($head === null || !str_starts_with($head, 'RIFF') || substr($head, 8, 4) !== 'WEBP') {
            return null;
        }
        $end      = 8 + unpack('V', $head, 4)[1];
        $position = 12;
        for ($step = 0; $step < self::MAX_STEPS && $position + 8 <= $end; $step++) {
            $chunk = self::bytes($handle, 8);
            if ($chunk === null) {
                return null;
            }
            $fourcc    = substr($chunk, 0, 4);
            $size      = unpack('V', $chunk, 4)[1];
            $position += 8;
            if ($size > $end - $position) {
                return null;
            }
            if ($fourcc === 'EXIF') {
                if ($size > self::MAX_EXIF_BYTES) {
                    return null;
                }
                $data = self::bytes($handle, $size);

                return $data === null ? null : self::withoutExifPrefix($data);
            }
            $skip = $size + ($size & 1);
            if (fseek($handle, $skip, SEEK_CUR) !== 0) {
                return null;
            }
            $position += $skip;
        }

        return null;
    }

    /** Some writers put the JPEG-style «Exif\0\0» in front of the TIFF block of a PNG / WebP. */
    private static function withoutExifPrefix(string $data): string
    {
        return str_starts_with($data, "Exif\x00\x00") ? substr($data, 6) : $data;
    }

    /**
     * Exactly $length bytes, or null when the file ends first.
     *
     * @param resource $handle
     */
    private static function bytes($handle, int $length): ?string
    {
        if ($length === 0) {
            return '';
        }
        $bytes = '';
        while (strlen($bytes) < $length) {
            $piece = fread($handle, $length - strlen($bytes));
            if ($piece === false || $piece === '') {
                return null;
            }
            $bytes .= $piece;
        }

        return $bytes;
    }
}

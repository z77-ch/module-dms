<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Images\Metadata;

/**
 * @internal The PNG part of {@see ImageMetadataStripper}: copies the chunks of an allow-list as
 *           they are and drops every other ancillary chunk. No pixel is decoded.
 *
 * **Kept:** the critical chunks (IHDR, PLTE, IDAT, IEND), the colour and display chunks (tRNS, cHRM,
 * gAMA, iCCP, sBIT, sRGB, cICP, mDCV, cLLI, bKGD, hIST, pHYs, sPLT) and the APNG animation (acTL,
 * fcTL, fdAT). **Dropped:** tEXt, zTXt, iTXt (XMP lives there), eXIf, tIME and every other or private
 * ancillary chunk; anything after IEND.
 *
 * **Malformed:** a wrong signature; IHDR not first, not 13 bytes or repeated; a chunk type that is
 * not four letters; a length above 2^31−1 or beyond the file; a CRC that does not match (checked
 * for every chunk, kept or dropped); an unknown CRITICAL chunk (its meaning cannot be judged); no
 * IDAT; IEND with data; the file ending before IEND.
 */
final class PngStripper
{
    public const SIGNATURE = "\x89PNG\r\n\x1A\n";

    private const KEEP = [
        'IHDR', 'PLTE', 'IDAT', 'IEND',
        'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP', 'mDCV', 'cLLI', 'bKGD', 'hIST', 'pHYs', 'sPLT',
        'acTL', 'fcTL', 'fdAT',
    ];

    public function strip(ByteStream $in, ByteSink $out): void
    {
        if ($in->read(8) !== self::SIGNATURE) {
            throw new MalformedImage('No PNG signature.');
        }
        $out->write(self::SIGNATURE);

        $first   = true;
        $hasData = false;
        while (true) {
            $length = $in->u32be();
            $type   = $in->read(4);
            if ($length > 0x7FFFFFFF) {
                throw new MalformedImage('A PNG chunk length above 2^31-1.');
            }
            if (preg_match('/^[A-Za-z]{4}$/', $type) !== 1) {
                throw new MalformedImage('A PNG chunk type that is not four letters.');
            }
            if ($first !== ($type === 'IHDR') || ($type === 'IHDR' && $length !== 13)) {
                throw new MalformedImage('IHDR is not the one 13-byte first chunk.');
            }
            $first = false;

            $keep     = in_array($type, self::KEEP, true);
            $critical = (ord($type[0]) & 0x20) === 0;
            if (!$keep && $critical) {
                throw new MalformedImage("An unknown critical PNG chunk '{$type}'.");
            }

            $hash = hash_init('crc32b');
            hash_update($hash, $type);
            if ($keep) {
                $out->write(pack('N', $length) . $type);
            }
            $in->pass($length, $keep ? $out : null, $hash);
            $crc = $in->read(4);
            if ($crc !== hash_final($hash, true)) {
                throw new MalformedImage("A PNG chunk '{$type}' with a wrong CRC.");
            }
            if ($keep) {
                $out->write($crc);
            }

            if ($type === 'IDAT') {
                $hasData = true;
            } elseif ($type === 'IEND') {
                if ($length !== 0 || !$hasData) {
                    throw new MalformedImage('IEND with data, or a PNG without IDAT.');
                }

                return; // anything after IEND is not read
            }
        }
    }
}

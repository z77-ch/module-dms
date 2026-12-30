<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Videos;

/**
 * Reads the header of an MP4 in pure PHP: display size, turn, duration, picture codec and H.264
 * profile — and refuses what a page cannot show everywhere (DMS-VIDEO-TYPE-001, build plan §7).
 *
 * An MP4 is a list of boxes, each with a length and a four-letter name. The probe SEEKS from box to
 * box: the picture data (`mdat`) is never read and `moov` never as a whole, so a file of several GB
 * with `moov` at its end costs a few small reads. It descends one fixed path only —
 * moov / trak / mdia / minf / stbl / stsd / sample entry / avcC, eight levels — and does not recurse:
 * nesting anywhere else is skipped as one box.
 *
 * **Every length in the file is untrusted.** A box must cover at least its own header (else the walk
 * would not move on) and end inside its parent; the number of boxes, the size of a header box and
 * the number of sample entries are limited; nothing is allocated by a length the file states.
 *
 * What it says is what the file DECLARES. It decodes nothing: it cannot tell that the picture is
 * intact, that the stream is what the header says, or that the sample tables point at real data.
 */
final class Mp4Probe
{
    /** All boxes looked at in one file. */
    private const MAX_BOXES = 10_000;

    /** A header box the probe reads from may state at most this length. */
    private const MAX_BOX_BYTES = 1024 * 1024;

    private const MAX_SAMPLE_ENTRIES = 8;

    /** Baseline, Main, Extended, High: 8 bit 4:2:0 by definition. */
    private const PROFILES = [66, 77, 88, 100];

    /** 1.0 in the 16.16 fixed point of a matrix, and the rounding a muxer may leave. */
    private const ONE         = 0x10000;
    private const MATRIX_SLIP = 16;

    /** Stored and shown size may differ by this many pixels before the file counts as anamorphic. */
    private const SIZE_SLIP = 2;

    private int $boxes = 0;

    /** @param resource $handle */
    private function __construct(private readonly mixed $handle, private readonly int $size)
    {
    }

    /**
     * Never throws for anything in the file; a refused file answers a VideoInfo with its reason.
     *
     * @param int $intSize only a test passes it (a 32-bit PHP cannot address a file above 2 GB)
     */
    public static function probe(string $path, int $intSize = PHP_INT_SIZE): VideoInfo
    {
        $handle = is_file($path) ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            return VideoInfo::refused(VideoRefusal::Unreadable, 'the file cannot be opened');
        }
        try {
            $size = fstat($handle)['size'] ?? null;
            if ($size === null) {
                return VideoInfo::refused(VideoRefusal::Unreadable, 'the file has no size');
            }
            if ($intSize < 8 && ($size < 0 || $size > 0x7FFFFFFF)) {
                return VideoInfo::refused(VideoRefusal::Platform, 'a file above 2 GB needs a 64-bit PHP');
            }

            return (new self($handle, $size))->read();
        } catch (VideoRefused $e) {
            return VideoInfo::refused($e->reason, $e->getMessage(), $e->codec, $e->profile);
        } finally {
            fclose($handle);
        }
    }

    private function read(): VideoInfo
    {
        [$moov, $headerAtEnd] = $this->topLevel();

        $parts = $this->children($moov, ['mvhd', 'mvex', 'cmov'], ['trak']);
        if (isset($parts['cmov'])) {
            throw new VideoRefused(VideoRefusal::CompressedHeader, 'the header is compressed (cmov)');
        }
        [$duration, $movieTurn] = $this->movieHeader($this->need($parts, 'mvhd', 'moov'));

        $videos  = [];
        $flagged = false; // does any track carry the enabled flag?
        $sound   = false;
        foreach ($parts['trak'] ?? [] as $trak) {
            $track   = $this->children($trak, ['tkhd', 'mdia']);
            $media   = $this->children($this->need($track, 'mdia', 'trak'), ['hdlr', 'minf']);
            $header  = $this->need($track, 'tkhd', 'trak');
            $enabled = $this->isEnabled($header);
            $flagged = $flagged || $enabled;
            $kind    = substr($this->head($this->need($media, 'hdlr', 'mdia'), 12), 8, 4);
            if ($kind === 'vide') {
                $videos[] = ['enabled' => $enabled, 'media' => $media] + $this->trackHeader($header);
            } elseif ($kind === 'soun') {
                foreach ($this->sampleEntries($media) as $entry) {
                    $sound = $sound || $entry['type'] !== 'mp4a';
                }
            }
        }

        if ($flagged) { // else a muxer that never sets the flag: every track counts
            $videos = array_values(array_filter($videos, static fn (array $video): bool => $video['enabled']));
        }
        if ($videos === []) {
            throw new VideoRefused(VideoRefusal::NoVideoTrack, 'no enabled video track');
        }
        if (count($videos) > 1) {
            throw new VideoRefused(VideoRefusal::SeveralVideoTracks, count($videos) . ' enabled video tracks');
        }

        $hints = [];
        if ($headerAtEnd) {
            $hints[] = VideoHint::HeaderAtEnd;
        }
        if (isset($parts['mvex'])) {
            $hints[] = VideoHint::Fragmented;
        }
        if ($sound) {
            $hints[] = VideoHint::Sound;
        }

        return $this->verdict($videos[0], $movieTurn, $duration, $hints);
    }

    /**
     * @param array{enabled: bool, matrix: string, w: int, h: int, media: array<string, mixed>} $video
     * @param list<VideoHint> $hints
     */
    private function verdict(array $video, int $movieTurn, ?float $duration, array $hints): VideoInfo
    {
        $coded = null;
        foreach ($this->sampleEntries($video['media']) as $entry) {
            $found   = $this->videoEntry($entry);
            $coded ??= $found;
        }

        [$w, $h] = [$video['w'], $video['h']];
        if ($w === 0 || $h === 0) {
            [$w, $h] = [$coded['w'], $coded['h']];
        }
        if ($w === 0 || $h === 0) {
            throw new VideoRefused(VideoRefusal::NoDimensions, 'neither tkhd nor the sample entry states a size');
        }
        if (abs($w - $coded['w']) > self::SIZE_SLIP || abs($h - $coded['h']) > self::SIZE_SLIP) {
            $hints[] = VideoHint::Anamorphic;
        }

        // A player applies both matrices, the track's and the movie's; plain turns add up.
        $turn = ($this->turn($video['matrix'], 'tkhd') + $movieTurn) % 360;
        if ($turn % 180 !== 0) {
            [$w, $h] = [$h, $w];
        }

        return VideoInfo::accepted($w, $h, $coded['w'], $coded['h'], $turn, $duration, $coded['codec'], $coded['profile'], $coded['level'], $hints);
    }

    /**
     * Walks the whole file once: finds `moov`, and proves that every top-level box ends inside the file.
     *
     * @return array{array{type: string, start: int, end: int}, bool} the header, and whether it lies behind the picture data
     */
    private function topLevel(): array
    {
        $brand = null;
        $moov  = null;
        $data  = false;
        $atEnd = false;
        try {
            foreach ($this->boxes(0, $this->size, true) as $box) {
                if ($box['type'] === 'ftyp') {
                    if ($brand !== null) {
                        throw new VideoRefused(VideoRefusal::Malformed, 'two ftyp boxes');
                    }
                    $brand = substr($this->head($box, 8), 0, 4);
                    if ($brand === 'qt  ') {
                        throw new VideoRefused(VideoRefusal::QuickTime, 'the major brand is QuickTime');
                    }
                } elseif ($box['type'] === 'moov') {
                    if ($moov !== null) {
                        throw new VideoRefused(VideoRefusal::Malformed, 'two moov boxes');
                    }
                    $moov  = $box;
                    $atEnd = $data;
                } elseif ($box['type'] === 'mdat') {
                    $data = true;
                }
            }
        } catch (VideoRefused $e) {
            // Any other file read as boxes ends in nonsense lengths: without ftyp it is simply no MP4.
            if ($brand === null && in_array($e->reason, [VideoRefusal::Malformed, VideoRefusal::Truncated], true)) {
                throw new VideoRefused(VideoRefusal::NotMp4, 'no ftyp box');
            }
            throw $e;
        }
        if ($brand === null) {
            throw new VideoRefused(VideoRefusal::NotMp4, 'no ftyp box');
        }
        if ($moov === null) {
            throw new VideoRefused(VideoRefusal::NoHeader, 'no moov box');
        }

        return [$moov, $atEnd];
    }

    /**
     * The boxes between two offsets, one after the other. The caller may move the file position.
     *
     * @return \Generator<int, array{type: string, start: int, end: int}> start / end of the content
     */
    private function boxes(int $from, int $end, bool $top = false): \Generator
    {
        $overrun = $top ? VideoRefusal::Truncated : VideoRefusal::Malformed;
        while ($from < $end) {
            if (++$this->boxes > self::MAX_BOXES) {
                throw new VideoRefused(VideoRefusal::TooComplex, 'more than ' . self::MAX_BOXES . ' boxes');
            }
            $room = $end - $from;
            if ($room === 4 && !$top && $this->bytes($from, 4) === "\0\0\0\0") {
                return; // QuickTime-derived writers close a list with a 32-bit zero
            }
            if ($room < 8) {
                throw new VideoRefused($overrun, "{$room} bytes at {$from}: no room for a box header");
            }
            $head   = $this->bytes($from, 8);
            $length = unpack('N', $head)[1];
            $type   = substr($head, 4, 4);
            $header = 8;
            if ($length === 1) {
                if ($room < 16) {
                    throw new VideoRefused($overrun, "the 64-bit length at {$from} does not fit");
                }
                [, $high, $low] = unpack('N2', $this->bytes($from + 8, 8));
                // Above PHP_INT_MAX this becomes a float — still larger than any room, so refused below.
                $length = $high * 4294967296 + $low;
                $header = 16;
            } elseif ($length === 0 && $top) {
                $length = $room;
            }
            if ($length < $header) {
                throw new VideoRefused(VideoRefusal::Malformed, "the box at {$from} is shorter than its header");
            }
            if ($length > $room) {
                throw new VideoRefused($overrun, "the box at {$from} runs past its end");
            }
            $next = $from + (int) $length;
            yield ['type' => $type, 'start' => $from + $header, 'end' => $next];
            $from = $next;
        }
    }

    /**
     * The named children of a box. `$single` ones must not come twice (which one would a player
     * take?), `$many` ones answer a list; every other child is skipped.
     *
     * @param array{type: string, start: int, end: int} $parent
     * @param list<string> $single
     * @param list<string> $many
     * @return array<string, mixed>
     */
    private function children(array $parent, array $single, array $many = []): array
    {
        $found = [];
        foreach ($this->boxes($parent['start'], $parent['end']) as $box) {
            if (in_array($box['type'], $many, true)) {
                $found[$box['type']][] = $box;
            } elseif (in_array($box['type'], $single, true)) {
                if (isset($found[$box['type']])) {
                    throw new VideoRefused(VideoRefusal::Malformed, "two {$box['type']} boxes in {$parent['type']}");
                }
                $found[$box['type']] = $box;
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $boxes
     * @return array{type: string, start: int, end: int}
     */
    private function need(array $boxes, string $type, string $parent): array
    {
        return $boxes[$type] ?? throw new VideoRefused(VideoRefusal::Malformed, "no {$type} box in {$parent}");
    }

    /**
     * `mvhd`: the duration in seconds (null when none is stated) and the turn of the movie matrix.
     *
     * @param array{type: string, start: int, end: int} $box
     * @return array{?float, int}
     */
    private function movieHeader(array $box): array
    {
        $long  = $this->isLongVersion($box);
        $bytes = $this->head($box, $long ? 84 : 72);
        $scale = unpack('N', $bytes, $long ? 20 : 12)[1];
        if ($scale === 0) {
            throw new VideoRefused(VideoRefusal::Malformed, 'mvhd with a time scale of 0');
        }
        $raw = substr($bytes, $long ? 24 : 16, $long ? 8 : 4);
        if (trim($raw, "\xFF") === '' || trim($raw, "\x00") === '') {
            $duration = null; // all ones = «unknown»
        } else {
            $words    = array_values(unpack('N*', $raw));
            $duration = ($long ? $words[0] * 4294967296.0 + $words[1] : (float) $words[0]) / $scale;
        }

        return [$duration, $this->turn(substr($bytes, $long ? 48 : 36, 36), 'mvhd')];
    }

    /**
     * `tkhd` of a video track. The matrix stays raw: a disabled track's may be anything.
     *
     * @param array{type: string, start: int, end: int} $box
     * @return array{matrix: string, w: int, h: int}
     */
    private function trackHeader(array $box): array
    {
        $long  = $this->isLongVersion($box);
        $bytes = $this->head($box, $long ? 96 : 84);
        $at    = $long ? 52 : 40;
        [, $w, $h] = unpack('N2', $bytes, $at + 36);

        return [
            'matrix' => substr($bytes, $at, 36),
            'w'      => (int) round($w / self::ONE),
            'h'      => (int) round($h / self::ONE),
        ];
    }

    /** @param array{type: string, start: int, end: int} $tkhd */
    private function isEnabled(array $tkhd): bool
    {
        return (ord($this->head($tkhd, 4)[3]) & 1) === 1;
    }

    /**
     * Version 1 (64-bit times) or 0; another one has a layout nobody knows.
     *
     * @param array{type: string, start: int, end: int} $box
     */
    private function isLongVersion(array $box): bool
    {
        $version = ord($this->head($box, 4)[0]);
        if ($version > 1) {
            throw new VideoRefused(VideoRefusal::Malformed, "{$box['type']} version {$version}");
        }

        return $version === 1;
    }

    /** The clockwise turn a matrix (a b u / c d v / x y w) stands for: 0, 90, 180, 270. */
    private function turn(string $matrix, string $box): int
    {
        $cell = array_map(
            static fn (int $value): int => $value >= 0x80000000 ? $value - 0x100000000 : $value,
            array_values(unpack('N9', $matrix)),
        );
        [$a, $b, $u, $c, $d, $v] = $cell;
        $near = static fn (int $value, int $target): bool => abs($value - $target * self::ONE) <= self::MATRIX_SLIP;
        if ($u === 0 && $v === 0) {
            foreach ([0 => [1, 0, 0, 1], 90 => [0, 1, -1, 0], 180 => [-1, 0, 0, -1], 270 => [0, -1, 1, 0]] as $turn => $want) {
                if ($near($a, $want[0]) && $near($b, $want[1]) && $near($c, $want[2]) && $near($d, $want[3])) {
                    return $turn;
                }
            }
        }

        throw new VideoRefused(VideoRefusal::Matrix, "the {$box} matrix is no turn by a multiple of 90 degrees");
    }

    /**
     * The sample entries of a track (`minf/stbl/stsd`), at least one.
     *
     * @param array<string, mixed> $media the children of `mdia`
     * @return list<array{type: string, start: int, end: int}>
     */
    private function sampleEntries(array $media): array
    {
        $table = $this->children($this->need($media, 'minf', 'mdia'), ['stbl']);
        $table = $this->children($this->need($table, 'stbl', 'minf'), ['stsd']);
        $stsd  = $this->need($table, 'stsd', 'stbl');
        $count = unpack('N', $this->head($stsd, 8), 4)[1];
        if ($count === 0) {
            throw new VideoRefused(VideoRefusal::Malformed, 'stsd without an entry');
        }
        if ($count > self::MAX_SAMPLE_ENTRIES) {
            throw new VideoRefused(VideoRefusal::TooComplex, "stsd states {$count} entries");
        }

        $entries = [];
        foreach ($this->boxes($stsd['start'] + 8, $stsd['end']) as $entry) {
            $entries[] = $entry;
            if (count($entries) === $count) {
                return $entries;
            }
        }

        throw new VideoRefused(VideoRefusal::Malformed, "stsd states {$count} entries, holds " . count($entries));
    }

    /**
     * One picture sample entry: refused unless it is H.264 in a profile every browser plays.
     *
     * @param array{type: string, start: int, end: int} $entry
     * @return array{codec: string, w: int, h: int, profile: int, level: int}
     */
    private function videoEntry(array $entry): array
    {
        // Printable only: the name goes into a sentence and a log.
        $codec = (string) preg_replace('/[^A-Za-z0-9 ._-]/', '?', $entry['type']);
        if ($entry['type'] === 'encv') {
            throw new VideoRefused(VideoRefusal::Encrypted, 'the video track is encrypted (encv)');
        }
        if ($entry['type'] !== 'avc1' && $entry['type'] !== 'avc3') {
            throw new VideoRefused(VideoRefusal::Codec, "the video codec is {$codec}", $codec);
        }

        [, $w, $h] = unpack('n2', $this->head($entry, 78), 24);
        $parts  = $this->children(['start' => $entry['start'] + 78] + $entry, ['avcC']);
        $config = $this->head($this->need($parts, 'avcC', $codec), 7);
        if (ord($config[0]) !== 1) {
            throw new VideoRefused(VideoRefusal::Malformed, 'avcC version ' . ord($config[0]));
        }
        $profile = ord($config[1]);
        if (!in_array($profile, self::PROFILES, true)) {
            throw new VideoRefused(VideoRefusal::CodecProfile, "H.264 profile {$profile}", $codec, $profile);
        }

        return ['codec' => $codec, 'w' => $w, 'h' => $h, 'profile' => $profile, 'level' => ord($config[3])];
    }

    /**
     * The first $length bytes of a header box's content — only of a box within the size limit.
     *
     * @param array{type: string, start: int, end: int} $box
     */
    private function head(array $box, int $length): string
    {
        $room = $box['end'] - $box['start'];
        if ($room > self::MAX_BOX_BYTES) {
            throw new VideoRefused(VideoRefusal::TooComplex, "a header box of {$room} bytes");
        }
        if ($room < $length) {
            throw new VideoRefused(VideoRefusal::Malformed, "a header box of {$room} bytes, {$length} needed");
        }

        return $this->bytes($box['start'], $length);
    }

    /** Exactly $length bytes at an offset; every caller asks for a small fixed number. */
    private function bytes(int $offset, int $length): string
    {
        $bytes = fseek($this->handle, $offset) === 0 ? fread($this->handle, $length) : false;
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new VideoRefused(VideoRefusal::Unreadable, "cannot read {$length} bytes at {$offset}");
        }

        return $bytes;
    }
}

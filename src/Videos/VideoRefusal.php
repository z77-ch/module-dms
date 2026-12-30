<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Videos;

/**
 * Why {@see Mp4Probe} refuses a file. The sentence for the person is {@see VideoInfo::message()}.
 */
enum VideoRefusal: string
{
    /** The file cannot be opened or read. */
    case Unreadable = 'unreadable';

    /** No MP4 container: no `ftyp` box (WebM, AVI, an old QuickTime file, anything else). */
    case NotMp4 = 'not-mp4';

    /** A QuickTime file (`.mov`): the major brand is `qt  `. */
    case QuickTime = 'quicktime';

    /** A length runs past the end of the file, or the file ends inside a box header. */
    case Truncated = 'truncated';

    /** The box structure contradicts itself, or a box the probe needs is missing or twice there. */
    case Malformed = 'malformed';

    /** A limit against crafted files: too many boxes, a header box too large, too many sample entries. */
    case TooComplex = 'too-complex';

    /** No `moov` box: the header is missing (an aborted recording). */
    case NoHeader = 'no-header';

    /** The header is compressed (`cmov`). */
    case CompressedHeader = 'compressed-header';

    /** The picture track is encrypted (`encv`). */
    case Encrypted = 'encrypted';

    /** No (enabled) picture track. */
    case NoVideoTrack = 'no-video-track';

    /** More than one enabled picture track. */
    case SeveralVideoTracks = 'several-video-tracks';

    /** The declared picture codec is not H.264. */
    case Codec = 'codec';

    /** H.264, but a profile browsers do not play everywhere (10 bit, 4:2:2, 4:4:4). */
    case CodecProfile = 'codec-profile';

    /** The display matrix is no plain turn by a multiple of 90° (mirrored, scaled, skewed). */
    case Matrix = 'matrix';

    /** Neither the track nor the sample entry states a size. */
    case NoDimensions = 'no-dimensions';

    /** A file above 2 GB on a 32-bit PHP. */
    case Platform = 'platform';
}

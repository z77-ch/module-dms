<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Videos;

/**
 * What {@see Mp4Probe} noticed on a file it accepts. The sentence for the person is
 * {@see VideoInfo::hintMessage()}.
 */
enum VideoHint: string
{
    /** `moov` lies behind the picture data: the video starts later on a page. */
    case HeaderAtEnd = 'header-at-end';

    /** A fragmented MP4 (`mvex`): its header often states no duration. */
    case Fragmented = 'fragmented';

    /** A sound track that is not `mp4a`. */
    case Sound = 'sound';

    /** The stored size differs from the shown one (non-square pixels, a clean aperture). */
    case Anamorphic = 'anamorphic';
}

<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Images\Metadata;

/**
 * What {@see ImageMetadataStripper::strip()} did with one file.
 *
 * Only `Cleaned` leaves a target behind; on the other two the target path is removed, so a caller
 * never serves a half-written or unchecked copy.
 */
enum StripOutcome: string
{
    /** The target holds the image without its metadata (pixel data copied untouched). */
    case Cleaned = 'cleaned';

    /** A container the stripper has no model for (HEIC, AVIF, TIFF, SVG, …) — nothing written. */
    case Unsupported = 'unsupported';

    /** The file did not parse as its container without doubt — nothing written (fail closed). */
    case Malformed = 'malformed';
}

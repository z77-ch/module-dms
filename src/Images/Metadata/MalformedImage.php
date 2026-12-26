<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Images\Metadata;

/**
 * @internal Raised by the container strippers when a file does not parse without doubt (a truncated
 *           structure, a length that overruns, a missing end marker, an unknown critical part).
 *           {@see ImageMetadataStripper::strip()} turns it into {@see StripOutcome::Malformed}.
 */
final class MalformedImage extends \RuntimeException
{
}

<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Videos;

/**
 * @internal Ends the reading inside {@see Mp4Probe}; {@see Mp4Probe::probe()} turns it into a
 *           refused {@see VideoInfo} and never lets it out.
 */
final class VideoRefused extends \RuntimeException
{
    public function __construct(
        public readonly VideoRefusal $reason,
        string $message,
        public readonly string $codec = '',
        public readonly int $profile = 0,
    ) {
        parent::__construct($message);
    }
}

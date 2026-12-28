<?php

namespace Z77\Module\Dms\Services;

/**
 * «Bild anpassen» refused a request ({@see ImageAdjustService}); nothing was written. The message
 * is the German line the dialog shows. `kind` tells the dialog what to do: an invalid value stays
 * in the dialog, a stale one asks to reload, a throttled preview waits.
 */
final class ImageAdjustRefused extends \RuntimeException
{
    public const INVALID   = 'invalid';
    public const STALE     = 'stale';
    public const THROTTLED = 'throttled';

    public function __construct(string $message, public readonly string $kind = self::INVALID)
    {
        parent::__construct($message);
    }
}

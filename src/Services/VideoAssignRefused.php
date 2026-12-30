<?php

namespace Z77\Module\Dms\Services;

/**
 * «Video zuordnen» refused a request ({@see VideoTypeService}); nothing was stored and the staged
 * files are still there. The message is the German line the window shows. `kind` tells the window
 * what to do: an invalid value stays in the window, a stale one asks to reload, a conflict asks
 * «überschreiben?».
 */
final class VideoAssignRefused extends \RuntimeException
{
    public const INVALID  = 'invalid';
    public const STALE    = 'stale';
    public const CONFLICT = 'conflict';

    public function __construct(string $message, public readonly string $kind = self::INVALID)
    {
        parent::__construct($message);
    }
}

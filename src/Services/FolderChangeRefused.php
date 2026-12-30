<?php

namespace Z77\Module\Dms\Services;

/**
 * A folder is not renamed, moved or given another key, because a folder that holds documents — itself
 * or one below it — would get another list of types (DMS-FOLDER-KEY-001, owner 2026-12-29: a fixed
 * hierarchy is not torn apart). Nothing was written. The message is the German line a dialog shows at
 * the field that caused it.
 */
final class FolderChangeRefused extends \RuntimeException
{
}

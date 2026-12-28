<?php

namespace Z77\Module\Dms\Images;

/**
 * Another image-type computation held the installation's lock longer than the wait
 * ({@see ComputationLock}). Nothing was stored; the person tries again. The message is the
 * German line the upload row and the Drive show (no «Class: » prefix — the chunked upload
 * shows only such texts to the person).
 */
final class ComputationBusy extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Server rechnet gerade ein anderes Bild, bitte erneut versuchen.');
    }
}

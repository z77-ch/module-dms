<?php

namespace Z77\Module\Dms\Passes;

use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Images\ImageMarks;
use Z77\Module\Dms\Types\FolderTypeList;

/**
 * The marks of a passed-through document in the Drive (DMS-PASS-TYPE-001), beside
 * {@see ImageMarks} and {@see \Z77\Module\Dms\Videos\VideoMarks}: derived on display, never stored.
 *
 *  - «Typ passt nicht zum Ordner» — the folder has a list and its type is not in it, or takes no such file
 *    any more. Only a changed config brings it: a move the list does not take is refused. The file stays
 *    as it is and the page still shows it;
 *  - «Alter Stand» — kept stock ({@see Document::isKept()}), and nothing else.
 */
final class PassMarks
{
    /**
     * @param PassType            $type what the document was passed through as ({@see PassTypeRegistry::of()})
     * @param FolderTypeList|null $list of its folder now
     * @return array<string, string> mark => German label
     */
    public static function of(Document $doc, PassType $type, ?FolderTypeList $list): array
    {
        if ($doc->isDeleted()) {
            return [];
        }
        $mark = match (true) {
            $doc->isKept()                                                                      => ImageMarks::KEPT,
            $list !== null && !($list->passTypes[$type->name] ?? null)?->names($doc->getExt()) => ImageMarks::TYPE_CHANGED,
            default                                                                             => null,
        };

        return $mark === null ? [] : [$mark => ImageMarks::LABELS[$mark]];
    }
}

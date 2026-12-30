<?php

namespace Z77\Module\Dms\Videos;

use Z77\Module\Dms\Entities\Document;

/**
 * The marks of a display video in the Drive (DMS-VIDEO-TYPE-001, video-type-bauplan §11), the twin of
 * {@see \Z77\Module\Dms\Images\ImageMarks}: derived on display, never stored.
 *
 *  - «Typ passt nicht zum Ordner» — the document's type is not in its folder's list: the video was moved
 *    into a folder without a list or restored into a changed one, or the config changed (a rename or
 *    move of the folder cannot do it). The files stay as they are, there is no type to compare the
 *    other marks with. One that a project's script took over ({@see Document::isKept()}) says
 *    «Alter Stand» instead: it lies there on purpose;
 *  - «Grösse Mobile fehlt» — sizes of the type without a file (a missing one falls back at delivery);
 *  - «Kleiner als Videotyp» — a stored file no longer passes the check of its size (the config grew);
 *  - «Poster fehlt» — a stored file of a configured size without a poster.
 */
final class VideoMarks
{
    public const KEPT         = 'kept';
    public const TYPE_CHANGED = 'type-changed';
    public const MISSING      = 'missing';
    public const SMALLER      = 'smaller';
    public const POSTER       = 'poster';

    /**
     * @param VideoType|null $type the document's type while its folder's list has it, else null
     *                             ({@see \Z77\Module\Dms\Types\FolderRule::videoTypeFor()})
     * @return array<string, string> mark => German label; empty for every document that is no display video
     */
    public static function of(Document $doc, ?VideoType $type): array
    {
        $set = VideoSet::of($doc);
        if ($set === null || $doc->isDeleted()) {
            return [];
        }
        if ($type === null) {
            return $doc->isKept() ? [self::KEPT => 'Alter Stand'] : [self::TYPE_CHANGED => 'Typ passt nicht zum Ordner'];
        }

        $missing = [];
        $smaller = false;
        $bare    = false;
        foreach ($type->sizes as $name => $size) {
            $file = $set->files[$name] ?? null;
            if ($file === null) {
                $missing[] = $size->label();
                continue;
            }
            $smaller = $smaller || $size->judgeDimensions($file['w'], $file['h']) !== null;
            $bare    = $bare || $file['poster'] === null;
        }

        return array_filter([
            self::MISSING => match (count($missing)) {
                0       => null,
                1       => "Grösse {$missing[0]} fehlt",
                default => 'Grössen ' . implode(', ', $missing) . ' fehlen',
            },
            self::SMALLER => $smaller ? 'Kleiner als Videotyp' : null,
            self::POSTER  => $bare ? 'Poster fehlt' : null,
        ]);
    }
}

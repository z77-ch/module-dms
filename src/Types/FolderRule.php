<?php

namespace Z77\Module\Dms\Types;

use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Images\DocumentKind;
use Z77\Module\Dms\Images\ImageProfile;
use Z77\Module\Dms\Images\ImageTypeRenderer;
use Z77\Module\Dms\Passes\PassType;
use Z77\Module\Dms\Passes\PassTypeRegistry;
use Z77\Module\Dms\Videos\VideoType;

/**
 * What a folder says about the files in it (DMS-FOLDER-KEY-001), as {@see FolderRules::of()} resolves
 * it: EITHER the list of types the config gives its path, which refuses everything else, OR — without
 * a list — the profile its pictures follow (the legacy assignment, else the partition's `default`,
 * else none), which refuses nothing. Immutable, true for the moment it was resolved.
 */
final class FolderRule
{
    /**
     * @param string|null         $ident   the partition's `key ?? slug`; null = the folder has none
     * @param FolderTypeList|null $list    the types the folder allows; null = it has no list
     * @param ImageProfile|null   $profile of a folder without a list; always null beside a list
     * @param PassTypeRegistry|null $passes the pass-through types of the installation; null = none
     */
    public function __construct(
        public readonly ?string $ident,
        public readonly ?FolderTypeList $list,
        public readonly ?ImageProfile $profile,
        private readonly ?PassTypeRegistry $passes = null,
    ) {
    }

    /** What a stored document was passed through as ({@see PassTypeRegistry::of()}), whatever the list says now; null = it was not. */
    public function passTypeOf(Document $doc): ?PassType
    {
        return $this->ident === null ? null : $this->passes?->of($this->ident, $doc);
    }

    /**
     * The profile a stored picture follows here. With a list: its own type while the list has it, else
     * the type its shape speaks for; null = the list takes no such file. Without: the folder's profile.
     * One that was passed through has none anywhere: nothing is ever computed for it.
     *
     * @param array{0: int, 1: int}|null $size display size, where the caller read it from the file;
     *                                         null = the document's
     */
    public function imageProfileFor(Document $doc, ?array $size = null): ?ImageProfile
    {
        if ($this->passTypeOf($doc) !== null) {
            return null;
        }
        if ($this->list === null) {
            return $this->profile;
        }
        if ($doc->getKind() !== DocumentKind::Image->value || !ImageTypeRenderer::isEligibleMime($doc->getMimeType())) {
            return null;
        }
        [$width, $height] = $size ?? [(int) $doc->getWidth(), (int) $doc->getHeight()];

        return $this->list->imageTypes[(string) $doc->getProfile()]
            ?? ($width > 0 && $height > 0 ? $this->list->imageTypeFor($width, $height) : null);
    }

    /** The type a stored display video was assigned to, while the folder's list has it; else null. */
    public function videoTypeFor(Document $doc): ?VideoType
    {
        return $this->list?->videoTypes[(string) $doc->getProfile()] ?? null;
    }

    /**
     * Whether a slug is unique here regardless of the extension: the sizes of a type carry the type's
     * format, so `foto.jpg` and `foto.png` would share the address `foto.t1100.webp` (§15 Q8).
     */
    public function slugIgnoresExt(): bool
    {
        return $this->list !== null || ($this->profile?->isImageType() ?? false);
    }
}

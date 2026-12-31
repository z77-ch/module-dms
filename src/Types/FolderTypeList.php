<?php

namespace Z77\Module\Dms\Types;

use Z77\Module\Dms\Images\ImageProfile;
use Z77\Module\Dms\Images\ImageTypeRenderer;
use Z77\Module\Dms\Passes\PassType;
use Z77\Module\Dms\Videos\VideoInfo;
use Z77\Module\Dms\Videos\VideoSet;
use Z77\Module\Dms\Videos\VideoType;

/**
 * The image, video and pass-through types a folder allows (DMS-FOLDER-KEY-001, folder-key-bauplan §2, §3.1): one
 * entry of the project's `folderTypesConfig.inc.php`, its names resolved to their definitions.
 * Immutable; {@see FolderTypeRegistry::listFor()} hands it out. What is not in the list is refused.
 *
 * The type of a file is chosen by its content: the caller knows the file's kind and asks
 * {@see passTypeFor()} first — the one rule which family a file belongs to —, then
 * {@see imageTypeFor()} for a still picture, {@see videoTypeFor()} for the MP4 files of a run. Null
 * means that the list takes no such file, and {@see refusal()} says what it does take.
 */
final class FolderTypeList
{
    /** Two aspects count as equally near below this difference (of logarithms): 0.6875 and 1/0.6875 from a square. */
    private const ASPECT_EPSILON = 1e-9;

    /** @var array<string, ImageProfile> name => image type, in the order of the config */
    public readonly array $imageTypes;

    /** @var array<string, VideoType> name => video type, in the order of the config */
    public readonly array $videoTypes;

    /** @var array<string, PassType> name => pass-through type, in the order of the config */
    public readonly array $passTypes;

    /**
     * @param string                                $path  the path of the config entry the list comes from, placeholders as written
     * @param list<ImageProfile|VideoType|PassType> $types in the order of the config
     */
    public function __construct(public readonly string $path, array $types)
    {
        $images = [];
        $videos = [];
        $passes = [];
        foreach ($types as $type) {
            if ($type instanceof VideoType) {
                $videos[$type->name] = $type;
            } elseif ($type instanceof PassType) {
                $passes[$type->name] = $type;
            } else {
                $images[$type->name] = $type;
            }
        }
        $this->imageTypes = $images;
        $this->videoTypes = $videos;
        $this->passTypes  = $passes;
    }

    /** Whether the folder allows the type, of whichever family. */
    public function has(string $name): bool
    {
        return isset($this->imageTypes[$name]) || isset($this->videoTypes[$name]) || isset($this->passTypes[$name]);
    }

    /** Whether two folders allow the same: the same names with the same definitions, in any order; null = no list. */
    public static function same(?self $a, ?self $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return $a->imageTypes == $b->imageTypes && $a->videoTypes == $b->videoTypes && $a->passTypes == $b->passTypes;
    }

    /** Whether a file goes the way of a video: by its name, its content is judged by the probe. */
    public static function isVideoName(string $fileName): bool
    {
        return strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) === VideoSet::EXT;
    }

    /** What is certain from the name alone, before the first byte: false = no type of the list takes it. */
    public function takesName(string $fileName): bool
    {
        return $this->passTypeNaming(pathinfo($fileName, PATHINFO_EXTENSION)) !== null
            || (self::isVideoName($fileName) ? $this->videoTypes !== [] : $this->imageTypes !== []);
    }

    /** The pass-through type that names the kind of this extension, whatever else the list has; at most one does. */
    public function passTypeNaming(string $ext): ?PassType
    {
        foreach ($this->passTypes as $type) {
            if ($type->names($ext)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * THE rule which family a file belongs to (DMS-PASS-TYPE-001, content-area-folder-bauplan §11.4): the
     * pass-through type that takes it unchanged, or null = the image and video types judge it.
     *
     * Where a folder has a video type, every MP4 is judged by it. Where it has an image type, every picture
     * without movement is a matter of the image types; only one that moves passes.
     *
     * @param \Closure(): bool $still whether the content is a picture without movement ({@see \Z77\Module\Dms\Passes\PassContent::isStill()});
     *                                asked only when it decides
     */
    public function passTypeFor(string $ext, \Closure $still): ?PassType
    {
        $type = $this->passTypeNaming($ext);
        if ($type === null) {
            return null;
        }
        $picture = str_starts_with(PassType::KINDS[(string) PassType::kindOf($ext)], 'image/');

        return match (true) {
            strtolower($ext) === VideoSet::EXT       => $this->videoTypes === [] ? $type : null,
            $picture && $this->imageTypes !== []     => $still() ? null : $type,
            default                                  => $type,
        };
    }

    /**
     * Whether a file of this kind is taken: a video by its name, a picture by its MIME type (JPEG, PNG,
     * WebP), a pass-through file by both. The content decides after that — a film may fit no size, a WebP
     * may be animated.
     */
    public function takes(string $fileName, string $mime): bool
    {
        if (self::isVideoName($fileName)) {
            return $this->takesName($fileName);
        }
        $ext  = pathinfo($fileName, PATHINFO_EXTENSION);
        $pass = $this->passTypeNaming($ext) !== null && PassType::fitsMime($ext, $mime);

        return $pass || ($this->imageTypes !== [] && ImageTypeRenderer::isEligibleMime($mime));
    }

    /**
     * Whether the original can become a picture of this folder (the picker's source list and the
     * copy ask the same): large enough for one of the image types, and not transparent where that
     * type writes JPG. `$transparent` null = not known, the save path decides.
     */
    public function fitsSource(int $width, int $height, ?bool $transparent): bool
    {
        foreach ($this->imageTypes as $type) {
            if (($transparent !== true || $type->format !== 'jpg') && $type->fits($width, $height)) {
                return true;
            }
        }

        return false;
    }

    /** The types as a person reads them: «Kachel hoch, Kachel quer (Bild) und Kachel Video (MP4)». */
    public function label(): string
    {
        $names = static fn (array $types, string $kind): ?string => $types === [] ? null : self::labels($types) . " ({$kind})";

        return implode(' und ', array_filter([$names($this->imageTypes, 'Bild'), $names($this->videoTypes, 'MP4'), $this->passTypes === [] ? null : self::labels($this->passTypes)]));
    }

    /**
     * What the folder answers to a file its list does not take: «Dieser Ordner nimmt: Kachel hoch,
     * Kachel Video, Animation (GIF)»; `$reason` = why this one.
     */
    public function refusal(string $reason = ''): string
    {
        $takes = 'Dieser Ordner nimmt: ' . self::labels([...array_values($this->imageTypes), ...array_values($this->videoTypes), ...array_values($this->passTypes)]);

        return $reason === '' ? $takes : "{$takes}. {$reason}";
    }

    /** @param array<ImageProfile|VideoType|PassType> $types */
    private static function labels(array $types): string
    {
        return implode(', ', array_map(static fn (ImageProfile|VideoType|PassType $type): string => $type->label() . ($type instanceof PassType ? " ({$type->kindsLabel()})" : ''), $types));
    }

    /** Why a film fits no size of any type of the list. */
    public function videoReasons(VideoInfo $info): string
    {
        if (!$info->isAccepted()) {
            return $info->message();
        }
        $reasons = array_map(static fn (VideoType $type): string => $type->reasons($info), $this->videoTypes);

        return count($reasons) === 1 ? reset($reasons) : implode(' ', array_map(
            static fn (VideoType $type, string $reason): string => $type->label() . " – {$reason}",
            $this->videoTypes,
            $reasons,
        ));
    }

    /**
     * The image type for a picture by its shape, `$width` / `$height` in display orientation: a type
     * of the same orientation (upright, landscape, square) with the nearest aspect; else a type
     * without a fixed aspect; else the nearest aspect of all. The earlier name wins a tie.
     */
    public function imageTypeFor(int $width, int $height): ?ImageProfile
    {
        if ($width < 1 || $height < 1) {
            throw new \InvalidArgumentException("FolderTypeList: a picture needs positive dimensions, got {$width} × {$height}.");
        }

        $best     = null;
        $bestRank = [];
        foreach ($this->imageTypes as $type) {
            $aspect = $type->aspect();
            // Compared as a ratio: twice as wide is as far away as half as wide.
            $distance = $aspect === null ? 0.0 : abs(log($width / $height / $aspect));
            $group    = match (true) {
                $aspect === null                           => 1,
                ($aspect <=> 1.0) === ($width <=> $height) => 0,
                default                                    => 2,
            };
            if ($best === null
                || $group < $bestRank[0]
                || ($group === $bestRank[0] && $distance < $bestRank[1] - self::ASPECT_EPSILON)) {
                $best     = $type;
                $bestRank = [$group, $distance];
            }
        }

        return $best;
    }

    /**
     * The video type for the files of one run, the first of {@see videoTypesFor()}; null = no file
     * passes a size of any type.
     *
     * @param array<string, VideoInfo> $files key => what the probe read
     */
    public function videoTypeFor(array $files): ?VideoType
    {
        return $this->videoTypesFor($files)[0] ?? null;
    }

    /**
     * The video types that speak for the files of one run equally well, in the order of the list:
     * first by how many files find a size of their own ORIENTATION, then by how many it takes at all
     * ({@see VideoType::suggest()}). With `fit` a large landscape film passes an upright size too, so
     * the count alone would leave it to the order (owner 2026-12-29). More than one = a person decides;
     * none = no file passes a size of any type.
     *
     * @param array<string, VideoInfo> $files key => what the probe read
     * @return list<VideoType>
     */
    public function videoTypesFor(array $files): array
    {
        $best  = [];
        $first = [0, 0];
        foreach ($this->videoTypes as $type) {
            $taken    = $type->suggest($files);
            $oriented = array_filter($taken, static function (string $key, string $size) use ($type, $files): bool {
                return ($files[$key]->width <=> $files[$key]->height) === ($type->sizes[$size]->width <=> $type->sizes[$size]->height);
            }, ARRAY_FILTER_USE_BOTH);
            $rank = [count($oriented), count($taken)];
            if ($taken !== [] && $rank >= $first) {
                $best  = $rank > $first ? [$type] : [...$best, $type];
                $first = $rank;
            }
        }

        return $best;
    }
}

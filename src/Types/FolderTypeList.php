<?php

namespace Z77\Module\Dms\Types;

use Z77\Module\Dms\Images\ImageProfile;
use Z77\Module\Dms\Images\ImageTypeRenderer;
use Z77\Module\Dms\Videos\VideoInfo;
use Z77\Module\Dms\Videos\VideoSet;
use Z77\Module\Dms\Videos\VideoType;

/**
 * The image and video types a folder allows (DMS-FOLDER-KEY-001, folder-key-bauplan §2, §3.1): one
 * entry of the project's `folderTypesConfig.inc.php`, its names resolved to their definitions.
 * Immutable; {@see FolderTypeRegistry::listFor()} hands it out. What is not in the list is refused.
 *
 * The type of a file is chosen by its content: the caller knows the file's kind and asks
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

    /**
     * @param string                       $path  the path of the config entry the list comes from, placeholders as written
     * @param list<ImageProfile|VideoType> $types in the order of the config
     */
    public function __construct(public readonly string $path, array $types)
    {
        $images = [];
        $videos = [];
        foreach ($types as $type) {
            if ($type instanceof VideoType) {
                $videos[$type->name] = $type;
            } else {
                $images[$type->name] = $type;
            }
        }
        $this->imageTypes = $images;
        $this->videoTypes = $videos;
    }

    /** Whether the folder allows the type, image or video. */
    public function has(string $name): bool
    {
        return isset($this->imageTypes[$name]) || isset($this->videoTypes[$name]);
    }

    /** Whether two folders allow the same: the same names with the same definitions, in any order; null = no list. */
    public static function same(?self $a, ?self $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return $a->imageTypes == $b->imageTypes && $a->videoTypes == $b->videoTypes;
    }

    /** Whether a file goes the way of a video: by its name, its content is judged by the probe. */
    public static function isVideoName(string $fileName): bool
    {
        return strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) === VideoSet::EXT;
    }

    /** What is certain from the name alone, before the first byte: false = no type of the list takes it. */
    public function takesName(string $fileName): bool
    {
        return self::isVideoName($fileName) ? $this->videoTypes !== [] : $this->imageTypes !== [];
    }

    /**
     * Whether a file of this kind is taken: a video by its name, a picture by its MIME type (JPEG, PNG,
     * WebP). The content decides after that — a film may fit no size, a WebP may be animated.
     */
    public function takes(string $fileName, string $mime): bool
    {
        return $this->takesName($fileName) && (self::isVideoName($fileName) || ImageTypeRenderer::isEligibleMime($mime));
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

        return implode(' und ', array_filter([$names($this->imageTypes, 'Bild'), $names($this->videoTypes, 'MP4')]));
    }

    /**
     * What the folder answers to a file its list does not take: «Dieser Ordner nimmt: Kachel hoch,
     * Kachel Video»; `$reason` = why this one.
     */
    public function refusal(string $reason = ''): string
    {
        $takes = 'Dieser Ordner nimmt: ' . self::labels([...array_values($this->imageTypes), ...array_values($this->videoTypes)]);

        return $reason === '' ? $takes : "{$takes}. {$reason}";
    }

    /** @param array<ImageProfile|VideoType> $types */
    private static function labels(array $types): string
    {
        return implode(', ', array_map(static fn (ImageProfile|VideoType $type): string => $type->label(), $types));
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

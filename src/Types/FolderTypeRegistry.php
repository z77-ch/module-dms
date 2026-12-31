<?php

namespace Z77\Module\Dms\Types;

use Z77\Core\DI;
use Z77\Module\Dms\Images\ImageProfile;
use Z77\Module\Dms\Images\ImageProfileRegistry;
use Z77\Module\Dms\Passes\PassType;
use Z77\Module\Dms\Passes\PassTypeRegistry;
use Z77\Module\Dms\Videos\VideoSet;
use Z77\Module\Dms\Videos\VideoType;
use Z77\Module\Dms\Videos\VideoTypeRegistry;

/**
 * Which image, video and pass-through types a folder allows — the folder is the key (DMS-FOLDER-KEY-001,
 * folder-key-bauplan §2): `partitionIdent => folder path => list of type names` from the DMS
 * `App/Config/folderTypesConfig.inc.php`, which the PROJECT provides through the override tree (the
 * framework ships none; a missing file = no folder has a list). The file holds names only; what a
 * type IS stands in `imageProfilesConfig`, `videoTypesConfig` or `passTypesConfig` of the same partition.
 *
 * A path is the folder's slug path below its partition, segments joined by `/`; the segment `*`
 * stands for exactly one folder level.
 */
final class FolderTypeRegistry
{
    private const ANY = '*';

    /** @param array<string, array<string, FolderTypeList>> $byPartition partitionIdent => (path => list) */
    public function __construct(private array $byPartition = [])
    {
    }

    /**
     * Read and check the project's config; every violation throws with the name of its key.
     *
     * @param ImageProfileRegistry|null $images the image types the names are looked up in; null = read
     *                                          from the project when there is an entry
     * @param VideoTypeRegistry|null    $videos the video types, likewise
     * @param PassTypeRegistry|null     $passes the pass-through types, likewise
     */
    public static function fromConfig(?ImageProfileRegistry $images = null, ?VideoTypeRegistry $videos = null, ?PassTypeRegistry $passes = null): self
    {
        $config = DI::getConfigManager()->getArrayConfig(
            configName: 'App/Config/folderTypesConfig',
            nameSpace: 'Z77\\Module\\Dms\\',
            throwError: false,
        );

        $byPartition = [];
        foreach ($config->getAll() as $partitionIdent => $entries) {
            $partitionIdent = (string) $partitionIdent;
            if (!is_array($entries)) {
                throw new \InvalidArgumentException("folderTypesConfig: partition '{$partitionIdent}' must be an array of folder paths.");
            }
            foreach ($entries as $path => $names) {
                $path  = (string) $path; // PHP turns the key '2026' into an integer
                $where = "folderTypesConfig ({$partitionIdent}): path '{$path}'";
                self::assertPath($path, $where);
                if (!is_array($names) || !array_is_list($names) || $names === []) {
                    throw new \InvalidArgumentException("{$where} must name its types as a list with at least one name.");
                }
                $images ??= ImageProfileRegistry::fromConfig();
                $videos ??= VideoTypeRegistry::fromConfig($images);
                $passes ??= PassTypeRegistry::fromConfig($images, $videos);

                $types = [];
                foreach ($names as $name) {
                    if (!is_string($name)) {
                        throw new \InvalidArgumentException("{$where}: a type is named by a string, got " . get_debug_type($name) . '.');
                    }
                    if (isset($types[$name])) {
                        throw new \InvalidArgumentException("{$where}: '{$name}' is named twice.");
                    }
                    $types[$name] = self::type($images, $videos, $passes, $partitionIdent, $name, $where);
                }
                self::assertOneWay($types, $where);
                $byPartition[$partitionIdent][$path] = new FolderTypeList($path, array_values($types));
            }
        }

        return new self($byPartition);
    }

    /**
     * The types the folder allows, or null = it has no list and behaves as a folder without a type.
     *
     * An entry with as many segments as the path matches when each is `*` or equal; of several the
     * one with the first literal from the left where the other has `*` wins. A folder without a match
     * of its own inherits from the nearest ancestor that has one. The one entry's list is the whole
     * answer, lists are never merged.
     *
     * @param string       $partitionIdent the partition's `key ?? slug`
     * @param list<string> $slugPath       the folder slugs below the partition, the folder itself last;
     *                                     empty = the partition itself, which never has a list
     */
    public function listFor(string $partitionIdent, array $slugPath): ?FolderTypeList
    {
        for ($path = array_values($slugPath); $path !== []; array_pop($path)) {
            $best        = null;
            $bestPattern = '';
            foreach ($this->byPartition[$partitionIdent] ?? [] as $entry => $list) {
                $pattern = self::match(explode('/', (string) $entry), $path);
                if ($pattern !== null && ($best === null || strcmp($pattern, $bestPattern) < 0)) {
                    $best        = $list;
                    $bestPattern = $pattern;
                }
            }
            if ($best !== null) {
                return $best;
            }
        }

        return null;
    }

    /**
     * One letter per segment, `a` = literal, `b` = placeholder, so the smaller string is the more
     * specific entry; null = the entry does not match the path.
     *
     * @param list<string> $segments
     * @param list<string> $path
     */
    private static function match(array $segments, array $path): ?string
    {
        if (count($segments) !== count($path)) {
            return null;
        }
        $pattern = '';
        foreach ($segments as $i => $segment) {
            if ($segment !== self::ANY && $segment !== $path[$i]) {
                return null;
            }
            $pattern .= $segment === self::ANY ? 'b' : 'a';
        }

        return $pattern;
    }

    private static function assertPath(string $path, string $where): void
    {
        foreach (explode('/', $path) as $segment) {
            if ($segment === '') {
                throw new \InvalidArgumentException("{$where} has an empty segment — no '/' at either end, none doubled.");
            }
            if ($segment !== self::ANY && preg_match('/^[a-z0-9][a-z0-9-]*$/D', $segment) !== 1) {
                throw new \InvalidArgumentException(
                    "{$where}: '{$segment}' is neither a folder slug (a-z, 0-9, '-') nor '*', which stands for exactly one whole level."
                );
            }
        }
    }

    /**
     * A file has one way into a folder: a list whose pass-through type names what another of its types
     * judges is an error here and not a silent precedence — the config says at the first request which
     * holds, not an editor's refused upload.
     *
     * @param array<string, ImageProfile|VideoType|PassType> $types
     */
    private static function assertOneWay(array $types, string $where): void
    {
        $image = $video = null;
        foreach ($types as $name => $type) {
            $image ??= $type instanceof ImageProfile ? $name : null;
            $video ??= $type instanceof VideoType ? $name : null;
        }
        $taken = [];
        foreach ($types as $name => $type) {
            foreach ($type instanceof PassType ? $type->kinds : [] as $kind) {
                if ($kind === VideoSet::EXT && $video !== null) {
                    throw new \InvalidArgumentException("{$where}: '{$name}' takes mp4, and the list has the video type '{$video}': an MP4 in this folder is always judged by the video type. Name a pass-through type without 'mp4' here.");
                }
                if (in_array($kind, PassType::STILL, true) && $image !== null) {
                    throw new \InvalidArgumentException("{$where}: '{$name}' takes {$kind}, and the list has the image type '{$image}': a still picture in this folder always becomes an image type. Name a pass-through type without '{$kind}' here.");
                }
                if (isset($taken[$kind])) {
                    throw new \InvalidArgumentException("{$where}: '{$taken[$kind]}' and '{$name}' both take {$kind} — one of them.");
                }
                $taken[$kind] = $name;
            }
        }
    }

    private static function type(
        ImageProfileRegistry $images,
        VideoTypeRegistry $videos,
        PassTypeRegistry $passes,
        string $partitionIdent,
        string $name,
        string $where,
    ): ImageProfile|VideoType|PassType {
        if (in_array($name, [ImageProfileRegistry::ADMIN, ImageProfileRegistry::DEFAULT], true)) {
            throw new \InvalidArgumentException("{$where}: '{$name}' is a reserved profile name and cannot be assigned to a folder.");
        }
        $image = $images->get($partitionIdent, $name);
        $video = $videos->get($partitionIdent, $name);
        if ($image !== null && $video !== null) {
            throw new \InvalidArgumentException("{$where}: '{$name}' is defined twice in this partition, in imageProfilesConfig and in videoTypesConfig.");
        }
        $pass = $passes->get($partitionIdent, $name);
        if ($pass !== null) {
            return $pass; // unique across the three files (PassTypeRegistry)
        }
        if ($video !== null) {
            return $video;
        }
        if ($image === null) {
            throw new \InvalidArgumentException("{$where}: '{$name}' is neither an image type (imageProfilesConfig) nor a video type (videoTypesConfig) nor a pass-through type (passTypesConfig) of this partition.");
        }
        if (!$image->isImageType()) {
            throw new \InvalidArgumentException("{$where}: '{$name}' is an image profile without 'format' — only an image type can be assigned here.");
        }

        return $image;
    }
}

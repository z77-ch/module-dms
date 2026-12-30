<?php

namespace Z77\Module\Dms\Videos;

use Z77\Core\DI;
use Z77\Module\Dms\Images\ImageProfileRegistry;

/**
 * The project's video types, partition-scoped like the image profiles ({@see ImageProfileRegistry}):
 * `partitionIdent => typeName => sizes` from the DMS `App/Config/videoTypesConfig.inc.php`, which
 * the PROJECT provides through the override tree (the framework ships none; a missing file = no
 * video types). A folder names its type in the same field as an image profile (`Folder::$profile`),
 * so a name must be unique across both files of a partition.
 */
final class VideoTypeRegistry
{
    /** @param array<string, array<string, VideoType>> $byPartition partitionIdent => (name => type) */
    public function __construct(private array $byPartition = [])
    {
    }

    /**
     * Read and check the project's config; every violation throws with the name of its key.
     *
     * @param ImageProfileRegistry|null $images the image profiles the names are checked against;
     *                                          null = read from the project when there is a video type
     */
    public static function fromConfig(?ImageProfileRegistry $images = null): self
    {
        $config = DI::getConfigManager()->getArrayConfig(
            configName: 'App/Config/videoTypesConfig',
            nameSpace: 'Z77\\Module\\Dms\\',
            throwError: false,
        );

        $byPartition = [];
        foreach ($config->getAll() as $partitionIdent => $typesCfg) {
            if (!is_array($typesCfg)) {
                throw new \InvalidArgumentException("videoTypesConfig: partition '{$partitionIdent}' must be an array of video types.");
            }
            foreach ($typesCfg as $name => $typeCfg) {
                $name  = (string) $name;
                $where = "videoTypesConfig ({$partitionIdent}): ";
                if (!is_array($typeCfg)) {
                    throw new \InvalidArgumentException("{$where}video type '{$name}' must be a config array.");
                }
                // `default` is what a folder WITHOUT a list follows, `admin` the framework's own.
                if (in_array($name, [ImageProfileRegistry::ADMIN, ImageProfileRegistry::DEFAULT], true)) {
                    throw new \InvalidArgumentException("{$where}'{$name}' is a reserved profile name and cannot be a video type.");
                }
                $images ??= ImageProfileRegistry::fromConfig();
                if ($images->has((string) $partitionIdent, $name)) {
                    throw new \InvalidArgumentException("{$where}'{$name}' is already an image profile of this partition (imageProfilesConfig) — a document records one name for both.");
                }
                try {
                    $byPartition[(string) $partitionIdent][$name] = VideoType::fromConfig($name, $typeCfg);
                } catch (\InvalidArgumentException $e) {
                    throw new \InvalidArgumentException($where . $e->getMessage(), 0, $e);
                }
            }
        }

        return new self($byPartition);
    }

    /** The video type of a partition (root folder's `key ?? slug`) by name, or null. */
    public function get(string $partitionIdent, string $name): ?VideoType
    {
        return $this->byPartition[$partitionIdent][$name] ?? null;
    }

    /** Whether the installation defines any video type. */
    public function hasVideoType(): bool
    {
        return $this->byPartition !== [];
    }

    public function has(string $partitionIdent, string $name): bool
    {
        return $this->get($partitionIdent, $name) !== null;
    }
}

<?php

namespace Z77\Module\Dms\Passes;

use Z77\Core\DI;
use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Images\ImageProfileRegistry;
use Z77\Module\Dms\Videos\VideoTypeRegistry;

/**
 * The project's pass-through types, partition-scoped like the image and video types:
 * `partitionIdent => typeName => definition` from the DMS `App/Config/passTypesConfig.inc.php`, which
 * the PROJECT provides through the override tree (the framework ships none; a missing file = no
 * pass-through types). A document records one type name (`Document::$profile`), so a name is unique
 * across the three files of a partition.
 */
final class PassTypeRegistry
{
    /** @param array<string, array<string, PassType>> $byPartition partitionIdent => (name => type) */
    public function __construct(private array $byPartition = [])
    {
    }

    /**
     * Read and check the project's config; every violation throws with the name of its key.
     *
     * @param ImageProfileRegistry|null $images the image profiles the names are checked against; null =
     *                                          read from the project when there is a pass-through type
     * @param VideoTypeRegistry|null    $videos the video types, likewise
     */
    public static function fromConfig(?ImageProfileRegistry $images = null, ?VideoTypeRegistry $videos = null): self
    {
        $config = DI::getConfigManager()->getArrayConfig(
            configName: 'App/Config/passTypesConfig',
            nameSpace: 'Z77\\Module\\Dms\\',
            throwError: false,
        );

        $byPartition = [];
        foreach ($config->getAll() as $partitionIdent => $typesCfg) {
            $partitionIdent = (string) $partitionIdent;
            if (!is_array($typesCfg)) {
                throw new \InvalidArgumentException("passTypesConfig: partition '{$partitionIdent}' must be an array of pass-through types.");
            }
            foreach ($typesCfg as $name => $typeCfg) {
                $name  = (string) $name;
                $where = "passTypesConfig ({$partitionIdent}): ";
                if (!is_array($typeCfg)) {
                    throw new \InvalidArgumentException("{$where}pass-through type '{$name}' must be a config array.");
                }
                if (in_array($name, [ImageProfileRegistry::ADMIN, ImageProfileRegistry::DEFAULT], true)) {
                    throw new \InvalidArgumentException("{$where}'{$name}' is a reserved profile name and cannot be a pass-through type.");
                }
                $images ??= ImageProfileRegistry::fromConfig();
                $videos ??= VideoTypeRegistry::fromConfig($images);
                $file     = match (true) {
                    $images->has($partitionIdent, $name) => 'an image profile of this partition (imageProfilesConfig)',
                    $videos->has($partitionIdent, $name) => 'a video type of this partition (videoTypesConfig)',
                    default                              => null,
                };
                if ($file !== null) {
                    throw new \InvalidArgumentException("{$where}'{$name}' is already {$file} — a document records one name.");
                }
                try {
                    $byPartition[$partitionIdent][$name] = PassType::fromConfig($name, $typeCfg);
                } catch (\InvalidArgumentException $e) {
                    throw new \InvalidArgumentException($where . $e->getMessage(), 0, $e);
                }
            }
        }

        return new self($byPartition);
    }

    /** The pass-through type of a partition (root folder's `key ?? slug`) by name, or null. */
    public function get(string $partitionIdent, string $name): ?PassType
    {
        return $this->byPartition[$partitionIdent][$name] ?? null;
    }

    /** Whether any partition defines a pass-through type of this name. */
    public function knows(string $name): bool
    {
        foreach ($this->byPartition as $types) {
            if (isset($types[$name])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The type a stored document was passed through as, or null = it was not. The recorded name decides, not
     * the list of its folder: a changed list rewrites nothing.
     */
    public function of(string $partitionIdent, Document $doc): ?PassType
    {
        return $doc->getImage() === [] && !$doc->isDisplayVideo() ? $this->get($partitionIdent, (string) $doc->getProfile()) : null;
    }
}

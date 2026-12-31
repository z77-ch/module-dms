<?php

namespace Z77\Module\Dms\Types;

use Z77\Core\DI;
use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Entities\Folder;
use Z77\Module\Dms\Images\ImageProfile;
use Z77\Module\Dms\Images\ImageProfileRegistry;
use Z77\Module\Dms\Passes\PassTypeRegistry;
use Z77\Module\Dms\Videos\VideoTypeRegistry;
use Z77\Persistence\Resolver\UnifiedEntityManager;

/**
 * The one place that turns a stored folder into its {@see FolderRule} (DMS-FOLDER-KEY-001): the folder
 * tree gives the partition and the slug path, {@see FolderTypeRegistry} the list for it. Every byte
 * path, move, mark and recomputation asks here. A controller too:
 *
 *   FolderRules::create()->of($folderId)->list   // ?FolderTypeList — what the folder takes
 *
 * The configs are read on first use: a service that never asks for a type is not stopped by a
 * malformed one. The tree is read on every call, nothing about a folder is remembered.
 */
final class FolderRules
{
    public function __construct(
        private UnifiedEntityManager $em,
        private ImageProfileRegistry $images,
        private ?VideoTypeRegistry $videos = null,
        private ?FolderTypeRegistry $lists = null,
        private ?PassTypeRegistry $passes = null,
    ) {
    }

    public static function create(): self
    {
        return new self(DI::getUnifiedEntityManager(), ImageProfileRegistry::fromConfig());
    }

    /** What the folder says; an unknown folder and the drive root say nothing. */
    public function of(?int $folderId): FolderRule
    {
        return $this->resolve($folderId, $this->index());
    }

    /**
     * What a folder will say that does not exist yet: the types follow from its slug path alone, the
     * profile of one without a list from the nearest folder above it.
     *
     * @param string       $ident     the partition's `key ?? slug`
     * @param list<string> $slugPath  below the partition, the folder itself last
     * @param int|null     $nearestId the deepest folder on the way that exists; null = not even the partition
     */
    public function ofMissing(string $ident, array $slugPath, ?int $nearestId): FolderRule
    {
        return $this->rule($ident, $slugPath, $nearestId === null ? null : $this->chainOf($nearestId, $this->index())[2]);
    }

    /**
     * Why a folder may not be renamed, moved or get another key, or null (owner 2026-12-29: a fixed
     * hierarchy is not torn apart): the path is the key to the types, so the change may not give another
     * list — or none, or a first one — to a folder that holds live documents, itself or one below it.
     * Empty folders and folders whose list stays the same are free; the trash blocks nothing.
     *
     * @param Folder $changed the folder as it would be afterwards (a copy: same id, new slug, parent or key)
     */
    public function changeRefusal(Folder $changed): ?string
    {
        $before   = $this->index();
        $after    = [(int) $changed->getId() => $changed] + $before;
        $children = [];
        foreach ($after as $id => $folder) {
            $children[(int) $folder->getParentId()][] = $id;
        }

        $queue = [(int) $changed->getId()];
        $seen  = [];
        while (($id = array_shift($queue)) !== null) {
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            array_push($queue, ...($children[$id] ?? []));

            $was     = $this->resolve($id, $before)->list;
            $becomes = $this->resolve($id, $after)->list;
            if (FolderTypeList::same($was, $becomes)) {
                continue;
            }
            foreach ($this->em->getRepository(Document::class)->findByFolder($id) as $doc) {
                if (!$doc->isDeleted()) {
                    $names = [];
                    for ($cur = $id; $cur !== (int) $changed->getId(); $cur = (int) $before[$cur]->getParentId()) {
                        array_unshift($names, $before[$cur]->getName());
                    }
                    $who = $names === []
                        ? 'Der Ordner'
                        : '«' . implode(' › ', [$before[(int) $changed->getId()]->getName(), ...$names]) . '»';

                    return "{$who} bekäme andere Typen und ist nicht leer: «{$doc->getDisplayName()}».";
                }
            }
        }

        return null;
    }

    /**
     * Folders whose stored profile names an image or video type and that have no list (§2.7): the name
     * types nothing since the assignment stands in the config. For the health check and the rebuild's
     * listing; nothing is rewritten.
     *
     * @return list<array{id: int, name: string, type: string, line: string}> `line` = the entry to write
     *                                                                        into folderTypesConfig.inc.php
     */
    public function storedTypeNames(): array
    {
        $index = $this->index();
        $found = [];
        foreach ($index as $id => $folder) {
            $name = $folder->getProfile();
            if ($name === null) {
                continue;
            }
            [$ident, $path] = $this->chainOf($id, $index);
            $isType = $ident !== null && (($this->images->get($ident, $name)?->isImageType() ?? false) || $this->videos()->has($ident, $name));
            if (!$isType || $this->resolve($id, $index)->list !== null) {
                continue;
            }
            // A partition has no entry of its own: `*` is every folder of its first level.
            $entry   = $path === [] ? '*' : implode('/', $path);
            $found[] = ['id' => $id, 'name' => $folder->getName(), 'type' => $name, 'line' => "'{$ident}' => ['{$entry}' => ['{$name}']]"];
        }

        return $found;
    }

    /** @param array<int, Folder> $index */
    private function resolve(?int $folderId, array $index): FolderRule
    {
        [$ident, $path, $assigned] = $this->chainOf($folderId, $index);

        return $ident === null ? new FolderRule(null, null, null) : $this->rule($ident, $path, $assigned);
    }

    /** @param list<string> $path */
    private function rule(string $ident, array $path, ?string $assigned): FolderRule
    {
        $this->passes ??= PassTypeRegistry::fromConfig($this->images, $this->videos);
        $this->lists  ??= FolderTypeRegistry::fromConfig($this->images, $this->videos, $this->passes);
        $list = $this->lists->listFor($ident, $path);

        return new FolderRule($ident, $list, $list === null ? $this->unlistedProfile($ident, $assigned) : null, $this->passes);
    }

    /**
     * The profile of a folder without a list: the assigned one (its own or the nearest inherited),
     * else the partition's `default`, else none. Lenient by design: an assignment the config lost, or
     * the name of a type — which only a list assigns — falls back instead of failing the upload.
     */
    private function unlistedProfile(string $ident, ?string $assigned): ?ImageProfile
    {
        $profile = $assigned !== null ? $this->images->get($ident, $assigned) : null;

        return $profile !== null && !$profile->isImageType() ? $profile : $this->images->get($ident, ImageProfileRegistry::DEFAULT);
    }

    /**
     * One walk up to the drive root: the partition's ident (`key ?? slug` of the link just below the
     * root), the slugs from there down to the folder, and the nearest assigned profile (partition
     * included). Derived, never stored (ADR-020); a broken or too long chain gives nothing.
     *
     * @param array<int, Folder> $index
     * @return array{0: ?string, 1: list<string>, 2: ?string}
     */
    private function chainOf(?int $folderId, array $index): array
    {
        $chain   = [];
        $profile = null;
        $guard   = Folder::MAX_CHAIN;
        for ($cur = $folderId; $cur !== null && $guard-- > 0; $cur = $folder->getParentId()) {
            $folder = $index[$cur] ?? null;
            if ($folder === null) {
                break;
            }
            if ($folder->getParentId() === null) {
                $partition = array_pop($chain);
                $ident     = $partition?->getKey() ?? $partition?->getSlug();

                return $ident === null || $ident === ''
                    ? [null, [], null]
                    : [$ident, array_reverse(array_map(static fn (Folder $f): string => $f->getSlug(), $chain)), $profile];
            }
            $profile ??= $folder->getProfile();
            $chain[]   = $folder;
        }

        return [null, [], null];
    }

    /** @return array<int, Folder> */
    private function index(): array
    {
        $index = [];
        foreach ($this->em->getRepository(Folder::class)->findAll() as $folder) {
            if ($folder->getId() !== null) {
                $index[$folder->getId()] = $folder;
            }
        }

        return $index;
    }

    private function videos(): VideoTypeRegistry
    {
        return $this->videos ??= VideoTypeRegistry::fromConfig($this->images);
    }
}

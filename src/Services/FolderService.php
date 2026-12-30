<?php

namespace Z77\Module\Dms\Services;

use Z77\Core\DI;
use Z77\Core\Exception\NotFoundException;
use Z77\Persistence\Resolver\UnifiedEntityManager;
use Z77\Module\Dms\Entities\Folder;
use Z77\Module\Dms\Images\ImageProfileRegistry;
use Z77\Module\Dms\Repositories\FolderRepository;
use Z77\Module\Dms\ValueObjects\ActivityEvent;
use Z77\Module\Dms\Videos\VideoTypeRegistry;
use Z77\Shared\Libraries\Convention\Naming;
use Z77\Shared\Tree\TreeService;

/**
 * Folder domain operations for the DMS (create / rename / move / delete) plus the
 * invariants that go with them: URL-safe sibling-unique slug, the empty/system delete
 * guard, and the reparent cycle guard. The folder rules live in the domain, not the
 * surface (ADR-019) — the counterpart of {@see DocumentService} for the folder tree.
 *
 * Scope is the tree itself (ADR-020/021): ONE drive root at the top, its children are
 * the partitions. The partition LIFECYCLE (create/rename/move/delete — by `add`/`move`
 * with a `null`/root parent or on a partition itself) is SUPER_USER-only (ADR-021 / D5);
 * below a partition the normal ACL rights gate. The drive root itself is always locked
 * (system); module-declared partitions (`system = true`, carrying a `key`) are
 * rename/move/delete-locked (S4): their slug is the top segment of every public URL of
 * the partition and their key is the module's address.
 *
 * Mutating methods validate and throw (`InvalidArgumentException` for bad input,
 * `NotFoundException` for a missing folder, `RuntimeException` for a blocked delete);
 * the caller surfaces the message. Rename/move re-materialize the public tree (a
 * slug/parent change moves descendant `/media` paths); create/delete do not (a new
 * folder is empty, delete is only allowed on empty folders).
 */
final class FolderService
{
    private const NAME_MAX = 120;

    private ?TreeService $tree = null;

    public function __construct(
        private FolderRepository $folders,
        private UnifiedEntityManager $em,
        private DocumentService $documents,
        private Authz $authz,
    ) {}

    public static function create(): self
    {
        $uem = DI::getUnifiedEntityManager();

        return new self(
            $uem->getRepository(Folder::class),
            $uem,
            DocumentService::create(),
            Authz::create(),
        );
    }

    /** Create a folder under $parentId (null or the drive root = a new partition, SUPER_USER only). */
    public function add(?int $parentId, string $name): Folder
    {
        // `null` means "under the drive root" (there is no other top, ADR-021).
        $driveId = (int) $this->documents->driveRoot()->getId();
        $parentId ??= $driveId;

        // A child of the drive root = a new partition (ADR-020/021) → SUPER_USER only.
        // A subfolder needs write on the parent.
        if ($parentId === $driveId) {
            $this->authz->requireSuperUser();
        } else {
            $this->authz->require('folder', $parentId, 'write');
        }
        $this->assertName($name);
        if (!$this->folders->find($parentId) instanceof Folder) {
            throw new \InvalidArgumentException('Ziel-Ordner nicht gefunden.');
        }
        $this->assertDepth($parentId, 0);

        $folder = new Folder();
        $folder->setName($name);
        $folder->setParentId($parentId);
        $folder->setSystem(false);
        $folder->setSortKey($this->treeService()->nextSortKey($this->folders->findAll(), $folder));
        $folder->setSlug($this->uniqueSlug($folder));
        $this->em->persist($folder);
        $this->em->flush();
        ActivityLog::folder(ActivityEvent::FOLDER_CREATED, (int) $folder->getId(), $parentId);

        return $folder;
    }

    /**
     * Rename a folder (name + re-slug); drops the descendants' stale materialized paths.
     *
     * @throws FolderChangeRefused a folder that holds documents would get another list of types (the slug
     *                             path is the key to it, DMS-FOLDER-KEY-001)
     * @throws \RuntimeException
     */
    public function rename(int $id, string $name): Folder
    {
        $this->authz->require('folder', $id, 'manage');
        $folder = $this->require($id);
        $this->assertSystemRootUnlocked($folder, 'umbenannt');
        $this->requirePartitionGate($folder); // partition lifecycle = SUPER_USER (ADR-021/D5)
        $this->assertName($name);

        $renamed = clone $folder;
        $renamed->setName($name);
        $renamed->setSlug($this->uniqueSlug($renamed, $folder->getSlug()));
        $this->documents->assertFolderMayChange($renamed);

        $this->documents->invalidateMaterializedFolder($id, pathGoesAway: true); // slug change → old descendant media paths, BEFORE re-slug
        $unchanged = $name === $folder->getName();
        $folder->setName($name);
        $folder->setSlug($renamed->getSlug());
        $this->em->persist($folder);
        $this->em->flush();
        if (!$unchanged) {
            ActivityLog::folder(ActivityEvent::FOLDER_RENAMED, $id, $folder->getParentId());
        }

        return $folder;
    }

    /**
     * Move a folder under $targetId; drops the descendants' stale materialized paths.
     * Moving to the top (`null`) creates a new partition root → Super-User only.
     *
     * @throws FolderChangeRefused a folder that holds documents would get another list of types
     * @throws \RuntimeException
     */
    public function move(int $id, ?int $targetId): Folder
    {
        $this->authz->require('folder', $id, 'manage');
        $folder = $this->require($id);
        $this->assertSystemRootUnlocked($folder, 'verschoben');
        $this->requirePartitionGate($folder); // demoting a partition = SUPER_USER (ADR-021/D5)

        // `null` means "under the drive root" (there is no other top, ADR-021).
        $driveId = (int) $this->documents->driveRoot()->getId();
        $targetId ??= $driveId;

        if ($targetId === $driveId) {
            // Promoting a folder to a child of the drive root creates a partition
            // (ADR-020/021) — the same privilege as creating one.
            $this->authz->requireSuperUser();
        } else {
            if (!$this->folders->find($targetId) instanceof Folder) {
                throw new \InvalidArgumentException('Ziel-Ordner nicht gefunden.');
            }
            $this->authz->require('folder', $targetId, 'write');
        }
        if ($targetId === $id || $this->isDescendant($targetId, $id)) {
            throw new \InvalidArgumentException('Ein Ordner kann nicht in sich selbst oder einen Unterordner verschoben werden.');
        }

        if ($folder->getParentId() === $targetId) {
            return $folder; // it stands there already: no path changes, no copy goes, the slug stays
        }
        $this->assertDepth($targetId, $this->subtreeHeight($id));
        // X1 (owner 2026-12-11): out of a sealed area only ADMIN / SUPER_USER — the folder's
        // whole subtree would leave the vault with it.
        $this->documents->assertMayLeaveSeal($folder->getDeliveryMode(), $folder->getParentId(), $targetId);

        $moved = clone $folder;
        $moved->setParentId($targetId);
        $moved->setSlug($this->uniqueSlug($moved)); // re-unique among the new siblings
        $this->documents->assertFolderMayChange($moved);

        $this->documents->invalidateMaterializedFolder($id, pathGoesAway: true); // reparent → old descendant media paths, BEFORE the change
        $from = $folder->getParentId();
        $folder->setParentId($targetId);
        $folder->setSlug($moved->getSlug());
        $this->em->persist($folder);
        $this->em->flush();
        ActivityLog::folder(ActivityEvent::FOLDER_MOVED, $id, $targetId, $from);
        // Under a partition whose `default` is an image type now: two pictures of one folder must not share
        // a slug (owner 2026-12-28, §15 Q8 addendum) — the later one gets the next free one, as at upload.
        $this->documents->resolveSlugCollisionsIn($id);

        return $folder;
    }

    /**
     * Set (or clear) a partition's `key` — its stable address for `rootFolder()` /
     * `forModule()` / `?key=` mounts (ADR-021 revision: the key is UI-settable, but ONLY
     * here and only by a SUPER_USER; the `?key=` REQUEST resolution stays find-only, S2).
     * Restricted to human-created partitions: a module-declared (`system`) partition's
     * key is the module's identity and stays code-only. Enforced unique tree-wide;
     * `Folder::DRIVE_KEY` is reserved.
     *
     * The key is also the partition's name in the type configs (`key ?? slug`): with another one every
     * list below would be read from another block, so it is refused like a rename that does the same.
     *
     * @throws \InvalidArgumentException not a partition / reserved / bad charset / duplicate
     * @throws FolderChangeRefused       a folder that holds documents would get another list of types
     * @throws \RuntimeException         module-declared (system) partition
     */
    public function setKey(int $id, ?string $key): Folder
    {
        $this->authz->requireSuperUser();
        $folder = $this->require($id);
        if (!$this->isPartition($folder)) {
            throw new \InvalidArgumentException('Nur Bereiche (oberste Ordner unter dem Drive) können einen Key tragen.');
        }
        if ($folder->isSystem()) {
            throw new \RuntimeException('Der Key eines modul-verwalteten Bereichs ist die Modul-Adresse und kann nicht geändert werden.');
        }
        if ($key === Folder::DRIVE_KEY) {
            throw new \InvalidArgumentException("Der Key '" . Folder::DRIVE_KEY . "' ist für den Drive-Root reserviert.");
        }
        if ($key !== null) {
            foreach ($this->folders->findAll() as $other) {
                if ($other->getId() !== $id && $other->getKey() === $key) {
                    throw new \InvalidArgumentException("Der Key '{$key}' wird bereits verwendet. Er muss eindeutig sein.");
                }
            }
        }

        $rekeyed = clone $folder;
        $rekeyed->setKey($key); // validates the slug charset (S2); throws on garbage
        $this->documents->assertFolderMayChange($rekeyed);

        $folder->setKey($key);
        $this->em->persist($folder);
        $this->em->flush();

        return $folder;
    }

    /**
     * Assign (or clear) a folder's LEGACY image profile — a name without `format` from the block of the
     * folder's PARTITION in the project's DMS `imageProfilesConfig` (project override). Uploads into
     * the subtree resolve it via inheritance at save time ({@see \Z77\Module\Dms\Types\FolderRules});
     * clearing (`null`/`''`) restores inheritance from the parent chain.
     * Gate: effective `manage` (like {@see rename}); the drive root never carries a
     * profile. No re-materialization — profiles do not change URLs or bytes.
     *
     * An image or video type is not assigned here (owner 2026-12-29, DMS-FOLDER-KEY-001): the project's
     * `folderTypesConfig.inc.php` gives them to a folder by its path, the one source for it.
     *
     * @throws \InvalidArgumentException unknown profile for the partition / a type / `admin` / drive root
     */
    public function setProfile(int $id, ?string $profile): Folder
    {
        $this->authz->require('folder', $id, 'manage');
        $folder = $this->require($id);
        if ($folder->getParentId() === null) {
            throw new \InvalidArgumentException('Der Drive-Root kann kein Bildprofil tragen.');
        }

        $profile = $profile !== null ? trim($profile) : null;
        $profile = $profile === '' ? null : $profile;
        if ($profile !== null) {
            $ident  = (string) $this->documents->partitionIdentOf($id);
            $images = ImageProfileRegistry::fromConfig();
            if (($images->get($ident, $profile)?->isImageType() ?? false) || VideoTypeRegistry::fromConfig($images)->has($ident, $profile)) {
                throw new \InvalidArgumentException('Bild- und Videotypen werden in der Konfiguration dem Ordnerpfad zugeordnet, nicht hier.');
            }
            // `admin` is framework-fixed (always generated) and never an assignment.
            if ($profile === ImageProfileRegistry::ADMIN || !$images->has($ident, $profile)) {
                throw new \InvalidArgumentException(
                    "Das Bildprofil '{$profile}' ist für diesen Bereich nicht definiert."
                );
            }
        }

        $folder->setProfile($profile);
        $this->em->persist($folder);
        $this->em->flush();

        return $folder;
    }

    /**
     * Delete a folder (only when empty and not a system folder). Returns the former parent id.
     * Reports the folder alone: {@see blockReason} refuses a folder with live documents, nothing
     * goes with it. What already lies in the trash stays there and was reported when it went.
     */
    public function delete(int $id): ?int
    {
        $this->authz->require('folder', $id, 'manage');
        $folder = $this->require($id);
        $this->requirePartitionGate($folder); // deleting a partition = SUPER_USER (ADR-021/D5)
        if (($reason = $this->blockReason($folder)) !== null) {
            throw new \RuntimeException($reason);
        }
        $parentId = $folder->getParentId();
        $this->documents->invalidateMaterializedFolder($id, pathGoesAway: true); // an empty folder may still own an empty media directory
        $this->em->remove($folder);
        ActivityLog::folder(ActivityEvent::FOLDER_DELETED, $id, $parentId);

        return $parentId;
    }

    /** Delete guard: system folders and non-empty folders (subfolders or live docs) cannot be deleted. */
    public function blockReason(Folder $folder): ?string
    {
        if ($folder->isSystem()) {
            return 'Dies ist ein geschützter System-Ordner und kann nicht gelöscht werden.';
        }
        foreach ($this->folders->findAll() as $f) {
            if ($f->getParentId() === $folder->getId()) {
                return 'Der Ordner ist nicht leer. Bitte zuerst Unterordner und Dokumente verschieben oder löschen.';
            }
        }
        if ($this->documents->listByFolder($folder->getId()) !== []) {
            return 'Der Ordner ist nicht leer. Bitte zuerst Unterordner und Dokumente verschieben oder löschen.';
        }
        return null;
    }

    /**
     * The drive root is always locked (ADR-021 rule 1 — the single mandatory top), and
     * S4: a module-declared partition (`system` child of the root) must never change its
     * slug (top segment of every public URL of the partition) or its position (its `key`
     * is the module's address and only valid on a partition).
     */
    private function assertSystemRootUnlocked(Folder $folder, string $verb): void
    {
        if ($folder->getParentId() === null) {
            throw new \RuntimeException(
                "Der Drive-Root kann nicht {$verb} werden."
            );
        }
        if ($folder->isSystem() && $this->isPartition($folder)) {
            throw new \RuntimeException(
                "Dieser Bereich ist modul-verwaltet und kann nicht {$verb} werden."
            );
        }
    }

    /** Whether the folder is a partition (a direct child of the drive root, ADR-021). */
    private function isPartition(Folder $folder): bool
    {
        $parentId = $folder->getParentId();
        if ($parentId === null) {
            return false; // the drive root itself
        }
        $parent = $this->folders->find($parentId);

        return $parent instanceof Folder && $parent->getParentId() === null;
    }

    /**
     * ADR-021 / D5: the lifecycle of a PARTITION (rename/move/delete) is SUPER_USER-only —
     * a delegated `manage` on the partition lets an area admin work INSIDE it, not
     * reshape the partition set itself. No-op below the partition level.
     */
    private function requirePartitionGate(Folder $folder): void
    {
        if ($this->isPartition($folder)) {
            $this->authz->requireSuperUser();
        }
    }

    private function assertName(string $name): void
    {
        if ($name === '') {
            throw new \InvalidArgumentException('Bitte einen Ordnernamen angeben.');
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            throw new \InvalidArgumentException('Der Ordnername ist zu lang (max. ' . self::NAME_MAX . ' Zeichen).');
        }
    }

    private function require(int $id): Folder
    {
        $folder = $id ? $this->folders->find($id) : null;
        if (!$folder instanceof Folder) {
            throw new NotFoundException('Ordner nicht gefunden');
        }
        return $folder;
    }

    /** URL-safe slug, unique among siblings (same parent, self excluded), `-2`/`-3`… on collision. */
    private function uniqueSlug(Folder $folder, ?string $ownSlug = null): string
    {
        $base = Naming::toSlug($folder->getName());
        if ($base === '') {
            $base = 'ordner';
        }
        $taken = [];
        foreach ($this->folders->findAll() as $sibling) {
            if ($sibling->getId() !== $folder->getId() && $sibling->getParentId() === $folder->getParentId()) {
                $taken[$sibling->getSlug()] = true;
            }
        }
        // A partition's slug is the first segment of the `/media` path: it must not take over a
        // hand-placed directory there. A partition keeping its slug through a rename keeps its own.
        $isPartition = $folder->getParentId() === (int) $this->documents->driveRoot()->getId();
        $slug = $base;
        $n    = 2;
        while (isset($taken[$slug]) || ($isPartition && $slug !== $ownSlug && $this->documents->mediaDirectoryExists($slug))) {
            $slug = $base . '-' . $n++;
        }
        return $slug;
    }

    /**
     * Whether $maybeChild lies inside the subtree of $ancestor (walking parent links). A walk
     * that does not reach the top within {@see Folder::MAX_CHAIN} links (too deep, or a cycle)
     * answers yes — the move is refused rather than risk closing a cycle (DMS-DEPTH-001).
     */
    private function isDescendant(int $maybeChild, int $ancestor): bool
    {
        $parentOf = $this->parentIndex();
        $cur      = $maybeChild;
        $guard    = Folder::MAX_CHAIN;
        while ($cur !== null && $guard-- > 0) {
            if (!array_key_exists($cur, $parentOf)) {
                return false; // dangling — the walk ends outside any subtree
            }
            $parent = $parentOf[$cur];
            if ($parent === $ancestor) {
                return true;
            }
            $cur = $parent;
        }
        return $cur !== null;
    }

    /**
     * DMS-DEPTH-001: a folder placed under `$parentId`, carrying a subtree `$height` levels
     * deep below itself, must keep every chain within {@see Folder::MAX_CHAIN} links (the drive
     * root included). Every parent walk stops there and fails closed beyond, so a deeper tree
     * would read as sealed, inactive and pathless. A parent whose own chain does not reach the
     * top within the limit (or dangles) refuses too.
     *
     * @throws \InvalidArgumentException when the tree would grow too deep
     */
    private function assertDepth(int $parentId, int $height): void
    {
        $parentOf = $this->parentIndex();
        $length   = 0;
        $cur      = $parentId;
        while ($cur !== null) {
            if (!array_key_exists($cur, $parentOf) || ++$length > Folder::MAX_CHAIN) {
                $length = PHP_INT_MAX; // dangling, too deep or a cycle
                break;
            }
            $cur = $parentOf[$cur];
        }
        if ($length === PHP_INT_MAX || $length + 1 + $height > Folder::MAX_CHAIN) {
            throw new \InvalidArgumentException(
                'Die Ordner-Struktur würde zu tief (höchstens ' . (Folder::MAX_CHAIN - 1) . ' Ebenen unter dem Drive).'
            );
        }
    }

    /**
     * How many folder levels lie below `$id` (0 = no subfolder), breadth first over the parent
     * index; stops counting past {@see Folder::MAX_CHAIN} (enough to refuse any move).
     */
    private function subtreeHeight(int $id): int
    {
        $children = [];
        foreach ($this->parentIndex() as $child => $parent) {
            if ($parent !== null) {
                $children[$parent][] = $child;
            }
        }
        $height = 0;
        $level  = [$id];
        $seen   = [$id => true];
        while ($height <= Folder::MAX_CHAIN) {
            $next = [];
            foreach ($level as $node) {
                foreach ($children[$node] ?? [] as $child) {
                    if (!isset($seen[$child])) {
                        $seen[$child] = true;
                        $next[]       = $child;
                    }
                }
            }
            if ($next === []) {
                break;
            }
            $height++;
            $level = $next;
        }
        return $height;
    }

    /** @return array<int, ?int> every folder's parent id, keyed by folder id */
    private function parentIndex(): array
    {
        $parentOf = [];
        foreach ($this->folders->findAll() as $folder) {
            if ($folder->getId() !== null) {
                $parentOf[(int) $folder->getId()] = $folder->getParentId();
            }
        }
        return $parentOf;
    }

    private function treeService(): TreeService
    {
        // One tree, no partitions by scope (ADR-020) — the roots are the partitions.
        return $this->tree ??= new TreeService(fn(Folder $f) => null);
    }
}

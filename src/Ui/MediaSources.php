<?php
namespace Z77\Module\Dms\Ui;

use Z77\Module\Dms\Entities\Document,
    Z77\Module\Dms\Entities\Folder,
    Z77\Module\Dms\Services\Authz,
    Z77\Module\Dms\Services\DocumentService,
    Z77\Module\Dms\Services\UploadService,
    Z77\Module\Dms\Types\FolderTypeList
;

/**
 * The pictures of the whole Drive a folder can take over — what the picker's tab «Aus
 * dem Drive» shows ({@see MediaSlotTrait}, DMS-FOLDER-KEY-001). Presentation: the copy asks every
 * condition again ({@see UploadService::copyFrom()}).
 *
 * A picture is here when it lies in a folder the session may `read` and may be read itself, is live
 * and active, not sealed, and fits the folder's list, if it has one ({@see UploadService::isCopySource()}). What is not here
 * is not counted, named or hinted at: a folder's path is printed only as far up as the session may
 * read, and the folder filter knows no other folder.
 *
 * The order of the tests is the order of their cost: the record first, then what a folder decides
 * (asked once per folder), the document's own right last.
 */
final class MediaSources
{
    /** @var list<Document> newest first */
    private array $documents = [];

    /** @var array<int, Folder> every folder, the unreadable ones too — never handed out */
    private array $folders = [];

    /** @var array<int, bool> */
    private array $readable = [];

    /** @var array<int, bool> document id => not delivered publicly */
    private array $protected = [];

    /**
     * @param list<Folder>        $folders every folder
     * @param FolderTypeList|null $list    of the folder that takes one; null = it has none, every still picture
     */
    public function __construct(array $folders, ?FolderTypeList $list, private DocumentService $docs, private Authz $authz)
    {
        // Siblings in the editor's order, as the Drive's tree.
        usort($folders, static fn (Folder $a, Folder $b): int => [$a->getSortKey(), (int) $a->getId()] <=> [$b->getSortKey(), (int) $b->getId()]);
        foreach ($folders as $folder) {
            $this->folders[(int) $folder->getId()] = $folder;
        }

        $modes  = [];
        $active = [];
        foreach ($docs->listAll() as $doc) {
            $folderId = (int) $doc->getFolderId();
            if (!UploadService::isCopySource($doc, $list) || $docs->passTypeOf($doc) !== null || !$doc->isActive() || !$this->mayRead($folderId)) {
                continue;
            }
            // Both follow from the document's own setting and its folder alone.
            $mode = $modes[$folderId . ':' . $doc->getDeliveryMode()] ??= $docs->effectiveDeliveryMode($doc);
            if ($mode === 'sealed' || !($active[$folderId] ??= $docs->isActiveChain($doc)) || !$authz->allows('document', (int) $doc->getId(), 'read')) {
                continue;
            }
            $this->documents[]                    = $doc;
            $this->protected[(int) $doc->getId()] = $mode !== 'public';
        }
        usort($this->documents, static fn (Document $a, Document $b): int => (int) $b->getId() <=> (int) $a->getId());
    }

    /**
     * @param int|null $folderId only this folder and those below it
     * @param string   $name     a part of the file name
     * @return list<Document>
     */
    public function find(?int $folderId, string $name): array
    {
        $name = mb_strtolower(trim($name));

        return array_values(array_filter($this->documents, fn (Document $doc): bool =>
            ($folderId === null || in_array($folderId, $this->chain((int) $doc->getFolderId()), true))
            && ($name === '' || str_contains(mb_strtolower($doc->getDisplayName()), $name))));
    }

    public function isProtected(Document $doc): bool
    {
        return $this->protected[(int) $doc->getId()] ?? true;
    }

    /** «Archiv › Presse»: the folder's path, upwards as far as the session may read. */
    public function path(int $folderId): string
    {
        return implode(' › ', array_map(fn (int $id): string => $this->folders[$id]->getName(), $this->readableChain($folderId)));
    }

    /**
     * The folder filter: every readable folder that holds an offered picture, itself or below it, in
     * tree order, with the number of them.
     *
     * @return list<array{id: int, parent: int|null, name: string, count: int}>
     */
    public function nodes(): array
    {
        $count = [];
        foreach ($this->documents as $doc) {
            foreach ($this->chain((int) $doc->getFolderId()) as $id) {
                $count[$id] = ($count[$id] ?? 0) + 1;
            }
        }
        $children = [];
        foreach ($this->folders as $id => $folder) {
            if (isset($count[$id]) && $this->mayRead($id)) {
                // The nearest readable folder above: one between them the session may not see is left out.
                $above = array_filter($this->chain($id), fn (int $up): bool => $up !== $id && $this->mayRead($up));
                $children[(int) end($above)][] = $id;
            }
        }

        $nodes = [];
        $walk  = function (int $parent) use (&$walk, &$nodes, $children, $count): void {
            foreach ($children[$parent] ?? [] as $id) {
                $nodes[] = ['id' => $id, 'parent' => $parent === 0 ? null : $parent, 'name' => $this->folders[$id]->getName(), 'count' => $count[$id]];
                $walk($id);
            }
        };
        $walk(0);

        return $nodes;
    }

    private function mayRead(int $folderId): bool
    {
        return $this->readable[$folderId] ??= isset($this->folders[$folderId]) && $this->authz->allows('folder', $folderId, 'read');
    }

    /** @return list<int> from the partition down to the folder, the drive root left out */
    private function chain(int $folderId): array
    {
        $chain = [];
        $guard = Folder::MAX_CHAIN;
        for ($folder = $this->folders[$folderId] ?? null; $folder !== null && $folder->getParentId() !== null && $guard-- > 0; $folder = $this->folders[$folder->getParentId()] ?? null) {
            array_unshift($chain, (int) $folder->getId());
        }

        return $chain;
    }

    /** @return list<int> the end of the chain up to the first folder the session may not read */
    private function readableChain(int $folderId): array
    {
        $visible = [];
        foreach (array_reverse($this->chain($folderId)) as $id) {
            if (!$this->mayRead($id)) {
                break;
            }
            array_unshift($visible, $id);
        }

        return $visible;
    }
}

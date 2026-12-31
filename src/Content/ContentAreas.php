<?php

namespace Z77\Module\Dms\Content;

use Z77\Core\Config\AuthRole;
use Z77\Core\DI;
use Z77\Module\Dms\Entities\Document;
use Z77\Module\Dms\Entities\Folder;
use Z77\Module\Dms\Images\ImageProfile;
use Z77\Module\Dms\Images\ImageProfileRegistry;
use Z77\Module\Dms\Passes\PassTypeRegistry;
use Z77\Module\Dms\Services\Authz;
use Z77\Module\Dms\Services\DocumentService;
use Z77\Module\Dms\Services\ModuleDrive;
use Z77\Module\Dms\Services\ModuleGrants;
use Z77\Module\Dms\Videos\VideoType;
use Z77\Module\Dms\Videos\VideoTypeRegistry;
use Z77\Shared\Content\Blueprint;
use Z77\Shared\Content\ContentExtensions;
use Z77\Shared\Entities\Content;

/**
 * The folder of a content area (CONTENT-AREA-FOLDER-001, content-area-folder-bauplan §2, §3 f). The
 * ONE place that knows the rule:
 *
 *   - an area is one slot of one blueprint; its folder is `<content partition>/<page slug>/<slot key>`;
 *   - a content document WITHOUT a blueprint has one folder for all its blocks: `<content partition>/<slug>`
 *     (`$slot` null).
 *
 * The partition is the module key {@see ContentDocuments::MODULE_KEY}, remapped only through
 * `dmsConfig['moduleFolders']`. The folders are found by SLUG, never by name. Language, variant, block
 * type and field play no part.
 *
 * A name that is no folder slug is refused, never transformed: a transformation would be a second naming
 * rule beside the one of the type config. Every method that takes an area throws {@see AreaRefused} for
 * one that is not declared.
 */
final class ContentAreas
{
    /** The Drive's name of the partition when it is created here. */
    private const PARTITION_NAME = 'Inhalte';

    /** Who may do what in a partition created here (owner 2026-11-11). Role ACEs match by exact name: each role on its own. */
    private const PARTITION_GRANTS = [AuthRole::EDITOR => 'write', AuthRole::ADMIN => 'manage'];

    /** What a folder slug may be (`folderTypesConfig` speaks the same charset), with a length a path can carry. */
    private const FOLDER_NAME = '/^[a-z0-9][a-z0-9-]{0,63}\z/';

    private ?ContentExtensions $extensions = null;

    private function __construct(private DocumentService $documents)
    {
    }

    public static function create(): self
    {
        return new self(DocumentService::create());
    }

    /**
     * The folder of an area; the partition, the page's folder and the area's are created when missing.
     * The trusted system path, for a script or an importer: it asks for no person's right. A person's
     * upload goes through {@see open()}.
     *
     * @throws AreaRefused
     */
    public function folder(string $slug, ?string $slot = null): Folder
    {
        $path = $this->path($slug, $slot);

        return $this->partition()->folderAt(...$path);
    }

    /**
     * Find-only: null while nobody has stored anything there. What a save and a render ask.
     *
     * @throws AreaRefused
     */
    public function find(string $slug, ?string $slot = null): ?Folder
    {
        $path = $this->path($slug, $slot);

        return $this->documents->findModule(ContentDocuments::MODULE_KEY)?->findAt(...$path);
    }

    /**
     * The folder of an area for the person who puts something into it: an existing one is handed out as it
     * is — whether he may read it stays the caller's question — a missing one is made only for a person who
     * may `write` in the content partition. Null = there is none and he may make none; nothing is made then,
     * the partition neither. It may write: MUST NOT be called on a GET, which asks {@see look()}.
     *
     * @throws AreaRefused
     */
    public function open(string $slug, ?string $slot = null): ?Folder
    {
        $place = $this->look($slug, $slot);

        return $place->folder ?? ($place->mayMake ? $this->folder($slug, $slot) : null);
    }

    /**
     * Where an area stands or will stand, and what the person may do there. Makes nothing.
     *
     * @throws AreaRefused
     */
    public function look(string $slug, ?string $slot = null): AreaPlace
    {
        $path      = $this->path($slug, $slot);
        $drive     = $this->documents->findModule(ContentDocuments::MODULE_KEY);
        $partition = $this->documents->moduleTargetKey(ContentDocuments::MODULE_KEY);
        if ($drive === null) {
            // As {@see partition()} will set it up.
            return new AreaPlace(null, null, $partition, $path, [self::PARTITION_NAME, ...$path], 'public', $this->newPartitionAllows('read'), $this->newPartitionAllows('write'));
        }
        $nearest = $drive->root();
        $missing = $path;
        while ($missing !== [] && ($next = $drive->findAt(...array_slice($path, 0, count($path) - count($missing) + 1))) !== null) {
            $nearest = $next;
            array_shift($missing);
        }
        $authz = Authz::create();

        return new AreaPlace(
            $missing === [] ? $nearest : null,
            $nearest,
            $partition,
            $path,
            $missing,
            $this->documents->effectiveFolderDeliveryMode($nearest),
            $authz->allows('folder', (int) $nearest->getId(), 'read'),
            $authz->allows('folder', (int) $drive->root()->getId(), 'write'),
        );
    }

    /**
     * Whether the person would have the right in a partition that {@see partition()} creates: by the grants
     * it sets, by the ones a module declares for it, or by a right on the drive above it.
     */
    private function newPartitionAllows(string $level): bool
    {
        $ladder = ['read' => 1, 'write' => 2, 'manage' => 3];
        $authz  = Authz::create();
        $drive  = DI::getUnifiedEntityManager()->getRepository(Folder::class)->findDriveRoot();
        if ($authz->allows('folder', (int) $drive?->getId(), $level)) {
            return true;
        }
        foreach ([self::PARTITION_GRANTS, ModuleGrants::declared()[ContentDocuments::MODULE_KEY] ?? []] as $grants) {
            foreach ($grants as $role => $right) {
                if ($ladder[$right] >= $ladder[$level] && in_array($role, $authz->current()->roles, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Take a stored document over into the folder of an area AS IT IS — for the script with which a project
     * takes over an existing site (owner 2026-12-30: «bilder bleiben wie sie sind, es hat ja nur mit dem
     * pfad zu tun»). The document is moved, nothing is computed: it keeps its profile or type, its variants
     * and its image record, whatever the folder's list says, and carries the mark of kept stock
     * ({@see Document::isKept()}) until a person chooses or adjusts it or replaces its file.
     *
     * Its public address changes with the folder, and with a slug that is taken there (`foto` → `foto-2`);
     * the tokens stay. The trusted system path like {@see folder()}: no person's right is asked, the missing
     * folders are made. Idempotent: a document that lies there already is not written again, and one that a
     * person has chosen since is not marked again.
     *
     * Refused, with nothing written: an area nobody declared; a document that does not exist or lies in the
     * trash; a sealed one (a vault is opened by a person) and one under retention (a record, no website
     * picture); one that lies in the folder of another area (one document serves one area, the second gets a
     * copy); a picture or display video whose type the content partition does not define with the same sizes, or
     * a passed-through file whose type is not defined there for its kind —
     * templates look the type up in the partition the document lies in, the page would change.
     *
     * @throws AreaRefused
     */
    public function adopt(int $documentId, string $slug, ?string $slot = null): Document
    {
        $path = $this->path($slug, $slot);
        $doc  = $this->documents->get($documentId);
        if ($doc === null) {
            throw new AreaRefused("Das Dokument Nr. {$documentId} gibt es nicht (oder es liegt im Papierkorb).");
        }
        $what = "Das Dokument Nr. {$documentId} «{$doc->getDisplayName()}»";
        if ($doc->getFolderId() !== $this->find($slug, $slot)?->getId()) {
            if ($this->documents->effectiveDeliveryMode($doc) === 'sealed') {
                throw new AreaRefused("{$what} ist versiegelt.");
            }
            if ($doc->isRetained()) {
                throw new AreaRefused("{$what} steht unter Aufbewahrung bis {$doc->getRetentionUntil()}.");
            }
            if (($area = $this->areaOf((int) $doc->getFolderId())) !== null) {
                throw new AreaRefused("{$what} gehört schon zum Bereich «{$area}». Ein zweiter Bereich braucht eine eigene Kopie.");
            }
            if (($missing = $this->missingType($doc)) !== null) {
                throw new AreaRefused("{$what} ist als «{$doc->getProfile()}» " . ($this->documents->passTypeOf($doc) !== null ? 'gespeichert' : 'gerechnet') . ". {$missing}");
            }
        }
        $this->documents->keepIn($doc, (int) $this->partition()->folderAt(...$path)->getId());

        return $doc;
    }

    /** The slug path of the area whose folder this is (partition first), or null: it is no area's. */
    private function areaOf(int $folderId): ?string
    {
        $partition = $this->documents->findModule(ContentDocuments::MODULE_KEY)?->root();
        $folders   = DI::getUnifiedEntityManager()->getRepository(Folder::class);
        $folder    = $folders->find($folderId);
        if ($partition === null || !$folder instanceof Folder) {
            return null;
        }
        $page = $folder->getParentId() === $partition->getId() ? null : $folders->find((int) $folder->getParentId());
        if ($page !== null && $page->getParentId() !== $partition->getId()) {
            return null;
        }
        $names = $page === null ? [$folder->getSlug()] : [$page->getSlug(), $folder->getSlug()];
        try {
            $this->path($names[0], $names[1] ?? null);
        } catch (AreaRefused) {
            return null;
        }

        return implode('/', [$partition->getSlug(), ...$names]);
    }

    /**
     * What the content partition's config lacks for the document to be shown there as it is shown now, or null.
     * {@see \Z77\Module\Dms\Images\MediaSrcset} and {@see \Z77\Module\Dms\Videos\MediaVideo} read the sizes
     * from the type of that name in the partition the document LIES in.
     */
    private function missingType(Document $doc): ?string
    {
        $name = $doc->getProfile();
        if ($this->documents->passTypeOf($doc) !== null) {
            $to = $this->targetIdent();

            return PassTypeRegistry::fromConfig()->get($to, (string) $name)?->names($doc->getExt()) ? null
                : "passTypesConfig.inc.php braucht diesen Typ mit '{$doc->getExt()}' auch unter '{$to}', sonst zeigt die Seite es nicht.";
        }
        if ($name === null || ($doc->getImage() === [] && !$doc->isDisplayVideo())) {
            return null; // legacy sizes: read from the document alone
        }
        $from  = (string) $this->documents->partitionIdentOf((int) $doc->getFolderId());
        $to    = $this->targetIdent();
        $types = $doc->isDisplayVideo() ? VideoTypeRegistry::fromConfig() : ImageProfileRegistry::fromConfig();
        $sizes = static function (string $ident) use ($types, $name): mixed {
            $type = $types->get($ident, $name);

            return match (true) {
                $type instanceof VideoType                              => [$type->fit, $type->sizes],
                $type instanceof ImageProfile && $type->isImageType() => array_fill_keys($type->variantNames(), true),
                default                                                 => null,
            };
        };

        return $sizes($from) == $sizes($to) ? null
            : ($doc->isDisplayVideo() ? 'videoTypesConfig' : 'imageProfilesConfig')
                . ".inc.php braucht diesen Typ mit denselben Grössen auch unter '{$to}', sonst zeigt die Seite es anders.";
    }

    /** The name the type configs know the content partition by, also before it exists. */
    private function targetIdent(): string
    {
        return $this->documents->findModule(ContentDocuments::MODULE_KEY)?->root()->getKey() ?? $this->documents->moduleTargetKey(ContentDocuments::MODULE_KEY);
    }

    /**
     * Why a folder keeps its name and its place: it is the folder of a declared page (`<slug>`) or of an
     * area of it (`<slug>/<slot key>`); else null. The German line the rename or move dialog shows.
     */
    public function claims(Folder $folder): ?string
    {
        $partition = $this->documents->findModule(ContentDocuments::MODULE_KEY)?->root()->getId();
        if ($partition === null || $folder->getParentId() === null) {
            return null;
        }
        if ($folder->getParentId() === $partition) {
            return $this->extensions()->blueprint($folder->getSlug()) === null ? null
                : "Dieser Ordner gehört zur Seite «{$folder->getSlug()}». Sein Name und sein Platz sind fest.";
        }
        $page = DI::getUnifiedEntityManager()->getRepository(Folder::class)->find($folder->getParentId());
        if (!$page instanceof Folder || $page->getParentId() !== $partition) {
            return null;
        }
        $slot = $this->extensions()->blueprint($page->getSlug())?->slot($folder->getSlug());

        return $slot === null ? null
            : "Dieser Ordner gehört zum Bereich «{$slot['label']}» der Seite «{$page->getSlug()}». Sein Name und sein Platz sind fest.";
    }

    /**
     * The content partition, created when missing. One this call CREATES is made public and gets
     * {@see PARTITION_GRANTS}. An existing or remapped one stays as people have set it.
     */
    public function partition(): ModuleDrive
    {
        $drive = $this->documents->forModule(ContentDocuments::MODULE_KEY, self::PARTITION_NAME);
        if ($drive->created()) {
            $drive->ensurePublic();
            foreach (self::PARTITION_GRANTS as $role => $right) {
                $drive->grantRole($role, $right);
            }
        }

        return $drive;
    }

    /** Whether a page slug or a slot key can name a folder. */
    public static function isFolderName(string $name): bool
    {
        return preg_match(self::FOLDER_NAME, $name) === 1;
    }

    /**
     * The checked slug path of an area below the content partition.
     *
     * @return list<string>
     * @throws AreaRefused
     */
    private function path(string $slug, ?string $slot): array
    {
        if (!self::isFolderName($slug)) {
            throw new AreaRefused('Der Seitenname ' . self::quote($slug) . ' kann kein Ordner sein (erlaubt: a–z, 0–9 und -).');
        }
        $blueprint = $this->extensions()->blueprint($slug);
        if ($blueprint === null) {
            if ($slot !== null) {
                throw new AreaRefused('Die Seite ' . self::quote($slug) . ' hat keine festen Bereiche.');
            }
            if (DI::getUnifiedEntityManager()->getRepository(Content::class)->findBy(['slug' => $slug]) === []) {
                throw new AreaRefused('Den Inhalt ' . self::quote($slug) . ' gibt es nicht.');
            }

            return [$slug];
        }

        return [$slug, $this->slot($blueprint, $slot)];
    }

    /** @throws AreaRefused */
    private function slot(Blueprint $blueprint, ?string $slot): string
    {
        if ($slot === null) {
            throw new AreaRefused('Die Seite ' . self::quote($blueprint->slug()) . ' hat feste Bereiche; es fehlt, welcher gemeint ist.');
        }
        if (!self::isFolderName($slot)) {
            throw new AreaRefused('Der Bereich ' . self::quote($slot) . ' der Seite ' . self::quote($blueprint->slug()) . ' kann kein Ordner sein (erlaubt: a–z, 0–9 und -).');
        }
        if ($blueprint->slot($slot) === null) {
            throw new AreaRefused('Die Seite ' . self::quote($blueprint->slug()) . ' hat keinen Bereich ' . self::quote($slot) . '.');
        }

        return $slot;
    }

    private function extensions(): ContentExtensions
    {
        return $this->extensions ??= ContentExtensions::assemble();
    }

    /** A name for a message; it may come from a request, so only a short printable part of it. */
    private static function quote(string $name): string
    {
        return '«' . preg_replace('/[^\x20-\x7E]/', '?', substr($name, 0, 64)) . '»';
    }
}

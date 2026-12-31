<?php

namespace Z77\Module\Dms\Passes;

use Z77\Module\Dms\Images\ImageProfile;
use Z77\Module\Dms\Images\UploadTypes;
use Z77\Shared\Upload\UploadPolicy;

/**
 * A pass-through type (DMS-PASS-TYPE-001, content-area-folder-bauplan §11): a set of file kinds and a
 * size limit. A file of it is stored and delivered as it is, nothing is ever computed for it. Immutable
 * value object assembled from the project's `passTypesConfig.inc.php` ({@see PassTypeRegistry}).
 *
 * The kinds are a closed set of the framework, each one a kind that every installation accepts anyway
 * and that is delivered inert: a pass-through type narrows, it never widens the upload rules
 * ({@see UploadTypes}). A project cannot add to the set.
 */
final class PassType
{
    /** The closed set: extension => the MIME the content must have, which is also the stored one. */
    public const KINDS = [
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'jpg'  => 'image/jpeg',
        'png'  => 'image/png',
        'mp4'  => 'video/mp4',
        'json' => 'application/json', // a Lottie animation and no other JSON ({@see LottieDocument})
    ];

    /** The still pictures an image type computes: never named beside one ({@see \Z77\Module\Dms\Types\FolderTypeRegistry}). */
    public const STILL = ['jpg', 'png'];

    private const KEYS = ['ext', 'label', 'maxBytes'];

    /** @param list<string> $kinds keys of {@see KINDS}, in the order of the config */
    private function __construct(
        public readonly string $name,
        public readonly array $kinds,
        public readonly ?int $maxBytes = null,
        private readonly ?string $label = null,
    ) {
    }

    /**
     * Build a type from its config block, e.g.
     * `fromConfig('animation', ['label' => 'Animation', 'ext' => ['gif', 'webp'], 'maxBytes' => 3145728])`.
     * Everything else throws with the name of its key.
     */
    public static function fromConfig(string $name, array $cfg): self
    {
        $where = "PassType '{$name}'";
        // One plain word: it stands in the document's record.
        if (preg_match('/^[a-z0-9_-]+$/iD', $name) !== 1) {
            throw new \InvalidArgumentException("{$where}: a type name takes letters, digits, '_' and '-' only.");
        }
        foreach (array_keys($cfg) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                throw new \InvalidArgumentException("{$where}: unknown key '{$key}' — a pass-through type has 'ext', 'label' and 'maxBytes'; sizes belong to an image or a video type.");
            }
        }

        $ext = $cfg['ext'] ?? null;
        if (!is_array($ext) || !array_is_list($ext) || $ext === []) {
            throw new \InvalidArgumentException("{$where}: 'ext' must be a list with at least one extension.");
        }
        $kinds = [];
        foreach ($ext as $one) {
            if (!is_string($one)) {
                throw new \InvalidArgumentException("{$where}: 'ext' names an extension by a string, got " . get_debug_type($one) . '.');
            }
            $kind = self::kindOf($one) ?? throw new \InvalidArgumentException("{$where}: 'ext' cannot name '{$one}'" . self::whyNot($one) . ' — possible are ' . implode(', ', array_keys(self::KINDS)) . '.');
            if (in_array($kind, $kinds, true)) {
                throw new \InvalidArgumentException("{$where}: 'ext' names '{$kind}' twice.");
            }
            $kinds[] = $kind;
        }

        $label = $cfg['label'] ?? null;
        if ($label !== null && (!is_string($label) || trim($label) === '')) {
            throw new \InvalidArgumentException("{$where}: 'label' must be a text that is not empty.");
        }
        $maxBytes = $cfg['maxBytes'] ?? null;
        if ($maxBytes !== null && (!is_int($maxBytes) || $maxBytes < 1)) {
            throw new \InvalidArgumentException("{$where}: 'maxBytes' must be a positive integer, the bytes of the largest file.");
        }

        return new self($name, $kinds, $maxBytes, $label);
    }

    /** The kind of the closed set an extension stands for (`jpeg` is `jpg`), or null. */
    public static function kindOf(string $ext): ?string
    {
        $ext = strtolower($ext);
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;

        return isset(self::KINDS[$ext]) ? $ext : null;
    }

    /** Whether a sniffed MIME fits the kind of an extension: a JSON reads as plain text too, its content decides. */
    public static function fitsMime(string $ext, string $mime): bool
    {
        $kind = self::kindOf($ext);

        return $kind !== null && ($mime === self::KINDS[$kind] || ($kind === 'json' && $mime === 'text/plain'));
    }

    /** Whether the type names the kind of a file with this extension; its content is judged by {@see PassContent}. */
    public function names(string $ext): bool
    {
        return in_array(self::kindOf($ext), $this->kinds, true);
    }

    /** What a person reads: the config's `label`, else the name as words. */
    public function label(): string
    {
        return $this->label ?? ImageProfile::labelOf($this->name);
    }

    /** «GIF, WEBP». */
    public function kindsLabel(): string
    {
        return strtoupper(implode(', ', $this->kinds));
    }

    /** «Animation · GIF, WEBP · bis 3 MB». */
    public function line(): string
    {
        return $this->label() . ' · ' . $this->kindsLabel() . ($this->maxBytes === null ? '' : ' · bis ' . UploadPolicy::formatBytes($this->maxBytes));
    }

    private static function whyNot(string $ext): string
    {
        return match (true) {
            UploadTypes::isExecutable($ext)                      => ' (a web server may run it)',
            in_array(strtolower($ext), UploadTypes::PAGE, true) => ' (a browser runs it as a page or script)',
            default                                              => '',
        };
    }
}

<?php

namespace Z77\Module\Dms\Passes;

/**
 * A Lottie animation (JSON) that carries neither script nor an address (DMS-PASS-TYPE-001,
 * content-area-folder-bauplan §11.5, §11.15). The file is drawn by a player script of the PROJECT; the
 * framework ships none. So the file is judged here, before it is stored, by what the common players do
 * with it — the whole tree, since `slots`, precompositions and layers can hold the same members:
 *
 *  - `x` as a string (or a list with one): an expression, run as JavaScript by the full player;
 *  - `fPath` of a font, `u` of an asset, `p` as a string that is no embedded picture, `segments`, an asset
 *    of the type «data source»: files the player loads. Anything but null and '' is refused there, whatever
 *    its JSON type: a player joins `true`, a number or a list to an address as well;
 *  - `tg`: the HTML element the HTML renderer creates for a layer;
 *  - any other string that is an address, a CSS `url(…)` or markup. Only the words of a text layer and the
 *    `meta` block may name an address.
 *
 * Sources: the specification (lottie.github.io/lottie-spec/latest: composition, assets, properties, slots),
 * the format as exporters write it (lottiefiles.github.io/lottie-docs: assets, text, layers, expressions),
 * the player's source (github.com/airbnb/lottie-web, player/js: ExpressionManager, FontManager,
 * imagePreloader, AnimationItem, HBaseElement), read 2026-12-31. A known carrier is refused, not removed:
 * the bytes are stored as they came. No player is vouched for.
 */
final class LottieDocument
{
    /** Fixed, asked by {@see PassContent} before the file is read: decoding needs a multiple of it in memory. */
    public const MAX_BYTES = 2 * 1024 * 1024;

    private const MAX_DEPTH = 64;
    private const MAX_SIDE  = 16384;
    private const NO_LOTTIE = 'Das ist keine Lottie-Animation.';
    private const ADDRESS   = 'Die Animation lädt Dateien von einer Adresse. Bilder müssen in der Datei selbst stehen (PNG, JPG, WebP), Schriften als Formen.';
    private const MARKUP    = 'Die Animation enthält HTML.';

    private function __construct(public readonly int $width, public readonly int $height)
    {
    }

    /** @throws \RuntimeException why it is not taken, as the person reads it */
    public static function read(string $path): self
    {
        try {
            $root = json_decode((string) file_get_contents($path), false, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException($e->getCode() === JSON_ERROR_DEPTH ? 'Die Animation ist zu tief verschachtelt.' : self::NO_LOTTIE);
        }
        if (!$root instanceof \stdClass || !self::isLottie($root)) {
            throw new \RuntimeException(self::NO_LOTTIE);
        }
        self::assertInert($root);

        return new self((int) $root->w, (int) $root->h);
    }

    /** `v` stands in what exporters write, not in the specification: judged only when it is there. */
    private static function isLottie(\stdClass $root): bool
    {
        foreach (['w', 'h'] as $side) {
            $value = $root->{$side} ?? null;
            if ((!is_int($value) && !is_float($value)) || $value != (int) $value || $value < 1 || $value > self::MAX_SIDE) {
                return false;
            }
        }
        foreach (['fr', 'ip', 'op'] as $time) {
            if (!is_int($root->{$time} ?? null) && !is_float($root->{$time} ?? null)) {
                return false;
            }
        }
        if (!is_array($root->layers ?? null) || !is_array($root->assets ?? []) || (isset($root->v) && !is_string($root->v))) {
            return false;
        }
        foreach ($root->layers as $layer) {
            if (!$layer instanceof \stdClass || !is_int($layer->ty ?? null)) {
                return false;
            }
        }

        return true;
    }

    private static function assertInert(\stdClass $root): void
    {
        if (($root->segments ?? null) !== null && $root->segments !== []) {
            throw new \RuntimeException(self::ADDRESS);
        }
        foreach ($root->assets ?? [] as $asset) {
            // A data source is a further JSON; `p` is no number here, as it is in a shape.
            if ($asset instanceof \stdClass && (($asset->t ?? null) == 3 || (isset($asset->p) && !is_string($asset->p)))) {
                throw new \RuntimeException(self::ADDRESS);
            }
        }
        foreach (get_object_vars($root) as $name => $value) {
            self::walk($value, (string) $name, $root, $name === 'meta');
        }
    }

    /** @param bool $words inside `meta`: read by people, by no player */
    private static function walk(mixed $value, string $name, ?\stdClass $holder, bool $words): void
    {
        if ($name === 'x' && self::holdsString($value)) {
            throw new \RuntimeException('Die Animation enthält Skript (Expressions).');
        }
        if ((($name === 'fPath' || $name === 'u') && $value !== null && $value !== '') || ($name === 'p' && is_array($value) && self::holdsString($value))) {
            throw new \RuntimeException(self::ADDRESS);
        }
        if ($name === 'tg' && $value !== null && $value !== '') {
            throw new \RuntimeException(self::MARKUP);
        }
        if (is_string($value)) {
            self::assertPlain($value, $name, $holder, $words);
        } elseif (is_array($value)) {
            foreach ($value as $one) {
                self::walk($one, '', null, $words);
            }
        } elseif ($value instanceof \stdClass) {
            foreach (get_object_vars($value) as $member => $one) {
                self::walk($one, (string) $member, $value, $words);
            }
        }
    }

    private static function assertPlain(string $value, string $name, ?\stdClass $holder, bool $words): void
    {
        if ($name === 'p' && $value !== '') {
            if (!self::isEmbeddedPicture($value) || ($holder->e ?? null) != 1) {
                throw new \RuntimeException(self::ADDRESS);
            }

            return;
        }
        if (preg_match('#<[a-z!/?]#i', $value) === 1) {
            throw new \RuntimeException(self::MARKUP);
        }
        // A browser drops control characters and blanks around and inside a scheme.
        $bare = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $value);
        if (stripos($bare, 'url(') !== false
            || (!$words && $name !== 't' && preg_match('#^(?:(?:javascript|vbscript|data|https?|ftp|file|blob|wss?):|[a-z][a-z0-9+.-]*://|[/\\\\]{2})#i', $bare) === 1)) {
            throw new \RuntimeException(self::ADDRESS);
        }
    }

    private static function isEmbeddedPicture(string $value): bool
    {
        if (preg_match('#^data:image/(?:png|jpeg|webp);base64,#', $value, $head) !== 1) {
            return false;
        }
        $data = rtrim(substr($value, strlen($head[0])), '=');

        return $data !== '' && strspn($data, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/') === strlen($data);
    }

    private static function holdsString(mixed $value): bool
    {
        return is_string($value) ? $value !== '' : (is_array($value) && array_filter($value, self::holdsString(...)) !== []);
    }
}

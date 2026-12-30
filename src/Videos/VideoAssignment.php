<?php

namespace Z77\Module\Dms\Videos;

/**
 * What the window «Video zuordnen» shows at one moment (DMS-VIDEO-TYPE-001, folder-key-bauplan
 * stage 3c): which file fills which size of the type, computed from the state of
 * {@see \Z77\Module\Dms\Services\VideoTypeService} and what the person chose so far. Pure and without
 * a right of its own: it proposes and describes, «Übernehmen» judges everything again.
 */
final class VideoAssignment
{
    /**
     * @param array<string, array<string, mixed>> $files    `files` of the state
     * @param array<string, string>               $assigned size => key of its file, each file once
     * @param string|null                         $leading  the size of the stored original
     * @param bool                                $keep     no stored file may be removed
     */
    private function __construct(
        public readonly VideoType $type,
        private readonly array $files,
        public readonly array $assigned,
        private readonly ?string $leading,
        private readonly bool $keep,
    ) {
    }

    /**
     * The person's choice wins where it is possible; a file of `$fresh` that has no place yet takes a
     * free size, else the size its dimensions speak for, unless another fresh file holds that. So a
     * new file replaces a stored one, which stays on offer.
     *
     * @param array<string, mixed>        $state  {@see \Z77\Module\Dms\Services\VideoTypeService::state()} / `stateOf()`
     * @param array<string, string>|null  $chosen size => key as the window stands, the size changed last first (a file
     *                                            named twice stays there); null = the state's proposal
     * @param list<string>                $fresh  keys of the uploads that came since
     */
    public static function of(array $state, ?array $chosen = null, array $fresh = []): self
    {
        /** @var VideoType $type */
        $type     = $state['type'];
        $files    = $state['files'];
        $assigned = $chosen === null ? $state['assigned'] : [];
        foreach ($chosen ?? [] as $size => $key) {
            if (isset($files[$key], $type->sizes[$size]) && $files[$key]['fits'][$size] === null && !in_array($key, $assigned, true)) {
                $assigned[$size] = $key;
            }
        }

        $fresh = array_values(array_filter($fresh, static fn (string $key): bool => isset($files[$key])));
        usort($fresh, static fn (string $a, string $b): int => $files[$b]['w'] * $files[$b]['h'] <=> $files[$a]['w'] * $files[$a]['h']);
        foreach ($fresh as $key) {
            if (in_array($key, $assigned, true)) {
                continue;
            }
            $size = $type->sizeFor($files[$key]['w'], $files[$key]['h'], $assigned) ?? $files[$key]['proposed'];
            if ($size !== null && !in_array($assigned[$size] ?? '', $fresh, true)) {
                $assigned[$size] = $key;
            }
        }

        return new self($type, $files, $assigned, $state['leading'] ?? null, $state['keep'] ?? false);
    }

    /**
     * One row per size, in the order of the config.
     *
     * @return list<array{size: VideoSize, key: ?string, file: ?array<string, mixed>, passes: bool, options: array<string, string>,
     *               required: bool, missing: ?string}> `options` = key => label of the files that
     *         fit; `missing` = the sentence of an empty size, which says only that: how the page
     *         shows such a video is the frontend's CSS, unknown here (owner 2026-12-29)
     */
    public function rows(): array
    {
        $rows = [];
        foreach ($this->type->sizes as $name => $size) {
            $key     = $this->assigned[$name] ?? null;
            $options = [];
            foreach ($this->files as $id => $file) {
                if ($file['fits'][$name] === null) {
                    $options[(string) $id] = $file['name'] . ($file['stored'] ? ' (gespeichert)' : '');
                }
            }
            $file   = $key !== null ? $this->files[$key] : null;
            $rows[] = [
                'size'     => $size,
                'key'      => $key,
                'file'     => $file,
                // A stored file keeps its size also when the config asks for more by now.
                'passes'   => $file !== null && $size->judgeDimensions($file['w'], $file['h']) === null,
                'options'  => $options,
                // The stored original may be replaced, never removed; with `keep` no stored file goes.
                'required' => $key !== null && ($name === $this->leading || ($this->keep && $file['stored'])),
                'missing'  => $key === null ? "Grösse {$size->label()} fehlt." : null,
            ];
        }

        return $rows;
    }

    /**
     * The uploads that fit no size of the type, with the reason of the size nearest to them: of their own
     * orientation, among those the smallest.
     *
     * @return list<array{name: string, reason: string}>
     */
    public function misfits(): array
    {
        $rows = [];
        foreach ($this->files as $file) {
            if ($file['stored'] || in_array(null, $file['fits'], true)) {
                continue;
            }
            $sizes = $this->type->sizes;
            uasort($sizes, static function (VideoSize $a, VideoSize $b) use ($file): int {
                $rank = static fn (VideoSize $size): array => [
                    abs(($file['w'] <=> $file['h']) - ($size->width <=> $size->height)),
                    $size->width * $size->height,
                ];

                return $rank($a) <=> $rank($b);
            });
            $rows[] = ['name' => $file['name'], 'reason' => (string) $file['fits'][array_key_first($sizes)]];
        }

        return $rows;
    }
}

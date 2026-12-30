<?php
namespace Z77\Module\Dms\Ui;

use Z77\Core\Http\Response\FetchResponse,
    Z77\Module\Dms\Entities\Document,
    Z77\Module\Dms\Services\VideoTypeService
;

/**
 * Where the window «Video zuordnen» works ({@see VideoAssignTrait}): the Drive, or the media picker of one
 * folder ({@see MediaVideoTrait}). The window itself is the same; its addresses — and with them the gate in
 * front of every request — and what follows «Übernehmen» are the host's.
 */
final class VideoMount
{
    /**
     * @param array{window: string, upload: string, frame: string, apply: string, discard: string} $urls
     *        `window` always has a query, the script appends to it
     * @param array<string, mixed> $transport the `dms-chunk` config of the window's own upload zone
     * @param \Closure(Document): FetchResponse $behind what happens behind the window, which closes itself on the answer
     * @param VideoTypeService $videos the service that judges the right on a stored video: the picker's knows its folder
     * @param string|null $region the fetch region the Drive's requests name; the picker derives its own
     */
    public function __construct(
        public readonly array $urls,
        public readonly array $transport,
        public readonly \Closure $behind,
        public readonly VideoTypeService $videos,
        public readonly ?string $region = null,
    ) {
    }
}

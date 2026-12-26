<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Images\Metadata;

/**
 * @internal Buffered writer onto the target handle, for the container strippers. Counts what it was
 *           given ({@see position()}) and can overwrite a size field once the size is known
 *           ({@see patch()}, the RIFF size of a WebP). A failing write throws \RuntimeException.
 */
final class ByteSink
{
    private const FLUSH_AT = 65536;

    private string $pending = '';
    private int $position = 0;

    /** @param resource $handle a seekable file opened for writing */
    public function __construct(private readonly mixed $handle)
    {
    }

    public function write(string $bytes): void
    {
        $this->pending  .= $bytes;
        $this->position += strlen($bytes);
        if (strlen($this->pending) >= self::FLUSH_AT) {
            $this->flush();
        }
    }

    /** The number of bytes written so far = the offset of the next byte in the target. */
    public function position(): int
    {
        return $this->position;
    }

    /** Overwrites bytes already written at $at (a size field); the position stays at the end. */
    public function patch(int $at, string $bytes): void
    {
        if ($at < 0 || $at + strlen($bytes) > $this->position) {
            throw new \LogicException('ByteSink: a patch outside what was written.');
        }
        $this->flush();
        if (fseek($this->handle, $at) !== 0) {
            throw new \RuntimeException('ImageMetadataStripper: seeking in the target failed.');
        }
        $this->put($bytes);
        if (fseek($this->handle, 0, SEEK_END) !== 0) {
            throw new \RuntimeException('ImageMetadataStripper: seeking in the target failed.');
        }
    }

    public function flush(): void
    {
        if ($this->pending !== '') {
            $this->put($this->pending);
            $this->pending = '';
        }
    }

    private function put(string $bytes): void
    {
        $total = strlen($bytes);
        $done  = 0;
        while ($done < $total) {
            $written = fwrite($this->handle, $done === 0 ? $bytes : substr($bytes, $done));
            if ($written === false || $written === 0) {
                throw new \RuntimeException('ImageMetadataStripper: writing the target failed.');
            }
            $done += $written;
        }
    }
}

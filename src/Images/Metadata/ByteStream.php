<?php

declare(strict_types=1);

namespace Z77\Module\Dms\Images\Metadata;

/**
 * @internal Buffered forward reader over a file handle, for the container strippers.
 *
 * Every read is exact: a stream that ends before the bytes a structure announced throws
 * {@see MalformedImage} — a truncated file is never reported as cleaned. A read error of the handle
 * looks like the end of the stream and so ends the same way (fail closed). Large runs of image data
 * are passed through in pieces ({@see pass()}, {@see passEntropyData()}); only headers and small
 * segments are held in memory.
 */
final class ByteStream
{
    private const CHUNK = 65536;

    private string $buffer = '';
    private int $offset = 0;
    private bool $ended = false;

    /** @param resource $handle opened for reading */
    public function __construct(private readonly mixed $handle)
    {
    }

    /** Exactly $length bytes — for headers and segments (a JPEG segment is at most 64 KB). */
    public function read(int $length): string
    {
        if ($length < 0) {
            throw new MalformedImage('A negative length.');
        }
        if ($length === 0) {
            return '';
        }
        if (!$this->fill($length)) {
            throw new MalformedImage('The file ends inside a structure.');
        }
        $bytes = substr($this->buffer, $this->offset, $length);
        $this->offset += $length;

        return $bytes;
    }

    public function byte(): int
    {
        return ord($this->read(1));
    }

    public function u16be(): int
    {
        return unpack('n', $this->read(2))[1];
    }

    public function u32be(): int
    {
        return unpack('N', $this->read(4))[1];
    }

    public function u32le(): int
    {
        return unpack('V', $this->read(4))[1];
    }

    /**
     * Passes exactly $length bytes on to $sink — or drops them when $sink is null — without holding
     * them all in memory; $hash, when given, is fed the same bytes (a PNG chunk's CRC).
     */
    public function pass(int $length, ?ByteSink $sink, ?\HashContext $hash = null): void
    {
        if ($length < 0) {
            throw new MalformedImage('A negative length.');
        }
        while ($length > 0) {
            if (!$this->fill(1)) {
                throw new MalformedImage('The file ends inside a structure.');
            }
            $take  = min($length, strlen($this->buffer) - $this->offset);
            $piece = substr($this->buffer, $this->offset, $take);
            $this->offset += $take;
            $length       -= $take;
            $sink?->write($piece);
            if ($hash !== null) {
                hash_update($hash, $piece);
            }
        }
    }

    /** Passes everything up to the end of the stream on to $sink (a container without a metadata model). */
    public function passRest(ByteSink $sink): void
    {
        while ($this->fill(1)) {
            $sink->write(substr($this->buffer, $this->offset));
            $this->offset = strlen($this->buffer);
        }
    }

    /**
     * JPEG entropy-coded data after an SOS header: passes the bytes on to $sink up to the next
     * marker and returns that marker's code (its 0xFF and code are consumed, not written).
     *
     * Inside the data a stuffed 0xFF00 and the restart markers RST0–RST7 are data and pass; a 0xFF
     * followed by another 0xFF is a fill byte and is dropped. The stream ending before a marker is
     * malformed (a JPEG without its end).
     */
    public function passEntropyData(ByteSink $sink): int
    {
        while (true) {
            if (!$this->fill(1)) {
                throw new MalformedImage('Scan data without an end marker.');
            }
            $ff = strpos($this->buffer, "\xFF", $this->offset);
            if ($ff === false) {
                $sink->write(substr($this->buffer, $this->offset));
                $this->offset = strlen($this->buffer);
                continue;
            }
            if ($ff > $this->offset) {
                $sink->write(substr($this->buffer, $this->offset, $ff - $this->offset));
                $this->offset = $ff;
            }
            // The byte after the 0xFF decides; fill() may move the buffer, $this->offset follows.
            if (!$this->fill(2)) {
                throw new MalformedImage('Scan data without an end marker.');
            }
            $code = ord($this->buffer[$this->offset + 1]);
            if ($code === 0x00 || ($code >= 0xD0 && $code <= 0xD7)) {
                $sink->write(substr($this->buffer, $this->offset, 2));
                $this->offset += 2;
                continue;
            }
            $this->offset += 1;
            if ($code === 0xFF) {
                continue; // a fill byte before a marker
            }
            $this->offset += 1;

            return $code;
        }
    }

    /** Whether $length bytes are buffered after reading on as far as needed; false when the stream ends first. */
    private function fill(int $length): bool
    {
        if (strlen($this->buffer) - $this->offset >= $length) {
            return true;
        }
        if ($this->offset > 0) {
            $this->buffer = substr($this->buffer, $this->offset);
            $this->offset = 0;
        }
        while (strlen($this->buffer) < $length && !$this->ended) {
            $chunk = fread($this->handle, max(self::CHUNK, $length - strlen($this->buffer)));
            if ($chunk === false || $chunk === '') {
                $this->ended = true;
                break;
            }
            $this->buffer .= $chunk;
        }

        return strlen($this->buffer) >= $length;
    }
}

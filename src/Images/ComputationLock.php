<?php

namespace Z77\Module\Dms\Images;

/**
 * ONE image-type computation per installation at a time (image-tool-bauplan §8, decision 6
 * «one by one»): an exclusive `flock` on a file in the installation's disposable state directory
 * (`var/lib/dms/imaging.lock`, ADR-034/035 — wiping it releases nothing that runs, it only
 * resets). Taken by the save path of an image type, the recompute of one document and the CLI
 * rebuild — two people, the upload component's three parallel requests and Imagick's
 * 337 MB per render never overlap, without touching the kernel upload component.
 *
 * Waits up to {@see WAIT_SECONDS} for the holder, then {@see ComputationBusy}. Re-entrant within
 * one process (a recompute inside a move inside a lock): a second `run()` on the same file only
 * counts, it never opens a second handle — two handles of one process would block each other.
 * A process the host kills releases its lock with its handle.
 */
final class ComputationLock
{
    /** How long a computation waits for the one running before it gives up. */
    public const WAIT_SECONDS = 120;

    /** Pause between two attempts while waiting, in microseconds. */
    private const POLL_MICROS = 250_000;

    /** @var array<string, array{0: resource, 1: int}> lock file => [handle, depth] of this process */
    private static array $held = [];

    public function __construct(
        private string $file,
        private int $waitSeconds = self::WAIT_SECONDS,
    ) {}

    /** The installation's lock under `var/lib/dms`. */
    public static function forInstallation(): self
    {
        return new self(rtrim(str_replace('\\', '/', ABS_BASE_PATH), '/') . '/var/lib/dms/imaging.lock');
    }

    /**
     * Runs $work while holding the lock.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     * @throws ComputationBusy when the lock stays taken longer than the wait
     */
    public function run(\Closure $work): mixed
    {
        if (isset(self::$held[$this->file])) {
            self::$held[$this->file][1]++;
            try {
                return $work();
            } finally {
                self::$held[$this->file][1]--;
            }
        }

        $handle = $this->acquire();
        self::$held[$this->file] = [$handle, 1];
        try {
            return $work();
        } finally {
            unset(self::$held[$this->file]);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return resource */
    private function acquire()
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("ComputationLock: cannot create the directory {$dir}.");
        }
        $handle = fopen($this->file, 'c');
        if ($handle === false) {
            throw new \RuntimeException("ComputationLock: cannot open {$this->file}.");
        }
        $until = microtime(true) + $this->waitSeconds;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $until) {
                fclose($handle);
                throw new ComputationBusy();
            }
            usleep(self::POLL_MICROS);
        }

        return $handle;
    }
}

<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Concurrency;

/**
 * At most `count` executions of one kind at once in this pod, without waiting (spec:
 * docs/features/overload-protection/spec.md, R1 and D18): a place is an exclusive `flock` on one of `count` files of the
 * directory, and when every one is held the work is refused at once with {@see NoFreeSlot}. The places count executions
 * of PHP, not connections of clients, so a client that disconnects does not free a place while its request still runs.
 *
 * `flock` excludes separate opens of a file, also within one process, so every attempt opens the file itself and the
 * place is released by closing it (in `finally`). After a fatal error of PHP (`memory_limit`) the end of the request
 * closes its streams, which releases the lock too. No network, Redis or database: the places hold in this pod only.
 */
final readonly class ExecutionSlots
{
    /**
     * @param string $directory the directory of the lock files, created when missing
     * @param int    $count     the number of places, at least one
     * @param string $name      the kind of work, the prefix of its files (independent sets share a directory)
     */
    public function __construct(private string $directory, private int $count, private string $name)
    {
        if ($count < 1) {
            throw new \InvalidArgumentException(\sprintf('The places "%s" need at least one place, %d given.', $name, $count));
        }
        if (1 !== preg_match('/^[a-z0-9_-]+$/', $name)) {
            throw new \InvalidArgumentException(\sprintf('The name of places "%s" is not a plain file name.', $name));
        }
    }

    /**
     * Runs the work in a free place and returns its result; the failure of the work passes through after the place is
     * freed. When every place is taken it throws {@see NoFreeSlot} and the work did not run.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function run(\Closure $work): mixed
    {
        $place = $this->acquire();
        try {
            return $work();
        } finally {
            flock($place, \LOCK_UN);
            fclose($place);
        }
    }

    /**
     * @return resource
     */
    private function acquire()
    {
        $this->ensureDirectory();
        for ($i = 0; $i < $this->count; ++$i) {
            $path = \sprintf('%s/%s-%d.lock', $this->directory, $this->name, $i);
            $file = @fopen($path, 'c');
            if (false === $file) {
                throw new \RuntimeException(\sprintf('The place file "%s" cannot be opened.', $path));
            }
            if (flock($file, \LOCK_EX | \LOCK_NB)) {
                return $file;
            }
            fclose($file);
        }

        throw new NoFreeSlot(\sprintf('All %d places "%s" of this pod are taken.', $this->count, $this->name));
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }
        // Another thread may create it at the same time: only a directory that still does not exist is an error.
        if (!@mkdir($this->directory, 0o700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(\sprintf('The directory of places "%s" cannot be created.', $this->directory));
        }
    }
}

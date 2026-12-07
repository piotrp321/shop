<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use Psr\Clock\ClockInterface;

/**
 * The daily purge of the transfers (R2): the jobs a year after their creation with their files and audit, in batches,
 * the file first and then the row, so a failure leaves the job for the next run; then the uploads and files without a
 * job, started more than an hour ago (a job records its upload right after starting it).
 */
final readonly class PurgeTransfers
{
    private const int BATCH = 100;

    public function __construct(
        private ExportJobs $jobs,
        private ExportFiles $files,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{jobs: int, leftovers: int}
     */
    public function __invoke(): array
    {
        $now = $this->clock->now();
        $removed = 0;
        do {
            $ids = $this->jobs->expired($now, self::BATCH);
            foreach ($ids as $id) {
                $this->files->discard($id, $this->jobs->uploadOf($id));
                $this->jobs->delete($id);
                ++$removed;
            }
        } while (self::BATCH === \count($ids));

        $leftovers = $this->files->sweep($this->jobs->holds(...), $now->modify('-1 hour'));

        return ['jobs' => $removed, 'leftovers' => $leftovers];
    }
}

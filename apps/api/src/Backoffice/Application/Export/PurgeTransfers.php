<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use App\Backoffice\Application\Import\ImportFiles;
use App\Backoffice\Application\Import\ImportJobs;
use Psr\Clock\ClockInterface;

/**
 * The daily purge of the transfers (R2): the import jobs left pending for a day or unapproved for a week are cancelled
 * (I1, I4); the jobs a year after their creation are removed with their files and audit, in batches, the files first
 * and then the row, so a failure leaves the job for the next run; then the uploads and files without a job, started
 * more than an hour ago (a job records its upload right after starting it).
 */
final readonly class PurgeTransfers
{
    private const int BATCH = 100;

    public function __construct(
        private ExportJobs $jobs,
        private ExportFiles $files,
        private ImportJobs $imports,
        private ImportFiles $importFiles,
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
            $abandoned = $this->imports->abandon($now->modify('-1 day'), $now->modify('-7 days'), self::BATCH);
            foreach ($abandoned as $job) {
                // A pending job has only its upload; the source and the report of a validated one stay with the job.
                if (null !== $job['uploadId']) {
                    $this->importFiles->discard($job['id'], $job['uploadId']);
                }
                $this->imports->clearWork($job['id']);
            }
        } while (self::BATCH === \count($abandoned));
        do {
            $ids = $this->jobs->expired($now, self::BATCH);
            foreach ($ids as $id) {
                $this->files->discard($id, $this->jobs->uploadOf($id));
                $this->jobs->delete($id);
                ++$removed;
            }
        } while (self::BATCH === \count($ids));
        do {
            $ids = $this->imports->expired($now, self::BATCH);
            foreach ($ids as $id) {
                $this->importFiles->discard($id, $this->imports->uploadOf($id));
                $this->imports->delete($id);
                ++$removed;
            }
        } while (self::BATCH === \count($ids));

        $before = $now->modify('-1 hour');
        $leftovers = $this->files->sweep($this->jobs->holds(...), $before) + $this->importFiles->sweep($this->imports->holds(...), $before);

        return ['jobs' => $removed, 'leftovers' => $leftovers];
    }
}

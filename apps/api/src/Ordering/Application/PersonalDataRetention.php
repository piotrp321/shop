<?php

declare(strict_types=1);

namespace App\Ordering\Application;

use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\Port\OrderPersonalData;

/**
 * The retention of personal data (docs/features/privacy/spec.md): the real orders (not of the demo data generator)
 * keep the personal data of the visitor for PERIOD after their placement; ordering:anonymize-expired removes them,
 * with their copies in the customers of the panel, and the descriptions of the return and complaint requests PERIOD
 * after their submission.
 */
final readonly class PersonalDataRetention
{
    public const string PERIOD = '30 days';

    public function __construct(
        private OrderPersonalData $orders,
        private Clock $clock,
    ) {
    }

    /**
     * Anonymizes every real order placed more than PERIOD ago, in batches of at most $batchSize orders (a transaction
     * each), until a batch is not full. The boundary is fixed when the walk starts, so the walk ends however long the
     * batches take.
     *
     * @return int the orders anonymized
     */
    public function anonymizeExpired(int $batchSize): int
    {
        return $this->walk($batchSize, $this->orders->anonymizePlacedBefore(...));
    }

    /**
     * Clears the description of every return and complaint request of a real order submitted more than PERIOD ago,
     * in batches like anonymizeExpired().
     *
     * @return int the requests cleared
     */
    public function clearExpiredRequestDescriptions(int $batchSize): int
    {
        return $this->walk($batchSize, $this->orders->clearRequestDescriptionsSubmittedBefore(...));
    }

    /**
     * @param \Closure(\DateTimeImmutable, int): int $batch
     */
    private function walk(int $batchSize, \Closure $batch): int
    {
        $before = $this->clock->now()->sub(\DateInterval::createFromDateString(self::PERIOD));
        $total = 0;
        do {
            $done = $batch($before, $batchSize);
            $total += $done;
        } while ($done === $batchSize);

        return $total;
    }
}

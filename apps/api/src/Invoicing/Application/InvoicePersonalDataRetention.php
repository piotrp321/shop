<?php

declare(strict_types=1);

namespace App\Invoicing\Application;

use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Application\Port\InvoicePersonalData;

/**
 * The retention of the documents (docs/features/invoicing/spec.md, D10): the documents of the real orders keep the data
 * of the buyer for PERIOD after the placement of their order, the same period as the orders themselves
 * (docs/features/privacy/spec.md); invoicing:anonymize-expired removes them.
 */
final readonly class InvoicePersonalDataRetention
{
    public const string PERIOD = '30 days';

    public function __construct(
        private InvoicePersonalData $documents,
        private Clock $clock,
    ) {
    }

    /**
     * Anonymizes every document of a real order placed more than PERIOD ago, in batches of at most $batchSize
     * documents (a transaction each), until a batch is not full. The boundary is fixed when the walk starts.
     *
     * @return int the documents anonymized
     */
    public function anonymizeExpired(int $batchSize): int
    {
        $placedBefore = $this->clock->now()->sub(\DateInterval::createFromDateString(self::PERIOD));
        $total = 0;
        do {
            $anonymized = $this->documents->anonymizePlacedBefore($placedBefore, $batchSize);
            $total += $anonymized;
        } while ($anonymized === $batchSize);

        return $total;
    }
}

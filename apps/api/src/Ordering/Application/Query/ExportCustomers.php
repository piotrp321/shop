<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * A page of the export of the customer list (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): the search of the
 * list, with its rules and messages, and only the customers whose first order was placed at or before the start of the job.
 */
final readonly class ExportCustomers
{
    /**
     * @param string|null               $q         the search term of the list, see {@see BackofficeCustomerSearchTerm}
     * @param \DateTimeImmutable        $startedAt the start of the job: customers whose first order is later are not exported
     * @param array<string, mixed>|null $cursor    the cursor of the previous page, as it was returned
     * @param positive-int              $limit
     */
    public function __construct(
        public ?string $q,
        public \DateTimeImmutable $startedAt,
        public ?array $cursor,
        public int $limit,
    ) {
    }
}

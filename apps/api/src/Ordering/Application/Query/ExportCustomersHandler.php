<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\BackofficeCustomerReader;
use App\Ordering\Domain\ControlCharacters;
use App\Ordering\Domain\OrderOwner;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportCustomersHandler
{
    public function __construct(private BackofficeCustomerReader $customers)
    {
    }

    /**
     * The search of the list (its rule: BackofficeCustomerSearchTerm), read by the customer id, the one key of a customer
     * that does not change while the export runs (every sort of the list is by a value a new order changes), so a changed
     * customer is exported once (E4). Only the customers whose first order was placed at or before the start of the job
     * (the summaries have no creation time: the first order creates the row); one customer more than the limit is read to
     * tell the end. Nothing is counted.
     *
     * @throws InvalidBackofficeCustomerList   the search term breaks the rule of the list
     * @throws InvalidBackofficeCustomerCursor a cursor that is not of this export
     */
    public function __invoke(ExportCustomers $query): CustomerExportPage
    {
        $fragment = null === $query->q ? null : BackofficeCustomerSearchTerm::fragment($query->q);
        $after = self::after($query->cursor);

        $customers = $this->customers->exportPage($fragment, $after, $query->startedAt, $query->limit + 1);
        $ended = \count($customers) <= $query->limit;
        $customers = \array_slice($customers, 0, $query->limit);
        $last = array_last($customers);
        $cursor = null === $last ? ($query->cursor ?? []) : ['after' => $last->customerId];

        return new CustomerExportPage(array_map(ListBackofficeCustomersHandler::item(...), $customers), $cursor, $ended);
    }

    /**
     * @param array<string, mixed>|null $cursor
     *
     * @throws InvalidBackofficeCustomerCursor
     */
    private static function after(?array $cursor): ?string
    {
        if (null === $cursor || [] === $cursor) {
            return null;
        }
        $id = $cursor['after'] ?? null;
        if (!\is_string($id) || '' === $id || mb_strlen($id) > OrderOwner::MAX_CUSTOMER_ID_LENGTH || ControlCharacters::in($id)) {
            throw new InvalidBackofficeCustomerCursor();
        }

        return $id;
    }
}

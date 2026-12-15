<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Ordering\Application\Query\BackofficeCustomerCursor;
use App\Ordering\Application\Query\BackofficeCustomerSort;
use App\Shared\Domain\BoundedCount;

/**
 * Reads the customer summaries and the refunds of their orders for the panel, without locks. Read-only.
 */
interface BackofficeCustomerReader
{
    /**
     * The customers that match the fragment (of the email or the name, any letter case; none: every customer),
     * strictly after the cursor, in the order of the sort, the customer id ascending breaking the ties.
     *
     * @param string|null                   $fragment 3 to 100 characters, as typed; only with the sort by the last order
     * @param BackofficeCustomerCursor|null $after    of the same sort
     * @param int                           $limit    1 or more
     *
     * @return list<ListedCustomer> at most $limit
     */
    public function page(?string $fragment, BackofficeCustomerSort $sort, ?BackofficeCustomerCursor $after, int $limit): array;

    /**
     * The customers that match the fragment (as page()) whose first order was placed at or before $firstOrderUntil,
     * strictly after the customer id, the customer id ascending: the key of the export, which never changes.
     *
     * @param string|null $fragment        3 to 100 characters, as typed
     * @param string|null $afterCustomerId the last customer of the previous page
     * @param int         $limit           1 or more
     *
     * @return list<ListedCustomer> at most $limit
     */
    public function exportPage(?string $fragment, ?string $afterCustomerId, \DateTimeImmutable $firstOrderUntil, int $limit): array;

    /**
     * How many customers match the fragment, counted up to $limit (at most $limit + 1 rows are read).
     */
    public function count(?string $fragment, int $limit = 10_000): BoundedCount;

    public function find(string $customerId): ?CustomerSummary;

    /**
     * The refunds of the orders of the customer that were transferred, in grosze: the refunds of the cancellations and
     * of the returns with their completion (the definitions of the sales report). The refunds still due and the
     * payments given back besides an order (a second payment, one after the deadline) are not in it: those orders are
     * paid ones, so it is a part of the paid gross of the summary.
     */
    public function refundedGross(string $customerId): int;
}

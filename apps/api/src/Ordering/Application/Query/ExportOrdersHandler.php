<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\BackofficeOrderFilter;
use App\Ordering\Application\Port\BackofficeOrderReader;
use App\Ordering\Application\Port\ListedOrder;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportOrdersHandler
{
    public function __construct(private BackofficeOrderReader $orders)
    {
    }

    /**
     * The filter of the list (its rules: ListBackofficeOrdersHandler::filterOf()), read by a key that does not change while
     * the export runs, so a changed order is exported once (E4): (placed_at, id) in the direction of the sort by placement,
     * newest first for the sort by the amount (whose value an order may change) and for the refunds (whose nearest due
     * date moves when one of them is made), the latter on the partial index of the pending refunds by placement. Only
     * the orders placed at or before the start of the job; one order
     * more than the limit is read to tell the end. Nothing is counted.
     *
     * @throws InvalidBackofficeOrderList   the filters break a rule of the list
     * @throws InvalidBackofficeOrderCursor a cursor that is not of this export
     */
    public function __invoke(ExportOrders $query): OrderExportPage
    {
        $list = self::filterOfTheList($query);
        $sort = BackofficeOrderSort::PlacedAscending === $list->sort ? BackofficeOrderSort::PlacedAscending : BackofficeOrderSort::PlacedDescending;
        $filter = new BackofficeOrderFilter($list->status, $list->pendingRefunds, $list->number, $list->email, $sort, $list->fragment, $list->placedFrom, $list->placedBefore, $list->refundDueBefore, $list->customerId, $query->startedAt, $list->paymentState, $list->deliveryMethodId);
        $after = self::after($query->cursor, $sort);

        $orders = $this->orders->page($filter, $after, $query->limit + 1);
        $ended = \count($orders) <= $query->limit;
        $orders = \array_slice($orders, 0, $query->limit);
        $last = array_last($orders);
        $cursor = null === $last ? ($query->cursor ?? []) : ['after' => BackofficeOrderCursor::after($last, $sort)->encode()];

        return new OrderExportPage(
            array_map(static fn (ListedOrder $order): BackofficeOrderListItem => ListBackofficeOrdersHandler::item($order, $query->startedAt), $orders),
            $cursor,
            $ended,
        );
    }

    /**
     * @throws InvalidBackofficeOrderList
     */
    private static function filterOfTheList(ExportOrders $query): BackofficeOrderFilter
    {
        $list = new ListBackofficeOrders($query->status, $query->pendingRefunds, $query->q, null, 1, $query->sort, $query->placedFrom, $query->placedTo, $query->overdueRefunds, $query->customerId, $query->paymentState, $query->deliveryMethodId);

        return ListBackofficeOrdersHandler::filterOf($list, $query->startedAt);
    }

    /**
     * @param array<string, mixed>|null $cursor
     *
     * @throws InvalidBackofficeOrderCursor
     */
    private static function after(?array $cursor, BackofficeOrderSort $sort): ?BackofficeOrderCursor
    {
        if (null === $cursor || [] === $cursor) {
            return null;
        }
        $text = $cursor['after'] ?? null;

        return \is_string($text) ? BackofficeOrderCursor::decode($text, $sort) : throw new InvalidBackofficeOrderCursor();
    }
}

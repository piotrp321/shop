<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Export;

use App\Ordering\Application\Query\BackofficeOrderListItem;
use App\Ordering\Application\Query\BackofficeOrderSort;
use App\Ordering\Application\Query\ExportOrders;
use App\Ordering\Application\Query\OrderExportPage;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\PaymentState;
use App\Ordering\UI\Http\BackofficeOrderAttributes;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the order list (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): a row per order with the filters of
 * the list, read from the database by (placed_at, id) in the direction of the sort by placement, newest first for any other
 * sort, the refunds by their due date ({@see ExportOrders}); only the orders placed at or before the start of the job (E4).
 * No snapshot: every page is its own short read.
 *
 * @implements ExportSource<OrderExportQuery>
 */
final class OrderExportSource implements ExportSource
{
    use HandleTrait;

    /** The names of the statuses in the panel (apps/admin/src/orders/format.ts). */
    private const array STATUS_LABELS = [
        'new' => 'Czeka na płatność',
        'paid' => 'Opłacone',
        'shipped' => 'Wysłane',
        'delivered' => 'Dostarczone',
        'cancelled' => 'Anulowane',
        'returned' => 'Zwrócone',
    ];
    private const array REFUND_LABELS = ['pending' => 'do wykonania', 'overdue' => 'po terminie'];
    /** The names of the payment states in the panel (apps/admin/src/orders/format.ts). */
    private const array PAYMENT_LABELS = [
        'awaiting' => 'Oczekuje na płatność',
        'unpaid' => 'Nieopłacone',
        'paid' => 'Opłacone',
        'refund_pending' => 'Zwrot do wykonania',
        'partially_refunded' => 'Częściowo zwrócone',
        'refunded' => 'Zwrócone',
    ];

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'orders';
    }

    public function attribute(): string
    {
        return BackofficeOrderAttributes::EXPORT_ORDERS;
    }

    public function fileName(): string
    {
        return 'zamowienia';
    }

    public function header(): array
    {
        return ['numer', 'zlozone', 'status', 'email', 'klient', 'wartosc_brutto', 'waluta', 'sztuk', 'zwrot_kwota', 'zwrot_termin', 'platnosc', 'dostawa', 'id_zamowienia'];
    }

    public function filtersClass(): string
    {
        return OrderExportQuery::class;
    }

    public function check(object $filters): void
    {
        // Every filter is checked by the validation of the class; none names a record.
    }

    public function describe(object $filters): array
    {
        $labels = [];
        if (null !== $filters->status) {
            $labels[] = 'Status: '.(self::STATUS_LABELS[$filters->status] ?? $filters->status);
        }
        if (\is_string($filters->refund)) {
            $labels[] = 'Zwroty: '.(self::REFUND_LABELS[$filters->refund] ?? $filters->refund);
        }
        if (\is_string($filters->q)) {
            $labels[] = 'Szukaj: '.$filters->q;
        }
        if (\is_string($filters->placedFrom)) {
            $labels[] = 'Złożone od: '.$filters->placedFrom;
        }
        if (\is_string($filters->placedTo)) {
            $labels[] = 'Złożone do: '.$filters->placedTo;
        }
        if (\is_string($filters->customerId)) {
            $labels[] = 'Klient: '.$filters->customerId;
        }
        if (\is_string($filters->payment)) {
            $labels[] = 'Płatność: '.(self::PAYMENT_LABELS[$filters->payment] ?? $filters->payment);
        }
        if (null !== $filters->deliveryMethodId) {
            $labels[] = 'Metoda dostawy: '.$filters->deliveryMethodId;
        }

        return $labels;
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        // The validation has accepted only texts here.
        $page = $this->handle(new ExportOrders(
            null === $filters->status ? null : OrderStatus::from($filters->status),
            null !== $filters->refund,
            'overdue' === $filters->refund,
            \is_string($filters->q) ? $filters->q : null,
            \is_string($filters->sort) ? BackofficeOrderSort::from($filters->sort) : null,
            \is_string($filters->placedFrom) ? $filters->placedFrom : null,
            \is_string($filters->placedTo) ? $filters->placedTo : null,
            \is_string($filters->customerId) ? $filters->customerId : null,
            $startedAt,
            $cursor,
            $limit,
            \is_string($filters->payment) ? PaymentState::from($filters->payment) : null,
            null === $filters->deliveryMethodId ? null : strtolower($filters->deliveryMethodId),
        ));
        \assert($page instanceof OrderExportPage);

        return new ExportPage(array_map(self::row(...), $page->items), $page->cursor, $page->ended);
    }

    public function close(array $cursor): void
    {
        // The cursor holds no snapshot.
    }

    /**
     * @return list<string|int|null>
     */
    private static function row(BackofficeOrderListItem $order): array
    {
        // The refunds still to make: their sum and the nearest due date.
        $refund = $order->refund;

        return [
            $order->number,
            CsvFormat::polishTime($order->placedAt),
            self::STATUS_LABELS[$order->status] ?? $order->status,
            $order->email,
            $order->fullName,
            CsvFormat::amount($order->totalGross),
            $order->currency,
            $order->itemCount,
            null === $refund ? null : CsvFormat::amount($refund->amount),
            null === $refund ? null : CsvFormat::polishTime($refund->dueAt),
            self::PAYMENT_LABELS[$order->paymentState] ?? $order->paymentState,
            $order->deliveryMethodName,
            $order->orderId,
        ];
    }
}

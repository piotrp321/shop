<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Persistence\Doctrine;

use App\Payment\Application\Port\OrderNumbers;
use App\Payment\Application\Query\InvalidPaymentRefundCursor;
use App\Payment\Application\Query\ListPaymentRefunds;
use App\Payment\Application\Query\PaymentRefundCursor;
use App\Payment\Application\Query\PaymentRefundPage;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The refunds of payments of the list (DbalPaymentRefunds), one more than the page to tell the next one. The total
 * (BoundedCounter, the same conditions) only on a first page that has a next one.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListPaymentRefundsHandler
{
    private DbalPaymentRefunds $refunds;

    public function __construct(
        Connection $connection,
        private BoundedCounter $counter,
        OrderNumbers $orderNumbers,
    ) {
        $this->refunds = new DbalPaymentRefunds($connection, $orderNumbers);
    }

    /**
     * @throws InvalidPaymentRefundCursor
     */
    public function __invoke(ListPaymentRefunds $query): PaymentRefundPage
    {
        $state = $query->state;
        $after = null === $query->after ? null : PaymentRefundCursor::decode($query->after, $state);
        $items = $this->refunds->read($state, $after, null, $query->perPage + 1);
        $hasNext = \count($items) > $query->perPage;
        $items = \array_slice($items, 0, $query->perPage);

        $next = null;
        $last = array_last($items);
        if ($hasNext && null !== $last) {
            $next = DbalPaymentRefunds::cursorAfter($last, $state)->encode();
        }
        $total = null;
        if (null === $after) {
            $total = $hasNext ? $this->counter->count('payment_payment', [DbalPaymentRefunds::CONDITIONS[$state->value]]) : new BoundedCount(\count($items), false);
        }

        return new PaymentRefundPage($items, $next, $total);
    }
}

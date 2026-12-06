<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Persistence\Doctrine;

use App\Payment\Application\Port\OrderNumbers;
use App\Payment\Application\Query\InvalidPaymentRefundCursor;
use App\Payment\Application\Query\ListPaymentRefunds;
use App\Payment\Application\Query\PaymentRefundCursor;
use App\Payment\Application\Query\PaymentRefundPage;
use App\Payment\Application\Query\PaymentRefundState;
use App\Payment\Application\Query\PaymentRefundView;
use App\Payment\Domain\OrderId;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The refunds of payments read with DBAL by the keyset of a partial index of payment_payment
 * (payment_payment_refund_pending_idx, payment_payment_refund_completed_idx), the numbers of their orders in one batch
 * from Ordering. The total (BoundedCounter, the same conditions) only on a first page that has a next one.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListPaymentRefundsHandler
{
    /** The rows of each list, exactly the conditions of its partial index; also of the queue of the dashboard. */
    public const array CONDITIONS = [
        'pending' => 'refund_required_reason IS NOT NULL AND refund_completed_at IS NULL',
        'completed' => 'refund_completed_at IS NOT NULL',
    ];

    public function __construct(
        private Connection $connection,
        private BoundedCounter $counter,
        private OrderNumbers $orderNumbers,
    ) {
    }

    /**
     * @throws InvalidPaymentRefundCursor
     */
    public function __invoke(ListPaymentRefunds $query): PaymentRefundPage
    {
        $state = $query->state;
        $after = null === $query->after ? null : PaymentRefundCursor::decode($query->after, $state);
        $pending = PaymentRefundState::Pending === $state;
        $moment = $pending ? 'refund_required_at' : 'refund_completed_at';
        $conditions = [self::CONDITIONS[$state->value]];
        $parameters = [];
        if (null !== $after) {
            $conditions[] = \sprintf('(%s, id) %s (:at, CAST(:id AS uuid))', $moment, $pending ? '>' : '<');
            $parameters = ['at' => $after->at->format('Y-m-d H:i:sP'), 'id' => $after->paymentId];
        }
        $direction = $pending ? 'ASC' : 'DESC';
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                'SELECT id, order_id, provider, amount, currency, executed_at, refund_required_reason, refund_required_at, refund_completed_at, refund_completed_by_username, refund_note
                 FROM payment_payment WHERE %s ORDER BY %s %s, id %s LIMIT %d',
                implode(' AND ', $conditions),
                $moment,
                $direction,
                $direction,
                $query->perPage + 1,
            ),
            $parameters,
        );
        $hasNext = \count($rows) > $query->perPage;
        $rows = \array_slice($rows, 0, $query->perPage);
        $numbers = $this->orderNumbers->numbersOf(array_map(static fn (array $row): OrderId => OrderId::fromString(PaymentRows::text($row, 'order_id')), $rows));
        $items = array_map(static function (array $row) use ($numbers): PaymentRefundView {
            $orderId = PaymentRows::text($row, 'order_id');

            return new PaymentRefundView(
                PaymentRows::text($row, 'id'),
                $orderId,
                $numbers[$orderId] ?? null,
                PaymentRows::text($row, 'provider'),
                PaymentRows::integer($row, 'amount'),
                PaymentRows::text($row, 'currency'),
                PaymentRows::moment($row, 'executed_at') ?? throw new \LogicException('A payment to refund succeeded.'),
                PaymentRows::refund($row) ?? throw new \LogicException('A refund of the list is required.'),
            );
        }, $rows);

        $next = null;
        if ($hasNext) {
            $last = end($items);
            \assert($last instanceof PaymentRefundView);
            $at = $pending ? $last->refund->requiredAt : ($last->refund->completion->completedAt ?? throw new \LogicException('A completed refund has its moment.'));
            $next = new PaymentRefundCursor($state, $at, $last->paymentId)->encode();
        }
        $total = null;
        if (null === $after) {
            $total = $hasNext ? $this->counter->count('payment_payment', [self::CONDITIONS[$state->value]]) : new BoundedCount(\count($items), false);
        }

        return new PaymentRefundPage($items, $next, $total);
    }
}

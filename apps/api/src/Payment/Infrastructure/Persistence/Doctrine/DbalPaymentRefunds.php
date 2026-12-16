<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Persistence\Doctrine;

use App\Payment\Application\Port\OrderNumbers;
use App\Payment\Application\Query\PaymentRefundCursor;
use App\Payment\Application\Query\PaymentRefundState;
use App\Payment\Application\Query\PaymentRefundView;
use App\Payment\Domain\OrderId;
use Doctrine\DBAL\Connection;

/**
 * The refunds of payments of one state, read with DBAL by the keyset of its partial index of payment_payment
 * (payment_payment_refund_pending_idx, payment_payment_refund_completed_idx): the pending ones by the moment the refund
 * became required, oldest first, the completed ones by the moment of completion, newest first. Both moments are set once,
 * so a refund keeps its place. The numbers of their orders come in one batch from Ordering. For the list and its export.
 */
final readonly class DbalPaymentRefunds
{
    /** The rows of each list, exactly the conditions of its partial index; also of the queue of the dashboard. */
    public const array CONDITIONS = [
        'pending' => 'refund_required_reason IS NOT NULL AND refund_completed_at IS NULL',
        'completed' => 'refund_completed_at IS NOT NULL',
    ];

    public function __construct(
        private Connection $connection,
        private OrderNumbers $orderNumbers,
    ) {
    }

    /**
     * @param \DateTimeImmutable|null $requiredUntil only the refunds required at or before this moment
     * @param int                     $limit         at least 1
     *
     * @return list<PaymentRefundView>
     */
    public function read(PaymentRefundState $state, ?PaymentRefundCursor $after, ?\DateTimeImmutable $requiredUntil, int $limit): array
    {
        $pending = PaymentRefundState::Pending === $state;
        $moment = self::moment($state);
        $conditions = [self::CONDITIONS[$state->value]];
        $parameters = [];
        if (null !== $after) {
            $conditions[] = \sprintf('(%s, id) %s (:at, CAST(:id AS uuid))', $moment, $pending ? '>' : '<');
            $parameters['at'] = $after->at->format('Y-m-d H:i:sP');
            $parameters['id'] = $after->paymentId;
        }
        if (null !== $requiredUntil) {
            $conditions[] = 'refund_required_at <= :requiredUntil';
            $parameters['requiredUntil'] = $requiredUntil->format('Y-m-d H:i:s.uP');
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
                $limit,
            ),
            $parameters,
        );
        $orders = $this->orderNumbers->ordersOf(array_map(static fn (array $row): OrderId => OrderId::fromString(PaymentRows::text($row, 'order_id')), $rows));

        return array_map(static function (array $row) use ($orders): PaymentRefundView {
            $orderId = PaymentRows::text($row, 'order_id');
            $order = $orders[$orderId] ?? null;

            return new PaymentRefundView(
                PaymentRows::text($row, 'id'),
                $orderId,
                $order?->number,
                PaymentRows::text($row, 'provider'),
                PaymentRows::integer($row, 'amount'),
                PaymentRows::text($row, 'currency'),
                PaymentRows::moment($row, 'executed_at') ?? throw new \LogicException('A payment to refund succeeded.'),
                PaymentRows::refund($row) ?? throw new \LogicException('A refund of the list is required.'),
                $order?->buyerName,
                $order?->buyerEmail,
            );
        }, $rows);
    }

    /**
     * The position after the refund in the list of its state.
     */
    public static function cursorAfter(PaymentRefundView $refund, PaymentRefundState $state): PaymentRefundCursor
    {
        $at = PaymentRefundState::Pending === $state
            ? $refund->refund->requiredAt
            : ($refund->refund->completion->completedAt ?? throw new \LogicException('A completed refund has its moment.'));

        return new PaymentRefundCursor($state, $at, $refund->paymentId);
    }

    private static function moment(PaymentRefundState $state): string
    {
        return PaymentRefundState::Pending === $state ? 'refund_required_at' : 'refund_completed_at';
    }
}

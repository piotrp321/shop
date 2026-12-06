<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Persistence\Doctrine;

use App\Payment\Application\Query\ListOrderPayments;
use App\Payment\Application\Query\OrderPaymentView;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * The payments of an order read with DBAL through the index (order_id, created_at), newest first.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListOrderPaymentsHandler
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<OrderPaymentView>
     */
    public function __invoke(ListOrderPayments $query): array
    {
        if (!Uuid::isValid($query->orderId)) {
            return [];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                'SELECT id, provider, status, amount, currency, created_at, executed_at, refund_required_reason, refund_required_at, refund_completed_at, refund_completed_by_username, refund_note
                 FROM payment_payment WHERE order_id = CAST(:order AS uuid) ORDER BY created_at DESC, id DESC LIMIT %d',
                ListOrderPayments::MAX_PAYMENTS,
            ),
            ['order' => $query->orderId],
        );

        return array_map(static fn (array $row): OrderPaymentView => new OrderPaymentView(
            PaymentRows::text($row, 'id'),
            PaymentRows::text($row, 'provider'),
            PaymentRows::text($row, 'status'),
            PaymentRows::integer($row, 'amount'),
            PaymentRows::text($row, 'currency'),
            PaymentRows::moment($row, 'created_at') ?? throw new \LogicException('A payment has its moment of creation.'),
            PaymentRows::moment($row, 'executed_at'),
            PaymentRows::refund($row),
        ), $rows);
    }
}

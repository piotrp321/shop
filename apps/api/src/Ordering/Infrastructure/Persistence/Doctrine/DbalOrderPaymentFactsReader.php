<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Port\OrderPaymentFacts;
use App\Ordering\Application\Port\OrderPaymentFactsReader;
use App\Ordering\Domain\AccessToken;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderOwner;
use App\Ordering\Domain\OrderStatus;
use Doctrine\DBAL\Connection;

/**
 * One SELECT by the primary key of ordering_order, on the connection of the caller (inside the transaction of
 * StartPayment it sees what that transaction sees). The owner is read the way DoctrineOrderRepository reads it.
 */
final readonly class DbalOrderPaymentFactsReader implements OrderPaymentFactsReader
{
    public function __construct(private Connection $connection)
    {
    }

    public function find(OrderId $orderId): ?OrderPaymentFacts
    {
        $row = $this->connection->fetchAssociative(
            'SELECT number, owner_type, customer_id, access_token, status, total_gross, currency, payment_deadline FROM ordering_order WHERE id = ?',
            [$orderId->toString()],
        );
        if (false === $row) {
            return null;
        }
        \assert(\is_string($row['number']) && \is_string($row['owner_type']) && \is_string($row['status']) && \is_int($row['total_gross']) && \is_string($row['currency']) && \is_string($row['payment_deadline']));
        $customerId = $row['customer_id'];
        $token = $row['access_token'];
        \assert((null === $customerId || \is_string($customerId)) && (null === $token || \is_string($token)));

        return new OrderPaymentFacts(
            $orderId,
            $row['number'],
            DoctrineOrderRepository::CUSTOMER === $row['owner_type'] ? OrderOwner::customer($customerId ?? '') : OrderOwner::guest(),
            null === $token ? null : AccessToken::fromString($token),
            OrderStatus::from($row['status']),
            $row['total_gross'],
            $row['currency'],
            new \DateTimeImmutable($row['payment_deadline']),
        );
    }
}

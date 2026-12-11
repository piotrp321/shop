<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Port\ReceivedProducts;
use Doctrine\DBAL\Connection;

/**
 * The orders of the customer through the index (customer_id, placed_at, id) of the orders of customers, their lines
 * through the index of the order id: a few rows per customer.
 */
final readonly class DbalReceivedProducts implements ReceivedProducts
{
    public function __construct(private Connection $connection)
    {
    }

    public function received(string $customerId, string $productId): bool
    {
        return true === $this->connection->fetchOne(
            "SELECT EXISTS (
                SELECT 1 FROM ordering_order o JOIN ordering_order_line l ON l.order_id = o.id
                WHERE o.owner_type = 'customer' AND o.customer_id = :customerId AND o.delivered_at IS NOT NULL AND l.product_id = :productId
            )",
            ['customerId' => $customerId, 'productId' => $productId],
        );
    }
}

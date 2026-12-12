<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

use Doctrine\DBAL\Connection;

/**
 * The favourite products of the generated customers (docs/features/wishlist/spec.md, D9): about a third of the
 * customers with a demo order get 1 to 20 published products picked from the whole catalog. One pass of SQL; the choice
 * is a function of the customer id and the catalog, so a second run adds nothing, and a customer who already has
 * favourites keeps them.
 */
final readonly class WishlistLoader
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return int the favourites written
     */
    public function load(): int
    {
        return (int) $this->connection->executeStatement(
            "INSERT INTO customer_wishlist_item (customer_id, product_id, created_at, checked_at)
             SELECT c.customer_id, p.id, c.last_order_at, c.last_order_at
             FROM (
                 SELECT customer_id, max(placed_at) AS last_order_at
                 FROM ordering_order
                 WHERE demo AND owner_type = 'customer' AND email <> ''
                 GROUP BY customer_id
             ) AS c
             CROSS JOIN (SELECT max(public_id) AS top FROM catalog_product) AS bound
             CROSS JOIN LATERAL generate_series(1, 1 + (abs(hashtextextended(c.customer_id, 1)) % 20)::int) AS k
             CROSS JOIN LATERAL (
                 SELECT id FROM catalog_product
                 WHERE status = 'published' AND public_id >= 1 + abs(hashtextextended(c.customer_id || ':' || k, 2)) % bound.top
                 ORDER BY public_id LIMIT 1
             ) AS p
             WHERE abs(hashtextextended(c.customer_id, 3)) % 3 = 0
               AND NOT EXISTS (SELECT 1 FROM customer_wishlist_item w WHERE w.customer_id = c.customer_id)
             ON CONFLICT DO NOTHING",
        );
    }
}

<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

use Doctrine\DBAL\Connection;

/**
 * The saved addresses of the generated customers (docs/features/checkout-delivery/spec.md, D10; docs/features/demo-data/spec.md,
 * "Klienci"): every customer with a demo order to an address gets each address its orders went to, once, with the name
 * and phone of the first order that used it and the moment of that order; the address of the last order is the default.
 * One pass of SQL over the loaded orders; the ids come from the ids of the orders, so a second run adds nothing, and a
 * customer who already has an address keeps the book as it is.
 */
final readonly class AddressesLoader
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return int the addresses written
     */
    public function load(): int
    {
        return (int) $this->connection->executeStatement(
            "WITH shipped AS (
                 SELECT o.id, o.customer_id, o.full_name, o.phone, o.street, o.postal_code, o.city, o.placed_at
                 FROM ordering_order o
                 WHERE o.demo AND o.owner_type = 'customer' AND o.street IS NOT NULL AND o.email <> ''
                   AND NOT EXISTS (SELECT 1 FROM customer_address a WHERE a.customer_id = o.customer_id)
             ), first_use AS (
                 SELECT DISTINCT ON (customer_id, street, postal_code, city) id, customer_id, full_name, phone, street, postal_code, city, placed_at
                 FROM shipped
                 ORDER BY customer_id, street, postal_code, city, placed_at, id
             ), last_order AS (
                 SELECT DISTINCT ON (customer_id) customer_id, street, postal_code, city
                 FROM shipped
                 ORDER BY customer_id, placed_at DESC, id DESC
             )
             INSERT INTO customer_address (id, customer_id, full_name, phone, street, postal_code, city, is_default, created_at, checked_at)
             SELECT CAST(md5('customer-address:' || f.id) AS uuid), f.customer_id, f.full_name, f.phone, f.street, f.postal_code, f.city,
                    (f.street, f.postal_code, f.city) = (l.street, l.postal_code, l.city), f.placed_at, f.placed_at
             FROM first_use f JOIN last_order l USING (customer_id)
             ON CONFLICT DO NOTHING",
        );
    }
}

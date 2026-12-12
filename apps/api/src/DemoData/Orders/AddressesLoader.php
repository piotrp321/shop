<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

use Doctrine\DBAL\Connection;

/**
 * The saved addresses of the generated customers (docs/features/checkout-delivery/spec.md, D10): every customer with
 * a demo order to an address gets the address of the last one as the default address of the book, with the name and
 * phone of that order. One pass of SQL over the loaded orders; the ids come from the ids of the orders, so a second run
 * adds nothing, and a customer who already has a default address keeps the book as it is.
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
            "INSERT INTO customer_address (id, customer_id, full_name, phone, street, postal_code, city, is_default, created_at, checked_at)
             SELECT CAST(md5('customer-address:' || last.id) AS uuid), last.customer_id, last.full_name, last.phone, last.street, last.postal_code,
                    last.city, true, last.placed_at, last.placed_at
             FROM (
                 SELECT DISTINCT ON (o.customer_id) o.id, o.customer_id, o.full_name, o.phone, o.street, o.postal_code, o.city, o.placed_at
                 FROM ordering_order o
                 WHERE o.demo AND o.owner_type = 'customer' AND o.street IS NOT NULL AND o.email <> ''
                 ORDER BY o.customer_id, o.placed_at DESC, o.id DESC
             ) AS last
             ON CONFLICT DO NOTHING",
        );
    }
}

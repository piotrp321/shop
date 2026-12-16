<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Demo;

use App\Ordering\Application\Port\OrderingReset;
use Doctrine\DBAL\Connection;

/**
 * Truncates the orders with their lines, the VAT shares of their deliveries, history, notifications, claims of unpaid orders and the read models they made, the hourly sales and
 * the customers (in one statement: the foreign keys refuse a truncation of the orders alone) and deletes the queue of their ExpireUnpaidOrder messages (`scheduled`, which only Ordering uses);
 * the other queues of messenger_messages (`outbox`, `failed`) stay.
 */
final readonly class DbalOrderingReset implements OrderingReset
{
    public function __construct(private Connection $connection)
    {
    }

    public function reset(): void
    {
        $this->connection->executeStatement('TRUNCATE ordering_unpaid_order_claim, ordering_order_notification, ordering_return_request_notification, ordering_order_return_notification, ordering_order_access_link_notification, ordering_return_request, ordering_order_return, ordering_order_note, ordering_order_status_change, ordering_order_details_change, ordering_order_line, ordering_order_delivery_vat, ordering_order, ordering_sales_hour, ordering_sales_product_day, ordering_customer');
        $this->connection->executeStatement("DELETE FROM messenger_messages WHERE queue_name = 'scheduled'");
        // The record of a full verification (demo-data:verify) is about data that is gone now.
        $this->connection->executeStatement('DELETE FROM demo_data_verification');
    }
}

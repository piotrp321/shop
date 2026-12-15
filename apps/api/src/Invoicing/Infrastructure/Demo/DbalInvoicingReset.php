<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Demo;

use App\Invoicing\Application\Port\InvoicingReset;
use Doctrine\DBAL\Connection;

/**
 * Truncates the documents and the remembered billing details of the customers (the companies of the generated accounts): with the orders gone, the series start again from 1.
 */
final readonly class DbalInvoicingReset implements InvoicingReset
{
    public function __construct(private Connection $connection)
    {
    }

    public function reset(): void
    {
        $this->connection->executeStatement('TRUNCATE invoicing_invoice_notification, invoicing_invoice, invoicing_billing_profile');
    }
}

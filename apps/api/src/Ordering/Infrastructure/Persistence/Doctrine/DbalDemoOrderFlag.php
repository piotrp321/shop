<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Port\DemoOrderFlag;
use Doctrine\DBAL\Connection;

/**
 * One UPDATE of the flag: the record of the order does not map it, and the record of a request reads it back as stored,
 * so a later save of the aggregate keeps it.
 */
final readonly class DbalDemoOrderFlag implements DemoOrderFlag
{
    public function __construct(private Connection $connection)
    {
    }

    public function mark(string $orderId): void
    {
        $this->connection->executeStatement('UPDATE ordering_order SET demo = true WHERE id = ? AND NOT demo', [$orderId]);
    }

    public function markReturnRequests(string $orderId): void
    {
        $this->connection->executeStatement('UPDATE ordering_return_request SET demo = true WHERE order_id = ? AND NOT demo', [$orderId]);
    }
}

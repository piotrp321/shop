<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Query\GetOrderIdByNumber;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One read of ordering_order by its unique number (ordering_order_number_key).
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetOrderIdByNumberHandler
{
    public function __construct(private Connection $connection)
    {
    }

    public function __invoke(GetOrderIdByNumber $query): ?string
    {
        $id = $this->connection->fetchOne('SELECT id FROM ordering_order WHERE number = ?', [$query->number]);

        return \is_string($id) ? $id : null;
    }
}

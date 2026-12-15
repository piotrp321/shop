<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Query\GetOrderNumbers;
use App\Ordering\Application\Query\OrderReference;
use App\Shared\Domain\CursorText;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One read of ordering_order by its primary key for the whole batch, in the order of the ids asked for.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetOrderNumbersHandler
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array<string, OrderReference> each known order by its id
     *
     * @throws \InvalidArgumentException more than GetOrderNumbers::MAX_ORDERS ids
     */
    public function __invoke(GetOrderNumbers $query): array
    {
        if (\count($query->orderIds) > GetOrderNumbers::MAX_ORDERS) {
            throw new \InvalidArgumentException(\sprintf('At most %d orders in one query.', GetOrderNumbers::MAX_ORDERS));
        }
        // Only ids as stored reach the query: anything else would fail the cast to uuid, or find a row under
        // another spelling of its id.
        $ids = array_values(array_unique(array_filter($query->orderIds, CursorText::isUuid(...))));
        if ([] === $ids) {
            return [];
        }
        /** @var array<string, array{number: string, full_name: string, email: string}> $found */
        $found = $this->connection->fetchAllAssociativeIndexed(
            'SELECT id, number, full_name, email FROM ordering_order WHERE id IN (?)',
            [$ids],
            [ArrayParameterType::STRING],
        );
        $numbers = [];
        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $numbers[$id] = new OrderReference($found[$id]['number'], $found[$id]['full_name'], $found[$id]['email']);
            }
        }

        return $numbers;
    }
}

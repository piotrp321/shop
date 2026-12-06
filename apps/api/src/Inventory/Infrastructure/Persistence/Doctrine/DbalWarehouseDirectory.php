<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Persistence\Doctrine;

use App\Inventory\Application\Port\WarehouseDirectory;
use App\Inventory\Application\Query\WarehouseSummary;
use App\Inventory\Domain\Warehouse\WarehouseId;
use Doctrine\DBAL\Connection;

/**
 * At most Warehouse::LIMIT rows, read whole by the index (priority, code).
 */
final readonly class DbalWarehouseDirectory implements WarehouseDirectory
{
    private const string COLUMNS = 'id, code, name, priority, version';

    public function __construct(private Connection $connection)
    {
    }

    public function all(): array
    {
        return array_map(
            self::fromRow(...),
            $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM inventory_warehouse ORDER BY priority, code'),
        );
    }

    public function find(WarehouseId $id): ?WarehouseSummary
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM inventory_warehouse WHERE id = :id', ['id' => $id->toString()]);

        return false === $row ? null : self::fromRow($row);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function fromRow(array $row): WarehouseSummary
    {
        \assert(\is_string($row['id']) && \is_string($row['code']) && \is_string($row['name']) && \is_int($row['priority']) && \is_int($row['version']));

        return new WarehouseSummary($row['id'], $row['code'], $row['name'], $row['priority'], $row['version']);
    }
}

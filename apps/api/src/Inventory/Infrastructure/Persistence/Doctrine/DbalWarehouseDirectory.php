<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Persistence\Doctrine;

use App\Inventory\Application\Port\WarehouseDirectory;
use App\Inventory\Application\Query\VariantWarehouseStock;
use App\Inventory\Application\Query\WarehouseRef;
use App\Inventory\Application\Query\WarehouseSummary;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Warehouse\WarehouseId;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * At most Warehouse::LIMIT rows, read whole by the index (priority, code).
 */
final readonly class DbalWarehouseDirectory implements WarehouseDirectory
{
    private const string COLUMNS = 'id, code, name, priority, street, postal_code, city, contact_person, email, phone, version';

    public function __construct(private Connection $connection)
    {
    }

    public function idsOf(array $codes): array
    {
        if ([] === $codes) {
            return [];
        }
        $ids = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT code, id FROM inventory_warehouse WHERE code IN (:codes)',
            ['codes' => array_values(array_unique($codes))],
            ['codes' => ArrayParameterType::STRING],
        ) as $row) {
            \assert(\is_string($row['code']) && \is_string($row['id']));
            $ids[$row['code']] = $row['id'];
        }

        return $ids;
    }

    public function all(): array
    {
        return array_map(
            self::fromRow(...),
            $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM inventory_warehouse ORDER BY priority, code'),
        );
    }

    public function page(?WarehouseId $after, int $limit): array
    {
        $sql = 'SELECT '.self::COLUMNS.' FROM inventory_warehouse '.(null === $after ? '' : 'WHERE id > :after ').'ORDER BY id LIMIT :limit';
        $params = null === $after ? ['limit' => $limit] : ['after' => $after->toString(), 'limit' => $limit];

        return array_map(self::fromRow(...), $this->connection->fetchAllAssociative($sql, $params));
    }

    public function find(WarehouseId $id): ?WarehouseSummary
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM inventory_warehouse WHERE id = :id', ['id' => $id->toString()]);

        return false === $row ? null : self::fromRow($row);
    }

    /**
     * One read of the rows of the variants by the primary key (variant_id first), each joined to its warehouse by its key.
     */
    public function stockOf(array $variantIds): array
    {
        if ([] === $variantIds) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.variant_id, w.id, w.code, w.name, s.physical FROM inventory_warehouse_stock s JOIN inventory_warehouse w ON w.id = s.warehouse_id
             WHERE s.variant_id = ANY(CAST(:ids AS uuid[])) ORDER BY s.variant_id, w.priority, w.code',
            ['ids' => '{'.implode(',', array_map(static fn (VariantId $id): string => $id->toString(), $variantIds)).'}'],
        );

        $stock = [];
        foreach ($rows as $row) {
            \assert(\is_string($row['variant_id']) && \is_string($row['id']) && \is_string($row['code']) && \is_string($row['name']) && \is_int($row['physical']));
            $stock[$row['variant_id']][] = new VariantWarehouseStock(new WarehouseRef($row['id'], $row['code'], $row['name']), $row['physical']);
        }

        return $stock;
    }

    /**
     * One read by the primary key of the rows (variant_id first).
     */
    public function unitsOf(array $variantIds, ?WarehouseId $warehouse = null): array
    {
        if ([] === $variantIds) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT variant_id, warehouse_id, physical FROM inventory_warehouse_stock WHERE variant_id = ANY(CAST(:ids AS uuid[]))'
                .(null === $warehouse ? '' : ' AND warehouse_id = :warehouse'),
            ['ids' => '{'.implode(',', array_map(static fn (VariantId $id): string => $id->toString(), $variantIds)).'}']
                + (null === $warehouse ? [] : ['warehouse' => $warehouse->toString()]),
        );
        $units = [];
        foreach ($rows as $row) {
            \assert(\is_string($row['variant_id']) && \is_string($row['warehouse_id']) && \is_int($row['physical']));
            $units[$row['variant_id']][$row['warehouse_id']] = $row['physical'];
        }

        return $units;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function fromRow(array $row): WarehouseSummary
    {
        \assert(\is_string($row['id']) && \is_string($row['code']) && \is_string($row['name']) && \is_int($row['priority']) && \is_int($row['version']));

        $text = static fn (string $column): ?string => \is_string($row[$column]) ? $row[$column] : null;

        return new WarehouseSummary(
            $row['id'], $row['code'], $row['name'], $row['priority'],
            $text('street'), $text('postal_code'), $text('city'), $text('contact_person'), $text('email'), $text('phone'),
            $row['version'],
        );
    }
}

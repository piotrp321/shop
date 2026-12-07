<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\ORM\Mapping as ORM;

/**
 * Schema definition of the units of a variant in a warehouse, part of the StockItem aggregate: the sum of the rows of
 * a variant is `physical` of its stock record. DoctrineStockItemRepository reads and writes the rows with plain
 * statements (DBAL); this record is for doctrine:schema and the migrations. No foreign key to the stock record: the
 * row of a variant is written only under the lock of its stock record. The migration adds the CHECK physical ≥ 0.
 */
#[ORM\Entity]
#[ORM\Table(name: 'inventory_warehouse_stock')]
class WarehouseStockRecord
{
    public const string PHYSICAL_CHECK = 'inventory_warehouse_stock_physical_check';

    #[ORM\Column]
    public int $physical;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $variantId,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: WarehouseRecord::class)]
        #[ORM\JoinColumn(name: 'warehouse_id', referencedColumnName: 'id', nullable: false)]
        public readonly WarehouseRecord $warehouse,
    ) {
    }
}

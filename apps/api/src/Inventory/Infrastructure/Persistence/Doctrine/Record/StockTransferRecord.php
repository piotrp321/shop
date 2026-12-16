<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Schema definition of the StockTransfer aggregate; its lines are the StockTransferLineRecord rows of the same id.
 * DoctrineStockTransferRepository and DbalStockTransferReader read and write the rows with plain statements (DBAL);
 * this record is for doctrine:schema and the migrations. The number is an identity column given by the database; the
 * list of the panel pages by it (newest first), also within a status or a warehouse. The migration adds the CHECK of
 * two different warehouses.
 */
#[ORM\Entity]
#[ORM\Table(name: 'inventory_stock_transfer')]
#[ORM\UniqueConstraint(name: 'inventory_stock_transfer_number_key', columns: ['number'])]
#[ORM\UniqueConstraint(name: 'inventory_stock_transfer_idempotency_key_key', columns: ['idempotency_key'])]
#[ORM\Index(name: 'inventory_stock_transfer_status_number_idx', columns: ['status', 'number'])]
#[ORM\Index(name: 'inventory_stock_transfer_source_number_idx', columns: ['source_warehouse_id', 'number'])]
#[ORM\Index(name: 'inventory_stock_transfer_destination_number_idx', columns: ['destination_warehouse_id', 'number'])]
class StockTransferRecord
{
    #[ORM\Column(type: Types::BIGINT, insertable: false, updatable: false, generated: 'INSERT')]
    public int $number;

    #[ORM\Column(length: 100)]
    public string $idempotencyKey;

    #[ORM\Column(length: 16)]
    public string $status;

    #[ORM\ManyToOne(targetEntity: WarehouseRecord::class)]
    #[ORM\JoinColumn(name: 'source_warehouse_id', referencedColumnName: 'id', nullable: false)]
    public WarehouseRecord $sourceWarehouse;

    #[ORM\ManyToOne(targetEntity: WarehouseRecord::class)]
    #[ORM\JoinColumn(name: 'destination_warehouse_id', referencedColumnName: 'id', nullable: false)]
    public WarehouseRecord $destinationWarehouse;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $note;

    #[ORM\Column]
    public int $lineCount;

    #[ORM\Column]
    public int $totalQuantity;

    #[ORM\Column]
    public int $version;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    public ?string $createdBy;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $dispatchedAt;

    #[ORM\Column(nullable: true)]
    public ?string $dispatchedBy;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $receivedAt;

    #[ORM\Column(nullable: true)]
    public ?string $receivedBy;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $cancelledAt;

    #[ORM\Column(nullable: true)]
    public ?string $cancelledBy;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $id,
    ) {
    }
}

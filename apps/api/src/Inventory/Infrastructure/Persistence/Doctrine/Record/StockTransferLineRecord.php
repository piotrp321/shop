<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\ORM\Mapping as ORM;

/**
 * One line of a stock transfer: a variant (no foreign key to Catalog), its quantity and the SKU and names of the
 * variant when the transfer was created. Written with the transfer and never changed. The index of the variant finds
 * the open transfers of a variant that Catalog is about to delete (docs/features/stock-transfers/spec.md, T6).
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'inventory_stock_transfer_line')]
#[ORM\Index(name: 'inventory_stock_transfer_line_variant_idx', columns: ['variant_id'])]
class StockTransferLineRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: StockTransferRecord::class)]
        #[ORM\JoinColumn(name: 'transfer_id', referencedColumnName: 'id', nullable: false)]
        public readonly StockTransferRecord $transfer,
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $variantId,
        #[ORM\Column]
        public readonly int $quantity,
        #[ORM\Column(length: 100)]
        public readonly string $sku,
        #[ORM\Column(type: 'guid')]
        public readonly string $productId,
        #[ORM\Column(length: 255)]
        public readonly string $productName,
        #[ORM\Column(length: 255)]
        public readonly string $variantLabel,
    ) {
    }
}

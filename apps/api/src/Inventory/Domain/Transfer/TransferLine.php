<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Transfer;

use App\Inventory\Domain\Stock\VariantId;

/**
 * Units of one variant moved by a transfer, with the SKU and the names of the variant as Catalog had them when the
 * transfer was created (the transfer is a document: it keeps what the staff member saw).
 */
final readonly class TransferLine
{
    public function __construct(
        public VariantId $variantId,
        public int $quantity,
        public string $sku,
        public string $productId,
        public string $productName,
        public string $variantLabel,
    ) {
    }
}

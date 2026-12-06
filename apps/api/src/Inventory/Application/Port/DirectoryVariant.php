<?php

declare(strict_types=1);

namespace App\Inventory\Application\Port;

use App\Inventory\Domain\Stock\VariantId;

final readonly class DirectoryVariant
{
    /**
     * @param string $label the values of the variant joined by ", ", empty for the default variant
     * @param string $sku   the code of the seller in Catalog, empty when there is none
     */
    public function __construct(
        public VariantId $id,
        public string $label,
        public string $sku = '',
    ) {
    }
}

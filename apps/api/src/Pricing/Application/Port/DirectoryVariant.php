<?php

declare(strict_types=1);

namespace App\Pricing\Application\Port;

use App\Pricing\Domain\Price\VariantId;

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

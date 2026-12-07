<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * A variant of a {@see ProductExportRecord}.
 */
final readonly class ProductExportVariant
{
    /**
     * @param list<string> $optionValues the values of the product's axes, in their order
     */
    public function __construct(
        public string $id,
        public string $sku,
        public string $ean,
        public array $optionValues,
    ) {
    }
}

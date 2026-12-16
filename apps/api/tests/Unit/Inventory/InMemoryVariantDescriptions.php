<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory;

use App\Inventory\Application\Port\DescribedVariant;
use App\Inventory\Application\Port\VariantDescriptions;

final class InMemoryVariantDescriptions implements VariantDescriptions
{
    /** @var array<string, DescribedVariant> */
    private array $variants = [];

    public function add(string $variantId, string $sku): void
    {
        $this->variants[$variantId] = new DescribedVariant('product-'.$variantId, 'Produkt', '', $sku);
    }

    public function describe(array $ids): array
    {
        $described = [];
        foreach ($ids as $id) {
            if (isset($this->variants[$id->toString()])) {
                $described[$id->toString()] = $this->variants[$id->toString()];
            }
        }

        return $described;
    }
}

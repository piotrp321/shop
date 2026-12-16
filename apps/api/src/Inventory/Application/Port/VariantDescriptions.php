<?php

declare(strict_types=1);

namespace App\Inventory\Application\Port;

use App\Inventory\Domain\Stock\VariantId;

interface VariantDescriptions
{
    public const int MAX_VARIANTS = 1000;

    /**
     * The variants with their products, of drafts too (the panel moves the stock of a draft).
     *
     * @param list<VariantId> $ids 1 to 1000
     *
     * @return array<string, DescribedVariant> by variant id; a variant that does not exist in Catalog is absent
     */
    public function describe(array $ids): array;
}

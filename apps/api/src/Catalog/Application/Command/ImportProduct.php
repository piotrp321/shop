<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

/**
 * The whole target of one product of a CSV import (docs/features/csv-transfer/spec.md, I6): the caller merged the file
 * over the current data (I9), so the command carries every field. `productId` names the product the code has, or is the
 * id of a new one; the ids of new variants come from the caller too (UUIDv5 of the import, the code and the SKU), so a
 * repeated unit gives the same ids. The images are not part of it: the import keeps them as they are.
 * `version` is the version of the product the caller merged over; a product written since then is a conflict.
 */
final readonly class ImportProduct
{
    /**
     * @param list<array{name: string, value: string}>                                $parameters
     * @param list<string>                                                            $additionalCategoryIds
     * @param 'draft'|'published'                                                     $status
     * @param list<string>                                                            $variantAxes
     * @param list<array{id: string, values: list<string>, sku: string, ean: string}> $variants              every variant of the product, in their order
     */
    public function __construct(
        public string $productId,
        public bool $exists,
        public string $code,
        public string $name,
        public string $slug,
        public string $shortDescription,
        public string $brand,
        public string $description,
        public array $parameters,
        public string $mainCategoryId,
        public array $additionalCategoryIds,
        public string $taxClass,
        public string $status,
        public array $variantAxes,
        public array $variants,
        public ?string $actorId,
        public ?int $version = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Inventory\Application\Port;

/**
 * A product of Catalog with its variants.
 */
final readonly class DescribedProduct
{
    /**
     * @param list<DirectoryVariant> $variants in presentation order
     * @param ProductThumbnail|null  $image    the thumbnail, when it was asked for and the product has an image
     */
    public function __construct(
        public DirectoryProduct $product,
        public array $variants,
        public ?ProductThumbnail $image = null,
    ) {
    }
}

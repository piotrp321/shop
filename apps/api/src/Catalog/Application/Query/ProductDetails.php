<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * Everything the product page shows apart from the price and the stock (those come from the offer of the product).
 * `slug` is worked out from the name ({@see \App\Catalog\Application\Address\ProductSlug}), never stored.
 */
final readonly class ProductDetails
{
    /**
     * @param list<ProductParameterView>  $parameters  in presentation order
     * @param list<BreadcrumbItem>        $breadcrumb  categories from the root to the main category of the product
     * @param list<ImageView>             $images      all the images in position order, in the `product` size
     * @param list<ZoomImageView>         $zoomImages  the same images in the same order, in the `zoom` size
     * @param list<string>                $variantAxes names of the axes, in order
     * @param list<ProductDetailsVariant> $variants    in position order
     */
    public function __construct(
        public string $id,
        public int $publicId,
        public string $slug,
        public string $name,
        public string $shortDescription,
        public string $brand,
        public string $description,
        public array $parameters,
        public array $breadcrumb,
        public array $images,
        public array $zoomImages,
        public array $variantAxes,
        public array $variants,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\Application\Search;

use App\Catalog\Domain\Product\ProductCode;
use App\Catalog\Domain\Product\ProductId;

final readonly class ProductDocumentBuilder
{
    /**
     * Prices, what can be bought and the "from" price are copied from the offer, never computed here: the rule
     * belongs to the module of the offer, so the index agrees with the tile.
     *
     * @param ProductFacts|null       $facts   the offer of the product, null when the offer has none
     * @param int                     $version the version of the document in the index
     * @param ProductRatingFacts|null $rating  the published ratings of the product, null without one
     */
    public function build(ProductSearchSnapshot $snapshot, ?ProductFacts $facts, int $version, ?ProductRatingFacts $rating = null): ProductDocument
    {
        // Each path runs from the root to the category inclusive, so their union is every category of the
        // product plus all its ancestors; paths of categories in one subtree share their prefix.
        $ancestorIds = array_values(array_unique(array_merge(...$snapshot->categoryPaths)));

        $variants = [];
        foreach ($snapshot->variants as $variant) {
            // A variant the offer does not know has no price and cannot be bought.
            $offer = $facts->variants[$variant['id']] ?? null;
            $variants[] = new VariantDocument(
                $offer?->gross,
                $offer->purchasable ?? false,
                array_map(
                    static fn (string $axis, string $value): string => $axis.VariantDocument::OPTION_SEPARATOR.$value,
                    $snapshot->variantAxes,
                    $variant['values'],
                ),
            );
        }

        return new ProductDocument(
            $snapshot->id,
            $version,
            $snapshot->name,
            $snapshot->publicId,
            $snapshot->shortDescription,
            $snapshot->mainCategoryId,
            // The main category's path comes first in the snapshot.
            implode('/', $snapshot->categoryPaths[0]),
            [$snapshot->mainCategoryId, ...$snapshot->additionalCategoryIds],
            $ancestorIds,
            $snapshot->mainImage,
            $snapshot->categoryNames,
            $variants,
            $facts?->fromGross,
            $snapshot->status,
            $snapshot->updatedAt,
            $snapshot->productVersion,
            $snapshot->firstPublishedAt,
            $rating,
            '' === $snapshot->brand ? null : $snapshot->brand,
            $snapshot->filterableParameters,
            // A product stored without a code has the code of its id (CSV-TRANSFER, K3), so every document has one.
            $snapshot->code ?? ProductCode::ofId(ProductId::fromString($snapshot->id))->value(),
            $snapshot->mainCategoryName,
            $snapshot->skus,
        );
    }
}

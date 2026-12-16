<?php

declare(strict_types=1);

namespace App\Catalog\Application\Audit;

use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Product\Product;
use App\Catalog\Domain\Product\ProductImage;
use App\Catalog\Domain\Product\ProductParameter;
use App\Catalog\Domain\Product\ProductVariant;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resources of the catalog (docs/features/audit-log/spec.md, "Zawartość wpisu (D4)"): a product, a category
 * and a filterable parameter, with the values of their audit fields in the form of the API. The long description of a
 * product is written as a hash only, so an entry shows that it changed, not its HTML.
 */
final class CatalogAudit
{
    public static function product(): AuditResource
    {
        return new AuditResource('product', [
            'code', 'name', 'shortDescription', 'brand', 'descriptionHash', 'parameters', 'mainCategoryId',
            'additionalCategoryIds', 'taxClass', 'images', 'variantAxes', 'variants', 'status',
        ]);
    }

    public static function category(): AuditResource
    {
        return new AuditResource('category', ['name', 'slug', 'parentId', 'position']);
    }

    public static function filterableParameter(): AuditResource
    {
        return new AuditResource('filterable_parameter', ['name']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function productState(Product $product): array
    {
        return [
            'code' => $product->code()->value(),
            'name' => $product->name()->value(),
            'shortDescription' => $product->shortDescription()->value(),
            'brand' => $product->brand()->value(),
            'descriptionHash' => hash('sha256', $product->description()->value()),
            'parameters' => array_map(
                static fn (ProductParameter $parameter): array => ['name' => $parameter->name(), 'value' => $parameter->value()],
                $product->parameters()->toList(),
            ),
            'mainCategoryId' => $product->categories()->main()->toString(),
            'additionalCategoryIds' => array_map(
                static fn ($id): string => $id->toString(),
                $product->categories()->additional(),
            ),
            'taxClass' => $product->taxClass()->value,
            'images' => array_map(
                static fn (ProductImage $image): array => ['key' => $image->key()->toString(), 'alt' => $image->alt()],
                $product->images()->toList(),
            ),
            'variantAxes' => $product->variantAxes()->names(),
            'variants' => array_map(
                static fn (ProductVariant $variant): array => [
                    'id' => $variant->id()->toString(),
                    'sku' => $variant->sku()?->value(),
                    'ean' => $variant->ean()?->value(),
                    'values' => $variant->values()->toList(),
                ],
                $product->variants()->toList(),
            ),
            'status' => $product->status()->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function categoryState(Category $category): array
    {
        return [
            'name' => $category->name()->value(),
            'slug' => $category->slug()->value(),
            'parentId' => $category->parentId()?->toString(),
            'position' => $category->position(),
        ];
    }
}

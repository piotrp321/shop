<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Domain\Product\ProductId;
use App\Catalog\Domain\Product\VariantId;

/**
 * What other modules need to know about variants, read straight from the Catalog tables. Every method is one read and
 * answers for drafts too; `published` tells the queries of the store which rows to leave out.
 */
interface VariantSource
{
    /**
     * A variant that does not exist is left out, the order is unspecified. The main image is the first of the
     * images of the product.
     *
     * @param list<VariantId> $ids
     *
     * @return list<array{id: string, productId: string, name: string, values: list<string>, mainImage: array{key: string, alt: string}|null, published: bool, sku: string|null}>
     */
    public function summaries(array $ids): array;

    /**
     * @return array{id: string, productId: string, taxClass: string}|null
     */
    public function find(VariantId $id): ?array;

    /**
     * find() for many variants in one read. A variant that does not exist is left out, the order is unspecified.
     *
     * @param list<VariantId> $ids
     *
     * @return list<array{id: string, productId: string, taxClass: string}>
     */
    public function findMany(array $ids): array;

    /**
     * A product that does not exist is left out, the order of products is unspecified; the variants of a product
     * are in position order. The main image is the first of the images of the product.
     *
     * Without $withDetails the name is '' and the main image null: the statement then does not read the wide columns of
     * the products (the offers of the store need neither).
     *
     * @param list<ProductId> $ids
     *
     * @return list<array{productId: string, name: string, axes: list<string>, taxClass: string, published: bool, mainImage: array{key: string, alt: string}|null, variants: list<array{id: string, values: list<string>, sku: string}>}> an empty SKU: the variant has none
     */
    public function ofProducts(array $ids, bool $withDetails = true): array;

    /**
     * The variants of SKUs as stored (CodeText), of drafts too; a SKU of no variant is left out.
     *
     * @param list<string> $skus
     *
     * @return array<string, string> the variant id by SKU
     */
    public function idsBySku(array $skus): array;

    /**
     * @param int $limit at least 1
     *
     * @return list<array{id: string, productName: string, values: list<string>, taxClass: string}> ordered by id, starting after $after
     */
    public function page(?VariantId $after, int $limit): array;
}

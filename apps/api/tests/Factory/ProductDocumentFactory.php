<?php

declare(strict_types=1);

namespace App\Tests\Factory;

use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Domain\Product\ProductStatus;
use Zenstruck\Foundry\ObjectFactory;

/**
 * Builds search index documents (the read model), published unless the status says otherwise. The category fields
 * are given by the test.
 *
 * @extends ObjectFactory<ProductDocument>
 */
final class ProductDocumentFactory extends ObjectFactory
{
    public static function class(): string
    {
        return ProductDocument::class;
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaults(): array
    {
        $main = self::faker()->uuid();

        return [
            'id' => self::faker()->uuid(),
            'version' => 1,
            'name' => self::faker()->words(3, true),
            'publicId' => self::faker()->unique()->numberBetween(1, 2_000_000_000),
            'shortDescription' => self::faker()->sentence(),
            'mainCategoryId' => $main,
            'mainCategoryPath' => $main,
            'categoryIds' => [$main],
            'categoryAncestorIds' => [$main],
            'mainImage' => null,
            'categoryNames' => [],
            'variants' => [],
            'fromGross' => null,
            'status' => ProductStatus::Published,
        ];
    }
}

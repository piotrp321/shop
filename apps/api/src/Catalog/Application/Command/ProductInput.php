<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Application\Port\ProductImageStorage;
use App\Catalog\Application\Port\ProductImageStorageUnavailable;
use App\Catalog\Domain\Category\CategoryId;
use App\Catalog\Domain\Category\CategoryNotFound;
use App\Catalog\Domain\Category\CategoryRepository;
use App\Catalog\Domain\Product\ImageKey;
use App\Catalog\Domain\Product\ImageNotFound;
use App\Catalog\Domain\Product\ProductCategories;
use App\Catalog\Domain\Product\ProductId;
use App\Catalog\Domain\Product\ProductImage;
use App\Catalog\Domain\Product\ProductImages;
use App\Catalog\Domain\Product\ProductParameter;
use App\Catalog\Domain\Product\ProductParameters;
use App\Catalog\Domain\Product\ProductRepository;
use App\Catalog\Domain\Product\ProductVariants;
use App\Catalog\Domain\Product\Sku;
use App\Catalog\Domain\Product\SkuUsedByAnotherProduct;
use App\Catalog\Domain\Product\UnknownCategory;

/**
 * Turns the data of a product write (CreateProduct, EditProduct) into the values of the domain.
 */
final readonly class ProductInput
{
    public function __construct(private CategoryRepository $categories, private ProductImageStorage $imageStorage)
    {
    }

    /**
     * @param list<array{name: string, value: string}> $parameters in presentation order
     *
     * @throws \InvalidArgumentException
     */
    public static function parameters(array $parameters): ProductParameters
    {
        return ProductParameters::create(array_map(
            static fn (array $parameter): ProductParameter => ProductParameter::of($parameter['name'], $parameter['value']),
            $parameters,
        ));
    }

    /**
     * The check of the SKUs of a write against the variants of the other products, before anything is saved. The variants
     * of the product itself are not taken, so the codes of two of them may be swapped and a repeated write is a conflict
     * of the version, not of the SKU. A write that passed it may still lose a race: the unique index decides then.
     *
     * @param array<string, string>|null $owners the product id by stored SKU, read beforehand for the SKUs of many
     *                                           writes (ProductRepository::ownersOfSkus()); null reads them here
     *
     * @throws SkuUsedByAnotherProduct at the first row whose SKU another product has
     */
    public static function refuseSkusOfOtherProducts(ProductRepository $products, ProductId $product, ProductVariants $variants, ?array $owners = null): void
    {
        $skus = [];
        foreach ($variants->toList() as $variant) {
            if (null !== $variant->sku()) {
                $skus[] = $variant->sku();
            }
        }
        if ([] === $skus) {
            return;
        }

        // Looked up by key: a SKU of digits only is an int key of $owners (PHP), so its keys are never compared as text.
        $taken = null === $owners ? array_map(static fn (Sku $sku): string => $sku->value(), $products->skusOfOtherProducts($product, $skus)) : [];
        foreach ($variants->toList() as $index => $variant) {
            $sku = $variant->sku()?->value();
            if (null === $sku) {
                continue;
            }
            $usedElsewhere = null === $owners
                ? \in_array($sku, $taken, true)
                : isset($owners[$sku]) && $owners[$sku] !== $product->toString();
            if ($usedElsewhere) {
                throw new SkuUsedByAnotherProduct($index);
            }
        }
    }

    /**
     * Every category is locked against its delete until the end of the transaction of the write (a key share lock on
     * its row), so the delete of a category either counts this product or waits and the write then fails on the
     * missing category, never on the foreign key.
     *
     * A check that writes nothing gives the categories that exist, read beforehand for many products without a lock
     * (CategoryRepository::existing()): outside the transaction of a write no lock would be held anyway.
     *
     * @param list<string>             $additionalCategoryIds
     * @param array<string, true>|null $existing              the ids of the categories that exist; null locks them
     *
     * @throws UnknownCategory when the main or an additional category does not exist (the position of the additional one)
     */
    public function categories(string $mainCategoryId, array $additionalCategoryIds, ?array $existing = null): ProductCategories
    {
        $categories = ProductCategories::create(
            CategoryId::fromString($mainCategoryId),
            array_map(CategoryId::fromString(...), $additionalCategoryIds),
        );
        $this->requireCategory($categories->main(), null, $existing);
        foreach ($categories->additional() as $index => $categoryId) {
            $this->requireCategory($categoryId, $index, $existing);
        }

        return $categories;
    }

    /**
     * @param array<string, true>|null $existing
     */
    private function requireCategory(CategoryId $id, ?int $index, ?array $existing): void
    {
        if (null !== $existing) {
            if (!isset($existing[$id->toString()])) {
                throw new UnknownCategory($index);
            }

            return;
        }
        try {
            $this->categories->lockForAssignment($id);
        } catch (CategoryNotFound) {
            throw new UnknownCategory($index);
        }
    }

    /**
     * The originals are asked for last, after every rule of the images that needs no storage.
     *
     * @param list<array{key: string, alt: string}> $images in position order
     *
     * @throws ImageNotFound                  when an original is not stored (the position of the first one)
     * @throws ProductImageStorageUnavailable
     */
    public function images(array $images): ProductImages
    {
        $list = [];
        foreach ($images as $position => $image) {
            $list[] = ProductImage::of(ImageKey::fromString($image['key']), $image['alt'], $position);
        }

        $images = ProductImages::fromList($list);
        foreach ($images->toList() as $image) {
            if (!$this->imageStorage->exists($image->key()->toString())) {
                throw new ImageNotFound($image->position());
            }
        }

        return $images;
    }
}

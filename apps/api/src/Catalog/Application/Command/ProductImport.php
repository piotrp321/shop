<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Application\Event\IntegrationEvents;
use App\Catalog\Application\Port\Clock;
use App\Catalog\Application\Port\ProductImageStorage;
use App\Catalog\Application\Port\SearchIndexRebuildLock;
use App\Catalog\Application\Search\SearchIndexRebuildRunning;
use App\Catalog\Domain\Category\CategoryRepository;
use App\Catalog\Domain\Product\DuplicateVariantValues;
use App\Catalog\Domain\Product\Ean;
use App\Catalog\Domain\Product\InvalidProductVariants;
use App\Catalog\Domain\Product\InvalidVariantAxes;
use App\Catalog\Domain\Product\InvalidVariantValues;
use App\Catalog\Domain\Product\Product;
use App\Catalog\Domain\Product\ProductBrand;
use App\Catalog\Domain\Product\ProductCode;
use App\Catalog\Domain\Product\ProductCodeAlreadyTaken;
use App\Catalog\Domain\Product\ProductDescription;
use App\Catalog\Domain\Product\ProductId;
use App\Catalog\Domain\Product\ProductImages;
use App\Catalog\Domain\Product\ProductModifiedConcurrently;
use App\Catalog\Domain\Product\ProductName;
use App\Catalog\Domain\Product\ProductNotFound;
use App\Catalog\Domain\Product\ProductNotPublishable;
use App\Catalog\Domain\Product\ProductRepository;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Domain\Product\ProductVariant;
use App\Catalog\Domain\Product\ProductVariants;
use App\Catalog\Domain\Product\ShortDescription;
use App\Catalog\Domain\Product\Sku;
use App\Catalog\Domain\Product\SkuRepeated;
use App\Catalog\Domain\Product\SkuUsedByAnotherProduct;
use App\Catalog\Domain\Product\SlugAlreadyTaken;
use App\Catalog\Domain\Product\SlugLocked;
use App\Catalog\Domain\Product\SlugRequired;
use App\Catalog\Domain\Product\TaxClassCode;
use App\Catalog\Domain\Product\UnknownCategory;
use App\Catalog\Domain\Product\VariantAxes;
use App\Catalog\Domain\Product\VariantId;
use App\Catalog\Domain\Product\VariantIdentityLocked;
use App\Catalog\Domain\Product\VariantValues;
use App\Shared\Domain\Event\DomainEventPublisher;

/**
 * One product of a CSV import (I6, D6) by the rules of the aggregate: creates it as a draft and publishes it, or edits it
 * with its own images and sets its status. The same steps check a unit without a write (I3), so the validation of a
 * file and its execution give the same errors. A target equal to the current product is saved nowhere (I10).
 */
final readonly class ProductImport
{
    public const string CREATED = 'created';
    public const string CHANGED = 'changed';
    public const string UNCHANGED = 'unchanged';

    private ProductInput $input;

    public function __construct(
        private ProductRepository $products,
        CategoryRepository $categories,
        ProductImageStorage $imageStorage,
        private DomainEventPublisher $events,
        private Clock $clock,
        private SearchIndexRebuildLock $rebuildLock,
    ) {
        $this->input = new ProductInput($categories, $imageStorage);
    }

    /**
     * @param bool $write false checks the product and saves nothing
     *
     * @return self::CREATED|self::CHANGED|self::UNCHANGED
     *
     * @throws ProductModifiedConcurrently                                                           when a product changed since the caller read it (also a variant added in the meantime)
     * @throws ProductNotFound                                                                       when the product the caller read is gone
     * @throws ProductCodeAlreadyTaken                                                               when another product took the code of a new one in the meantime
     * @throws UnknownCategory
     * @throws SlugRequired
     * @throws SlugLocked
     * @throws SlugAlreadyTaken
     * @throws InvalidVariantAxes|InvalidVariantValues|InvalidProductVariants|DuplicateVariantValues
     * @throws SkuRepeated
     * @throws SkuUsedByAnotherProduct
     * @throws ProductNotPublishable
     * @throws VariantIdentityLocked
     * @throws SearchIndexRebuildRunning                                                             when a new product is written while the search index is rebuilt
     */
    public function run(ImportProduct $command, bool $write): string
    {
        $now = $this->clock->now();
        $id = ProductId::fromString($command->productId);
        $categories = $this->input->categories($command->mainCategoryId, $command->additionalCategoryIds);
        $variants = ProductVariants::create(
            VariantAxes::fromList($command->variantAxes),
            array_map(
                static fn (array $variant): ProductVariant => new ProductVariant(VariantId::fromString($variant['id']), VariantValues::fromList($variant['values']), Sku::optional($variant['sku']), Ean::optional($variant['ean'])),
                $command->variants,
            ),
        );
        ProductInput::refuseSkusOfOtherProducts($this->products, $id, $variants);

        if (!$command->exists) {
            if ($write && !$this->rebuildLock->tryShareInTransaction()) {
                throw new SearchIndexRebuildRunning();
            }
            $product = Product::create(
                $id,
                ProductCode::optional($command->code),
                ProductName::of($command->name),
                ProductInput::slug($command->slug, $command->name),
                ShortDescription::of($command->shortDescription),
                ProductBrand::of($command->brand),
                ProductDescription::of($command->description),
                ProductInput::parameters($command->parameters),
                $categories,
                TaxClassCode::from($command->taxClass),
                ProductImages::fromList([]),
                $variants,
                ProductStatus::Draft,
                $now,
            );
            $this->setStatus($product, $command->status, $now);
            $this->refuseTakenSlug($product, $write);
            if ($write) {
                $this->products->save($product, null, $command->actorId, $now);
                $this->events->publish(...IntegrationEvents::translate($product->releaseEvents()));
            }

            return self::CREATED;
        }

        $product = $this->products->get($id);
        // The fields the file lacks come from the read of the caller: a write since then would be overwritten.
        if (null !== $command->version && $product->version() !== $command->version) {
            throw new ProductModifiedConcurrently();
        }
        $before = self::state($product);
        // The variants of the command are all the variants the caller read: one added since then is not in them.
        $kept = array_map(static fn (ProductVariant $variant): string => $variant->id()->toString(), $variants->toList());
        foreach ($product->variants()->toList() as $variant) {
            if (!\in_array($variant->id()->toString(), $kept, true)) {
                throw new ProductModifiedConcurrently();
            }
        }
        $version = $product->version();
        $product->edit(
            ProductName::of($command->name),
            '' === $command->slug && $product->isSlugLocked() ? $product->slug() : ProductInput::slug($command->slug, $command->name),
            ShortDescription::of($command->shortDescription),
            ProductBrand::of($command->brand),
            ProductDescription::of($command->description),
            ProductInput::parameters($command->parameters),
            $categories,
            TaxClassCode::from($command->taxClass),
            $product->images(),
            $variants,
            [],
            $now,
        );
        $this->setStatus($product, $command->status, $now);
        if (self::state($product) === $before) {
            return self::UNCHANGED;
        }
        $this->refuseTakenSlug($product, $write);
        if ($write) {
            $this->products->save($product, $version, $command->actorId, $now);
            $this->events->publish(...IntegrationEvents::translate($product->releaseEvents()));
        }

        return self::CHANGED;
    }

    /**
     * The unique index refuses a taken slug at save; a check that saves nothing asks for it (the same error, I3).
     *
     * @throws SlugAlreadyTaken
     */
    private function refuseTakenSlug(Product $product, bool $write): void
    {
        if (!$write && $this->products->slugTakenByAnotherProduct($product->id(), $product->slug())) {
            throw new SlugAlreadyTaken();
        }
    }

    /**
     * @param 'draft'|'published' $status
     *
     * @throws ProductNotPublishable
     */
    private function setStatus(Product $product, string $status, \DateTimeImmutable $now): void
    {
        if (ProductStatus::Published->value === $status) {
            $product->publish($now);
        } else {
            $product->unpublish($now);
        }
    }

    /**
     * What an import may change, as stored values: equal states need no write.
     *
     * @return array<string, mixed>
     */
    private static function state(Product $product): array
    {
        return [
            'name' => $product->name()->value(),
            'slug' => $product->slug()->value(),
            'shortDescription' => $product->shortDescription()->value(),
            'brand' => $product->brand()->value(),
            'description' => $product->description()->value(),
            'parameters' => array_map(static fn ($parameter): array => [$parameter->name(), $parameter->value()], $product->parameters()->toList()),
            // The order of the additional categories is not stored (they are read by id).
            'categories' => [$product->categories()->main()->toString(), ...self::sorted(array_map(static fn ($category): string => $category->toString(), $product->categories()->additional()))],
            'taxClass' => $product->taxClass()->value,
            'status' => $product->status()->value,
            'axes' => $product->variantAxes()->names(),
            'variants' => array_map(static fn (ProductVariant $variant): array => [
                $variant->id()->toString(), $variant->values()->toList(), $variant->sku()?->value(), $variant->ean()?->value(),
            ], $product->variants()->toList()),
        ];
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}

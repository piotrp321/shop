<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Catalog;

use App\Catalog\Application\Query\BackofficeCategoryView;
use App\Catalog\Application\Query\BackofficeOfferFilter;
use App\Catalog\Application\Query\BackofficeProduct;
use App\Catalog\Application\Query\BackofficeProductPage;
use App\Catalog\Application\Query\GetBackofficeCategory;
use App\Catalog\Application\Query\InvalidProductCursor;
use App\Catalog\Application\Query\ListProductVariants;
use App\Catalog\Application\Query\ProductSnapshotPage;
use App\Catalog\Application\Query\ProductVariantList;
use App\Catalog\Application\Query\ReadProductSnapshot;
use App\Catalog\Application\Query\ReleaseProductSnapshot;
use App\Catalog\Application\Query\SearchBackofficeProducts;
use App\Catalog\Application\Query\VariantOption;
use App\Pricing\Application\Port\CatalogSnapshots;
use App\Pricing\Application\Port\CategoryNotFound;
use App\Pricing\Application\Port\DescribedProduct;
use App\Pricing\Application\Port\DirectoryPage;
use App\Pricing\Application\Port\DirectoryProduct;
use App\Pricing\Application\Port\DirectoryVariant;
use App\Pricing\Application\Port\InvalidPriceListCursor;
use App\Pricing\Application\Port\ProductDirectory;
use App\Pricing\Application\Port\ProductTaxClass;
use App\Pricing\Application\Port\SnapshotPage;
use App\Pricing\Domain\Price\ProductId;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Tax\TaxClass;
use App\Shared\Domain\Exception\NotFound;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Finds products through Catalog's search query and their variants and tax class through ListProductVariants (drafts
 * included), on the query bus. Catalog's tax class codes become Pricing's TaxClass, its not-found and cursor errors Pricing's own
 * exceptions. Other errors (an out-of-range term or page size, too many products) pass on. The snapshots of the export go
 * through Catalog's ReadProductSnapshot and ReleaseProductSnapshot, the products of a page through ListProductVariants.
 */
final class QueryBusProductDirectory implements ProductDirectory, CatalogSnapshots
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function page(?string $term, ?string $categoryId, ?string $after, int $perPage, ?string $sort = null): DirectoryPage
    {
        try {
            $page = $this->handle(new SearchBackofficeProducts($term, $categoryId, $after, $perPage, null, $sort));
        } catch (NotFound) {
            throw new CategoryNotFound();
        } catch (InvalidProductCursor) {
            throw new InvalidPriceListCursor();
        }
        \assert($page instanceof BackofficeProductPage);

        return new DirectoryPage(
            array_map(
                static fn (BackofficeProduct $product): DirectoryProduct => new DirectoryProduct(ProductId::fromString($product->id), $product->name, TaxClass::fromString($product->taxClass)),
                $page->items,
            ),
            $page->next,
            $page->total,
            $page->degraded,
        );
    }

    public function variantsOf(array $productIds): array
    {
        $variants = [];
        foreach ($this->variantLists($productIds) as $list) {
            $variants[$list->productId] = array_map(
                static fn (VariantOption $variant): DirectoryVariant => new DirectoryVariant(VariantId::fromString($variant->variantId), $variant->label, $variant->sku),
                $list->variants,
            );
        }

        return $variants;
    }

    public function describe(ProductId $productId): ?DescribedProduct
    {
        $list = $this->variantLists([$productId])[0] ?? null;

        return null === $list ? null : self::described($list);
    }

    public function read(?string $term, ?string $categoryId, ?string $status, bool $withoutImages, ?array $cursor, int $limit, ?bool $purchasable = null, ?int $priceMin = null, ?int $priceMax = null, array $brands = []): SnapshotPage
    {
        $page = $this->handle(new ReadProductSnapshot($term, $categoryId, $status, $withoutImages, $cursor, $limit, new BackofficeOfferFilter($purchasable, $priceMin, $priceMax, $brands)));
        \assert($page instanceof ProductSnapshotPage);

        $described = [];
        foreach (array_chunk($page->productIds, ListProductVariants::MAX_PRODUCTS) as $ids) {
            foreach ($this->variantLists(array_map(ProductId::fromString(...), $ids)) as $list) {
                $described[$list->productId] = self::described($list);
            }
        }
        // A product deleted after the snapshot was opened is left out.
        $products = [];
        foreach ($page->productIds as $id) {
            if (isset($described[$id])) {
                $products[] = $described[$id];
            }
        }

        return new SnapshotPage($products, $page->cursor, $page->ended);
    }

    public function release(array $cursor): void
    {
        $this->handle(new ReleaseProductSnapshot($cursor));
    }

    public function categoryName(string $categoryId): string
    {
        try {
            $category = $this->handle(new GetBackofficeCategory($categoryId));
        } catch (NotFound) {
            throw new CategoryNotFound();
        }
        \assert($category instanceof BackofficeCategoryView);

        return $category->name;
    }

    private static function described(ProductVariantList $list): DescribedProduct
    {
        return new DescribedProduct(
            new DirectoryProduct(ProductId::fromString($list->productId), $list->productName, TaxClass::fromString($list->taxClass)),
            array_map(
                static fn (VariantOption $variant): DirectoryVariant => new DirectoryVariant(VariantId::fromString($variant->variantId), $variant->label, $variant->sku),
                $list->variants,
            ),
        );
    }

    public function taxClassOf(ProductId $productId): ?ProductTaxClass
    {
        $list = $this->variantLists([$productId])[0] ?? null;

        return null === $list ? null : new ProductTaxClass(
            $productId,
            TaxClass::fromString($list->taxClass),
            array_map(static fn (VariantOption $variant): VariantId => VariantId::fromString($variant->variantId), $list->variants),
        );
    }

    /**
     * @param list<ProductId> $productIds
     *
     * @return list<ProductVariantList>
     */
    private function variantLists(array $productIds): array
    {
        // The panel lists drafts too: their prices and stock are set before the publication, and so are repriced.
        $lists = $this->handle(new ListProductVariants(array_map(static fn (ProductId $id): string => $id->toString(), $productIds), includeDrafts: true));
        \assert(\is_array($lists));

        return array_map(static function (mixed $list): ProductVariantList {
            \assert($list instanceof ProductVariantList);

            return $list;
        }, array_values($lists));
    }
}

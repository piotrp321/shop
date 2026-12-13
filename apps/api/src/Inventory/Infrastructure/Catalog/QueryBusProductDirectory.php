<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Catalog;

use App\Catalog\Application\Query\BackofficeCategoryView;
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
use App\Inventory\Application\Port\CatalogSnapshots;
use App\Inventory\Application\Port\CategoryNotFound;
use App\Inventory\Application\Port\DescribedProduct;
use App\Inventory\Application\Port\DirectoryPage;
use App\Inventory\Application\Port\DirectoryProduct;
use App\Inventory\Application\Port\DirectoryVariant;
use App\Inventory\Application\Port\InvalidStockListCursor;
use App\Inventory\Application\Port\ProductDirectory;
use App\Inventory\Application\Port\ProductThumbnail;
use App\Inventory\Application\Port\SnapshotPage;
use App\Inventory\Domain\Stock\ProductId;
use App\Inventory\Domain\Stock\VariantId;
use App\Shared\Domain\Exception\NotFound;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Finds products through Catalog's search query and their variants through ListProductVariants (drafts included), on
 * the query bus. Catalog's not-found and cursor errors become Inventory's own exceptions. Other errors (an out-of-range
 * term or page size, too many products) pass on. The snapshots of the export go through Catalog's ReadProductSnapshot and
 * ReleaseProductSnapshot, the products of a page through ListProductVariants.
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
            throw new InvalidStockListCursor();
        }
        \assert($page instanceof BackofficeProductPage);

        return new DirectoryPage(
            array_map(
                static fn (BackofficeProduct $product): DirectoryProduct => new DirectoryProduct(ProductId::fromString($product->id), $product->name),
                $page->items,
            ),
            $page->next,
            $page->total,
            $page->degraded,
        );
    }

    public function variantsOf(array $productIds): array
    {
        return array_map(static fn (DescribedProduct $product): array => $product->variants, $this->describe($productIds));
    }

    public function describe(array $productIds, bool $withImages = false): array
    {
        // The panel lists drafts too: their prices and stock are set before the publication.
        $lists = $this->handle(new ListProductVariants(array_map(static fn (ProductId $id): string => $id->toString(), $productIds), includeDrafts: true, withImages: $withImages));
        \assert(\is_array($lists));

        $described = [];
        foreach ($lists as $list) {
            \assert($list instanceof ProductVariantList);
            $described[$list->productId] = new DescribedProduct(
                new DirectoryProduct(ProductId::fromString($list->productId), $list->productName),
                array_map(
                    static fn (VariantOption $variant): DirectoryVariant => new DirectoryVariant(VariantId::fromString($variant->variantId), $variant->label, $variant->sku),
                    $list->variants,
                ),
                null === $list->image ? null : new ProductThumbnail($list->image->alt, $list->image->variants),
            );
        }

        return $described;
    }

    public function read(?string $term, ?string $categoryId, ?array $cursor, int $limit): SnapshotPage
    {
        $page = $this->handle(new ReadProductSnapshot($term, $categoryId, null, false, $cursor, $limit));
        \assert($page instanceof ProductSnapshotPage);

        $described = [];
        foreach (array_chunk($page->productIds, ListProductVariants::MAX_PRODUCTS) as $ids) {
            $described = [...$described, ...$this->describe(array_map(ProductId::fromString(...), $ids))];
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
}

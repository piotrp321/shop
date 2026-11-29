<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Catalog;

use App\Catalog\Application\Query\BackofficeProduct;
use App\Catalog\Application\Query\BackofficeProductPage;
use App\Catalog\Application\Query\InvalidProductCursor;
use App\Catalog\Application\Query\ListProductVariants;
use App\Catalog\Application\Query\ProductVariantList;
use App\Catalog\Application\Query\SearchBackofficeProducts;
use App\Catalog\Application\Query\VariantOption;
use App\Pricing\Application\Port\CategoryNotFound;
use App\Pricing\Application\Port\DescribedProduct;
use App\Pricing\Application\Port\DirectoryPage;
use App\Pricing\Application\Port\DirectoryProduct;
use App\Pricing\Application\Port\DirectoryVariant;
use App\Pricing\Application\Port\InvalidPriceListCursor;
use App\Pricing\Application\Port\ProductDirectory;
use App\Pricing\Application\Port\ProductTaxClass;
use App\Pricing\Domain\Price\ProductId;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Tax\TaxClass;
use App\Shared\Domain\Exception\NotFound;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Finds products through Catalog's search query and their variants and tax class through ListProductVariants (drafts
 * included), on the query bus. Catalog's tax class codes become Pricing's TaxClass, its not-found and cursor errors Pricing's own
 * exceptions. Other errors (an out-of-range term or page size, too many products) pass on.
 */
final class QueryBusProductDirectory implements ProductDirectory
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
        } catch (HandlerFailedException $failure) {
            // The bus wraps what the handler threw.
            $wrapped = $failure->getWrappedExceptions();
            $cause = 1 === \count($wrapped) ? $wrapped[array_key_first($wrapped)] : $failure;

            throw match (true) {
                $cause instanceof NotFound => new CategoryNotFound(),
                $cause instanceof InvalidProductCursor => new InvalidPriceListCursor(),
                default => $cause,
            };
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
                static fn (VariantOption $variant): DirectoryVariant => new DirectoryVariant(VariantId::fromString($variant->variantId), $variant->label),
                $list->variants,
            );
        }

        return $variants;
    }

    public function describe(ProductId $productId): ?DescribedProduct
    {
        $list = $this->variantLists([$productId])[0] ?? null;

        return null === $list ? null : new DescribedProduct(
            new DirectoryProduct($productId, $list->productName, TaxClass::fromString($list->taxClass)),
            array_map(
                static fn (VariantOption $variant): DirectoryVariant => new DirectoryVariant(VariantId::fromString($variant->variantId), $variant->label),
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
        try {
            // The panel lists drafts too: their prices and stock are set before the publication, and so are repriced.
            $lists = $this->handle(new ListProductVariants(array_map(static fn (ProductId $id): string => $id->toString(), $productIds), includeDrafts: true));
        } catch (HandlerFailedException $failure) {
            $wrapped = $failure->getWrappedExceptions();

            throw 1 === \count($wrapped) ? $wrapped[array_key_first($wrapped)] : $failure;
        }
        \assert(\is_array($lists));

        return array_map(static function (mixed $list): ProductVariantList {
            \assert($list instanceof ProductVariantList);

            return $list;
        }, array_values($lists));
    }
}

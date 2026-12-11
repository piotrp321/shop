<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Catalog;

use App\Catalog\Application\Query\GetVariant;
use App\Catalog\Application\Query\GetVariants;
use App\Catalog\Application\Query\ListProductVariants;
use App\Catalog\Application\Query\ListVariantIdentities;
use App\Catalog\Application\Query\ProductVariantList;
use App\Catalog\Application\Query\VariantIdentity;
use App\Catalog\Application\Query\VariantInfo;
use App\Inventory\Application\Port\CatalogVariant;
use App\Inventory\Application\Port\DescribedVariant;
use App\Inventory\Application\Port\VariantCatalog;
use App\Inventory\Application\Port\VariantDescriptions;
use App\Inventory\Application\Port\VariantsForInventory;
use App\Inventory\Domain\Stock\VariantId;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Asks Catalog about variants through its queries on the query bus, the one dependency of Inventory on Catalog.
 */
final class QueryBusCatalogVariants implements VariantCatalog, VariantsForInventory, VariantDescriptions
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function exists(VariantId $id): bool
    {
        $variant = $this->ask(new GetVariant($id->toString()));
        \assert(null === $variant || $variant instanceof VariantInfo);

        return null !== $variant;
    }

    public function page(?VariantId $after, int $limit): array
    {
        $batch = $this->ask(new ListVariantIdentities($after?->toString(), $limit));
        \assert(\is_array($batch));

        return array_values(array_map(static function (mixed $variant): CatalogVariant {
            \assert($variant instanceof VariantIdentity);

            return new CatalogVariant(VariantId::fromString($variant->variantId), $variant->key);
        }, $batch));
    }

    /**
     * One GetVariants for the products of the variants, then one ListProductVariants for each 100 of the products.
     */
    public function describe(array $ids): array
    {
        $variants = $this->ask(new GetVariants(array_map(static fn (VariantId $id): string => $id->toString(), $ids)));
        \assert(\is_array($variants));
        $wanted = [];
        $productIds = [];
        foreach ($variants as $variant) {
            \assert($variant instanceof VariantInfo);
            $wanted[strtolower($variant->variantId)] = true;
            $productIds[$variant->productId] = true;
        }

        $described = [];
        foreach (array_chunk(array_keys($productIds), ListProductVariants::MAX_PRODUCTS) as $chunk) {
            $lists = $this->ask(new ListProductVariants(array_map(strval(...), $chunk), includeDrafts: true));
            \assert(\is_array($lists));
            foreach ($lists as $list) {
                \assert($list instanceof ProductVariantList);
                foreach ($list->variants as $option) {
                    $id = strtolower($option->variantId);
                    if (isset($wanted[$id])) {
                        $described[$id] = new DescribedVariant($list->productId, $list->productName, $option->label, $option->sku);
                    }
                }
            }
        }

        return $described;
    }

    private function ask(object $query): mixed
    {
        return $this->handle($query);
    }
}

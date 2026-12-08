<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\DescribedProduct;
use App\Inventory\Application\Port\DirectoryVariant;
use App\Inventory\Domain\Stock\AvailabilityLevel;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockItemRepository;

/**
 * The products of Catalog with the stocks of all their variants, read with one query: the rows of the stock list and of its
 * export. A variant without a stored stock is listed without one; a stored stock, even an empty one at version 0, is
 * listed as it is, so that a correction can be based on its version.
 */
final readonly class StockListItems
{
    public function __construct(private StockItemRepository $stock)
    {
    }

    /**
     * @param list<DescribedProduct> $products
     * @param AvailabilityLevel|null $level    the level of the list: its variants are marked
     *
     * @return list<StockListItem>
     */
    public function of(array $products, ?AvailabilityLevel $level = null): array
    {
        $variantIds = [];
        foreach ($products as $described) {
            foreach ($described->variants as $variant) {
                $variantIds[] = $variant->id;
            }
        }

        $stored = [];
        if ([] !== $variantIds) {
            foreach ($this->stock->findMany($variantIds) as $item) {
                $stored[$item->id()->toString()] = $item;
            }
        }

        return array_map(static fn (DescribedProduct $described): StockListItem => self::item($described, $stored, $level), $products);
    }

    /**
     * @param array<string, StockItem> $stored variant id => stock
     */
    private static function item(DescribedProduct $described, array $stored, ?AvailabilityLevel $level): StockListItem
    {
        return new StockListItem(
            $described->product->id->toString(),
            $described->product->name,
            array_map(
                static function (DirectoryVariant $variant) use ($stored, $level): StockListVariant {
                    $item = $stored[$variant->id->toString()] ?? null;
                    $listed = null === $item ? null : ListedStock::of($item);

                    return new StockListVariant($variant->id->toString(), $variant->label, $listed, null !== $level && $listed?->level === $level->value, $variant->sku);
                },
                $described->variants,
            ),
        );
    }
}

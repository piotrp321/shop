<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\VariantSource;
use App\Catalog\Domain\Product\ProductId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductNamesHandler
{
    public function __construct(private VariantSource $source)
    {
    }

    /**
     * @return array<string, string>
     *
     * @throws \InvalidArgumentException no ids, too many or one that is no UUID
     */
    public function __invoke(GetProductNames $query): array
    {
        $count = \count($query->productIds);
        if ($count < 1 || $count > GetProductNames::MAX_PRODUCTS) {
            throw new \InvalidArgumentException(\sprintf('Between 1 and %d products must be given.', GetProductNames::MAX_PRODUCTS));
        }
        $ids = [];
        foreach ($query->productIds as $raw) {
            $id = ProductId::fromString($raw);
            $ids[$id->toString()] = $id;
        }
        $names = [];
        foreach ($this->source->ofProducts(array_values($ids)) as $row) {
            $names[$row['productId']] = $row['name'];
        }

        return $names;
    }
}

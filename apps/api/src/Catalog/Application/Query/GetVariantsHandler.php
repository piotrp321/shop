<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\VariantSource;
use App\Catalog\Domain\Product\VariantId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetVariantsHandler
{
    public function __construct(private VariantSource $source)
    {
    }

    /**
     * @return array<string, VariantInfo> by the variant id in lowercase
     *
     * @throws \InvalidArgumentException when an id is not a UUID or there are more than MAX_VARIANTS ids
     */
    public function __invoke(GetVariants $query): array
    {
        if (\count($query->variantIds) > GetVariants::MAX_VARIANTS) {
            throw new \InvalidArgumentException('At most 1000 variants can be read at once.');
        }
        $ids = [];
        foreach ($query->variantIds as $variantId) {
            $id = VariantId::fromString($variantId);
            $ids[$id->toString()] = $id;
        }

        $variants = [];
        foreach ($this->source->findMany(array_values($ids)) as $row) {
            $variants[$row['id']] = new VariantInfo($row['id'], $row['productId'], $row['taxClass']);
        }

        return $variants;
    }
}

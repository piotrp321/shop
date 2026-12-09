<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\VariantSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetVariantIdsBySkuHandler
{
    public function __construct(private VariantSource $source)
    {
    }

    /**
     * One read for all the SKUs.
     *
     * @return array<string, string> the variant id by SKU, only the SKUs of variants
     */
    public function __invoke(GetVariantIdsBySku $query): array
    {
        if (\count($query->skus) > GetVariantIdsBySku::MAX_SKUS) {
            throw new \InvalidArgumentException(\sprintf('At most %d SKUs.', GetVariantIdsBySku::MAX_SKUS));
        }

        return $this->source->idsBySku(array_values(array_unique($query->skus)));
    }
}

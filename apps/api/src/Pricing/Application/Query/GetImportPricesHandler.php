<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\ActivePromotions;
use App\Pricing\Application\Port\Clock;
use App\Pricing\Application\Port\VariantsBySku;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Price\VariantPriceRepository;
use App\Pricing\Domain\Tax\VatRates;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetImportPricesHandler
{
    public function __construct(
        private VariantsBySku $variants,
        private VariantPriceRepository $prices,
        private ActivePromotions $promotions,
        private VatRates $rates,
        private Clock $clock,
    ) {
    }

    /**
     * Three reads for all the SKUs: the variants, their prices and their active promotions.
     *
     * @return array<string, ImportPrice> by SKU, only the SKUs of variants
     */
    public function __invoke(GetImportPrices $query): array
    {
        $skus = array_values(array_unique($query->skus));
        if ([] === $skus) {
            return [];
        }
        $variants = $this->variants->of($skus);
        if ([] === $variants) {
            return [];
        }
        $ids = array_values($variants);
        $prices = [];
        foreach ($this->prices->findMany($ids) as $price) {
            $prices[$price->id()->toString()] = $price;
        }
        $active = $this->promotions->at($ids, $this->clock->now());

        return array_map(function (VariantId $id) use ($prices, $active): ImportPrice {
            $key = $id->toString();
            $price = $prices[$key] ?? null;

            return new ImportPrice(
                $key,
                $price?->breakdown()->gross()->amount(),
                $price?->version(),
                null !== $price && $price->isCurrent($this->rates),
                isset($active[$key]),
            );
        }, $variants);
    }
}

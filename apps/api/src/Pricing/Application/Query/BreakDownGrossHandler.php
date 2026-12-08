<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Domain\Money\Currency;
use App\Pricing\Domain\Money\Money;
use App\Pricing\Domain\Price\PriceBreakdown;
use App\Pricing\Domain\Tax\VatRate;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class BreakDownGrossHandler
{
    /**
     * @return list<GrossBreakdown>
     *
     * @throws \InvalidArgumentException a gross or a rate out of its range
     */
    public function __invoke(BreakDownGross $query): array
    {
        return array_map(static function (GrossAtRate $sum): GrossBreakdown {
            $split = PriceBreakdown::ofSummaryGross(Money::of($sum->gross, Currency::PLN), VatRate::fromBasisPoints($sum->rateBp));

            return new GrossBreakdown($sum->rateBp, $sum->gross, $split->net()->amount(), $split->vat()->amount());
        }, $query->sums);
    }
}

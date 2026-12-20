<?php

declare(strict_types=1);

namespace App\Cart\Infrastructure\Pricing;

use App\Cart\Application\Port\CartPrice;
use App\Cart\Application\Port\CartPrices;
use App\Cart\Domain\Currency;
use App\Cart\Domain\Money;
use App\Cart\Domain\ProductId;
use App\Cart\Domain\VariantId;
use App\Cart\Domain\VariantPromotion;
use App\Pricing\Application\Query\GetCurrentPrices;
use App\Pricing\Application\Query\PriceSnapshot;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The current (effective) gross prices of variants through Pricing's GetCurrentPrices on the query bus, with the
 * catalog gross and the promotion that gives the price. A price in a currency the cart does not sell in counts as no
 * current price.
 */
final class QueryBusCartPrices implements CartPrices
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function current(array $ids, bool $withLowestPriorPrice = false, array $products = []): array
    {
        if ([] === $ids) {
            return [];
        }

        $current = $this->handle(new GetCurrentPrices(
            array_map(static fn (VariantId $id): string => $id->toString(), $ids),
            $withLowestPriorPrice,
            array_map(static fn (ProductId $id): string => $id->toString(), $products),
        ));
        \assert(\is_array($current));

        $prices = [];
        foreach ($current as $price) {
            \assert($price instanceof PriceSnapshot);
            $currency = Currency::tryFrom($price->currency);
            if (null !== $currency) {
                // A lowered price is presented only when Pricing allows it (R8): otherwise as the catalog price.
                $promotion = true === $price->promotion?->discountShown ? $price->promotion : null;
                $prices[] = new CartPrice(
                    VariantId::fromString($price->variantId),
                    Money::of($price->gross, $currency),
                    Money::of(null === $promotion ? $price->gross : $price->regularGross, $currency),
                    null === $promotion ? null : new VariantPromotion(
                        $promotion->endsAt,
                        null === $promotion->lowestPriorGross ? null : Money::of($promotion->lowestPriorGross, $currency),
                    ),
                );
            }
        }

        return $prices;
    }
}

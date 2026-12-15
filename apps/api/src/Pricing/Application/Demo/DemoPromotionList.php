<?php

declare(strict_types=1);

namespace App\Pricing\Application\Demo;

use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\InvalidPromotion;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionPeriod;

/**
 * The demo promotions in the order of the file. A variant belongs to the first promotion whose patterns match its key
 * (see DemoPromotionSeeder), so a specific promotion goes before a general one.
 */
final readonly class DemoPromotionList
{
    /** @var list<DemoPromotion> */
    private array $promotions;

    /**
     * Every promotion has a `name`, `days` and exactly one benefit: `percentOff`, `amountOff` (grosze) or `freeDelivery`
     * (true, only a cart promotion). It is a promotion of variants (`patterns`) or a cart promotion
     * (`minimumOrderGross`, grosze, no patterns).
     *
     * @param list<array{name: string, days: int, percentOff?: int, amountOff?: int, freeDelivery?: bool, patterns?: list<string>, minimumOrderGross?: int, category?: string, startsInDays?: int}> $promotions in order
     *
     * @throws \InvalidArgumentException on an empty list, a name (by the rule of texts of the Promotion), benefit or length the Promotion would refuse, or a
     *                                   scope that is not exactly one of the two
     */
    public function __construct(array $promotions)
    {
        if ([] === $promotions) {
            throw new \InvalidArgumentException('The demo promotions must name at least one promotion.');
        }

        $list = [];
        foreach ($promotions as $promotion) {
            $name = $promotion['name'];
            try {
                $name = Promotion::validName($name);
            } catch (InvalidPromotion $e) {
                throw new \InvalidArgumentException(\sprintf('The demo promotion name %s is invalid: %s', json_encode($name, \JSON_INVALID_UTF8_SUBSTITUTE), $e->getMessage()), 0, $e);
            }
            $days = $promotion['days'];
            if ($days < 1 || $days > PromotionPeriod::MAX_DAYS) {
                throw new \InvalidArgumentException(\sprintf('The days of the demo promotion "%s" must be 1 to %d.', $name, PromotionPeriod::MAX_DAYS));
            }
            [$kind, $value] = $this->benefit($name, $promotion);

            $patterns = $promotion['patterns'] ?? [];
            $minimum = $promotion['minimumOrderGross'] ?? null;
            $category = $promotion['category'] ?? null;
            $startsInDays = $promotion['startsInDays'] ?? 0;
            if ($startsInDays < 0 || $startsInDays > 365) {
                throw new \InvalidArgumentException(\sprintf('The startsInDays of the demo promotion "%s" must be 0 to 365.', $name));
            }
            if (null !== $category) {
                if ([] !== $patterns || null !== $minimum || BenefitKind::FreeDelivery->value === $kind) {
                    throw new \InvalidArgumentException(\sprintf('The category demo promotion "%s" has a catalog benefit and no variant key patterns or minimum of the order.', $name));
                }
            } elseif (null !== $minimum) {
                if ([] !== $patterns) {
                    throw new \InvalidArgumentException(\sprintf('The cart demo promotion "%s" has a minimum of the order and no variant key patterns.', $name));
                }
                if ($minimum < 1 || $minimum > Promotion::MAX_MINIMUM_ORDER) {
                    throw new \InvalidArgumentException(\sprintf('The minimumOrderGross of the demo promotion "%s" must be 1 to %d.', $name, Promotion::MAX_MINIMUM_ORDER));
                }
            } elseif (BenefitKind::FreeDelivery->value === $kind) {
                throw new \InvalidArgumentException(\sprintf('The free delivery of the demo promotion "%s" needs a minimumOrderGross: it is a cart promotion.', $name));
            } elseif ([] === $patterns) {
                throw new \InvalidArgumentException(\sprintf('The demo promotion "%s" must name at least one variant key pattern.', $name));
            }

            $list[] = new DemoPromotion($name, $kind, $value, $days, array_map(static fn (string $pattern): VariantKeyPattern => new VariantKeyPattern($pattern), $patterns), $minimum, $category, $startsInDays);
        }
        $this->promotions = $list;
    }

    /**
     * @return list<DemoPromotion>
     */
    public function promotions(): array
    {
        return $this->promotions;
    }

    /**
     * @param array<string, mixed> $promotion
     *
     * @return array{string, int|null} the kind and the value of the benefit
     */
    private function benefit(string $name, array $promotion): array
    {
        $given = array_intersect_key($promotion, ['percentOff' => true, 'amountOff' => true, 'freeDelivery' => true]);
        if (1 !== \count($given)) {
            throw new \InvalidArgumentException(\sprintf('The demo promotion "%s" must have exactly one of percentOff, amountOff and freeDelivery.', $name));
        }
        try {
            if (isset($given['percentOff']) && \is_int($given['percentOff'])) {
                PercentOff::of($given['percentOff']);

                return [BenefitKind::Percent->value, $given['percentOff']];
            }
            if (isset($given['amountOff']) && \is_int($given['amountOff'])) {
                PromotionBenefit::of(BenefitKind::Amount, $given['amountOff']);

                return [BenefitKind::Amount->value, $given['amountOff']];
            }
        } catch (InvalidPromotion $e) {
            throw new \InvalidArgumentException(\sprintf('The benefit of the demo promotion "%s" is invalid: %s', $name, $e->getMessage()), 0, $e);
        }
        if (true !== ($given['freeDelivery'] ?? null)) {
            throw new \InvalidArgumentException(\sprintf('The benefit of the demo promotion "%s" must be an integer percentOff or amountOff, or freeDelivery: true.', $name));
        }

        return [BenefitKind::FreeDelivery->value, null];
    }
}

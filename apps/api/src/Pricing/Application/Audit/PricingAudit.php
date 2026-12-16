<?php

declare(strict_types=1);

namespace App\Pricing\Application\Audit;

use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\DiscountCode\DiscountCode;
use App\Pricing\Domain\Price\VariantPrice;
use App\Pricing\Domain\Promotion\Promotion;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resources of Pricing (docs/features/audit-log/spec.md, "Zakres audytu (D1)"): a promotion, a discount code
 * and the price of a variant, with their values in the form of the API (amounts in grosze, moments in RFC 3339, UTC).
 */
final class PricingAudit
{
    public const string PROMOTION = 'promotion';
    public const string DISCOUNT_CODE = 'discount_code';
    public const string VARIANT_PRICE = 'variant_price';

    public static function promotion(): AuditResource
    {
        return new AuditResource(self::PROMOTION, [
            'type', 'name', 'benefitKind', 'benefitValue', 'startsAt', 'endsAt', 'variantIds', 'categoryId', 'minimumOrderGross',
            'combinesWithCatalog', 'combinesWithCart', 'combinesWithCode', 'combinesWithFreeDelivery',
        ]);
    }

    public static function discountCode(): AuditResource
    {
        return new AuditResource(self::DISCOUNT_CODE, [
            'code', 'kind', 'value', 'minimumOrderGross', 'startsAt', 'endsAt', 'usageLimit', 'enabled',
            'combinesWithCatalog', 'combinesWithCart', 'combinesWithFreeDelivery',
        ]);
    }

    public static function variantPrice(): AuditResource
    {
        return new AuditResource(self::VARIANT_PRICE, ['gross', 'net', 'vatRate']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function promotionValues(Promotion $promotion): array
    {
        $variantIds = array_map(static fn ($id): string => $id->toString(), $promotion->variantIds());
        sort($variantIds);
        $combinations = $promotion->combinations();

        return [
            'type' => $promotion->type()->value,
            'name' => $promotion->name(),
            'benefitKind' => $promotion->benefit()->kind()->value,
            'benefitValue' => $promotion->benefit()->value(),
            'startsAt' => self::moment($promotion->period()->startsAt()),
            'endsAt' => self::moment($promotion->period()->endsAt()),
            'variantIds' => $variantIds,
            'categoryId' => $promotion->categoryId()?->toString(),
            'minimumOrderGross' => $promotion->minimumOrderGross(),
            'combinesWithCatalog' => $combinations->catalog,
            'combinesWithCart' => $combinations->cart,
            'combinesWithCode' => $combinations->code,
            'combinesWithFreeDelivery' => $combinations->freeDelivery,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function discountCodeValues(DiscountCode $code): array
    {
        /** @var Combinations $combinations */
        $combinations = $code->combinations();

        return [
            'code' => $code->code()->toString(),
            'kind' => $code->value()->kind()->value,
            'value' => $code->value()->value(),
            'minimumOrderGross' => $code->minimumOrder()?->gross(),
            'startsAt' => self::moment($code->period()->startsAt()),
            'endsAt' => null === $code->period()->endsAt() ? null : self::moment($code->period()->endsAt()),
            'usageLimit' => $code->usageLimit()?->value(),
            'enabled' => $code->isEnabled(),
            'combinesWithCatalog' => $combinations->catalog,
            'combinesWithCart' => $combinations->cart,
            'combinesWithFreeDelivery' => $combinations->freeDelivery,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function priceValues(VariantPrice $price): array
    {
        $breakdown = $price->breakdown();

        return [
            'gross' => $breakdown->gross()->amount(),
            'net' => $breakdown->net()->amount(),
            'vatRate' => $breakdown->rate()->basisPoints(),
        ];
    }

    private static function moment(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}

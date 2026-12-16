<?php

declare(strict_types=1);

namespace App\Pricing\Application\Command;

use App\Pricing\Application\Audit\PricingAudit;
use App\Pricing\Application\Port\CatalogCategories;
use App\Pricing\Application\Port\Clock;
use App\Pricing\Application\Port\PromotionWriteLock;
use App\Pricing\Application\Port\VariantTaxClasses;
use App\Pricing\Application\Query\ListedPrice;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Price\GrossPriceOutOfRange;
use App\Pricing\Domain\Price\PriceChangeOrigin;
use App\Pricing\Domain\Price\PriceChangeSource;
use App\Pricing\Domain\Price\PriceModifiedConcurrently;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Price\VariantNotFound;
use App\Pricing\Domain\Price\VariantPrice;
use App\Pricing\Domain\Price\VariantPriceRepository;
use App\Pricing\Domain\Promotion\CategoryId;
use App\Pricing\Domain\Promotion\PriceLockedByPromotion;
use App\Pricing\Domain\Promotion\PromotionRepository;
use App\Pricing\Domain\Tax\TaxClassWithoutRate;
use App\Pricing\Domain\Tax\VatRates;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class SetVariantPriceHandler
{
    public function __construct(
        private VariantPriceRepository $prices,
        private VariantTaxClasses $taxClasses,
        private VatRates $rates,
        private PromotionRepository $promotions,
        private PromotionWriteLock $lock,
        private Clock $clock,
        private CatalogCategories $categories,
        private AuditTrail $audit,
    ) {
    }

    /**
     * A first price takes the tax class of the variant's product from Catalog. An existing price keeps its own class
     * and takes its current rate, so the change also fixes an outdated rate. The same gross at the same rate changes
     * nothing.
     *
     * The price of a variant in a catalog promotion active at the moment of the change does not change (Q13), whatever
     * the version, while a variant without a price may get its first one (R3): one that lists it, or one of a category of its product (also when an amount passes the variant over). The change holds the lock of the promotion writes shared and reads the clock only then, and is written
     * at that moment: a promotion "from now" written concurrently starts after it, or is written first and refuses
     * it once active.
     *
     * @return ListedPrice the price as saved (with the version it was written with), or as stored when nothing changed
     *
     * @throws GrossPriceOutOfRange
     * @throws VariantNotFound
     * @throws PriceModifiedConcurrently when the expected version is not the stored one (null for an existing
     *                                   price, any version for a variant without price), checked again on write
     * @throws TaxClassWithoutRate
     * @throws PriceLockedByPromotion
     */
    public function __invoke(SetVariantPrice $command): ListedPrice
    {
        $gross = GrossPrice::pln($command->gross);
        $origin = $this->origin($command);
        $variantId = VariantId::fromString($command->variantId);

        $taxClass = $this->taxClasses->taxClassOf($variantId) ?? throw new VariantNotFound();

        $categoryIds = array_map(CategoryId::fromString(...), $this->categories->ofVariants([$variantId])[$variantId->toString()]['categoryIds'] ?? []);

        $this->lock->shared();
        $now = $this->clock->now();
        $price = $this->prices->find($variantId);
        // The first price of a variant is allowed in a promotion (R3): there is no price yet that the promotion holds.
        if (null !== $price && $this->promotions->isInActivePromotion($variantId, $categoryIds, $now)) {
            throw new PriceLockedByPromotion();
        }

        $before = null === $price ? null : PricingAudit::priceValues($price);
        if (null === $price) {
            if (null !== $command->expectedVersion) {
                throw new PriceModifiedConcurrently();
            }
            $price = VariantPrice::create($variantId, $gross, $taxClass, $this->rates, $origin, $now);
        } else {
            if ($command->expectedVersion !== $price->version()) {
                throw new PriceModifiedConcurrently();
            }
            $price->changeGross($gross, $this->rates, $origin, $now);
        }

        $this->prices->save($price);
        $this->record($command, $variantId, $before, PricingAudit::priceValues($price));

        return ListedPrice::of($price, $this->rates);
    }

    /**
     * The seed and an import row (its operation has its own entry, the rows their price history) write no entry.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>      $after
     */
    private function record(SetVariantPrice $command, VariantId $variantId, ?array $before, array $after): void
    {
        if (PriceChangeSource::Staff !== $command->source || !$command->audited) {
            return;
        }
        if (null === $before) {
            $this->audit->record(AuditChange::created(PricingAudit::variantPrice(), $variantId->toString(), null, $after));
        } elseif ($before === $after) {
            $this->audit->noChange();
        } else {
            $this->audit->record(AuditChange::updated(PricingAudit::variantPrice(), $variantId->toString(), null, $before, $after));
        }
    }

    private function origin(SetVariantPrice $command): PriceChangeOrigin
    {
        return match ($command->source) {
            PriceChangeSource::Staff => PriceChangeOrigin::staff($command->actorId ?? '', $command->actorName ?? ''),
            PriceChangeSource::Seed => PriceChangeOrigin::seed(),
            PriceChangeSource::TaxReconciliation => throw new \LogicException('A tax reconciliation never sets the gross.'),
        };
    }
}

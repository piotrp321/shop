<?php

declare(strict_types=1);

namespace App\Pricing\Application\TaxReconciliation;

use App\Pricing\Application\Port\PersistenceSession;
use App\Pricing\Application\Port\VariantTaxClasses;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Price\VariantPriceRepository;
use App\Pricing\Domain\Tax\VatRates;

/**
 * Brings one price to the tax class its variant's product has in Catalog now, after a change of the price was
 * committed: a first price takes the class before it is written, and the repricing after a change of the class made
 * meanwhile may have read the prices before that write (RepriceProductPrices finds nothing to reprice then). Read after
 * the commit, the class is the one Catalog has, so either this check or the repricing of a later change of the class
 * finds the price. A price already in the class is not written; the same rules as {@see PriceReconciler}.
 */
final readonly class ReconcileVariantPriceClass
{
    private PriceReconciler $reconciler;

    public function __construct(
        private VariantPriceRepository $prices,
        private VariantTaxClasses $taxClasses,
        VatRates $rates,
        PersistenceSession $session,
    ) {
        $this->reconciler = new PriceReconciler($prices, $rates, $session);
    }

    /**
     * When the price was saved, the class is read again, as RepriceProductPrices does: a change of the class committed
     * meanwhile may have been repriced before this save, which wrote the class read before.
     *
     * @return TaxDiscrepancy|null null when the price is in the class of its product, or there is no price or variant
     *
     * @throws TaxClassChangedWhileRepricing the class changed while the price was saved; the message is to be retried
     */
    public function __invoke(VariantId $variantId): ?TaxDiscrepancy
    {
        $price = $this->prices->find($variantId);
        $taxClass = null === $price ? null : $this->taxClasses->taxClassOf($variantId);
        if (null === $price || null === $taxClass || $price->taxClass()->equals($taxClass)) {
            return null;
        }

        $discrepancy = $this->reconciler->reconcile($price, $taxClass, apply: true);
        if (true === $discrepancy?->isFixed()) {
            $now = $this->taxClasses->taxClassOf($variantId);
            if (null !== $now && !$now->equals($taxClass)) {
                throw new TaxClassChangedWhileRepricing();
            }
        }

        return $discrepancy;
    }
}

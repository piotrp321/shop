<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Catalog;

use App\Pricing\Application\TaxReconciliation\ReconcileVariantPriceClass;
use App\Pricing\Application\TaxReconciliation\TaxClassChangedWhileRepricing;
use App\Pricing\Application\TaxReconciliation\TaxDiscrepancyOutcome;
use App\Pricing\Domain\Price\PriceChangeSource;
use App\Pricing\Domain\Price\PriceModifiedConcurrently;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Price\VariantPriceChanged;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * A changed price is checked against the class of its product in Catalog once the change is committed
 * (ReconcileVariantPriceClass): a first price written in the class read before a concurrent change of it is repriced
 * (#642). The writes of the tax reconciliation set that class themselves and are not checked again.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final readonly class ReconcileClassOnPriceChange
{
    public function __construct(private ReconcileVariantPriceClass $reconcile)
    {
    }

    /**
     * @throws UnrecoverableMessageHandlingException the class of the product has no VAT rate, or the event does not
     *                                               name a variant; the message goes to `failed`
     * @throws PriceModifiedConcurrently             a save was refused twice; Messenger retries the message
     * @throws TaxClassChangedWhileRepricing         the class changed while the price was saved; Messenger retries the message
     */
    public function __invoke(VariantPriceChanged $event): void
    {
        if (PriceChangeSource::TaxReconciliation === $event->source) {
            return;
        }
        try {
            $variantId = VariantId::fromString($event->variantId);
        } catch (\InvalidArgumentException $e) {
            // Pricing publishes only the prices it saved, so a retry cannot fix this.
            throw new UnrecoverableMessageHandlingException('VariantPriceChanged does not name a variant.', previous: $e);
        }

        $discrepancy = ($this->reconcile)($variantId);
        if (TaxDiscrepancyOutcome::NoRate === $discrepancy?->outcome) {
            // A rate comes with a deployment (PolishVatRates), not with a retry.
            throw new UnrecoverableMessageHandlingException(\sprintf('The tax class %s of variant %s has no VAT rate; its price keeps its class.', $discrepancy->expectedClass->toString(), $variantId->toString()));
        }
        if (TaxDiscrepancyOutcome::ModifiedConcurrently === $discrepancy?->outcome) {
            throw new PriceModifiedConcurrently();
        }
    }
}

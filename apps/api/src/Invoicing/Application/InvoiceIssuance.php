<?php

declare(strict_types=1);

namespace App\Invoicing\Application;

use App\Invoicing\Application\Port\InvoicedOrder;
use App\Invoicing\Application\Port\InvoiceLocks;
use App\Invoicing\Application\Port\IssueSettings;
use App\Invoicing\Application\Port\VatBreakdowns;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\InvoiceRepository;
use Symfony\Component\Uid\Uuid;

/**
 * The invoice of a shipped order (docs/features/invoicing/spec.md, "Wystawienie i korekty"), for the caller that holds
 * the lock of the order and found it without documents: the VAT by rate, the lock of the series, the next number and
 * the document added. The caller publishes its events.
 */
final readonly class InvoiceIssuance
{
    public function __construct(
        private InvoiceLocks $locks,
        private InvoiceRepository $invoices,
        private VatBreakdowns $breakdowns,
    ) {
    }

    public function issue(InvoicedOrder $order, \DateTimeImmutable $shippedAt, IssueSettings $settings, \DateTimeImmutable $now): Invoice
    {
        $rates = $this->breakdowns->summarize(InvoiceLine::grossByRate($order->lines));
        $series = InvoiceNumber::seriesOf(InvoiceKind::Vat, $now);
        $this->locks->lockSeries([$series]);

        $invoice = Invoice::issue(
            InvoiceId::fromString(Uuid::v7()->toRfc4122()),
            InvoiceNumber::of($series, $this->invoices->nextSequence($series)),
            $order->reference,
            $settings->seller,
            $order->buyer(),
            $order->email,
            $order->lines,
            $rates,
            $shippedAt,
            $order->paidAt,
            $settings->ksefEnabled,
            $now,
        );
        $this->invoices->add($invoice);

        return $invoice;
    }
}

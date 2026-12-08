<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

use App\Invoicing\Application\InvoiceIssuance;
use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Application\Port\InvoicedOrders;
use App\Invoicing\Application\Port\InvoiceLocks;
use App\Invoicing\Application\Port\InvoicingSettings;
use App\Invoicing\Application\Port\VatBreakdowns;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\InvoiceRepository;
use App\Invoicing\Domain\OrderDocuments;
use App\Shared\Domain\Event\DomainEventPublisher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * One transaction of command.bus (docs/features/invoicing/spec.md, "Reguły dokumentów zamówienia"): the lock of the
 * order, the order and its documents read under it; a returned order without documents gets its invoice first (the
 * return handled before the shipment), then the correction of the current invoice to the buyer of its last correction
 * of the data, numbered under the lock of its series, and InvoiceIssued of each document in the outbox. Idempotent from
 * the state: an order not returned, not shipped or with a correction of its return gets nothing.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class CorrectInvoiceForReturnHandler
{
    public function __construct(
        private InvoiceLocks $locks,
        private InvoicedOrders $orders,
        private InvoiceRepository $invoices,
        private InvoicingSettings $settings,
        private InvoiceIssuance $issuance,
        private VatBreakdowns $breakdowns,
        private DomainEventPublisher $events,
        private Clock $clock,
    ) {
    }

    public function __invoke(CorrectInvoiceForReturn $command): void
    {
        if (!Uuid::isValid($command->orderId)) {
            return;
        }
        // One spelling of the id for the lock: the same order in upper case would take another lock.
        $orderId = Uuid::fromString($command->orderId)->toRfc4122();
        $this->locks->lockOrder($orderId);
        $order = $this->orders->get($orderId);
        if (null === $order || null === $order->returnedAt || null === $order->shippedAt || null === $order->refundGross || [] === $order->returnedLines) {
            return;
        }
        $all = $this->invoices->ofOrder($orderId);
        $documents = new OrderDocuments($all);
        if ($documents->hasReturnCorrection()) {
            return;
        }
        $settings = $this->settings->forIssue();
        $now = $this->clock->now();
        $issued = [];
        $invoice = $documents->current();
        if (null === $invoice) {
            if ([] !== $all) {
                return;
            }
            $invoice = $this->issuance->issue($order, $order->shippedAt, $settings, $now);
            $issued[] = $invoice;
            $documents = new OrderDocuments([$invoice]);
        }
        $series = InvoiceNumber::seriesOf(InvoiceKind::Correction, $now);
        $this->locks->lockSeries([$series]);

        $correction = $invoice->correctReturn(
            InvoiceId::fromString(Uuid::v7()->toRfc4122()),
            InvoiceNumber::of($series, $this->invoices->nextSequence($series)),
            $documents->currentBuyer() ?? $invoice->buyer(),
            $order->returnedLines,
            $this->breakdowns->summarize($invoice->grossAfterReturn($order->returnedLines)),
            $order->refundGross,
            $now,
            $settings->ksefEnabled,
        );
        $this->invoices->add($correction);
        $this->invoices->save($invoice);
        foreach ([...$issued, $correction] as $document) {
            /** @var Invoice $document */
            $this->events->publish(...$document->releaseEvents());
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

use App\Invoicing\Application\Audit\InvoicingAudit;
use App\Invoicing\Application\Port\BuyerRules;
use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Application\Port\InvoicedOrders;
use App\Invoicing\Application\Port\InvoiceLocks;
use App\Invoicing\Application\Port\InvoicingSettings;
use App\Invoicing\Domain\BuyerNotCorrectable;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceModifiedConcurrently;
use App\Invoicing\Domain\InvoiceNotCurrent;
use App\Invoicing\Domain\InvoiceNotFound;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\InvoiceRepository;
use App\Invoicing\Domain\OrderDocuments;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Domain\Event\DomainEventPublisher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * One transaction of command.bus (docs/features/invoicing/spec.md, "Reguły dokumentów zamówienia"): the input by the
 * rules of the checkout, the lock of the order, its documents read under it, then the same taxpayer gives a correction
 * of the data and another one a correction to zero and a new invoice, numbered under the locks of their series.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class CorrectInvoiceBuyerHandler
{
    public function __construct(
        private BuyerRules $rules,
        private InvoiceLocks $locks,
        private InvoicedOrders $orders,
        private InvoiceRepository $invoices,
        private InvoicingSettings $settings,
        private DomainEventPublisher $events,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws InvoiceNotFound
     * @throws InvoiceNotCurrent
     * @throws InvoiceModifiedConcurrently
     * @throws BuyerNotCorrectable
     */
    public function __invoke(CorrectInvoiceBuyer $command): void
    {
        if (!Uuid::isValid($command->invoiceId)) {
            throw new InvoiceNotFound();
        }
        $invoiceId = InvoiceId::fromString(Uuid::fromString($command->invoiceId)->toRfc4122());
        $buyer = $this->rules->buyerOf($command->type, $command->name, $command->nip, $command->street, $command->postalCode, $command->city);
        $orderId = $this->invoices->orderOf($invoiceId) ?? throw new InvoiceNotFound();

        $this->locks->lockOrder($orderId);
        $order = $this->orders->get($orderId);
        $documents = new OrderDocuments($this->invoices->ofOrder($orderId));
        $invoice = $documents
            ->forBuyerCorrection($invoiceId, $command->expectedVersion, $buyer, null !== $order && [] !== $order->returns);
        $previous = $documents->currentBuyer() ?? $invoice->buyer();
        $ksef = $this->settings->forIssue()->ksefEnabled;
        $now = $this->clock->now();
        $correctionSeries = InvoiceNumber::seriesOf(InvoiceKind::Correction, $now);

        if ($invoice->isTaxpayer($buyer)) {
            $this->locks->lockSeries([$correctionSeries]);
            $documents = [$invoice->correctBuyer($this->newId(), $this->next($correctionSeries), $buyer, $now, $ksef)];
        } else {
            $invoiceSeries = InvoiceNumber::seriesOf(InvoiceKind::Vat, $now);
            $this->locks->lockSeries([$correctionSeries, $invoiceSeries]);
            $documents = [
                $invoice->correctToZero($this->newId(), $this->next($correctionSeries), $documents->currentBuyer() ?? $invoice->buyer(), $now, $ksef),
                $invoice->reissue($this->newId(), $this->next($invoiceSeries), $buyer, $now, $ksef),
            ];
        }
        foreach ($documents as $document) {
            $this->invoices->add($document);
        }
        $this->invoices->save($invoice);
        foreach ($documents as $document) {
            $this->events->publish(...$document->releaseEvents());
        }
        [$before, $after] = InvoicingAudit::buyerDifference($previous, $buyer);
        $this->audit->record(AuditChange::action(
            InvoicingAudit::invoice(),
            $invoice->id()->toString(),
            $invoice->number()->toString(),
            'buyer_corrected',
            $before,
            $after,
        )->withSummary(['documents' => array_map(static fn (Invoice $document): string => $document->number()->toString(), $documents)]));
    }

    private function newId(): InvoiceId
    {
        return InvoiceId::fromString(Uuid::v7()->toRfc4122());
    }

    private function next(string $series): InvoiceNumber
    {
        return InvoiceNumber::of($series, $this->invoices->nextSequence($series));
    }
}

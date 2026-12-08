<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

use App\Invoicing\Application\Port\InvoiceLocks;
use App\Invoicing\Application\Port\KsefGateway;
use App\Invoicing\Application\Port\KsefQueue;
use App\Invoicing\Domain\InvoiceRepository;
use App\Invoicing\Domain\KsefStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One transaction of command.bus under the lock of the order (docs/features/invoicing/spec.md, "KSeF"): a document in
 * processing asks KSeF again later, is accepted or is rejected; an acceptance queues the corrections waiting for this
 * invoice. A document in another state does nothing.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class CheckKsefStatusHandler
{
    public function __construct(
        private InvoiceRepository $invoices,
        private InvoiceLocks $locks,
        private KsefGateway $gateway,
        private KsefQueue $queue,
    ) {
    }

    public function __invoke(CheckKsefStatus $command): void
    {
        $found = KsefDocument::lock($command->invoiceId, $this->invoices, $this->locks);
        $document = $found?->document;
        if (null === $found || null === $document || KsefStatus::Pending !== $document->ksefStatus() || null === $document->ksef()) {
            return;
        }
        $answer = $this->gateway->status($document->ksef()->reference);
        if ($answer->isProcessing()) {
            $this->queue->checkStatus($document->id());

            return;
        }
        if (null !== $answer->rejection) {
            $document->rejectedInKsef($answer->rejection);
            $this->invoices->save($document);

            return;
        }
        \assert(null !== $answer->number && null !== $answer->acceptedAt);
        $document->acceptedInKsef($answer->number, $answer->acceptedAt);
        $this->invoices->save($document);
        foreach ($found->documents as $correction) {
            if ($correction->queueAfter($document)) {
                $this->invoices->save($correction);
                $this->queue->submit($correction->id());
            }
        }
    }
}

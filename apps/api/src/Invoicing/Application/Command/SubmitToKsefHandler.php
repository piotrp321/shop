<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

use App\Invoicing\Application\Port\InvalidKsefXml;
use App\Invoicing\Application\Port\InvoiceLocks;
use App\Invoicing\Application\Port\KsefGateway;
use App\Invoicing\Application\Port\KsefQueue;
use App\Invoicing\Application\Port\KsefXml;
use App\Invoicing\Domain\InvoiceRepository;
use App\Invoicing\Domain\KsefStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * One transaction of command.bus under the lock of the order (docs/features/invoicing/spec.md, "KSeF"): a queued
 * document gets its XML FA(3), goes to KSeF and waits for the check of its state; any other state does nothing, so a
 * repeated message sends nothing twice. The sending is inside the transaction: the local fake has no state, and a real
 * KSeF would need the reference stored before the call (out of the scope).
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class SubmitToKsefHandler
{
    public function __construct(
        private InvoiceRepository $invoices,
        private InvoiceLocks $locks,
        private KsefXml $xml,
        private KsefGateway $gateway,
        private KsefQueue $queue,
    ) {
    }

    public function __invoke(SubmitToKsef $command): void
    {
        $found = KsefDocument::lock($command->invoiceId, $this->invoices, $this->locks);
        if (null === $found || KsefStatus::Queued !== $found->document->ksefStatus()) {
            return;
        }
        $document = $found->document;
        try {
            $xml = $this->xml->of($document, $found->corrected());
        } catch (InvalidKsefXml $e) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
        }
        $document->sentToKsef($this->gateway->submit($document->seller()->nip, $xml));
        $this->invoices->save($document);
        $this->queue->checkStatus($document->id());
    }
}

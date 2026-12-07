<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

use App\Invoicing\Application\Port\InvoiceLocks;
use App\Invoicing\Application\Port\KsefQueue;
use App\Invoicing\Domain\InvoiceNotFound;
use App\Invoicing\Domain\InvoiceRepository;
use App\Invoicing\Domain\KsefTransitionNotAllowed;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One transaction of command.bus under the lock of the order: a rejected document goes to the queue and to KSeF again.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class RetryKsefSubmissionHandler
{
    public function __construct(private InvoiceRepository $invoices, private InvoiceLocks $locks, private KsefQueue $queue)
    {
    }

    /**
     * @throws InvoiceNotFound
     * @throws KsefTransitionNotAllowed when the document is not rejected
     */
    public function __invoke(RetryKsefSubmission $command): void
    {
        $document = KsefDocument::lock($command->invoiceId, $this->invoices, $this->locks)->document ?? throw new InvoiceNotFound();
        $document->retryInKsef();
        $this->invoices->save($document);
        $this->queue->submit($document->id());
    }
}

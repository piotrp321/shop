<?php

declare(strict_types=1);

namespace App\Invoicing\Application\EventHandler;

use App\Invoicing\Application\InvoiceDocuments;
use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Application\Port\InvoiceMailer;
use App\Invoicing\Application\Port\InvoicePdf;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceIssued;
use App\Shared\Application\Notification\NotificationLedger;
use App\Shared\Application\Notification\OnceSender;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Emails an issued document with its PDF to the buyer once (F11): the copy of InvoiceIssued in `notifications`, sent
 * once through OnceSender over invoicing_invoice_notification (invoicing.notification_ledger, config/services.yaml).
 * A document without an address (the retention removed the buyer) sends nothing and claims nothing. The PDF is made
 * only for the holder of the claim, outside any transaction.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'notifications')]
final readonly class SendInvoice
{
    public const string KIND = 'issued';

    private OnceSender $once;

    public function __construct(
        private InvoiceDocuments $documents,
        private InvoicePdf $pdf,
        private InvoiceMailer $mailer,
        NotificationLedger $notifications,
        private Clock $clock,
    ) {
        $this->once = new OnceSender($notifications);
    }

    public function __invoke(InvoiceIssued $event): void
    {
        $document = $this->documents->of(InvoiceId::fromString($event->invoiceId));
        if (null === $document) {
            // A document is never deleted, only the demo reset removes them: a retry does not bring it back.
            throw new UnrecoverableMessageHandlingException(\sprintf('Document "%s" of InvoiceIssued does not exist.', $event->invoiceId));
        }
        $email = $document->invoice->buyerEmail();
        if (null === $email) {
            return;
        }

        $this->once->send($event->invoiceId, self::KIND, $this->clock->now(...), fn () => $this->mailer->send($document, $email, $this->pdf->render($document)));
    }
}

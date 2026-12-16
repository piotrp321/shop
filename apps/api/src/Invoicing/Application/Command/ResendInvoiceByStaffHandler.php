<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

use App\Invoicing\Application\Audit\InvoicingAudit;
use App\Invoicing\Application\InvoiceDocuments;
use App\Invoicing\Application\ResendInvoice;
use App\Invoicing\Application\InvoiceWithoutEmail;
use App\Invoicing\Application\Port\InvoiceMailFailed;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceNotFound;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The transaction of command.bus around the email (docs/features/audit-log/spec.md, "Zapis (D2)"): the audit entry first,
 * then the email, so a mail transport that fails rolls the entry back and an entry is committed only for an email taken.
 * The entry has no address: the email of the buyer is personal data.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ResendInvoiceByStaffHandler
{
    public function __construct(private InvoiceDocuments $documents, private ResendInvoice $resend, private AuditTrail $audit)
    {
    }

    /**
     * @return string the address the document went to
     *
     * @throws InvoiceNotFound
     * @throws InvoiceWithoutEmail
     * @throws InvoiceMailFailed
     */
    public function __invoke(ResendInvoiceByStaff $command): string
    {
        $id = InvoiceId::fromString(strtolower($command->invoiceId));
        $document = $this->documents->of($id) ?? throw new InvoiceNotFound();
        $this->audit->record(AuditChange::action(InvoicingAudit::invoice(), $id->toString(), $document->invoice->number()->toString(), 'sent_again'));

        return $this->resend->send($id);
    }
}

<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Backoffice;

use App\Invoicing\Application\InvoiceDocument;
use App\Invoicing\Application\Query\BackofficeInvoiceListItem;
use App\Invoicing\Application\Query\BackofficeInvoicePage;
use App\Invoicing\Domain\CorrectionKind;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\Domain\OrderDocuments;
use App\Invoicing\Domain\RateSummary;
use App\Shared\UI\Http\BoundedCountResponse;

/**
 * The invoices of the panel as JSON of the schemas BackofficeInvoiceList, BackofficeInvoice and
 * BackofficeOrderInvoices of openapi-admin.json; moments in RFC 3339, UTC, the day of the sale as a date.
 */
final class InvoiceJson
{
    /**
     * @return array<string, mixed>
     */
    public static function page(BackofficeInvoicePage $page): array
    {
        return [
            'items' => array_map(static fn (BackofficeInvoiceListItem $item): array => [
                'invoiceId' => $item->invoiceId,
                'kind' => self::kind($item->kind),
                'correctionKind' => $item->correctionKind?->value,
                'number' => $item->number,
                'orderId' => $item->orderId,
                'orderNumber' => $item->orderNumber,
                'issuedAt' => self::moment($item->issuedAt),
                'totalGross' => $item->totalGross,
                'currency' => 'PLN',
                'buyerName' => $item->buyerName,
                'buyerNip' => $item->buyerNip,
                'personalDataRemoved' => $item->personalDataRemoved,
                'ksefStatus' => $item->ksefStatus->value,
            ], $page->items),
            'nextCursor' => $page->nextCursor,
            'total' => BoundedCountResponse::ofNullable($page->total),
        ];
    }

    /**
     * The card of a document with the documents of its order (itself among them) and the actions its state allows to
     * the staff member: a change needs finance.invoices.manage ($manages), the UPO is read with the card.
     *
     * @param list<Invoice> $orderDocuments oldest first
     *
     * @return array<string, mixed>
     */
    public static function card(InvoiceDocument $document, array $orderDocuments, bool $manages): array
    {
        $invoice = $document->invoice;
        $buyer = $invoice->buyer();
        $seller = $invoice->seller();
        $ksef = $invoice->ksef();
        $rejection = $ksef?->rejection;
        $documents = new OrderDocuments($orderDocuments);
        $current = $documents->current();
        // A document whose personal data are removed gives its removed buyer: the removal takes the documents in batches,
        // so a correction of its buyer may still hold the data for a while.
        $currentBuyer = $invoice->personalDataRemoved() ? $buyer : $documents->buyerOf($invoice);

        return [
            'invoiceId' => $invoice->id()->toString(),
            'kind' => self::kind($invoice->kind()),
            'correctionKind' => $invoice->correctionKind()?->value,
            'number' => $invoice->number()->toString(),
            'version' => $invoice->version(),
            'orderId' => $invoice->order()->orderId,
            'orderNumber' => $invoice->order()->orderNumber,
            'customerId' => $invoice->order()->customerId,
            'issuedAt' => self::moment($invoice->issuedAt()),
            'saleDate' => $invoice->saleDate()->format('Y-m-d'),
            'paidAt' => null === $invoice->paidAt() ? null : self::moment($invoice->paidAt()),
            'seller' => [
                'name' => $seller->name,
                'nip' => $seller->nip,
                'street' => $seller->street,
                'postalCode' => $seller->postalCode,
                'city' => $seller->city,
                'country' => $seller->country,
            ],
            'buyer' => [
                'type' => $buyer->type,
                'name' => $buyer->name,
                'nip' => $buyer->nip,
                'street' => $buyer->street,
                'postalCode' => $buyer->postalCode,
                'city' => $buyer->city,
                'country' => $buyer->country,
            ],
            'currentBuyer' => [
                'type' => $currentBuyer->type,
                'name' => $currentBuyer->name,
                'nip' => $currentBuyer->nip,
                'street' => $currentBuyer->street,
                'postalCode' => $currentBuyer->postalCode,
                'city' => $currentBuyer->city,
                'country' => $currentBuyer->country,
            ],
            'buyerEmail' => $invoice->buyerEmail(),
            'personalDataRemoved' => $invoice->personalDataRemoved(),
            'lines' => array_map(static fn (InvoiceLine $line): array => [
                'name' => $line->name,
                'quantity' => $line->quantity,
                'unitGross' => $line->unitGross,
                'rateBp' => $line->rateBp,
                'discount' => $line->discount,
                'gross' => $line->gross,
            ], $invoice->lines()),
            'rates' => array_map(static fn (RateSummary $rate): array => [
                'rateBp' => $rate->rateBp,
                'gross' => $rate->gross,
                'net' => $rate->net,
                'vat' => $rate->vat,
            ], $invoice->rates()),
            'totalGross' => $invoice->totalGross(),
            'totalNet' => $invoice->totalNet(),
            'totalVat' => $invoice->totalVat(),
            'currency' => 'PLN',
            'corrected' => null === $document->corrected ? null : [
                'invoiceId' => $document->corrected->id()->toString(),
                'number' => $document->corrected->number()->toString(),
            ],
            'correctionReason' => $invoice->correctionReason(),
            'ksef' => [
                'status' => $invoice->ksefStatus()->value,
                'reference' => $ksef?->reference,
                'number' => $ksef?->number?->toString(),
                'acceptedAt' => null === $ksef?->acceptedAt ? null : self::moment($ksef->acceptedAt),
                'error' => null === $rejection ? null : ['code' => $rejection->code, 'description' => $rejection->description],
            ],
            'related' => self::documents($orderDocuments),
            'actions' => [
                'downloadUpo' => KsefStatus::Accepted === $invoice->ksefStatus(),
                'retryKsef' => $manages && KsefStatus::Rejected === $invoice->ksefStatus(),
                'resendEmail' => $manages && null !== $invoice->buyerEmail(),
                'correctBuyer' => $manages && null !== $current && $current->id()->equals($invoice->id()) && !$invoice->personalDataRemoved(),
            ],
        ];
    }

    /**
     * The documents with the number of the return a correction of a return corrects: the n-th correction of a return
     * is the one of the n-th return of the order (OrderDocuments::returnCorrections()).
     *
     * @param list<Invoice> $documents oldest first
     *
     * @return list<array<string, mixed>>
     */
    public static function documents(array $documents): array
    {
        $returnSequence = 0;

        return array_map(static function (Invoice $invoice) use (&$returnSequence): array {
            $correctsReturn = CorrectionKind::Return === $invoice->correctionKind();

            return [
                'invoiceId' => $invoice->id()->toString(),
                'kind' => self::kind($invoice->kind()),
                'correctionKind' => $invoice->correctionKind()?->value,
                'number' => $invoice->number()->toString(),
                'issuedAt' => self::moment($invoice->issuedAt()),
                'totalGross' => $invoice->totalGross(),
                'currency' => 'PLN',
                'ksefStatus' => $invoice->ksefStatus()->value,
                'correctedInvoiceId' => $invoice->correctedInvoiceId()?->toString(),
                'returnSequence' => $correctsReturn ? ++$returnSequence : null,
            ];
        }, $documents);
    }

    private static function kind(InvoiceKind $kind): string
    {
        return InvoiceKind::Correction === $kind ? 'correction' : 'invoice';
    }

    private static function moment(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_RFC3339);
    }
}

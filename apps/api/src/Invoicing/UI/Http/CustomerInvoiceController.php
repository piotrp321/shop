<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http;

use App\Customer\Application\Security\AuthenticatedCustomer;
use App\Invoicing\Application\InvoiceDocuments;
use App\Invoicing\Application\Port\InvoicePdf;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceNotFound;
use App\Shared\Infrastructure\Http\RateLimit;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * The documents of the customer's orders in their account (docs/features/invoicing/spec.md, F13): the owner is the
 * customer of the token (`sub` of the `shop` realm), copied onto each document from its order. A document of another
 * customer or of a guest is the same 404 as an unknown one; every response is `private, no-store`.
 */
final readonly class CustomerInvoiceController
{
    public function __construct(private InvoiceDocuments $documents, private InvoicePdf $pdf)
    {
    }

    #[Route('/api/v1/me/orders/{orderId}/invoices', name: 'invoicing_customer_list', methods: ['GET'])]
    public function list(string $orderId, #[CurrentUser] AuthenticatedCustomer $customer): JsonResponse
    {
        $documents = Uuid::isValid($orderId) ? $this->documents->ofCustomerOrder($customer->id(), $orderId) : [];

        return new JsonResponse(array_map(static fn (Invoice $invoice): array => [
            'invoiceId' => $invoice->id()->toString(),
            'kind' => InvoiceKind::Correction === $invoice->kind() ? 'correction' : 'invoice',
            'number' => $invoice->number()->toString(),
            'issuedAt' => $invoice->issuedAt()->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_RFC3339),
            'totalGross' => $invoice->totalGross(),
            'currency' => 'PLN',
            'correctedInvoiceId' => $invoice->correctedInvoiceId()?->toString(),
        ], $documents));
    }

    #[Route('/api/v1/me/invoices/{invoiceId}/pdf', name: 'invoicing_customer_pdf', methods: ['GET'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::INVOICE_DOWNLOAD, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_CUSTOMER])]
    public function pdf(string $invoiceId, #[CurrentUser] AuthenticatedCustomer $customer): Response
    {
        try {
            $document = $this->documents->ofCustomer(InvoiceId::fromString(strtolower($invoiceId)), $customer->id());
        } catch (\InvalidArgumentException) {
            $document = null;
        }
        if (null === $document) {
            throw new InvoiceNotFound();
        }

        return new Response($this->pdf->render($document), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $document->fileName()),
            'Cache-Control' => 'private, no-store',
        ]);
    }
}

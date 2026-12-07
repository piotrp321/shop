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
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
#[Security(name: 'shop')]
final readonly class CustomerInvoiceController
{
    public function __construct(private InvoiceDocuments $documents, private InvoicePdf $pdf)
    {
    }

    #[Route('/api/v1/me/orders/{orderId}/invoices', name: 'invoicing_customer_list', methods: ['GET'])]
    #[OA\Get(
        operationId: 'listCustomerOrderInvoices',
        summary: 'Invoices of an order of the customer',
        description: 'The invoices and corrections of an order of the customer of the token, oldest first. An order without documents, an order '
            .'of another customer or of a guest, an unknown order and an id that is no UUID all give an empty list.',
        tags: ['Invoicing'],
        parameters: [
            new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Id of the order.', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The documents. Possibly none.', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/CustomerInvoice'))),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
    #[OA\Get(
        operationId: 'getCustomerInvoicePdf',
        summary: 'The PDF of a document of the customer',
        description: 'The PDF of an invoice or a correction of an order of the customer of the token, as an attachment named after its number '
            .'(FV-2026-12-000001.pdf). Rate limited per account.',
        tags: ['Invoicing'],
        parameters: [
            new OA\Parameter(name: 'invoiceId', in: 'path', required: true, description: 'Id of the document.', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The PDF.',
                headers: [new OA\Header(header: 'Content-Disposition', description: 'attachment; filename=<number>.pdf', schema: new OA\Schema(type: 'string'))],
                content: new OA\MediaType(mediaType: 'application/pdf', schema: new OA\Schema(type: 'string', format: 'binary')),
            ),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(404, 'No such document of the customer: unknown, an id that is no UUID, a document of another customer or of a guest (problem details, one text for every case).'),
            new OA\Response(response: 429, description: 'Too many downloads of the customer (by the account): the rate limit of the PDFs. Problem details with a Polish `detail`; `Retry-After` tells the seconds to wait.', headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt.', schema: new OA\Schema(type: 'integer', minimum: 1))], content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem'))),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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

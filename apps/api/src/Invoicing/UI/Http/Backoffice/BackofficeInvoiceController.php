<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Backoffice;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Invoicing\Application\Command\CorrectInvoiceBuyer;
use App\Invoicing\Application\Command\ResendInvoiceByStaff;
use App\Invoicing\Application\Command\RetryKsefSubmission;
use App\Invoicing\Application\InvoiceDocument;
use App\Invoicing\Application\InvoiceDocuments;
use App\Invoicing\Application\Port\InvoicePdf;
use App\Invoicing\Application\Port\KsefUpo;
use App\Invoicing\Application\Port\KsefXml;
use App\Invoicing\Application\Query\BackofficeInvoicePage;
use App\Invoicing\Application\Query\InvalidBackofficeInvoiceCursor;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceNotFound;
use App\Shared\Infrastructure\Http\RateLimit;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The invoices in the panel (docs/features/invoicing/spec.md, D11, F10, F14–F16): the list, the card of a document with
 * the documents of its order, its PDF, XML and UPO, the email sent again, the retry in KSeF, the correction of the
 * buyer, and the documents of an order. Reading the documents and their files needs `finance.invoices.view`; sending
 * the email again, the retry in KSeF and the correction of the buyer need `finance.invoices.manage`. Every response is
 * `private, no-store` (PrivateResponseCacheSubscriber).
 */
#[Security(name: 'backoffice')]
final readonly class BackofficeInvoiceController
{
    /** A UUID in any letter case; anything else matches no route (404), like an unknown document. */
    public const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    private const string NOT_FOUND = 'No such document, or the id is not a UUID (problem details).';

    public function __construct(
        private InvoiceDocuments $documents,
        private InvoicePdf $pdf,
        private KsefXml $xml,
        private KsefUpo $upo,
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    #[Route('/api/v1/admin/invoices', name: 'invoicing_backoffice_list', methods: ['GET'])]
    #[OA\Get(
        operationId: 'listBackofficeInvoices',
        summary: 'Invoices and corrections',
        description: 'The documents of all orders, newest first by default. `q` finds the exact number of a document, the number '
            .'of an order or a NIP; `kind`, `ksefStatus`, the days `issuedFrom`–`issuedTo` (Europe/Warsaw, both included) '
            .'and `customerId` filter. The sort by the total goes with those filters only in a search (otherwise a 400 at `sort`). Keyset '
            .'pages: `after` is the `nextCursor` of the previous page of the same sort. Requires the `finance.invoices.view` permission.',
        tags: ['Invoicing'],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'The number of a document (FV/1/12/2026), of an order (R-100001) or a NIP (10 digits).', schema: new OA\Schema(type: 'string', maxLength: 64)),
            new OA\Parameter(name: 'kind', in: 'query', required: false, description: 'Invoices or corrections only.', schema: new OA\Schema(type: 'string', enum: InvoiceListQuery::KINDS)),
            new OA\Parameter(name: 'ksefStatus', in: 'query', required: false, description: 'The state in KSeF.', schema: new OA\Schema(type: 'string', enum: InvoiceListQuery::KSEF_STATUSES)),
            new OA\Parameter(name: 'issuedFrom', in: 'query', required: false, description: 'The first day of the issue (Europe/Warsaw).', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'issuedTo', in: 'query', required: false, description: 'The last day of the issue (Europe/Warsaw), not before `issuedFrom`.', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'customerId', in: 'query', required: false, description: 'The documents of one account of the shop (its `sub`).', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: InvoiceListQuery::MAX_CUSTOMER_ID_LENGTH)),
            new OA\Parameter(name: 'sort', in: 'query', required: false, description: 'By the moment of the issue or by the gross; `-` for descending.', schema: new OA\Schema(type: 'string', enum: InvoiceListQuery::SORTS, default: '-issuedAt')),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `nextCursor` of the previous page of the same sort.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: InvoiceListQuery::MAX_CURSOR_LENGTH)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of the list. Possibly an empty one.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeInvoiceList')),
            new ProblemResponse(400, 'Invalid query parameters or paging cursor, also a cursor of another sort or the sort by the total with a filter outside a search (problem details with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `finance.invoices.view` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_VIEW)]
    public function list(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] InvoiceListQuery $query = new InvoiceListQuery()): JsonResponse
    {
        try {
            $page = $this->queryBus->dispatch($query->toQuery())->last(HandledStamp::class)?->getResult();
        } catch (InvalidBackofficeInvoiceCursor) {
            // A cursor nobody issued (for this sort) is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(InvoiceListQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }
        \assert($page instanceof BackofficeInvoicePage);

        return new JsonResponse(InvoiceJson::page($page));
    }

    #[Route('/api/v1/admin/invoices/{invoiceId}', name: 'invoicing_backoffice_card', requirements: ['invoiceId' => self::UUID], methods: ['GET'])]
    #[OA\Get(
        operationId: 'getBackofficeInvoice',
        summary: 'The card of a document',
        description: 'The copy of a document as issued (seller, buyer, lines, sums by rate), what it corrects, its state in KSeF, the '
            .'documents of its order and the actions its state allows. Requires the `finance.invoices.view` permission.',
        tags: ['Invoicing'],
        parameters: [new OA\Parameter(name: 'invoiceId', in: 'path', required: true, description: 'Id of the document (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The document.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeInvoice')),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `finance.invoices.view` permission (problem details).'),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_VIEW)]
    public function card(string $invoiceId): JsonResponse
    {
        return $this->cardOf($this->document($invoiceId));
    }

    #[Route('/api/v1/admin/invoices/{invoiceId}/pdf', name: 'invoicing_backoffice_pdf', requirements: ['invoiceId' => self::UUID], methods: ['GET'])]
    #[OA\Get(
        operationId: 'getBackofficeInvoicePdf',
        summary: 'The PDF of a document',
        description: 'The PDF of a document as an attachment named after its number (FV-1-12-2026.pdf). Requires the `finance.invoices.view` permission.',
        tags: ['Invoicing'],
        parameters: [new OA\Parameter(name: 'invoiceId', in: 'path', required: true, description: 'Id of the document (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The PDF.', headers: [new OA\Header(header: 'Content-Disposition', description: 'attachment; filename=<number>.pdf', schema: new OA\Schema(type: 'string'))], content: new OA\MediaType(mediaType: 'application/pdf', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `finance.invoices.view` permission (problem details).'),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_VIEW)]
    public function pdf(string $invoiceId): Response
    {
        $document = $this->document($invoiceId);

        return self::file($this->pdf->render($document), 'application/pdf', $document->fileName());
    }

    #[Route('/api/v1/admin/invoices/{invoiceId}/xml', name: 'invoicing_backoffice_xml', requirements: ['invoiceId' => self::UUID], methods: ['GET'])]
    #[OA\Get(
        operationId: 'getBackofficeInvoiceXml',
        summary: 'The XML FA(3) of a document',
        description: 'The XML of a document in the structure FA(3) of KSeF, made from its copy and checked with the schema, as an '
            .'attachment named after its number (FV-1-12-2026.xml). Requires the `finance.invoices.view` permission.',
        tags: ['Invoicing'],
        parameters: [new OA\Parameter(name: 'invoiceId', in: 'path', required: true, description: 'Id of the document (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The XML.', headers: [new OA\Header(header: 'Content-Disposition', description: 'attachment; filename=<number>.xml', schema: new OA\Schema(type: 'string'))], content: new OA\MediaType(mediaType: 'application/xml', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `finance.invoices.view` permission (problem details).'),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_VIEW)]
    public function xml(string $invoiceId): Response
    {
        $document = $this->document($invoiceId);

        return self::file($this->xml->of($document->invoice, $document->corrected), 'application/xml', self::named($document, 'xml'));
    }

    #[Route('/api/v1/admin/invoices/{invoiceId}/upo', name: 'invoicing_backoffice_upo', requirements: ['invoiceId' => self::UUID], methods: ['GET'])]
    #[OA\Get(
        operationId: 'getBackofficeInvoiceUpo',
        summary: 'The UPO of a document accepted in KSeF',
        description: 'The confirmation of receipt (UPO) of a document accepted in KSeF, simulated and marked as demo, as an attachment '
            .'(UPO-FV-1-12-2026.xml). A document in another state of KSeF is a 409. Requires the `finance.invoices.view` permission.',
        tags: ['Invoicing'],
        parameters: [new OA\Parameter(name: 'invoiceId', in: 'path', required: true, description: 'Id of the document (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The UPO.', headers: [new OA\Header(header: 'Content-Disposition', description: 'attachment; filename=UPO-<number>.xml', schema: new OA\Schema(type: 'string'))], content: new OA\MediaType(mediaType: 'application/xml', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `finance.invoices.view` permission (problem details).'),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(409, 'The document is not accepted in KSeF (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_VIEW)]
    public function upo(string $invoiceId): Response
    {
        $document = $this->document($invoiceId);

        return self::file($this->upo->of($document->invoice, $document->corrected), 'application/xml', 'UPO-'.self::named($document, 'xml'));
    }

    #[Route(
        '/api/v1/admin/invoices/{invoiceId}/email',
        name: 'invoicing_backoffice_email',
        requirements: ['invoiceId' => self::UUID],
        methods: ['POST'],
        defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::INVOICE_RESEND, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_PATH],
    )]
    #[OA\Post(
        operationId: 'resendBackofficeInvoice',
        summary: 'Send a document to its buyer again',
        description: 'Sends the email of the document with its PDF to the address of its buyer again, at once. Limited per document, '
            .'whoever sends it. A document whose personal data the retention removed has no address: a 422. Requires the `finance.invoices.manage` permission.',
        tags: ['Invoicing'],
        parameters: [new OA\Parameter(name: 'invoiceId', in: 'path', required: true, description: 'Id of the document (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The email went to the address of the buyer.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeInvoiceEmail')),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `finance.invoices.manage` permission (problem details).'),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(422, 'The document has no address of its buyer (problem details).'),
            new OA\Response(response: 429, description: 'The document was sent again too many times: the rate limit per document. Problem details with a Polish `detail`; `Retry-After` tells the seconds to wait.', headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt.', schema: new OA\Schema(type: 'integer', minimum: 1))], content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem'))),
            new ProblemResponse(503, 'The mail transport did not take the email, or the keys of the token issuer cannot be fetched (problem details without detail).'),
        ],
    )]
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_MANAGE)]
    public function email(string $invoiceId): JsonResponse
    {
        $email = $this->commandBus->dispatch(new ResendInvoiceByStaff($invoiceId))->last(HandledStamp::class)?->getResult();
        \assert(\is_string($email));

        return new JsonResponse(['email' => $email]);
    }

    #[Route('/api/v1/admin/invoices/{invoiceId}/ksef-retry', name: 'invoicing_backoffice_ksef_retry', requirements: ['invoiceId' => self::UUID], methods: ['POST'])]
    #[OA\Post(
        operationId: 'retryBackofficeInvoiceKsef',
        summary: 'Send a rejected document to KSeF again',
        description: 'Queues a document that KSeF rejected for KSeF again (state `queued`); a document in another state is a 409. '
            .'Requires the `finance.invoices.manage` permission.',
        tags: ['Invoicing'],
        parameters: [new OA\Parameter(name: 'invoiceId', in: 'path', required: true, description: 'Id of the document (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The document as it is now.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeInvoice')),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `finance.invoices.manage` permission (problem details).'),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(409, 'The document is not rejected in KSeF (problem details). Nothing is changed.'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_MANAGE)]
    public function retryKsef(string $invoiceId): JsonResponse
    {
        $this->commandBus->dispatch(new RetryKsefSubmission(strtolower($invoiceId)));

        return $this->cardOf($this->document($invoiceId));
    }

    #[Route('/api/v1/admin/invoices/{invoiceId}/buyer-correction', name: 'invoicing_backoffice_buyer_correction', requirements: ['invoiceId' => self::UUID], methods: ['POST'])]
    #[OA\Post(
        operationId: 'correctBackofficeInvoiceBuyer',
        summary: 'Correct the buyer of the current invoice of an order',
        description: 'Corrects the buyer of the invoice by the rules of the documents of an order (docs/features/invoicing/spec.md): '
            .'the same NIP (or a person) gives a correction of the data, another NIP a correction to zero and a new invoice. '
            .'Only the current invoice of its order, at the `version` the staff member saw. Requires the `finance.invoices.manage` permission.',
        tags: ['Invoicing'],
        parameters: [new OA\Parameter(name: 'invoiceId', in: 'path', required: true, description: 'Id of the invoice (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CorrectBuyerRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The invoice with the new documents of its order among `related`.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeInvoice')),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `finance.invoices.manage` permission (problem details).'),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(409, 'The document is not the current invoice of its order, or it changed since the `version` sent (problem details). Nothing is changed.'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A key is missing or of a wrong type, a field breaks the rules of the billing details, the personal data of the buyer were removed, the buyer is the same as the current one of the invoice after the rules of the billing details, or the NIP changes after a return (problem details with Polish `violations` or `detail`). Nothing is changed.'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_MANAGE)]
    public function correctBuyer(string $invoiceId, #[RequiredKeysBody] CorrectBuyerRequest $body): JsonResponse
    {
        // Validated by the body: an int and the fields of the billing details.
        \assert(\is_int($body->version) && \is_string($body->type) && \is_string($body->name) && \is_string($body->street) && \is_string($body->postalCode) && \is_string($body->city));
        $nip = \is_string($body->nip) && '' !== $body->nip ? $body->nip : null;
        $this->commandBus->dispatch(new CorrectInvoiceBuyer(strtolower($invoiceId), $body->version, $body->type, $body->name, $nip, $body->street, $body->postalCode, $body->city));

        return $this->cardOf($this->document($invoiceId));
    }

    #[Route('/api/v1/admin/orders/{orderId}/invoices', name: 'invoicing_backoffice_order_invoices', requirements: ['orderId' => self::UUID], methods: ['GET'])]
    #[OA\Get(
        operationId: 'listBackofficeOrderInvoices',
        summary: 'Invoices of an order',
        description: 'The invoices and corrections of an order, oldest first; an order without documents and an unknown one give an '
            .'empty list. Requires the `finance.invoices.view` permission.',
        tags: ['Invoicing'],
        parameters: [new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Id of the order (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The documents. Possibly none.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeOrderInvoices')),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `finance.invoices.view` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_VIEW)]
    public function orderInvoices(string $orderId): JsonResponse
    {
        return new JsonResponse(['items' => InvoiceJson::documents($this->documents->ofOrder(strtolower($orderId)))]);
    }

    /**
     * @throws InvoiceNotFound
     */
    private function document(string $invoiceId): InvoiceDocument
    {
        return $this->documents->of(self::id($invoiceId)) ?? throw new InvoiceNotFound();
    }

    private function cardOf(InvoiceDocument $document): JsonResponse
    {
        return new JsonResponse(InvoiceJson::card(
            $document,
            $this->documents->ofOrder($document->invoice->order()->orderId),
            $this->authorization->isGranted(PermissionCatalog::FINANCE_INVOICES_MANAGE),
        ));
    }

    private static function id(string $invoiceId): InvoiceId
    {
        return InvoiceId::fromString(strtolower($invoiceId));
    }

    private static function named(InvoiceDocument $document, string $extension): string
    {
        return str_replace('/', '-', $document->invoice->number()->toString()).'.'.$extension;
    }

    private static function file(string $content, string $type, string $name): Response
    {
        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => $type,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name),
            'Cache-Control' => 'private, no-store',
        ]);
    }
}

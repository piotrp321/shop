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
use App\Shared\UI\Http\RequiredKeysBody;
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
final readonly class BackofficeInvoiceController
{
    /** A UUID in any letter case; anything else matches no route (404), like an unknown document. */
    public const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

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
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_VIEW)]
    public function card(string $invoiceId): JsonResponse
    {
        return $this->cardOf($this->document($invoiceId));
    }

    #[Route('/api/v1/admin/invoices/{invoiceId}/pdf', name: 'invoicing_backoffice_pdf', requirements: ['invoiceId' => self::UUID], methods: ['GET'])]
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_VIEW)]
    public function pdf(string $invoiceId): Response
    {
        $document = $this->document($invoiceId);

        return self::file($this->pdf->render($document), 'application/pdf', $document->fileName());
    }

    #[Route('/api/v1/admin/invoices/{invoiceId}/xml', name: 'invoicing_backoffice_xml', requirements: ['invoiceId' => self::UUID], methods: ['GET'])]
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_VIEW)]
    public function xml(string $invoiceId): Response
    {
        $document = $this->document($invoiceId);

        return self::file($this->xml->of($document->invoice, $document->corrected), 'application/xml', self::named($document, 'xml'));
    }

    #[Route('/api/v1/admin/invoices/{invoiceId}/upo', name: 'invoicing_backoffice_upo', requirements: ['invoiceId' => self::UUID], methods: ['GET'])]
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
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_MANAGE)]
    public function email(string $invoiceId): JsonResponse
    {
        $email = $this->commandBus->dispatch(new ResendInvoiceByStaff($invoiceId))->last(HandledStamp::class)?->getResult();
        \assert(\is_string($email));

        return new JsonResponse(['email' => $email]);
    }

    #[Route('/api/v1/admin/invoices/{invoiceId}/ksef-retry', name: 'invoicing_backoffice_ksef_retry', requirements: ['invoiceId' => self::UUID], methods: ['POST'])]
    #[IsGranted(PermissionCatalog::FINANCE_INVOICES_MANAGE)]
    public function retryKsef(string $invoiceId): JsonResponse
    {
        $this->commandBus->dispatch(new RetryKsefSubmission(strtolower($invoiceId)));

        return $this->cardOf($this->document($invoiceId));
    }

    #[Route('/api/v1/admin/invoices/{invoiceId}/buyer-correction', name: 'invoicing_backoffice_buyer_correction', requirements: ['invoiceId' => self::UUID], methods: ['POST'])]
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

<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Port\CatalogImage;
use App\Ordering\Application\Query\BackofficeReturnRequestList;
use App\Ordering\Application\Query\BackofficeReturnRequestListItem;
use App\Ordering\Application\Query\GetBackofficeReturnRequest;
use App\Ordering\Application\Query\GetOrderLineImages;
use App\Ordering\Application\Query\InvalidBackofficeOrderCursor;
use App\Ordering\Application\Query\ListBackofficeReturnRequests;
use App\Ordering\Application\Query\ReturnRequestSearch;
use App\Ordering\Application\View\BackofficeReturnRequestView;
use App\Ordering\Domain\OrderOwner;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The return and complaint requests in the panel: the list and the detail (docs/features/post-sale/spec.md). Every
 * response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class BackofficeReturnRequestsController
{
    use HandleTrait;

    /** The variants Catalog is asked for at once (OrderCatalog). */
    private const int IMAGES_PER_ASK = 50;

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly AuthorizationCheckerInterface $authorization,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/return-requests', name: 'ordering_backoffice_return_requests', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listReturnRequests',
        summary: 'Return and complaint requests',
        description: 'A page of the requests: those waiting for a decision (`status=submitted`) oldest first, any other filter newest first, then by id. '
            .'The total is only on the first page. Requires the `returns.view` permission.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', required: false, description: 'Only the requests in this status.', schema: new OA\Schema(type: 'string', enum: BackofficeReturnRequestListQuery::STATUSES)),
            new OA\Parameter(name: 'kind', in: 'query', required: false, description: 'Only the requests of this kind.', schema: new OA\Schema(type: 'string', enum: BackofficeReturnRequestListQuery::KINDS)),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `nextCursor` of the previous page of the same filters.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: BackofficeOrderListQuery::MAX_CURSOR_LENGTH)),
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'The number of an order (`R-100001`, its requests) or of a request (`R-100001/1`), any letter case.', schema: new OA\Schema(type: 'string', maxLength: ReturnRequestSearch::MAX_LENGTH)),
            new OA\Parameter(name: 'customerId', in: 'query', required: false, description: 'Only the requests of the orders of one account of the shop (its `sub`).', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: OrderOwner::MAX_CUSTOMER_ID_LENGTH)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: ListBackofficeReturnRequests::MAX_PER_PAGE, default: ListBackofficeReturnRequests::DEFAULT_PER_PAGE)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of the list. Possibly an empty one.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeReturnRequestList')),
            new ProblemResponse(400, 'A parameter is invalid, or the cursor was not issued for these filters (problem details with Polish `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `returns.view` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::RETURNS_VIEW)]
    public function list(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] BackofficeReturnRequestListQuery $query = new BackofficeReturnRequestListQuery()): JsonResponse
    {
        $status = null === $query->status ? null : ReturnRequestStatus::from($query->status);
        $kind = null === $query->kind ? null : ReturnRequestKind::from($query->kind);
        try {
            $list = $this->handle(new ListBackofficeReturnRequests($status, $kind, $query->after, $query->perPage, $query->search(), $query->customer()));
        } catch (InvalidBackofficeOrderCursor) {
            // A cursor nobody issued (for these filters) is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(BackofficeOrderListQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }
        \assert($list instanceof BackofficeReturnRequestList);
        $images = [];
        foreach (array_chunk(array_values(array_unique(array_map(static fn (BackofficeReturnRequestListItem $item): string => $item->firstVariantId, $list->items))), self::IMAGES_PER_ASK) as $chunk) {
            /** @var array<string, CatalogImage> $chunkImages */
            $chunkImages = $this->handle(new GetOrderLineImages($chunk));
            $images += $chunkImages;
        }

        return new JsonResponse(BackofficeReturnRequestJson::list($list, $images));
    }

    #[Route('/api/v1/admin/return-requests/{requestId}', name: 'ordering_backoffice_return_request', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getReturnRequest',
        summary: 'Return or complaint request',
        description: 'The request with its lines (the line of the order, the pieces ordered and returned so far, the pieces requested), the refund of '
            .'all the pieces requested while it waits for a decision (`quoteAmount`, null when they no longer fit the order) and what the staff member may do '
            .'(`canDecide`: with `returns.decide`, while the request waits). Requires the `returns.view` permission.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'requestId', in: 'path', required: true, description: 'Request id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The request.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeReturnRequest')),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `returns.view` permission (problem details).'),
            new ProblemResponse(404, 'No such request, or the id is not a UUID (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::RETURNS_VIEW)]
    public function detail(string $requestId): JsonResponse
    {
        $request = $this->handle(new GetBackofficeReturnRequest($requestId));
        \assert($request instanceof BackofficeReturnRequestView);

        return new JsonResponse(BackofficeReturnRequestJson::request($request, $this->authorization->isGranted(PermissionCatalog::RETURNS_DECIDE)));
    }
}

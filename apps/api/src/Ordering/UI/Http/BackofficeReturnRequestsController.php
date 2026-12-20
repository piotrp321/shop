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
use App\Ordering\Application\View\BackofficeReturnRequestView;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestStatus;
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
    #[IsGranted(PermissionCatalog::RETURNS_VIEW)]
    public function detail(string $requestId): JsonResponse
    {
        $request = $this->handle(new GetBackofficeReturnRequest($requestId));
        \assert($request instanceof BackofficeReturnRequestView);

        return new JsonResponse(BackofficeReturnRequestJson::request($request, $this->authorization->isGranted(PermissionCatalog::RETURNS_DECIDE)));
    }
}

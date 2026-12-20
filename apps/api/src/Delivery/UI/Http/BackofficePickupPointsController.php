<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The search of the pickup points for the panel, where staff choose another point of an order
 * (docs/features/order-edit/spec.md): the search of the checkout behind the backoffice token and `orders.edit`.
 */
final readonly class BackofficePickupPointsController
{
    public function __construct(#[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus)
    {
    }

    #[Route('/api/v1/admin/pickup-points', name: 'delivery_backoffice_pickup_points', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::ORDERS_EDIT)]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] PickupPointsQuery $query): JsonResponse
    {
        return PickupPointsController::search($this->queryBus, $query);
    }
}

<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Inventory\Application\Query\GetPickingPlan;
use App\Inventory\Application\Query\PickingPlanLine;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class PickingPlanController
{
    use HandleTrait;

    /** The alphabet of ReservationKey; anything else matches no route (404), like an unknown reservation. */
    private const string KEY = '[A-Za-z0-9._:-]{1,100}';

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/reservations/{reservationKey}/picking-plan', name: 'inventory_picking_plan', requirements: ['reservationKey' => self::KEY], methods: ['GET'])]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_VIEW)]
    public function __invoke(string $reservationKey): JsonResponse
    {
        /** @var list<PickingPlanLine> $plan */
        $plan = $this->handle(new GetPickingPlan($reservationKey));

        return new JsonResponse(new PickingPlanResponse(array_map(PickingPlanLineResponse::of(...), $plan)));
    }
}

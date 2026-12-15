<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Inventory\Application\Query\GetPickingPlan;
use App\Inventory\Application\Query\PickingPlanLine;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getPickingPlan',
        summary: 'Picking plan of an active reservation',
        description: 'Which warehouses the shipment of an active reservation takes each line from, by the rule of the '
            .'shipment (warehouses by priority, then code, each giving what it holds) applied to the stocks as they are '
            .'now. The shipment sends this plan as `picking` and takes exactly it under lock; when the stocks changed so that it '
            .'no longer fits, the shipment answers 409 `picking-plan-changed` and the plan is read again. The '
            .'reservation key of an order is its id. Requires the `inventory.stock.view` permission.',
        tags: ['Inventory'],
        parameters: [
            new OA\Parameter(name: 'reservationKey', in: 'path', required: true, description: 'Reservation key (the order id for an order).', schema: new OA\Schema(type: 'string', maxLength: 100, pattern: '^[A-Za-z0-9._:-]+$')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The plan, a line per reserved variant.', content: new OA\JsonContent(ref: new Model(type: PickingPlanResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `inventory.stock.view` permission (problem details).'),
            new ProblemResponse(404, 'No such reservation, the reservation is released or committed, or the key is malformed (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_VIEW)]
    public function __invoke(string $reservationKey): JsonResponse
    {
        /** @var list<PickingPlanLine> $plan */
        $plan = $this->handle(new GetPickingPlan($reservationKey));

        return new JsonResponse(new PickingPlanResponse(array_map(PickingPlanLineResponse::of(...), $plan)));
    }
}

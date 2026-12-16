<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'searchBackofficePickupPoints',
        summary: 'Search pickup points',
        description: 'The pickup points whose postal code or city (without letter case) begins with `query`, by city and code, at most 20. Requires `orders.edit`.',
        tags: ['Delivery'],
        parameters: [new OA\Parameter(name: 'query', in: 'query', required: true, description: 'The beginning of a postal code or a city, 2 to 60 characters once trimmed.', schema: new OA\Schema(type: 'string', maxLength: 60, minLength: 2), example: 'Kra')],
        responses: [
            new OA\Response(response: 200, description: 'The points, maybe none.', content: new OA\JsonContent(
                required: ['items'],
                properties: [new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: PickupPointResponse::class)))],
            )),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `orders.edit` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::ORDERS_EDIT)]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] PickupPointsQuery $query): JsonResponse
    {
        return PickupPointsController::search($this->queryBus, $query);
    }
}

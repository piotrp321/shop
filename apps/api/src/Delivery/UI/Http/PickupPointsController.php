<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Delivery\Application\Query\PickupPointView;
use App\Delivery\Application\Query\SearchPickupPoints;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The search of the demonstration pickup points for the checkout (docs/features/checkout-delivery/spec.md, D7):
 * public, at most 20 points whose postal code or city begins with the text.
 */
final readonly class PickupPointsController
{
    public function __construct(#[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus)
    {
    }

    #[Route('/api/v1/pickup-points', name: 'delivery_pickup_points', methods: ['GET'])]
    #[OA\Get(
        operationId: 'searchPickupPoints',
        summary: 'Search pickup points',
        description: 'The pickup points whose postal code or city (without letter case) begins with `query`, by city and code, at most 20.',
        tags: ['Delivery'],
        parameters: [new OA\Parameter(name: 'query', in: 'query', required: true, description: 'The beginning of a postal code or a city, 2 to 60 characters once trimmed.', schema: new OA\Schema(type: 'string', maxLength: 60, minLength: 2), example: 'Kra')],
        responses: [
            new OA\Response(response: 200, description: 'The points, maybe none.', content: new OA\JsonContent(
                required: ['items'],
                properties: [new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: PickupPointResponse::class)))],
            )),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
        ],
    )]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] PickupPointsQuery $query): JsonResponse
    {
        return self::search($this->queryBus, $query);
    }

    /**
     * The answer of the search, the same for the checkout and the panel.
     */
    public static function search(MessageBusInterface $queryBus, PickupPointsQuery $query): JsonResponse
    {
        $views = $queryBus->dispatch(new SearchPickupPoints($query->query))->last(HandledStamp::class)?->getResult();
        \assert(\is_array($views));
        $items = [];
        foreach ($views as $view) {
            \assert($view instanceof PickupPointView);
            $items[] = PickupPointResponse::of($view);
        }

        return new JsonResponse(['items' => $items]);
    }
}

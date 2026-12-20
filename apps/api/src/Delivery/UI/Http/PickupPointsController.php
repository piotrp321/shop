<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Delivery\Application\Query\PickupPointView;
use App\Delivery\Application\Query\SearchPickupPoints;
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

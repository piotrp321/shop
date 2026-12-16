<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Delivery\Application\Query\DeliveryMethodView;
use App\Delivery\Application\Query\ListDeliveryMethods;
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

final class ListDeliveryMethodsController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/delivery-methods', name: 'delivery_methods', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listDeliveryMethods',
        summary: 'The delivery methods',
        description: 'Every delivery method, without pages: the active ones (at most 20) by position, then by name; then the '
            .'inactive ones by name (a method is never deleted, only disabled). The filter of the order list. Requires the `system.delivery_methods.view` permission.',
        tags: ['Delivery'],
        responses: [
            new OA\Response(response: 200, description: 'The methods.', content: new OA\JsonContent(ref: new Model(type: DeliveryMethodListResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `system.delivery_methods.view` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::SYSTEM_DELIVERY_METHODS_VIEW)]
    public function __invoke(): JsonResponse
    {
        /** @var list<DeliveryMethodView> $methods */
        $methods = $this->handle(new ListDeliveryMethods());

        return new JsonResponse(DeliveryMethodListResponse::of($methods));
    }
}

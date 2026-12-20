<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Delivery\Application\Query\DeliveryMethodView;
use App\Delivery\Application\Query\ListDeliveryMethods;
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
    #[IsGranted(PermissionCatalog::SYSTEM_DELIVERY_METHODS_VIEW)]
    public function __invoke(): JsonResponse
    {
        /** @var list<DeliveryMethodView> $methods */
        $methods = $this->handle(new ListDeliveryMethods());

        return new JsonResponse(DeliveryMethodListResponse::of($methods));
    }
}

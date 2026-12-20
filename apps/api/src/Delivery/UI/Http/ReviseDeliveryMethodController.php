<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Delivery\Application\Command\ReviseDeliveryMethod;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Changes a delivery method. The checks run in this order: the token (401), the permission (403), the method (404, before
 * the body, #[ExistingDeliveryMethod]), the body (400, 415, 422), then the version, the limit and the name (409).
 */
final readonly class ReviseDeliveryMethodController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private DeliveryMethodResponder $responder,
    ) {
    }

    #[Route('/api/v1/admin/delivery-methods/{id}', name: 'delivery_revise_method', methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::SYSTEM_DELIVERY_METHODS_MANAGE)]
    #[ExistingDeliveryMethod]
    public function __invoke(string $id, #[RequiredKeysBody] ReviseDeliveryMethodRequest $method): JsonResponse
    {
        // Validated by the payload mapping.
        \assert(\is_string($method->name) && \is_int($method->priceGross) && \is_bool($method->active) && \is_int($method->position) && \is_int($method->version));
        \assert((null === $method->description || \is_string($method->description)) && (null === $method->freeFromGross || \is_int($method->freeFromGross)));
        \assert((null === $method->trackingUrlTemplate || \is_string($method->trackingUrlTemplate)) && \is_string($method->kind));

        $this->commandBus->dispatch(new ReviseDeliveryMethod(
            $id,
            $method->version,
            $method->name,
            $method->description,
            $method->priceGross,
            $method->freeFromGross,
            $method->active,
            $method->position,
            $method->trackingUrlTemplate,
            $method->kind,
        ));

        return $this->responder->respond($id);
    }
}

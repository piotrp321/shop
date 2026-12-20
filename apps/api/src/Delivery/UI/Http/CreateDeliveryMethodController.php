<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Delivery\Application\Command\CreateDeliveryMethod;
use App\Shared\Infrastructure\Http\Idempotency\AdminCreations;
use App\Shared\UI\Http\IdempotencyKeyHeader;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class CreateDeliveryMethodController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private DeliveryMethodResponder $responder,
        private AdminCreations $creations,
    ) {
    }

    #[Route('/api/v1/admin/delivery-methods', name: 'delivery_create_method', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::SYSTEM_DELIVERY_METHODS_MANAGE)]
    public function __invoke(#[CurrentUser] AuthenticatedStaffMember $staffMember, Request $request, #[RequiredKeysBody] CreateDeliveryMethodRequest $method): JsonResponse
    {
        // Validated by the payload mapping.
        \assert(\is_string($method->name) && \is_int($method->priceGross) && \is_bool($method->active) && \is_int($method->position));
        \assert((null === $method->description || \is_string($method->description)) && (null === $method->freeFromGross || \is_int($method->freeFromGross)));
        \assert((null === $method->trackingUrlTemplate || \is_string($method->trackingUrlTemplate)) && \is_string($method->kind));

        $key = IdempotencyKeyHeader::of($request);
        $creation = $this->creations->create($staffMember->id(), $key, 'createDeliveryMethod', $method, fn (string $id) => $this->commandBus->dispatch(new CreateDeliveryMethod(
            $id,
            $method->name,
            $method->description,
            $method->priceGross,
            $method->freeFromGross,
            $method->active,
            $method->position,
            $method->trackingUrlTemplate,
            $method->kind,
        )));

        if (!$creation->created) {
            return $this->responder->respond($creation->id, Response::HTTP_OK);
        }
        $response = $this->responder->respond($creation->id, Response::HTTP_CREATED);
        $response->headers->set('Location', '/api/v1/admin/delivery-methods/'.$creation->id);

        return $response;
    }
}

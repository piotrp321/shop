<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\ChangeTrackingNumber;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A staff member adds, replaces or removes the tracking number of a shipped or delivered order. The checks run in the
 * order of the specification: the token (401), changing the number (403, the attribute, before the body), the body
 * (400, 415, 422), the order (404), then its version and status (409). Every response is `private, no-store`
 * (PrivateResponseCacheSubscriber).
 */
final class ChangeTrackingNumberController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'command.bus')] MessageBusInterface $commandBus,
        private readonly BackofficeOrderResponder $responder,
    ) {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/orders/{orderId}/tracking-number', name: 'ordering_backoffice_change_tracking_number', requirements: ['orderId' => BackofficeOrderController::UUID], methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::ORDERS_FULFIL)]
    public function __invoke(
        string $orderId,
        #[RequiredKeysBody]
        ChangeTrackingNumberRequest $change,
    ): JsonResponse {
        // Validated by the payload mapping: a string or null, and an integer.
        \assert((null === $change->trackingNumber || \is_string($change->trackingNumber)) && \is_int($change->version));

        $order = $this->handle(new ChangeTrackingNumber($orderId, $change->version, $change->trackingNumber));
        \assert($order instanceof BackofficeOrderView);

        return $this->responder->respond($order);
    }
}

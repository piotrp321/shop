<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\StaffTransition;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A staff member changes the status of an order. The checks run in the order of the specification: the token (401),
 * seeing orders (403, the attribute, before the body), the body (400, 415, 422), the permission of the transition of
 * the body (403), the order (404), then its version and status (409). Every response is `private, no-store`
 * (PrivateResponseCacheSubscriber).
 */
final class ChangeOrderStatusController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'command.bus')] MessageBusInterface $commandBus,
        private readonly AuthorizationCheckerInterface $authorization,
        private readonly BackofficeOrderResponder $responder,
    ) {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/orders/{orderId}/status-changes', name: 'ordering_backoffice_change_status', requirements: ['orderId' => BackofficeOrderController::UUID], methods: ['POST'])]
    #[IsGranted(PermissionCatalog::ORDERS_VIEW)]
    public function __invoke(
        string $orderId,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[RequiredKeysBody]
        ChangeOrderStatusRequest $change,
    ): JsonResponse {
        // Validated by the payload mapping: a transition, an integer and a string or null.
        \assert(\is_string($change->transition) && \is_int($change->version) && (null === $change->note || \is_string($change->note)) && (null === $change->trackingNumber || \is_string($change->trackingNumber)));
        $transition = StaffTransition::from($change->transition);
        if (!$this->authorization->isGranted(BackofficeOrderAttributes::CHANGE_ORDER_STATUS, $transition)) {
            throw new AccessDeniedException();
        }

        try {
            $order = $this->handle(new ChangeOrderStatus($orderId, $transition, $change->version, $change->note, $staffMember->id(), $staffMember->username(), $change->trackingNumber, $change->picking(), $change->lines(), PermissionCatalog::ORDER_TRANSITIONS[$transition->value]));
        } catch (InvalidReturnQuantities $refused) {
            throw ReturnLinesInput::unprocessable($change, $refused);
        }
        \assert($order instanceof BackofficeOrderView);

        return $this->responder->respond($order);
    }
}

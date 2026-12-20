<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\CompleteRefund;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A staff member marks the refund of an order made. The checks run in the order of the specification: the token
 * (401), completing refunds (403, the attribute, before the body), the body (400, 415, 422), the order (404), then its
 * version and refund (409). Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class CompleteRefundController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'command.bus')] MessageBusInterface $commandBus,
        private readonly BackofficeOrderResponder $responder,
    ) {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/orders/{orderId}/refund-completion', name: 'ordering_backoffice_complete_refund', requirements: ['orderId' => BackofficeOrderController::UUID], methods: ['POST'])]
    #[IsGranted(PermissionCatalog::FINANCE_REFUNDS_MANAGE)]
    public function __invoke(
        string $orderId,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[RequiredKeysBody]
        CompleteRefundRequest $completion,
    ): JsonResponse {
        // Validated by the payload mapping: an integer and a string or null.
        \assert(\is_int($completion->version) && (null === $completion->note || \is_string($completion->note)) && (null === $completion->returnId || \is_string($completion->returnId)));

        $order = $this->handle(new CompleteRefund($orderId, $completion->version, $completion->note, $staffMember->id(), $staffMember->username(), $completion->returnId));
        \assert($order instanceof BackofficeOrderView);

        return $this->responder->respond($order);
    }
}

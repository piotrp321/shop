<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\ChangeOrderDetails;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Domain\InvalidOrderDetails;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * A staff member corrects the contact, the shipping address or the pickup point and the billing details of an order
 * before its shipment (docs/features/order-edit/spec.md). The checks run in this order: the token (401), the permission
 * (403, before the body), the body (400, 415, 422), the order (404), its version and status (409), the details against
 * the kind of the delivery (422 at the field). Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class ChangeOrderDetailsController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'command.bus')] MessageBusInterface $commandBus,
        private readonly BackofficeOrderResponder $responder,
    ) {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/orders/{orderId}/details', name: 'ordering_backoffice_change_details', requirements: ['orderId' => BackofficeOrderController::UUID], methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::ORDERS_EDIT)]
    public function __invoke(
        string $orderId,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[RequiredKeysBody]
        ChangeOrderDetailsRequest $details,
    ): JsonResponse {
        // Validated by the payload mapping.
        \assert(\is_int($details->version) && \is_string($details->email) && \is_string($details->fullName) && \is_string($details->phone));
        \assert((null === $details->street || \is_string($details->street)) && (null === $details->postalCode || \is_string($details->postalCode)) && (null === $details->city || \is_string($details->city)) && (null === $details->pickupPointId || \is_string($details->pickupPointId)));

        try {
            $order = $this->handle(new ChangeOrderDetails(
                $orderId,
                $details->version,
                $details->email,
                $details->fullName,
                $details->phone,
                $details->street,
                $details->postalCode,
                $details->city,
                $details->pickupPointId,
                OrderPlacement::billingDetails($details->billingDetails),
                $staffMember->id(),
                $staffMember->username(),
            ));
        } catch (InvalidOrderDetails $refused) {
            throw new UnprocessableEntityHttpException(previous: new ValidationFailedException($details, new ConstraintViolationList([new ConstraintViolation($refused->getMessage(), null, [], $details, $refused->field, null)])));
        }
        \assert($order instanceof BackofficeOrderView);

        return $this->responder->respond($order);
    }
}

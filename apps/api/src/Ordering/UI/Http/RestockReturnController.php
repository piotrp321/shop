<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\RestockReturn;
use App\Ordering\Application\Port\ReturnedWarehouseMissing;
use App\Ordering\Application\View\BackofficeOrderView;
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
 * A staff member puts the goods of a returned order fit for sale back on the stock (P4 of
 * docs/features/order-management/spec.md). The checks run in the order of the specification: the token (401), the
 * permission (403, the attribute, before the body), the body (400, 415, 422), the order (404), its version and status (409),
 * then the quantities against the lines and the variants against the catalogue (422). Every response is
 * `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class RestockReturnController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'command.bus')] MessageBusInterface $commandBus,
        private readonly BackofficeOrderResponder $responder,
    ) {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/orders/{orderId}/return-restock', name: 'ordering_backoffice_restock_return', requirements: ['orderId' => BackofficeOrderController::UUID], methods: ['POST'])]
    #[IsGranted(PermissionCatalog::ORDERS_RESTOCK)]
    public function __invoke(
        string $orderId,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[RequiredKeysBody]
        RestockReturnRequest $restock,
    ): JsonResponse {
        // Validated by the payload mapping: an integer and a string or null.
        \assert(\is_string($restock->returnId) && \is_int($restock->version) && \is_string($restock->warehouseId) && (null === $restock->note || \is_string($restock->note)));

        try {
            $order = $this->handle(new RestockReturn(
                $orderId,
                $restock->returnId,
                $restock->version,
                $restock->warehouseId,
                $restock->lines(),
                $restock->note,
                $staffMember->id(),
                $staffMember->username(),
            ));
        } catch (ReturnedWarehouseMissing $missing) {
            // The warehouse is a field of the body, so its absence is a violation there.
            throw new UnprocessableEntityHttpException(previous: new ValidationFailedException($restock, new ConstraintViolationList([new ConstraintViolation($missing->getMessage(), null, [], $restock, 'warehouseId', $restock->warehouseId)])));
        }
        \assert($order instanceof BackofficeOrderView);

        return $this->responder->respond($order);
    }
}

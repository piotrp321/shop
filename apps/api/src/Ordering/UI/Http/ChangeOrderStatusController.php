<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\StaffTransition;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'changeOrderStatus',
        summary: 'Change the status of an order',
        description: 'Ships (the reserved units leave the stock), delivers, cancels (a new or a paid order; the reservation is released, '
            .'for a paid order a refund of the gross total is due in 14 days, for a new one the usage of its discount code is '
            .'released as by its expiry and nothing is refunded) or registers the return of an order (shipped or delivered; a refund is '
            .'due in 14 days, the stock stays). A return takes the returned pieces (`lines`, null for the whole order): the refund is '
            .'the value of the returned pieces after the discounts, half up per line, and the cost of the delivery only when every piece comes back '
            .'(`return-quote` gives it beforehand). Requires `orders.view` and the permission of the transition: `orders.fulfil` to ship '
            .'and deliver, `orders.cancel` to cancel, `orders.return` to register a return. A note is required to cancel and to register a return. A shipment takes an optional tracking number (`trackingNumber`, null or blank for none; the other transitions take none) and the picking plan of the order as the staff member saw it (`picking`, null for the other transitions): the units leave exactly the warehouses of the plan. Send the `version` of the order you saw: '
            .'an order changed since then is a 409 and nothing is changed, so repeating a change that succeeded is a 409 too. The '
            .'history entry names the staff member of the token. The customer gets an email about a shipment (with the tracking number and its link, '
            .'if there is one), a cancellation and a return.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Order id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ChangeOrderStatusRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The order as saved.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeOrder')),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `orders.view` permission, or the permission of the transition: `orders.fulfil` to ship or deliver, `orders.cancel` to cancel, `orders.return` to register a return (problem details).'),
            new ProblemResponse(404, 'No such order, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, 'The order changed since the given version, its status does not allow the change, or the picking plan of a shipment no longer fits the stock (problem details with a stable `type`, see `BackofficeOrderConflictProblem`). Nothing is changed.', 'BackofficeOrderConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'The transition is unknown, the version is not an integer of at least 1, the note breaks its rules or is missing to cancel or register a return, the picking plan is malformed (or given for another transition than a shipment), the returned pieces are not of the order, over its quantities, in a request of the customer waiting for a decision, none at all or given for another transition (at `lines`, `lines[i].variantId` or `lines[i].quantity`), or a key is missing or of a wrong type (problem details with Polish `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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

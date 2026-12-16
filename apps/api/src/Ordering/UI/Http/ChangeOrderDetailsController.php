<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\ChangeOrderDetails;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Domain\InvalidOrderDetails;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'changeOrderDetails',
        summary: 'Correct the details of an order',
        description: 'Replaces the contact (email, full name, phone), the shipping address of a courier order or the pickup point of an '
            .'order to a pickup point, and the billing details of an order that is new or paid. The delivery method does not change: a '
            .'courier order takes an address and no point, an order to a pickup point another point (or `null` to keep its point), no '
            .'address and billing details. Requires `orders.edit`. Send the `version` of the order you saw: an order changed since then '
            .'(also shipped) is a 409 and nothing is changed. The changed fields go to the timeline (`details`) with their values before '
            .'and after and the staff member of the token; details equal to the stored ones change nothing and keep the version. The '
            .'customer gets no email.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Order id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ChangeOrderDetailsRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The order as saved.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeOrder')),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `orders.edit` permission (problem details).'),
            new ProblemResponse(404, 'No such order, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, 'The order changed since the given version, it is past the shipment or cancelled, or its personal data were removed (problem details with a stable `type`, see `BackofficeOrderConflictProblem`). Nothing is changed.', 'BackofficeOrderConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field breaks its rules, a key is missing or of a wrong type, or the details do not fit the delivery of the order: an address of an order to a pickup point, a point of a courier order, a missing part of the address, missing billing details of an order to a pickup point or an unknown point (problem details with Polish `violations` at the field).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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

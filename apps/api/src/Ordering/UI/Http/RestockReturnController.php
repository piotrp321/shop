<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\RestockReturn;
use App\Ordering\Application\Port\ReturnedWarehouseMissing;
use App\Ordering\Application\View\BackofficeOrderView;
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
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'restockOrderReturn',
        summary: 'Put the goods of a return of an order back on the stock',
        description: 'Records how many pieces of each line of a return of an order are fit for sale and receives them on the stock '
            .'(a receipt of the staff member with the note "Zwrot <sequence> zamówienia <number>" in the stock history of each variant). '
            .'Once per return; the status, the history of statuses and the refunds stay. Requires the `orders.restock` permission. '
            .'Send the `version` of the order you saw: an order changed since then is a 409, so repeating a restock that '
            .'succeeded is a 409 too.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Order id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: RestockReturnRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The order as saved.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeOrder')),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `orders.restock` permission (problem details).'),
            new ProblemResponse(404, 'No such order, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, 'The order changed since the given version, or the return is not of the order or its goods do not wait to be restocked (problem details with a stable `type`, see `BackofficeOrderConflictProblem`). Nothing is changed.', 'BackofficeOrderConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A key is missing or of a wrong type, the note breaks its rules (Polish `violations`), a variant is not of the order or given twice, a quantity is over the pieces of the line returned with the return, the warehouse does not exist (a violation at `warehouseId`), or a variant to restock is no longer in the catalogue (problem details with a Polish `detail`). Nothing is changed.'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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

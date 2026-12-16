<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\CompleteRefund;
use App\Ordering\Application\View\BackofficeOrderView;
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
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'completeOrderRefund',
        summary: 'Mark the refund of an order made',
        description: 'Marks a refund to do of an order (of a return, `returnId`, or of the cancellation by staff, `returnId` null) as made, with the staff member of the token, '
            .'the moment and an optional note; the money itself is transferred by hand, outside the system. The status of the order '
            .'stays and no history entry is added. Requires the `finance.refunds.manage` permission. Send the `version` of the order you saw: an '
            .'order changed since then is a 409, so repeating a completion that succeeded is a 409 too.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Order id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CompleteRefundRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The order as saved.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeOrder')),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `finance.refunds.manage` permission (problem details).'),
            new ProblemResponse(404, 'No such order, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, 'The order changed since the given version, or it has no such refund to do (problem details with a stable `type`, see `BackofficeOrderConflictProblem`). Nothing is changed.', 'BackofficeOrderConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'The version is not an integer of at least 1, the note breaks its rules, or a key is missing or of a wrong type (problem details with Polish `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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

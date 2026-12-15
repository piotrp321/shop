<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\AddOrderNote;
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
 * A staff member who sees orders adds an internal note to one (docs/features/admin-tools/spec.md, N1–N4). The checks
 * run in the order of the specification: the token (401), seeing orders (403, the attribute, before the body), the
 * body (400, 415, 422), the order (404), then the limit of notes (409). Every response is `private, no-store`
 * (PrivateResponseCacheSubscriber).
 */
final class AddOrderNoteController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'command.bus')] MessageBusInterface $commandBus,
        private readonly BackofficeOrderResponder $responder,
    ) {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/orders/{orderId}/notes', name: 'ordering_backoffice_add_order_note', requirements: ['orderId' => BackofficeOrderController::UUID], methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'addOrderNote',
        summary: 'Add an internal note to an order',
        description: 'Adds a note for other staff members to the timeline of the order, with the staff member of the token and the '
            .'moment. Every staff member who sees orders may add one. Notes are only added: there is no editing or removal. A note '
            .'is no change of the order: its version stays, so a view of the order another staff member works on stays valid. '
            .'Notes are never shown to the customer, sent in emails or exported. At most 500 notes per order.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Order id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: AddOrderNoteRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The order with the note in its timeline.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeOrder')),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `orders.view` permission (problem details).'),
            new ProblemResponse(404, 'No such order, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, 'The order has 500 notes already (problem details with a stable `type`, see `BackofficeOrderConflictProblem`). Nothing is added.', 'BackofficeOrderConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'The text is missing, not a text, blank, too long or has a forbidden character (problem details with Polish `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::ORDERS_VIEW)]
    public function __invoke(
        string $orderId,
        #[RequiredKeysBody]
        AddOrderNoteRequest $note,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
    ): JsonResponse {
        // Validated by the body mapping: a string.
        \assert(\is_string($note->text));

        $order = $this->handle(new AddOrderNote($orderId, $note->text, $staffMember->id(), $staffMember->username()));
        \assert($order instanceof BackofficeOrderView);

        return $this->responder->respond($order, JsonResponse::HTTP_CREATED);
    }
}

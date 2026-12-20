<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\AddOrderNote;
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

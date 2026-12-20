<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\AcceptReturnRequest;
use App\Ordering\Application\Command\RejectReturnRequest;
use App\Ordering\Application\View\BackofficeReturnRequestView;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A staff member accepts a request (a return of the order through the existing registration of returns: the refund to
 * do, the correction of the invoice, the restock later) or rejects it with a reason (docs/features/post-sale/spec.md).
 * The checks run in the order of the other commands of the panel: the token (401), the permission (403, before the body),
 * the body (400, 415, 422), the request (404), its version and status (409), then the pieces (422). Every response is
 * `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class ReturnRequestDecisionController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'command.bus')] MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/return-requests/{requestId}/acceptance', name: 'ordering_backoffice_accept_return_request', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::RETURNS_DECIDE)]
    public function accept(
        string $requestId,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[RequiredKeysBody]
        AcceptReturnRequestRequest $acceptance,
    ): JsonResponse {
        // Validated by the payload mapping: an integer and a string or null.
        \assert(\is_int($acceptance->version) && \is_string($acceptance->note));
        try {
            $request = $this->handle(new AcceptReturnRequest($requestId, $acceptance->version, $acceptance->note, $acceptance->lines(), $staffMember->id(), $staffMember->username()));
        } catch (InvalidReturnQuantities $refused) {
            throw ReturnLinesInput::unprocessable($acceptance, $refused);
        }
        \assert($request instanceof BackofficeReturnRequestView);

        return new JsonResponse(BackofficeReturnRequestJson::request($request, true));
    }

    #[Route('/api/v1/admin/return-requests/{requestId}/rejection', name: 'ordering_backoffice_reject_return_request', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::RETURNS_DECIDE)]
    public function reject(
        string $requestId,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[RequiredKeysBody]
        RejectReturnRequestRequest $rejection,
    ): JsonResponse {
        // Validated by the payload mapping: an integer and a string.
        \assert(\is_int($rejection->version) && \is_string($rejection->reason));
        $request = $this->handle(new RejectReturnRequest($requestId, $rejection->version, $rejection->reason, $staffMember->id(), $staffMember->username()));
        \assert($request instanceof BackofficeReturnRequestView);

        return new JsonResponse(BackofficeReturnRequestJson::request($request, true));
    }
}

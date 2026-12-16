<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Command\AcceptReturnRequest;
use App\Ordering\Application\Command\RejectReturnRequest;
use App\Ordering\Application\View\BackofficeReturnRequestView;
use App\Ordering\Domain\InvalidReturnQuantities;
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
 * A staff member accepts a request (a return of the order through the existing registration of returns: the refund to
 * do, the correction of the invoice, the restock later) or rejects it with a reason (docs/features/post-sale/spec.md).
 * The checks run in the order of the other commands of the panel: the token (401), the permission (403, before the body),
 * the body (400, 415, 422), the request (404), its version and status (409), then the pieces (422). Every response is
 * `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class ReturnRequestDecisionController
{
    use HandleTrait;

    private const string CONFLICT = 'The request changed since the given version (also when a decision that succeeded is sent again), it was decided already, or the order no longer allows a return (problem details with a stable `type`, see `BackofficeOrderConflictProblem`). Nothing is changed.';

    public function __construct(#[Autowire(service: 'command.bus')] MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/return-requests/{requestId}/acceptance', name: 'ordering_backoffice_accept_return_request', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'acceptReturnRequest',
        summary: 'Accept a return or complaint request',
        description: 'Registers a return of the order with the pieces accepted (all the pieces requested, or fewer) and the note, as the registration of a return '
            .'from the panel does: its refund to do, the correction of the invoice and the restock later. The request is accepted with the return. '
            .'Requires the `returns.decide` permission. Send the `version` of the request you saw.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'requestId', in: 'path', required: true, description: 'Request id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: AcceptReturnRequestRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The request as saved.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeReturnRequest')),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `returns.decide` permission (problem details).'),
            new ProblemResponse(404, 'No such request, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, self::CONFLICT, 'BackofficeOrderConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A key is missing or of a wrong type, the note breaks its rules, or a line names a variant not of the request, twice, more pieces than requested or more than the order still has to return, or no piece at all (problem details with Polish `violations`). Nothing is changed.'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'rejectReturnRequest',
        summary: 'Reject a return or complaint request',
        description: 'Rejects the request with the reason, which the customer gets by email. The order does not change. Requires the `returns.decide` permission. '
            .'Send the `version` of the request you saw.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'requestId', in: 'path', required: true, description: 'Request id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: RejectReturnRequestRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The request as saved.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeReturnRequest')),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `returns.decide` permission (problem details).'),
            new ProblemResponse(404, 'No such request, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, self::CONFLICT, 'BackofficeOrderConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A key is missing or of a wrong type, or the reason breaks its rules (problem details with Polish `violations`). Nothing is changed.'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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

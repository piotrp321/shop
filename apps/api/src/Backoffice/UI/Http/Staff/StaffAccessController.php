<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Access\AccessChange;
use App\Backoffice\Application\Access\ChangeStaffAccess;
use App\Backoffice\Application\Access\GetAccessHistory;
use App\Backoffice\Application\Access\GetStaffAccess;
use App\Backoffice\Application\Access\StaffAccessView;
use App\Backoffice\Application\Access\UnknownRoles;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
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
 * The roles and the direct permissions of one staff member (docs/features/staff-rbac/spec.md, "Kontrakt API").
 */
final class StaffAccessController
{
    use HandleTrait;

    private const string ID = 'Staff account id; any other text is no account (404).';
    private const string UNAVAILABLE = 'Keycloak does not answer (problem details without detail). Also: '.ProblemResponse::ISSUER_UNAVAILABLE;

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/staff/{id}/access', name: 'backoffice_staff_access', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getStaffAccess',
        summary: 'Access of a staff member',
        description: 'The roles, the direct permissions and the effective permissions with their sources. Permission `staff.view`.',
        tags: ['Roles'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The access.', content: new OA\JsonContent(ref: new Model(type: StaffAccessResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member may not view the staff (problem details).'),
            new ProblemResponse(404, 'No such staff account (problem details).'),
            new ProblemResponse(503, self::UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function show(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        return $this->access($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/access', name: 'backoffice_change_staff_access', methods: ['PUT'])]
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'changeStaffAccess',
        summary: 'Change the access of a staff member',
        description: 'Sends the roles and the direct permissions as they should be, based on the `version` seen; the member gets '
            .'the change at the next request. Permission `staff.roles.manage` and the dominance over the member: no '
            .'superadministrator, not the staff member of the request, and no permission the staff member lacks before or after.',
        tags: ['Roles'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: StaffAccessRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The access after the change.', content: new OA\JsonContent(ref: new Model(type: StaffAccessResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member may not manage roles or lacks the dominance over the member (problem details).'),
            new ProblemResponse(404, 'No such staff account (problem details).'),
            new ProblemResponse(409, 'The access changed since the given version. Nothing is changed (problem details).'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a key is missing or of a wrong type, a permission is unknown or one it requires is missing, or a role does not exist (problem details, `violations` for a field).'),
            new ProblemResponse(503, self::UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_ROLES_MANAGE)]
    public function change(string $id, #[RequiredKeysBody] StaffAccessRequest $access, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        try {
            $this->commandBus->dispatch(new ChangeStaffAccess($id, AccessActor::of($actor), $access->expectedVersion(), $access->roleIds(), $access->permissions()));
        } catch (UnknownRoles $unknown) {
            // The field of the violation, as for every other invalid input of the body.
            throw new UnprocessableEntityHttpException(previous: new ValidationFailedException($access, new ConstraintViolationList([new ConstraintViolation($unknown->getMessage(), null, [], $access, 'roleIds', $access->roleIds())])));
        }

        return $this->access($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/history', name: 'backoffice_staff_history', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getStaffAccessHistory',
        summary: 'History of the access of a staff member',
        description: 'The changes of the roles and the direct permissions of the member, newest first, 20 a page. Permission `staff.view`.',
        tags: ['Roles'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Staff account id.', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'before', in: 'query', required: false, description: 'The `nextCursor` of the previous page.', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of the history. Possibly an empty one.', content: new OA\JsonContent(ref: new Model(type: AccessHistoryResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member may not view the staff (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function history(string $id, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] AccessHistoryQuery $query = new AccessHistoryQuery()): JsonResponse
    {
        /** @var list<AccessChange> $changes */
        $changes = $this->handle(new GetAccessHistory(AccessChange::STAFF, $id, $query->before(), AccessHistoryQuery::PAGE + 1));

        return new JsonResponse(AccessHistoryResponse::of($changes, AccessHistoryQuery::PAGE));
    }

    private function access(string $id, AuthenticatedStaffMember $actor): JsonResponse
    {
        /** @var StaffAccessView $access */
        $access = $this->handle(new GetStaffAccess($id, AccessActor::of($actor)));

        return new JsonResponse(StaffAccessResponse::of($access));
    }
}

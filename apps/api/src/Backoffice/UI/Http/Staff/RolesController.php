<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Access\AccessChange;
use App\Backoffice\Application\Access\AddRoleMember;
use App\Backoffice\Application\Access\ChangeRole;
use App\Backoffice\Application\Access\CreateRole;
use App\Backoffice\Application\Access\DeleteRole;
use App\Backoffice\Application\Access\GetAccessHistory;
use App\Backoffice\Application\Access\GetRole;
use App\Backoffice\Application\Access\ListRoleMembers;
use App\Backoffice\Application\Access\ListRoles;
use App\Backoffice\Application\Access\RemoveRoleMember;
use App\Backoffice\Application\Access\RoleMemberPage;
use App\Backoffice\Application\Access\RoleView;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The roles of the staff (docs/features/staff-rbac/spec.md, "Kontrakt API"): reading with staff.view, changes with
 * staff.roles.manage and the dominance over the role (and over the member for a change of members).
 */
final class RolesController
{
    use HandleTrait;

    private const string ID = 'Role id (UUID); any other text is no role (404).';
    private const string NOT_FOUND = 'No such role (problem details).';
    private const string FORBIDDEN_VIEW = 'The staff member may not view the staff (problem details).';
    private const string FORBIDDEN = 'The staff member may not manage roles, or the role (before or after the change) has a permission the staff member lacks (problem details).';
    private const string CONFLICT = 'The role changed since the given version, or another role has the name without regard to case (`role-name-taken`); see `RoleConflictProblem`. Nothing is changed.';
    private const string VERSION = '/^(0|[1-9][0-9]{0,17})$/D';

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/permissions', name: 'backoffice_permissions', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listPermissions',
        summary: 'The catalog of permissions',
        description: 'The tree of the permissions the roles and the staff members may have. Permission `staff.view`.',
        tags: ['Roles'],
        responses: [
            new OA\Response(response: 200, description: 'The catalog.', content: new OA\JsonContent(ref: new Model(type: PermissionCatalogResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN_VIEW),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function permissions(): JsonResponse
    {
        return new JsonResponse(PermissionCatalogResponse::catalog());
    }

    #[Route('/api/v1/admin/roles', name: 'backoffice_roles', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listRoles',
        summary: 'Roles',
        description: 'Every role with the number of its members, by name without regard to case. Permission `staff.view`.',
        tags: ['Roles'],
        responses: [
            new OA\Response(response: 200, description: 'The roles.', content: new OA\JsonContent(ref: new Model(type: RoleListResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN_VIEW),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function list(#[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        /** @var list<RoleView> $roles */
        $roles = $this->handle(new ListRoles(AccessActor::of($actor)));

        return new JsonResponse(RoleListResponse::of($roles));
    }

    #[Route('/api/v1/admin/roles/{id}', name: 'backoffice_role', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getRole',
        summary: 'A role',
        description: 'Permission `staff.view`.',
        tags: ['Roles'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The role.', content: new OA\JsonContent(ref: new Model(type: RoleResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN_VIEW),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function show(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        return $this->role($id, $actor);
    }

    #[Route('/api/v1/admin/roles', name: 'backoffice_create_role', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'createRole',
        summary: 'Create a role',
        description: 'Permission `staff.roles.manage`; every permission of the role must be one of the staff member\'s own.',
        tags: ['Roles'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: RoleRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The role created.', content: new OA\JsonContent(ref: new Model(type: RoleResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN),
            new ProblemResponse(409, 'Another role has the name without regard to case (`role-name-taken`); see `RoleConflictProblem`. Nothing is changed.', 'RoleConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a key is missing or of a wrong type, a permission is unknown or one it requires is missing (problem details with `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_ROLES_MANAGE)]
    public function create(#[RequiredKeysBody] RoleRequest $role, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $id = Uuid::v7()->toRfc4122();
        $this->commandBus->dispatch(new CreateRole($id, AccessActor::of($actor), $role->name(), $role->description(), $role->permissions()));

        return $this->role($id, $actor, Response::HTTP_CREATED);
    }

    #[Route('/api/v1/admin/roles/{id}', name: 'backoffice_change_role', methods: ['PUT'])]
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'changeRole',
        summary: 'Change a role',
        description: 'Sends the whole role as it should be, based on the `version` seen. Permission `staff.roles.manage`; every '
            .'permission of the role, before and after the change, must be one of the staff member\'s own. The members get the '
            .'change at their next request.',
        tags: ['Roles'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ChangeRoleRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The role after the change.', content: new OA\JsonContent(ref: new Model(type: RoleResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(409, self::CONFLICT, 'RoleConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a key is missing or of a wrong type, a permission is unknown or one it requires is missing (problem details with `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_ROLES_MANAGE)]
    public function change(string $id, #[RequiredKeysBody] ChangeRoleRequest $role, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new ChangeRole($id, AccessActor::of($actor), $role->expectedVersion(), $role->name(), $role->description(), $role->permissions()));

        return $this->role($id, $actor);
    }

    #[Route('/api/v1/admin/roles/{id}', name: 'backoffice_delete_role', methods: ['DELETE'])]
    #[Security(name: 'backoffice')]
    #[OA\Delete(
        operationId: 'deleteRole',
        summary: 'Delete a role',
        description: 'Deletes the role and takes it off every member, based on the `version` seen; the members lose its permissions '
            .'at their next request. Permission `staff.roles.manage` and every permission of the role among the staff member\'s own.',
        tags: ['Roles'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'expectedVersion', in: 'query', required: true, description: 'The `version` of the role the deletion is based on.', schema: new OA\Schema(type: 'integer', minimum: 0)),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Deleted.'),
            new ProblemResponse(400, 'The version is missing or not an integer from 0 (problem details with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(409, 'The role changed since the given version. Nothing is changed (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_ROLES_MANAGE)]
    public function delete(string $id, Request $request, #[CurrentUser] AuthenticatedStaffMember $actor): Response
    {
        // `all()`, not `get()`: a bracketed key (`expectedVersion[]=1`) must be a violation, not an exception.
        $version = $request->query->all()['expectedVersion'] ?? null;
        if (!\is_string($version) || 1 !== preg_match(self::VERSION, $version)) {
            throw new ValidationFailedException($request, new ConstraintViolationList([new ConstraintViolation(AccessBodyRules::EXPECTED_VERSION, null, [], $request, 'expectedVersion', null)]));
        }
        $this->commandBus->dispatch(new DeleteRole($id, AccessActor::of($actor), (int) $version));

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/v1/admin/roles/{id}/members', name: 'backoffice_role_members', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listRoleMembers',
        summary: 'Members of a role',
        description: 'The staff accounts with the role, by username. Permission `staff.view`.',
        tags: ['Roles'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'A part of the username, of a name or of the e-mail address, without regard to case.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: StaffListQuery::MAX_TERM_LENGTH)),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: StaffListQuery::MAX_PAGE, default: 1)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: StaffListQuery::MAX_PER_PAGE, default: StaffListQuery::DEFAULT_PER_PAGE)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of the members. Possibly an empty one.', content: new OA\JsonContent(ref: new Model(type: RoleMemberListResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN_VIEW),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(503, 'Keycloak does not answer (problem details without detail). Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function members(string $id, #[CurrentUser] AuthenticatedStaffMember $actor, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] StaffListQuery $query = new StaffListQuery()): JsonResponse
    {
        $page = $query->pageNumber();
        $perPage = $query->pageSize();
        // Validated by the query mapping.
        \assert(null !== $page && null !== $perPage);

        /** @var RoleMemberPage $members */
        $members = $this->handle(new ListRoleMembers($id, AccessActor::of($actor), $query->term(), $page, $perPage));

        return new JsonResponse(RoleMemberListResponse::of($members, $page, $perPage));
    }

    #[Route('/api/v1/admin/roles/{id}/members', name: 'backoffice_add_role_member', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'addRoleMember',
        summary: 'Give a role to a staff member',
        description: 'Idempotent. Permission `staff.roles.manage` and the dominance over the role and over the member: the member '
            .'is no superadministrator nor the staff member of the request, and has, also with the role, no permission the staff member lacks.',
        tags: ['Roles'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: RoleMemberRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The role after the change.', content: new OA\JsonContent(ref: new Model(type: RoleResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN),
            new ProblemResponse(404, 'No such role or staff account (problem details).'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'The staff id is missing or no UUID (problem details with `violations`).'),
            new ProblemResponse(503, 'Keycloak does not answer (problem details without detail). Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_ROLES_MANAGE)]
    public function addMember(string $id, #[RequiredKeysBody] RoleMemberRequest $member, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new AddRoleMember($id, $member->staffId(), AccessActor::of($actor)));

        return $this->role($id, $actor);
    }

    #[Route('/api/v1/admin/roles/{id}/members/{staffId}', name: 'backoffice_remove_role_member', methods: ['DELETE'])]
    #[Security(name: 'backoffice')]
    #[OA\Delete(
        operationId: 'removeRoleMember',
        summary: 'Take a role off a staff member',
        description: 'Idempotent. Permission `staff.roles.manage` and the dominance over the role and over the member.',
        tags: ['Roles'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'staffId', in: 'path', required: true, description: 'Staff account id.', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The role after the change.', content: new OA\JsonContent(ref: new Model(type: RoleResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(503, 'Keycloak does not answer (problem details without detail). Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_ROLES_MANAGE)]
    public function removeMember(string $id, string $staffId, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new RemoveRoleMember($id, $staffId, AccessActor::of($actor)));

        return $this->role($id, $actor);
    }

    #[Route('/api/v1/admin/roles/{id}/history', name: 'backoffice_role_history', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getRoleHistory',
        summary: 'History of a role',
        description: 'The changes of the role, newest first, 20 a page; also of a deleted role. Permission `staff.view`.',
        tags: ['Roles'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Role id.', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'before', in: 'query', required: false, description: 'The `nextCursor` of the previous page.', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of the history. Possibly an empty one.', content: new OA\JsonContent(ref: new Model(type: AccessHistoryResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN_VIEW),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function history(string $id, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] AccessHistoryQuery $query = new AccessHistoryQuery()): JsonResponse
    {
        /** @var list<AccessChange> $changes */
        $changes = $this->handle(new GetAccessHistory(AccessChange::ROLE, $id, $query->before(), AccessHistoryQuery::PAGE + 1));

        return new JsonResponse(AccessHistoryResponse::of($changes, AccessHistoryQuery::PAGE));
    }

    private function role(string $id, AuthenticatedStaffMember $actor, int $status = Response::HTTP_OK): JsonResponse
    {
        /** @var RoleView $role */
        $role = $this->handle(new GetRole($id, AccessActor::of($actor)));

        return new JsonResponse(RoleResponse::of($role), $status);
    }
}

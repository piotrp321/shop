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
use App\Shared\UI\Http\RequiredKeysBody;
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

    private const string VERSION = '/^(0|[1-9][0-9]{0,17})$/D';

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/permissions', name: 'backoffice_permissions', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function permissions(): JsonResponse
    {
        return new JsonResponse(PermissionCatalogResponse::catalog());
    }

    #[Route('/api/v1/admin/roles', name: 'backoffice_roles', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function list(#[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        /** @var list<RoleView> $roles */
        $roles = $this->handle(new ListRoles(AccessActor::of($actor)));

        return new JsonResponse(RoleListResponse::of($roles));
    }

    #[Route('/api/v1/admin/roles/{id}', name: 'backoffice_role', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function show(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        return $this->role($id, $actor);
    }

    #[Route('/api/v1/admin/roles', name: 'backoffice_create_role', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::STAFF_ROLES_MANAGE)]
    public function create(#[RequiredKeysBody] RoleRequest $role, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $id = Uuid::v7()->toRfc4122();
        $this->commandBus->dispatch(new CreateRole($id, AccessActor::of($actor), $role->name(), $role->description(), $role->permissions()));

        return $this->role($id, $actor, Response::HTTP_CREATED);
    }

    #[Route('/api/v1/admin/roles/{id}', name: 'backoffice_change_role', methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::STAFF_ROLES_MANAGE)]
    public function change(string $id, #[RequiredKeysBody] ChangeRoleRequest $role, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new ChangeRole($id, AccessActor::of($actor), $role->expectedVersion(), $role->name(), $role->description(), $role->permissions()));

        return $this->role($id, $actor);
    }

    #[Route('/api/v1/admin/roles/{id}', name: 'backoffice_delete_role', methods: ['DELETE'])]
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
    #[IsGranted(PermissionCatalog::STAFF_ROLES_MANAGE)]
    public function addMember(string $id, #[RequiredKeysBody] RoleMemberRequest $member, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new AddRoleMember($id, $member->staffId(), AccessActor::of($actor)));

        return $this->role($id, $actor);
    }

    #[Route('/api/v1/admin/roles/{id}/members/{staffId}', name: 'backoffice_remove_role_member', methods: ['DELETE'])]
    #[IsGranted(PermissionCatalog::STAFF_ROLES_MANAGE)]
    public function removeMember(string $id, string $staffId, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new RemoveRoleMember($id, $staffId, AccessActor::of($actor)));

        return $this->role($id, $actor);
    }

    #[Route('/api/v1/admin/roles/{id}/history', name: 'backoffice_role_history', methods: ['GET'])]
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

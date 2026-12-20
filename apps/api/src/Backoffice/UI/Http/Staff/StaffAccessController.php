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
use App\Shared\UI\Http\RequiredKeysBody;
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

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/staff/{id}/access', name: 'backoffice_staff_access', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function show(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        return $this->access($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/access', name: 'backoffice_change_staff_access', methods: ['PUT'])]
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

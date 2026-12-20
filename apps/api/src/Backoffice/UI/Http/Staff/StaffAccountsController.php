<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Command\ClearPendingTotpSetup;
use App\Backoffice\Application\Command\EndStaffSessions;
use App\Backoffice\Application\Command\GrantTotpExemption;
use App\Backoffice\Application\Command\ResetTotp;
use App\Backoffice\Application\Command\RevokeTotpExemption;
use App\Backoffice\Application\Query\GetStaffAccount;
use App\Backoffice\Application\Query\ListStaffAccounts;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Application\Staff\ChangeStaffAccountStatus;
use App\Backoffice\Application\Staff\CreateStaffAccount;
use App\Backoffice\Application\Staff\EndStaffAccountSessions;
use App\Backoffice\Application\Staff\SendStaffInvitation;
use App\Backoffice\Application\Staff\StaffAccountView;
use App\Backoffice\Application\Staff\StaffAccountViewPage;
use App\Backoffice\Application\Staff\StartStaffAccountCreation;
use App\Backoffice\Application\Staff\UpdateStaffAccount;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The staff accounts of the realm backoffice and their TOTP (docs/features/admin-totp/spec.md, "API"): reading with
 * staff.view, the operations on TOTP with staff.security.manage and the dominance over the account
 * (docs/features/staff-rbac/spec.md, "Reguła przewagi"); the life cycle of the accounts with staff.accounts.manage and the
 * same dominance (docs/features/staff-admin/spec.md). An operation answers with the account after it.
 */
final class StaffAccountsController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/staff', name: 'backoffice_staff_list', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function list(#[CurrentUser] AuthenticatedStaffMember $actor, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] StaffAccountListQuery $query = new StaffAccountListQuery()): JsonResponse
    {
        $page = $query->pageNumber();
        $perPage = $query->pageSize();
        // Validated by the query mapping.
        \assert(null !== $page && null !== $perPage);

        /** @var StaffAccountViewPage $accounts */
        $accounts = $this->handle(new ListStaffAccounts($query->filter(), $page, $perPage, AccessActor::of($actor)));

        return new JsonResponse(StaffListResponse::of($accounts, $page, $perPage));
    }

    #[Route('/api/v1/admin/staff/{id}', name: 'backoffice_staff_show', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function show(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/totp-exemption', name: 'backoffice_staff_grant_totp_exemption', methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::STAFF_SECURITY_MANAGE)]
    public function grantTotpExemption(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new GrantTotpExemption(AccessActor::of($actor), $id));
        $this->commandBus->dispatch(new ClearPendingTotpSetup($actor->id(), $id));

        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/totp-exemption', name: 'backoffice_staff_revoke_totp_exemption', methods: ['DELETE'])]
    #[IsGranted(PermissionCatalog::STAFF_SECURITY_MANAGE)]
    public function revokeTotpExemption(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new RevokeTotpExemption(AccessActor::of($actor), $id));
        $this->commandBus->dispatch(new EndStaffSessions($actor->id(), $id));

        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/totp-reset', name: 'backoffice_staff_reset_totp', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::STAFF_SECURITY_MANAGE)]
    public function resetTotp(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new ResetTotp(AccessActor::of($actor), $id));
        $this->commandBus->dispatch(new EndStaffSessions($actor->id(), $id));

        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff', name: 'backoffice_staff_create', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::STAFF_ACCOUNTS_MANAGE)]
    public function create(Request $request, #[RequiredKeysBody] StaffAccountRequest $account, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $command = new CreateStaffAccount(
            AccessActor::of($actor),
            StaffCreationKeyHeader::of($request),
            $account->username(),
            $account->firstName(),
            $account->lastName(),
            $account->email(),
            $account->roleIds(),
            $account->permissions(),
        );
        // Two transactions: the start of the creation is committed before the account of Keycloak exists.
        $this->commandBus->dispatch(new StartStaffAccountCreation($command));
        $created = $this->commandBus->dispatch($command)->last(HandledStamp::class)?->getResult();
        $response = $this->account($command->id, $actor);
        if (true === $created) {
            $response->setStatusCode(Response::HTTP_CREATED);
            $response->headers->set('Location', '/api/v1/admin/staff/'.$command->id);
        }

        return $response;
    }

    #[Route('/api/v1/admin/staff/{id}', name: 'backoffice_staff_update', methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::STAFF_ACCOUNTS_MANAGE)]
    public function update(string $id, #[RequiredKeysBody] StaffAccountUpdateRequest $account, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new UpdateStaffAccount(AccessActor::of($actor), $id, $account->firstName(), $account->lastName(), $account->email()));

        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/deactivate', name: 'backoffice_staff_deactivate', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::STAFF_ACCOUNTS_MANAGE)]
    public function deactivate(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        // Two transactions: the deactivation and its history are committed before the logout, which may fail.
        $this->commandBus->dispatch(new ChangeStaffAccountStatus(AccessActor::of($actor), $id, false));
        $this->commandBus->dispatch(new EndStaffAccountSessions(AccessActor::of($actor), $id));

        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/activate', name: 'backoffice_staff_activate', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::STAFF_ACCOUNTS_MANAGE)]
    public function activate(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new ChangeStaffAccountStatus(AccessActor::of($actor), $id, true));

        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/invitation', name: 'backoffice_staff_send_invitation', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::STAFF_ACCOUNTS_MANAGE)]
    public function sendInvitation(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new SendStaffInvitation(AccessActor::of($actor), $id));

        return $this->account($id, $actor);
    }

    private function account(string $id, AuthenticatedStaffMember $actor): JsonResponse
    {
        /** @var StaffAccountView $account */
        $account = $this->handle(new GetStaffAccount($id, AccessActor::of($actor)));

        return new JsonResponse(StaffAccountResponse::of($account));
    }
}

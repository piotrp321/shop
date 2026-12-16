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
use App\Backoffice\Application\Staff\StaffAccountView;
use App\Backoffice\Application\Staff\StaffAccountViewPage;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The staff accounts of the realm backoffice and their TOTP (docs/features/admin-totp/spec.md, "API"): reading with
 * staff.view, the operations on TOTP with staff.security.manage and the dominance over the account
 * (docs/features/staff-rbac/spec.md, "Reguła przewagi"). An operation is idempotent and answers with the account after it.
 */
final class StaffAccountsController
{
    use HandleTrait;

    private const string ID = 'Account id; any other text is no account (404).';
    private const string NOT_FOUND = 'No such staff account (problem details).';
    private const string FORBIDDEN_VIEW = 'The staff member may not view the staff (problem details).';
    private const string FORBIDDEN = 'The staff member may not manage the security of the staff, or lacks the dominance over this account: '
        .'it is a superadministrator, the own account, or has a permission the staff member lacks (problem details).';
    private const string UNAVAILABLE = 'Keycloak does not answer or refuses the service account of the API (problem details without detail). '
        .'Nothing or only a part of the operation is done; sending it again is safe.';

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/staff', name: 'backoffice_staff_list', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listStaffAccounts',
        summary: 'Staff accounts',
        description: 'The accounts of the realm `backoffice`, by username, with their roles and the state of their TOTP. '
            .'Permission `staff.view`.',
        tags: ['Staff'],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'A part of the username, of a name or of the e-mail address, without regard to case.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: StaffListQuery::MAX_TERM_LENGTH)),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: StaffListQuery::MAX_PAGE, default: 1)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: StaffListQuery::MAX_PER_PAGE, default: StaffListQuery::DEFAULT_PER_PAGE)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of the accounts. Possibly an empty one.', content: new OA\JsonContent(ref: new Model(type: StaffListResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN_VIEW),
            new ProblemResponse(503, self::UNAVAILABLE.' Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function list(#[CurrentUser] AuthenticatedStaffMember $actor, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] StaffListQuery $query = new StaffListQuery()): JsonResponse
    {
        $page = $query->pageNumber();
        $perPage = $query->pageSize();
        // Validated by the query mapping.
        \assert(null !== $page && null !== $perPage);

        /** @var StaffAccountViewPage $accounts */
        $accounts = $this->handle(new ListStaffAccounts($query->term(), $page, $perPage, AccessActor::of($actor)));

        return new JsonResponse(StaffListResponse::of($accounts, $page, $perPage));
    }

    #[Route('/api/v1/admin/staff/{id}', name: 'backoffice_staff_show', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getStaffAccount',
        summary: 'A staff account',
        description: 'Permission `staff.view`.',
        tags: ['Staff'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'The account.', content: new OA\JsonContent(ref: new Model(type: StaffAccountResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN_VIEW),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(503, self::UNAVAILABLE.' Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_VIEW)]
    public function show(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/totp-exemption', name: 'backoffice_staff_grant_totp_exemption', methods: ['PUT'])]
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'grantTotpExemption',
        summary: 'Exempt a staff account from TOTP',
        description: 'The account logs in with its password only, also when TOTP is required; its TOTP credential stays, and a '
            .'pending setup of TOTP is dropped. Its sessions go on. Permission `staff.security.manage` and the dominance over the account.',
        tags: ['Staff'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'The account after the change.', content: new OA\JsonContent(ref: new Model(type: StaffAccountResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(503, self::UNAVAILABLE.' Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_SECURITY_MANAGE)]
    public function grantTotpExemption(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new GrantTotpExemption(AccessActor::of($actor), $id));
        $this->commandBus->dispatch(new ClearPendingTotpSetup($actor->id(), $id));

        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/totp-exemption', name: 'backoffice_staff_revoke_totp_exemption', methods: ['DELETE'])]
    #[Security(name: 'backoffice')]
    #[OA\Delete(
        operationId: 'revokeTotpExemption',
        summary: 'End the exemption of a staff account from TOTP',
        description: 'The account follows the requirement of TOTP again, and every session of it ends (an access token already '
            .'issued lasts until it expires). Permission `staff.security.manage` and the dominance over the account.',
        tags: ['Staff'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'The account after the change.', content: new OA\JsonContent(ref: new Model(type: StaffAccountResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(503, self::UNAVAILABLE.' Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_SECURITY_MANAGE)]
    public function revokeTotpExemption(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new RevokeTotpExemption(AccessActor::of($actor), $id));
        $this->commandBus->dispatch(new EndStaffSessions($actor->id(), $id));

        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/totp-reset', name: 'backoffice_staff_reset_totp', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'resetTotp',
        summary: 'Reset the TOTP of a staff account',
        description: 'Removes the TOTP credentials of the account, whatever the requirement of TOTP, and ends every session of it '
            .'(an access token already issued lasts until it expires); the exemption stays as it is. Without an exemption the '
            .'account sets TOTP up at its next login while TOTP is required. Permission `staff.security.manage` and the dominance over the account.',
        tags: ['Staff'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'The account after the reset.', content: new OA\JsonContent(ref: new Model(type: StaffAccountResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(503, self::UNAVAILABLE.' Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_SECURITY_MANAGE)]
    public function resetTotp(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new ResetTotp(AccessActor::of($actor), $id));
        $this->commandBus->dispatch(new EndStaffSessions($actor->id(), $id));

        return $this->account($id, $actor);
    }

    private function account(string $id, AuthenticatedStaffMember $actor): JsonResponse
    {
        /** @var StaffAccountView $account */
        $account = $this->handle(new GetStaffAccount($id, AccessActor::of($actor)));

        return new JsonResponse(StaffAccountResponse::of($account));
    }
}

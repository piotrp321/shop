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
use App\Backoffice\Application\Staff\StaffListFilter;
use App\Backoffice\Application\Staff\StartStaffAccountCreation;
use App\Backoffice\Application\Staff\UpdateStaffAccount;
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

    private const string ID = 'Account id; any other text is no account (404).';
    private const string NOT_FOUND = 'No such staff account (problem details).';
    private const string FORBIDDEN_VIEW = 'The staff member may not view the staff (problem details).';
    private const string FORBIDDEN = 'The staff member may not manage the security of the staff, or lacks the dominance over this account: '
        .'it is a superadministrator, the own account, or has a permission the staff member lacks (problem details).';
    private const string FORBIDDEN_CREATE = 'The staff member may not manage the staff accounts, gives roles or permissions without '
        .'`staff.roles.manage`, or gives a permission they lack (problem details).';
    private const string FORBIDDEN_ACCOUNT = 'The staff member may not manage the staff accounts, or lacks the dominance over this account: '
        .'it is a superadministrator, the own account, or has a permission the staff member lacks (problem details).';
    private const string CONFLICT = 'A staff account has the username (`staff-username-taken`) or the e-mail address '
        .'(`staff-email-taken`) without regard to case; see `StaffConflictProblem`. Nothing is changed.';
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
        description: 'The accounts of the realm `backoffice` with their roles, their avatars and the state of their TOTP, '
            .'filtered and sorted. A role that does not exist matches no account. Permission `staff.view`.',
        tags: ['Staff'],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'A part of the username, of a name or of the e-mail address, without regard to case.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: StaffListQuery::MAX_TERM_LENGTH)),
            new OA\Parameter(name: 'roleId', in: 'query', required: false, description: 'Only the members of the role (never a superadministrator).', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'status', in: 'query', required: false, description: 'Only the accounts that may (`active`) or may not (`inactive`) log in.', schema: new OA\Schema(type: 'string', enum: StaffListFilter::STATUSES)),
            new OA\Parameter(name: 'totp', in: 'query', required: false, description: 'Only the accounts exempt from TOTP (`exempt`), else with (`configured`) or without (`missing`) a TOTP credential.', schema: new OA\Schema(type: 'string', enum: StaffListFilter::TOTP_STATES)),
            new OA\Parameter(name: 'sort', in: 'query', required: false, description: 'By the last name, the first name and the username in the Polish order (accounts without a last name last), or by the username; `-` reverses.', schema: new OA\Schema(type: 'string', enum: StaffListFilter::SORTS, default: StaffListFilter::SORT_LAST_NAME)),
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

    #[Route('/api/v1/admin/staff', name: 'backoffice_staff_create', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'createStaffAccount',
        summary: 'Create a staff account',
        description: 'Creates the account in Keycloak, gives it the roles and the direct permissions and sends it an invitation e-mail '
            .'to set its password (a link valid for 12 hours); TOTP is set up at the first login as the login settings require. '
            .'Permission `staff.accounts.manage`; roles or direct permissions also need `staff.roles.manage` and must be within the '
            .'staff member\'s own permissions. Sending the request again with the same `Idempotency-Key` finishes the same '
            .'account and answers 200; an existing username or e-mail address is a 409 and the existing account is never changed.',
        tags: ['Staff'],
        parameters: [
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, description: 'Key of the request, chosen by the client (e.g. a UUID made when the form opens) and sent again on a retry: 1 to 100 characters, letters, digits, ".", "_", ":" or "-".', schema: new OA\Schema(type: 'string', maxLength: 100, minLength: 1, pattern: StaffCreationKeyHeader::PATTERN)),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: StaffAccountRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The account created.', headers: [new OA\Header(header: 'Location', description: 'The address of the account.', schema: new OA\Schema(type: 'string'))], content: new OA\JsonContent(ref: new Model(type: StaffAccountResponse::class))),
            new OA\Response(response: 200, description: 'The account created earlier by a request with the same key and body.', content: new OA\JsonContent(ref: new Model(type: StaffAccountResponse::class))),
            new ProblemResponse(400, 'The `Idempotency-Key` header is missing or malformed, or the body is not JSON (problem details with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN_CREATE),
            new ProblemResponse(409, self::CONFLICT.' Also (`about:blank`): the key was used for another body; nothing of the account is shown.', 'StaffConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a key is missing or of a wrong type, a role does not exist, a permission is unknown or one it requires is missing (problem details with `violations` or a Polish `detail`).'),
            new ProblemResponse(503, self::UNAVAILABLE.' Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'updateStaffAccount',
        summary: 'Change the names and the e-mail address of a staff account',
        description: 'The username never changes. A new e-mail address is not verified until the account confirms it. '
            .'Permission `staff.accounts.manage` and the dominance over the account.',
        tags: ['Staff'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: StaffAccountUpdateRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The account after the change.', content: new OA\JsonContent(ref: new Model(type: StaffAccountResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN_ACCOUNT),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(409, 'Another staff account has the e-mail address without regard to case (`staff-email-taken`); see `StaffConflictProblem`. Nothing is changed.', 'StaffConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, or a key is missing or of a wrong type (problem details with `violations`).'),
            new ProblemResponse(503, self::UNAVAILABLE.' Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_ACCOUNTS_MANAGE)]
    public function update(string $id, #[RequiredKeysBody] StaffAccountUpdateRequest $account, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new UpdateStaffAccount(AccessActor::of($actor), $id, $account->firstName(), $account->lastName(), $account->email()));

        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/deactivate', name: 'backoffice_staff_deactivate', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'deactivateStaffAccount',
        summary: 'Deactivate a staff account',
        description: 'The account may no longer log in and every session of it ends (an access token already issued lasts until it '
            .'expires, at most 5 minutes); its roles and permissions stay. Sending it again changes nothing and ends the sessions again. '
            .'Permission `staff.accounts.manage` and the dominance over the account.',
        tags: ['Staff'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'The account after the change.', content: new OA\JsonContent(ref: new Model(type: StaffAccountResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN_ACCOUNT),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(503, self::UNAVAILABLE.' Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_ACCOUNTS_MANAGE)]
    public function deactivate(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        // Two transactions: the deactivation and its history are committed before the logout, which may fail.
        $this->commandBus->dispatch(new ChangeStaffAccountStatus(AccessActor::of($actor), $id, false));
        $this->commandBus->dispatch(new EndStaffAccountSessions(AccessActor::of($actor), $id));

        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/activate', name: 'backoffice_staff_activate', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'activateStaffAccount',
        summary: 'Activate a staff account',
        description: 'The account may log in again with the roles and permissions it kept. Sending it again changes nothing. '
            .'Permission `staff.accounts.manage` and the dominance over the account.',
        tags: ['Staff'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'The account after the change.', content: new OA\JsonContent(ref: new Model(type: StaffAccountResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN_ACCOUNT),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(503, self::UNAVAILABLE.' Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_ACCOUNTS_MANAGE)]
    public function activate(string $id, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        $this->commandBus->dispatch(new ChangeStaffAccountStatus(AccessActor::of($actor), $id, true));

        return $this->account($id, $actor);
    }

    #[Route('/api/v1/admin/staff/{id}/invitation', name: 'backoffice_staff_send_invitation', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'sendStaffInvitation',
        summary: 'Send the invitation of a staff account again',
        description: 'An e-mail with a link to set a new password, valid for 12 hours; an account that has a password gets the same link. '
            .'Permission `staff.accounts.manage` and the dominance over the account.',
        tags: ['Staff'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, description: self::ID, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'The invitation is sent; the account.', content: new OA\JsonContent(ref: new Model(type: StaffAccountResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN_ACCOUNT),
            new ProblemResponse(404, self::NOT_FOUND),
            new ProblemResponse(409, 'The account is inactive or has no e-mail address (`staff-invitation-impossible`); see `StaffConflictProblem`. Nothing is sent.', 'StaffConflictProblem'),
            new ProblemResponse(503, self::UNAVAILABLE.' Also: '.ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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

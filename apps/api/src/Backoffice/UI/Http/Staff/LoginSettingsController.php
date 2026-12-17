<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Command\ClearPendingTotpSetup;
use App\Backoffice\Application\Command\EndStaffSessions;
use App\Backoffice\Application\Command\SetTotpRequired;
use App\Backoffice\Application\Query\GetLoginSettings;
use App\Backoffice\Application\Query\LoginSettings;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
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
 * The requirement of TOTP for the whole staff, in the login flow of Keycloak, its one source (docs/features/admin-totp/spec.md,
 * T1, T4, T6): a permission of its own, staff.login_policy.manage (docs/features/staff-rbac/spec.md), because it changes
 * the login of everybody and no dominance bounds it.
 */
final class LoginSettingsController
{
    use HandleTrait;

    private const string FORBIDDEN = 'The staff member lacks the permission `staff.login_policy.manage` (problem details).';
    private const string UNAVAILABLE = 'Keycloak does not answer or refuses the service account of the API (problem details without detail), '
        .'or the login flow of the realm is not the one of the repository, so the requirement is unknown (type '
        .'`tag:piotrp321.github.io,2026:shop/problems/login-policy-unknown`). '.ProblemResponse::ISSUER_UNAVAILABLE;

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/settings/login', name: 'backoffice_login_settings', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getLoginSettings',
        summary: 'Login of the staff',
        description: 'Whether TOTP is required of the staff. Permission `staff.login_policy.manage`.',
        tags: ['Staff'],
        responses: [
            new OA\Response(response: 200, description: 'The settings.', content: new OA\JsonContent(ref: new Model(type: LoginSettingsResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN),
            new ProblemResponse(503, self::UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_LOGIN_POLICY_MANAGE)]
    public function show(): JsonResponse
    {
        return $this->settings();
    }

    #[Route('/api/v1/admin/settings/login', name: 'backoffice_update_login_settings', methods: ['PUT'])]
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'updateLoginSettings',
        summary: 'Change the login of the staff',
        description: 'Requiring TOTP ends every session of the staff before and after the change, also the session of this request '
            .'(an access token already issued lasts until it expires); a failure in the middle leaves TOTP not required or only '
            .'the sessions of those seconds, so sending it again is safe. Not requiring it keeps every TOTP credential and every '
            .'session. Permission `staff.login_policy.manage`.',
        tags: ['Staff'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: LoginSettingsRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The settings after the change.', content: new OA\JsonContent(ref: new Model(type: LoginSettingsResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, self::FORBIDDEN),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'The key is missing or not a boolean (problem details with `violations`, with a Polish `title`).'),
            new ProblemResponse(503, self::UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::STAFF_LOGIN_POLICY_MANAGE)]
    public function update(#[RequiredKeysBody] LoginSettingsRequest $settings, #[CurrentUser] AuthenticatedStaffMember $actor): JsonResponse
    {
        // Validated by the body reader.
        \assert(\is_bool($settings->totpRequired));
        $this->commandBus->dispatch(new SetTotpRequired($actor->id(), $settings->totpRequired));
        // After the commit of the change and its audit entry: a failure of these steps keeps them (SetTotpRequiredHandler).
        $this->commandBus->dispatch($settings->totpRequired ? new EndStaffSessions($actor->id(), null) : new ClearPendingTotpSetup($actor->id(), null));

        return $this->settings();
    }

    private function settings(): JsonResponse
    {
        /** @var LoginSettings $settings */
        $settings = $this->handle(new GetLoginSettings());

        return new JsonResponse(LoginSettingsResponse::of($settings));
    }
}

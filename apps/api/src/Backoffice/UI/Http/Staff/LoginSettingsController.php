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
use App\Shared\UI\Http\RequiredKeysBody;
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

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/settings/login', name: 'backoffice_login_settings', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::STAFF_LOGIN_POLICY_MANAGE)]
    public function show(): JsonResponse
    {
        return $this->settings();
    }

    #[Route('/api/v1/admin/settings/login', name: 'backoffice_update_login_settings', methods: ['PUT'])]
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

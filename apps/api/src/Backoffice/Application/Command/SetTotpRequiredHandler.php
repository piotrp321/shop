<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

use App\Backoffice\Application\Access\AccessAudit;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use App\Backoffice\Application\Port\LoginPolicy;
use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffSecurityLog;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reads the state first, so a flow of an unknown state logs nobody out. Turning the requirement on ends every session,
 * changes the requirement and ends the sessions begun in those seconds (the order of the Job keycloak-config): a failure
 * of the first two steps leaves it off, of the last one only sessions of those seconds. The same steps run when it is
 * already on, so a retry is a plain resend. Turning it off ends no session; it takes the stored action CONFIGURE_TOTP off
 * every account, so the switched-off requirement does not make an account set up TOTP at its login.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class SetTotpRequiredHandler
{
    public function __construct(
        private LoginPolicy $policy,
        private StaffAccounts $accounts,
        private StaffSecurityLog $log,
        private AuditTrail $audit,
    ) {
    }

    public function __invoke(SetTotpRequired $command): void
    {
        $operation = $command->required ? 'require_totp' : 'stop_requiring_totp';
        $this->log->record($command->actorId, $operation, null, function () use ($command): void {
            $before = $this->policy->totpRequired();
            // Before the changes in Keycloak: their failure rolls the entry back (docs/features/audit-log/spec.md, "Zapis (D2)").
            $this->audit->record(AuditChange::action(AccessAudit::loginSettings(), AccessAudit::LOGIN_SETTINGS_ID, null, AuditChange::UPDATED, ['totpRequired' => $before], ['totpRequired' => $command->required]));
            if (!$command->required) {
                $this->policy->requireTotp(false);
                $this->accounts->clearPendingTotpSetup();

                return;
            }
            $this->policy->endAllSessions();
            $this->policy->requireTotp(true);
            $this->policy->endAllSessions();
        });
    }
}

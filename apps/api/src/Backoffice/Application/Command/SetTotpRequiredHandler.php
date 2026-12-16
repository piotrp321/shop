<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

use App\Backoffice\Application\Access\AccessAudit;
use App\Backoffice\Application\Port\LoginPolicy;
use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffSecurityLog;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reads the state first, so a flow of an unknown state logs nobody out. Turning the requirement on ends every session
 * and changes the requirement; the caller then ends the sessions begun in those seconds with `EndStaffSessions`, after
 * this change and its audit entry are committed (the order of the Job keycloak-config). A failure of the first two steps
 * leaves it off, of the last one only sessions of those seconds. The same steps run when it is already on, so a retry
 * is a plain resend. Turning it off ends no session; it takes the stored action CONFIGURE_TOTP off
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
            $this->audit->record(AuditChange::updated(AccessAudit::loginSettings(), AccessAudit::LOGIN_SETTINGS_ID, null, ['totpRequired' => $before], ['totpRequired' => $command->required]));
            if (!$command->required) {
                $this->policy->requireTotp(false);
                $this->accounts->clearPendingTotpSetup();

                return;
            }
            $this->policy->endAllSessions();
            $this->policy->requireTotp(true);
        });
    }
}

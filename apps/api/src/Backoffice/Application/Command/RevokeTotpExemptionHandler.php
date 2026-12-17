<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

use App\Backoffice\Application\Access\AccessAudit;
use App\Backoffice\Application\Access\AccessChange;
use App\Backoffice\Application\Access\StaffDominance;
use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffSecurityLog;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The role first, then the sessions (`EndStaffSessions`, after the commit): a session begun in between already logged in under the new rule.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class RevokeTotpExemptionHandler
{
    public function __construct(
        private StaffAccounts $accounts,
        private StaffSecurityLog $log,
        private StaffDominance $dominance,
        private AuditTrail $audit,
    ) {
    }

    public function __invoke(RevokeTotpExemption $command): void
    {
        $this->log->record($command->actor->id, 'revoke_totp_exemption', $command->staffId, function () use ($command): void {
            $account = $this->dominance->assert($command->actor, $command->staffId);
            // Before the call of Keycloak: its failure rolls the entry back (docs/features/audit-log/spec.md, "Zapis (D2)").
            if ($account->totpExempt) {
                $this->audit->record(AuditChange::action(AccessAudit::staff(), $command->staffId, AccessAudit::label($account), AccessChange::TOTP_EXEMPTION_REVOKED, ['totpExempt' => true], ['totpExempt' => false]));
            } else {
                $this->audit->noChange();
            }
            $this->accounts->revokeTotpExemption($command->staffId);
        });
    }
}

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
 * The exemption works from the next login, so no session ends. The caller then takes the stored action CONFIGURE_TOTP
 * off the account with `ClearPendingTotpSetup`, after this change and its audit entry are committed. An account
 * already exempt has no entry, so a retry after a failure of that step logs no second grant.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class GrantTotpExemptionHandler
{
    public function __construct(
        private StaffAccounts $accounts,
        private StaffSecurityLog $log,
        private StaffDominance $dominance,
        private AuditTrail $audit,
    ) {
    }

    public function __invoke(GrantTotpExemption $command): void
    {
        $this->log->record($command->actor->id, 'grant_totp_exemption', $command->staffId, function () use ($command): void {
            $account = $this->dominance->assert($command->actor, $command->staffId);
            // Before the call of Keycloak: its failure rolls the entry back (docs/features/audit-log/spec.md, "Zapis (D2)").
            if ($account->totpExempt) {
                $this->audit->noChange();
            } else {
                $this->audit->record(AuditChange::action(AccessAudit::staff(), $command->staffId, AccessAudit::label($account), AccessChange::TOTP_EXEMPTION_GRANTED, null, ['totpExempt' => true]));
            }
            $this->accounts->grantTotpExemption($command->staffId);
        });
    }
}

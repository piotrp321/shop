<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

use App\Backoffice\Application\Access\StaffDominance;
use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffSecurityLog;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The role first, then the sessions: a session begun in between already logged in under the new rule.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class RevokeTotpExemptionHandler
{
    public function __construct(
        private StaffAccounts $accounts,
        private StaffSecurityLog $log,
        private StaffDominance $dominance,
    ) {
    }

    public function __invoke(RevokeTotpExemption $command): void
    {
        $this->log->record($command->actor->id, 'revoke_totp_exemption', $command->staffId, function () use ($command): void {
            $this->dominance->assert($command->actor, $command->staffId);
            $this->accounts->revokeTotpExemption($command->staffId);
            $this->accounts->endSessionsOf($command->staffId);
        });
    }
}

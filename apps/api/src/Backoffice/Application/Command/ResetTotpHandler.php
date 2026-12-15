<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

use App\Backoffice\Application\Access\StaffDominance;
use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffSecurityLog;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The credentials first, then the sessions: a session begun in between already logged in without the removed TOTP.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ResetTotpHandler
{
    public function __construct(
        private StaffAccounts $accounts,
        private StaffSecurityLog $log,
        private StaffDominance $dominance,
    ) {
    }

    public function __invoke(ResetTotp $command): void
    {
        $this->log->record($command->actor->id, 'reset_totp', $command->staffId, function () use ($command): void {
            $this->dominance->assert($command->actor, $command->staffId);
            $this->accounts->removeTotp($command->staffId);
            $this->accounts->endSessionsOf($command->staffId);
        });
    }
}

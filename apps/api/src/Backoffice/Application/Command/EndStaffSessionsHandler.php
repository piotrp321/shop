<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

use App\Backoffice\Application\Port\LoginPolicy;
use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffSecurityLog;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class EndStaffSessionsHandler
{
    public function __construct(
        private StaffAccounts $accounts,
        private LoginPolicy $policy,
        private StaffSecurityLog $log,
    ) {
    }

    public function __invoke(EndStaffSessions $command): void
    {
        $this->log->record($command->actorId, 'end_sessions', $command->staffId, function () use ($command): void {
            if (null === $command->staffId) {
                $this->policy->endAllSessions();

                return;
            }
            $this->accounts->endSessionsOf($command->staffId);
        });
    }
}

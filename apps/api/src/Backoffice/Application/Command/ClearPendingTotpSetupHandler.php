<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffSecurityLog;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ClearPendingTotpSetupHandler
{
    public function __construct(
        private StaffAccounts $accounts,
        private StaffSecurityLog $log,
    ) {
    }

    public function __invoke(ClearPendingTotpSetup $command): void
    {
        $this->log->record($command->actorId, 'clear_pending_totp_setup', $command->staffId, function () use ($command): void {
            $this->accounts->clearPendingTotpSetup($command->staffId);
        });
    }
}

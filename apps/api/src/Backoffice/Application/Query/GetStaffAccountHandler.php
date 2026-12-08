<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffAccount;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetStaffAccountHandler
{
    public function __construct(
        private StaffAccounts $accounts,
    ) {
    }

    public function __invoke(GetStaffAccount $query): StaffAccount
    {
        return $this->accounts->find($query->id);
    }
}

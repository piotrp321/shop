<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffAccountPage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListStaffAccountsHandler
{
    public function __construct(
        private StaffAccounts $accounts,
    ) {
    }

    public function __invoke(ListStaffAccounts $query): StaffAccountPage
    {
        return $this->accounts->page($query->search, ($query->page - 1) * $query->perPage, $query->perPage);
    }
}

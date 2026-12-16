<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffAccountView;
use App\Backoffice\Application\Staff\StaffAccountViews;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetStaffAccountHandler
{
    public function __construct(
        private StaffAccounts $accounts,
        private StaffAccountViews $views,
    ) {
    }

    public function __invoke(GetStaffAccount $query): StaffAccountView
    {
        return $this->views->of([$this->accounts->find($query->id)], $query->actor)[0];
    }
}

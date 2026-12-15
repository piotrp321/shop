<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Staff\StaffAccountViewPage;
use App\Backoffice\Application\Staff\StaffAccountViews;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListStaffAccountsHandler
{
    public function __construct(
        private StaffAccounts $accounts,
        private StaffAccountViews $views,
    ) {
    }

    public function __invoke(ListStaffAccounts $query): StaffAccountViewPage
    {
        $page = $this->accounts->page($query->search, ($query->page - 1) * $query->perPage, $query->perPage);

        return new StaffAccountViewPage($this->views->of($page->items, $query->actor), $page->total);
    }
}

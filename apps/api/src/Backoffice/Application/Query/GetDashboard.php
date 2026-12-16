<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

final readonly class GetDashboard
{
    /**
     * @param QueueAccess $queues         the queues the user may see, decided by their permissions
     * @param bool        $includeSales   whether the sales are wanted, decided by reports.sales.view
     * @param bool        $includeCatalog whether the catalogue numbers are wanted, decided by catalog.products.view
     */
    public function __construct(public QueueAccess $queues, public bool $includeSales = false, public bool $includeCatalog = false)
    {
    }
}

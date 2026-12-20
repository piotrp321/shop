<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\Dashboard;
use App\Backoffice\Application\Query\GetDashboard;
use App\Backoffice\Application\Query\QueueAccess;
use App\Backoffice\Application\Security\PermissionCatalog;
use Doctrine\DBAL\Exception\ConnectionException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The dashboard: the numbers of the catalog for whoever sees products, and each queue, the sales and the system status
 * under the permission of the screen or the action it leads to (docs/features/staff-rbac/spec.md, "Wymuszanie w API").
 */
final class DashboardController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly AuthorizationCheckerInterface $authorization,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/dashboard', name: 'backoffice_dashboard', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        try {
            /** @var Dashboard $dashboard */
            $dashboard = $this->handle(new GetDashboard(
                $this->queueAccess(),
                $this->authorization->isGranted(PermissionCatalog::REPORTS_SALES_VIEW),
                $this->authorization->isGranted(PermissionCatalog::CATALOG_PRODUCTS_VIEW),
            ));
        } catch (ConnectionException $cause) {
            // A lost database connection is an outage, not a bug.
            throw new ServiceUnavailableHttpException(previous: $cause);
        }

        return new JsonResponse(DashboardResponse::of($dashboard));
    }

    private function queueAccess(): QueueAccess
    {
        return new QueueAccess(
            $this->authorization->isGranted(PermissionCatalog::ORDERS_VIEW),
            $this->authorization->isGranted(PermissionCatalog::ORDERS_PENDING_PAYMENTS_VIEW),
            $this->authorization->isGranted(PermissionCatalog::FINANCE_REFUNDS_MANAGE),
            $this->authorization->isGranted(PermissionCatalog::INVENTORY_STOCK_CHANGE),
            $this->authorization->isGranted(PermissionCatalog::CATALOG_PRODUCTS_MANAGE),
            $this->authorization->isGranted(PermissionCatalog::FINANCE_REFUNDS_MANAGE),
            $this->authorization->isGranted(PermissionCatalog::CATALOG_REVIEWS_MODERATE),
            $this->authorization->isGranted(PermissionCatalog::FINANCE_INVOICES_MANAGE),
            $this->authorization->isGranted(PermissionCatalog::RETURNS_VIEW),
        );
    }
}

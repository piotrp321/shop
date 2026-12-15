<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\Dashboard;
use App\Backoffice\Application\Query\GetDashboard;
use App\Backoffice\Application\Query\QueueAccess;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\UI\Http\ProblemResponse;
use Doctrine\DBAL\Exception\ConnectionException;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getDashboard',
        summary: 'Dashboard',
        description: 'Catalogue numbers (`catalog.products.view`) and the queues of work: each queue only with the permission of the work it leads to (`queues` fields are null without it), counted up to 1000. The number of products is an estimate of the database (null before its first statistics). The sales of today, the last 7 and the last 30 days of completed hours only with `reports.sales.view` (`sales` is null without it). The system status (services, outbox, queues, search index) '
            .'only with `system.status.view`; without it `system` is null. A service that is down, a broker whose management API '
            .'does not answer (`queues` is null) or a search index that cannot be counted (`indexedProducts` is null, '
            .'`inSync` is false) does not fail the request.',
        tags: ['Staff'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The dashboard.',
                content: new OA\JsonContent(ref: new Model(type: DashboardResponse::class)),
            ),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.products.view` permission (problem details).'),
            new ProblemResponse(503, 'The database is unavailable, or the keys of the token issuer cannot be fetched (problem details without detail).'),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_VIEW)]
    public function __invoke(): JsonResponse
    {
        try {
            /** @var Dashboard $dashboard */
            $dashboard = $this->handle(new GetDashboard(
                $this->authorization->isGranted(PermissionCatalog::SYSTEM_STATUS_VIEW),
                $this->queueAccess(),
                $this->authorization->isGranted(PermissionCatalog::REPORTS_SALES_VIEW),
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

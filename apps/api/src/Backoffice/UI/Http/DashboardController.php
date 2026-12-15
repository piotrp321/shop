<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Query\Dashboard;
use App\Backoffice\Application\Query\GetDashboard;
use App\Backoffice\Application\Query\QueueAccess;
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

final class DashboardController
{
    use HandleTrait;

    /** Attribute of DashboardVoter (Infrastructure): the controller only knows its name. */
    private const string VIEW_SYSTEM_STATUS = 'VIEW_SYSTEM_STATUS';
    /** Attributes of the voters of the modules that own the queues (Ordering, Inventory, Catalog, Payment, Review): the controller only knows their names. */
    private const string VIEW_ORDERS = 'VIEW_ORDERS';
    private const string VIEW_PENDING_PAYMENTS = 'VIEW_PENDING_PAYMENTS';
    private const string COMPLETE_REFUND = 'COMPLETE_REFUND';
    private const string MANAGE_STOCK = 'MANAGE_STOCK';
    private const string MANAGE_PRODUCTS = 'MANAGE_PRODUCTS';
    private const string MANAGE_PAYMENT_REFUNDS = 'MANAGE_PAYMENT_REFUNDS';
    private const string MODERATE_REVIEWS = 'MODERATE_REVIEWS';
    private const string MANAGE_INVOICES = 'MANAGE_INVOICES';
    private const string VIEW_RETURN_REQUESTS = 'VIEW_RETURN_REQUESTS';
    /** Attribute of OrderVoter (Ordering): the sales only for administrators. */
    private const string VIEW_SALES = 'VIEW_SALES';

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
        description: 'Catalogue numbers and the queues of work for every staff member: each queue only for the roles that handle it (`queues` fields are null for the others), counted up to 1000. The number of products is an estimate of the database (null before its first statistics). The sales of today, the last 7 and the last 30 days of completed hours only for administrators (`sales` is null for other roles). The system status (services, outbox, queues, search index) '
            .'only for administrators; for other roles `system` is null. A service that is down, a broker whose management API '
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
            new ProblemResponse(503, 'The database is unavailable, or the keys of the token issuer cannot be fetched (problem details without detail).'),
        ],
    )]
    public function __invoke(): JsonResponse
    {
        try {
            /** @var Dashboard $dashboard */
            $dashboard = $this->handle(new GetDashboard(
                $this->authorization->isGranted(self::VIEW_SYSTEM_STATUS),
                $this->queueAccess(),
                $this->authorization->isGranted(self::VIEW_SALES),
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
            $this->authorization->isGranted(self::VIEW_ORDERS),
            $this->authorization->isGranted(self::VIEW_PENDING_PAYMENTS),
            $this->authorization->isGranted(self::COMPLETE_REFUND),
            $this->authorization->isGranted(self::MANAGE_STOCK),
            $this->authorization->isGranted(self::MANAGE_PRODUCTS),
            $this->authorization->isGranted(self::MANAGE_PAYMENT_REFUNDS),
            $this->authorization->isGranted(self::MODERATE_REVIEWS),
            $this->authorization->isGranted(self::MANAGE_INVOICES),
            $this->authorization->isGranted(self::VIEW_RETURN_REQUESTS),
        );
    }
}

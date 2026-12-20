<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\GetSalesReport;
use App\Ordering\Application\Query\SalesReport;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The sales report of the panel (docs/features/sales-reports/spec.md). Every response is `private, no-store`
 * (PrivateResponseCacheSubscriber).
 */
final class SalesReportController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly ValidatorInterface $validator,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/reports/sales', name: 'ordering_sales_report', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::REPORTS_SALES_VIEW)]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] SalesReportQuery $query = new SalesReportQuery()): JsonResponse
    {
        // A request without a query string gets the default object unvalidated: both days are required.
        $violations = $this->validator->validate($query);
        if (\count($violations) > 0) {
            throw new ValidationFailedException($query, $violations);
        }
        /** @var SalesReport $report */
        $report = $this->handle(new GetSalesReport($query->from(), $query->to()));

        return new JsonResponse(SalesReportResponse::of($report));
    }
}

<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\GetSalesReport;
use App\Ordering\Application\Query\SalesReport;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getSalesReport',
        summary: 'Sales report',
        description: 'The sales of the days from `from` to `to` (Europe/Warsaw, both included) compared with as many days right before them: the metrics with their change, '
            .'the series of the chart by the step of the length of the range and the 10 best products and categories. The sales are the goods of the orders paid in the period '
            .'(after the discounts, without the delivery), the refunds the goods part of the refunds completed in it; everything stored up to the request counts. '
            .'Requires the `reports.sales.view` permission.',
        tags: ['Reports'],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: true, description: 'The first day (Europe/Warsaw).', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: true, description: 'The last day (Europe/Warsaw), not before `from`, at most 3660 days from it.', schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The report.', content: new OA\JsonContent(ref: new Model(type: SalesReportResponse::class))),
            new ProblemResponse(400, 'A missing or invalid day, an inverted or too long range (problem details with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `reports.sales.view` permission (problem details).'),
            new OA\Response(response: 503, description: 'The keys of the token issuer cannot be fetched (problem details without detail), or a query of the database ran longer than its time limit (90 s) and was cancelled: problem details with a Polish `detail`; `Retry-After` tells the seconds to wait.', headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt (only with a cancelled query).', schema: new OA\Schema(type: 'integer', minimum: 1))], content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem'))),
        ],
    )]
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

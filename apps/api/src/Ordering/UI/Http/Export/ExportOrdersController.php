<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Export;

use App\Ordering\Application\Query\BackofficeOrderList;
use App\Ordering\Application\Query\BackofficeOrderListItem;
use App\Ordering\Application\Query\BackofficeOrderSort;
use App\Ordering\Application\Query\ListBackofficeOrders;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\UI\Http\BackofficeOrderAttributes;
use App\Ordering\UI\Http\BackofficeOrderListQuery;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\UI\Http\Csv\CsvDownload;
use App\Shared\UI\Http\Csv\CsvPage;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The order list as a CSV file (docs/features/admin-tools/spec.md, X1–X4): the list query page by page, 1000 orders a
 * page, up to CsvDownload::LIMIT, the number the list's counter counts up to.
 */
final class ExportOrdersController
{
    use HandleTrait;

    public const array HEADER = ['numer', 'zlozone', 'status', 'email', 'klient', 'wartosc_brutto', 'waluta', 'sztuk', 'zwrot_kwota', 'zwrot_termin', 'zwrot_wykonany', 'id_zamowienia'];
    /** One query of the list reads this many orders: plain rows of one table, so fewer and larger pages than the products'. */
    public const int PAGE = 1_000;
    /** The names of the statuses in the panel (apps/admin/src/orders/format.ts). */
    private const array STATUS_LABELS = [
        'new' => 'Czeka na płatność',
        'paid' => 'Opłacone',
        'shipped' => 'Wysłane',
        'delivered' => 'Dostarczone',
        'cancelled' => 'Anulowane',
        'returned' => 'Zwrócone',
    ];

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/orders/export', name: 'ordering_backoffice_orders_export', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'exportOrders',
        summary: 'Order list as CSV',
        description: 'The order list with the filters and sort of GET /api/v1/admin/orders as a CSV file (UTF-8 with BOM, `;`, '
            .'a text that starts like a formula gets an apostrophe): one row per order, at most 10 000, in the order of the list. '
            .'The moments are in Polish time (`YYYY-MM-DD HH:MM:SS`), the amounts in zloty with a decimal comma, the status is its '
            .'Polish name in the panel; the refund columns are empty without a refund. The whole file is written before the '
            .'response starts, so any failure is an error of the request. Administrators and support only.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', required: false, description: 'Only the orders in this status.', schema: new OA\Schema(ref: '#/components/schemas/BackofficeOrderStatus')),
            new OA\Parameter(name: 'refund', in: 'query', required: false, description: 'As in the list: `pending` or `overdue`. Neither takes `sort`, `placedFrom` or `placedTo`.', schema: new OA\Schema(type: 'string', enum: BackofficeOrderListQuery::REFUNDS)),
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'As in the list: an order number or a complete email address, otherwise a fragment of 3 to 100 characters of the number, the email or the name. Not with `sort` by the amount.', schema: new OA\Schema(type: 'string', minLength: 3, maxLength: ListBackofficeOrders::MAX_QUERY_LENGTH)),
            new OA\Parameter(name: 'placedFrom', in: 'query', required: false, description: 'The first day of the range of the placement, `YYYY-MM-DD` in Europe/Warsaw, included.', schema: new OA\Schema(type: 'string', format: 'date', pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$')),
            new OA\Parameter(name: 'placedTo', in: 'query', required: false, description: 'The last day of the range of the placement, `YYYY-MM-DD` in Europe/Warsaw, included; not before `placedFrom`.', schema: new OA\Schema(type: 'string', format: 'date', pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$')),
            new OA\Parameter(name: 'sort', in: 'query', required: false, description: 'The order, as in the list.', schema: new OA\Schema(type: 'string', enum: BackofficeOrderListQuery::SORTS, default: '-placedAt')),
            new OA\Parameter(name: 'customerId', in: 'query', required: false, description: 'Only the orders of this customer, with `status` only.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: 255)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The CSV file.', content: new OA\MediaType(mediaType: 'text/csv', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member may not export orders (problem details).'),
            new ProblemResponse(503, 'A query of the list ran longer than its time limit, or, with a search `q`, every place of the expensive lists of the panel in this pod of the API is taken: problem details with a Polish `detail`; `Retry-After` tells the seconds to wait.'),
        ],
    )]
    #[IsGranted(BackofficeOrderAttributes::EXPORT_ORDERS)]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] OrderExportQuery $query = new OrderExportQuery()): StreamedResponse
    {
        // The validation has accepted only texts here.
        $status = null === $query->status ? null : OrderStatus::from($query->status);
        $q = \is_string($query->q) ? $query->q : null;
        $placedFrom = \is_string($query->placedFrom) ? $query->placedFrom : null;
        $placedTo = \is_string($query->placedTo) ? $query->placedTo : null;
        $customerId = \is_string($query->customerId) ? $query->customerId : null;
        $sort = \is_string($query->sort) ? BackofficeOrderSort::from($query->sort) : null;

        return CsvDownload::of('zamowienia.csv', self::HEADER, function (?string $after, int $max) use ($status, $query, $q, $sort, $placedFrom, $placedTo, $customerId): CsvPage {
            /** @var BackofficeOrderList $list */
            $list = $this->handle(new ListBackofficeOrders($status, null !== $query->refund, $q, $after, $max, $sort, $placedFrom, $placedTo, 'overdue' === $query->refund, $customerId));

            return new CsvPage(array_map(self::row(...), $list->items), \count($list->items), $list->nextCursor);
        }, pageSize: self::PAGE);
    }

    /**
     * @return list<string|int|null>
     */
    private static function row(BackofficeOrderListItem $order): array
    {
        $refund = $order->refund;
        $completedAt = $refund?->completedAt;

        return [
            $order->number,
            CsvFormat::polishTime($order->placedAt),
            self::STATUS_LABELS[$order->status] ?? $order->status,
            $order->email,
            $order->fullName,
            CsvFormat::amount($order->totalGross),
            $order->currency,
            $order->itemCount,
            null === $refund ? null : CsvFormat::amount($refund->amount),
            null === $refund ? null : CsvFormat::polishTime($refund->dueAt),
            null === $completedAt ? null : CsvFormat::polishTime($completedAt),
            $order->orderId,
        ];
    }
}

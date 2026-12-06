<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http\Export;

use App\Inventory\Application\Query\ListBackofficeStock;
use App\Inventory\Application\Query\StockList;
use App\Inventory\UI\Http\BackofficeStockQuery;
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

final class ExportStockController
{
    use HandleTrait;

    /** The columns of the file; the import of stock reads `sku` and `stan_fizyczny` (docs/features/product-csv/spec.md). */
    public const array HEADER = ['sku', 'produkt', 'wariant', 'stan_fizyczny', 'zarezerwowane', 'dostepne', 'id_wariantu'];

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/stock/export', name: 'inventory_backoffice_stock_export', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'exportStock',
        summary: 'Stock list as CSV',
        description: 'The stock list with the filters and sort of GET /api/v1/admin/stock as a CSV file (UTF-8 with BOM, `;`, '
            .'a text that starts like a formula gets an apostrophe): one row per variant of at most 10 000 products, in the '
            .'order of the list. The stock columns are empty when the variant has no stock record; the SKU is empty when the '
            .'variant has none. Every staff member may read it. A failure after the start of the file cuts it short.',
        tags: ['Inventory'],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'A part of the product name, 2 to 100 characters.', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100)),
            new OA\Parameter(name: 'category', in: 'query', required: false, description: 'Category id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'sort', in: 'query', required: false, description: 'The order of the products, as in the list.', schema: new OA\Schema(type: 'string', enum: BackofficeStockQuery::SORTS, default: 'name')),
            new OA\Parameter(name: 'level', in: 'query', required: false, description: 'Only the products with a variant at the level, as in the list. Not with `q`, `category` or `sort` (a 400).', schema: new OA\Schema(type: 'string', enum: BackofficeStockQuery::LEVELS)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The CSV file.', content: new OA\MediaType(mediaType: 'text/csv', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(404, 'The `category` filter names a category that does not exist (problem details).'),
            new ProblemResponse(503, 'The search index cannot answer and the places of the fallback to the database are taken, or a query ran longer than its time limit: problem details with a Polish `detail`; `Retry-After` tells the seconds to wait.'),
        ],
    )]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] StockExportQuery $query = new StockExportQuery()): StreamedResponse
    {
        return CsvDownload::of('stany.csv', self::HEADER, function (?string $after, int $max) use ($query): CsvPage {
            /** @var StockList $list */
            $list = $this->handle(new ListBackofficeStock($query->term(), $query->category, $after, $max, $query->sort(), $query->level()));
            $rows = [];
            foreach ($list->items as $product) {
                foreach ($product->variants as $variant) {
                    $stock = $variant->stock;
                    $rows[] = [$variant->sku, $product->name, $variant->label, $stock?->physical, $stock?->reserved, $stock?->available, $variant->variantId];
                }
            }

            return new CsvPage($rows, \count($list->items), $list->next);
        });
    }
}

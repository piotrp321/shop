<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Export;

use App\Pricing\Application\Query\ListBackofficePrices;
use App\Pricing\Application\Query\PriceList;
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

final class ExportPricesController
{
    use HandleTrait;

    /** The columns of the file; the import of prices reads `sku` and `cena_brutto` (docs/features/product-csv/spec.md). */
    public const array HEADER = ['sku', 'produkt', 'wariant', 'cena_brutto', 'id_wariantu'];

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/prices/export', name: 'pricing_backoffice_prices_export', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'exportPrices',
        summary: 'Price list as CSV',
        description: 'The price list with the filters and sort of GET /api/v1/admin/prices as a CSV file (UTF-8 with BOM, `;`, '
            .'a text that starts like a formula gets an apostrophe): one row per variant of at most 10 000 products, in the '
            .'order of the list. The gross price is in zloty with a decimal comma, empty when the variant has none; the SKU is '
            .'empty when the variant has none. Every staff member may read it. A failure after the start of the file cuts it short.',
        tags: ['Pricing'],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'A part of the product name, 2 to 100 characters.', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100)),
            new OA\Parameter(name: 'category', in: 'query', required: false, description: 'Category id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'sort', in: 'query', required: false, description: 'The order of the products, as in the list.', schema: new OA\Schema(type: 'string', enum: \App\Pricing\UI\Http\BackofficePricesQuery::SORTS, default: 'name')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The CSV file.', content: new OA\MediaType(mediaType: 'text/csv', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(404, 'The `category` filter names a category that does not exist (problem details).'),
            new ProblemResponse(503, 'The search index cannot answer and the places of the fallback to the database are taken, or a query ran longer than its time limit: problem details with a Polish `detail`; `Retry-After` tells the seconds to wait.'),
        ],
    )]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] PriceExportQuery $query = new PriceExportQuery()): StreamedResponse
    {
        return CsvDownload::of('ceny.csv', self::HEADER, function (?string $after, int $max) use ($query): CsvPage {
            /** @var PriceList $list */
            $list = $this->handle(new ListBackofficePrices($query->term(), $query->category, $after, $max, $query->sort()));
            $rows = [];
            foreach ($list->items as $product) {
                foreach ($product->variants as $variant) {
                    $rows[] = [$variant->sku, $product->name, $variant->label, null === $variant->price ? null : self::zloty($variant->price->gross), $variant->variantId];
                }
            }

            return new CsvPage($rows, \count($list->items), $list->next);
        });
    }

    /**
     * Grosze as zloty with a decimal comma and two decimals, without a thousands separator: 12999 is "129,99".
     */
    private static function zloty(int $grosze): string
    {
        return \sprintf('%d,%02d', intdiv($grosze, 100), $grosze % 100);
    }
}

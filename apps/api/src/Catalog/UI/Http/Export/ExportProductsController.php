<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Export;

use App\Catalog\Application\Query\BackofficeProductList;
use App\Catalog\Application\Query\GetProductTexts;
use App\Catalog\Application\Query\ListBackofficeProducts;
use App\Catalog\Application\Query\ProductTexts;
use App\Catalog\UI\Http\BackofficeProductsQuery;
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

final class ExportProductsController
{
    use HandleTrait;

    /** The columns of the file; the import of products reads `id` and the texts (docs/features/product-csv/spec.md). */
    public const array HEADER = ['id', 'nazwa', 'marka', 'krotki_opis', 'opis', 'status', 'kategoria_glowna', 'slug', 'warianty'];

    /** Attribute of ProductVoter (Infrastructure): the controller only knows its name. */
    private const string VIEW_PRODUCTS = 'VIEW_PRODUCTS';

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/products/export', name: 'catalog_backoffice_products_export', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'exportProducts',
        summary: 'Product list as CSV',
        description: 'The product list with the filters and sort of GET /api/v1/admin/products as a CSV file (UTF-8 with BOM, `;`, '
            .'a text that starts like a formula gets an apostrophe): one row per product, at most 10 000, in the order of the list, '
            .'with the texts the list does not show (brand, short description, description). Every staff member may read it. '
            .'A failure after the start of the file cuts it short.',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'A part of the product name, 2 to 100 characters.', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100)),
            new OA\Parameter(name: 'category', in: 'query', required: false, description: 'Category id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'status', in: 'query', required: false, description: 'Only drafts or only published products.', schema: new OA\Schema(type: 'string', enum: ['draft', 'published'])),
            new OA\Parameter(name: 'sort', in: 'query', required: false, description: 'The order of the products, as in the list.', schema: new OA\Schema(type: 'string', enum: BackofficeProductsQuery::SORTS, default: 'name')),
            new OA\Parameter(name: 'images', in: 'query', required: false, description: '`none`: only the products without images.', schema: new OA\Schema(type: 'string', enum: ['none'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The CSV file.', content: new OA\MediaType(mediaType: 'text/csv', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(404, 'The `category` filter names a category that does not exist (problem details).'),
            new ProblemResponse(503, 'The search index cannot answer and the places of the fallback to the database are taken, or a query ran longer than its time limit: problem details with a Polish `detail`; `Retry-After` tells the seconds to wait.'),
        ],
    )]
    #[IsGranted(self::VIEW_PRODUCTS)]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ProductExportQuery $query = new ProductExportQuery()): StreamedResponse
    {
        return CsvDownload::of('produkty.csv', self::HEADER, function (?string $after, int $max) use ($query): CsvPage {
            /** @var BackofficeProductList $list */
            $list = $this->handle(new ListBackofficeProducts($query->term(), $query->category, $query->status, $after, $max, $query->sort(), 'none' === $query->images));
            /** @var array<string, ProductTexts> $texts */
            $texts = $this->handle(new GetProductTexts(array_map(static fn ($item): string => $item->id, $list->items)));
            $rows = [];
            foreach ($list->items as $product) {
                $text = $texts[$product->id] ?? null;
                if (null === $text) {
                    // Deleted between the list and its texts: not in the file.
                    continue;
                }
                $rows[] = [$product->id, $product->name, $text->brand, $text->shortDescription, $text->description, $product->status, $product->mainCategory->name, $product->slug, $product->variantCount];
            }

            return new CsvPage($rows, \count($list->items), $list->next);
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Query\GetProductEditView;
use App\Catalog\Application\Query\ProductEditView;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class GetBackofficeProductController
{
    use HandleTrait;

    /** A UUID in any letter case; anything else matches no route (404), like an unknown product. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/products/{id}', name: 'catalog_backoffice_product', requirements: ['id' => self::UUID], methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getProduct',
        summary: 'Product edit view',
        description: 'A product, also a draft, as the edit form needs it, with its `version`. Requires the `catalog.products.view` permission.',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Product id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The product.',
                content: new OA\JsonContent(ref: new Model(type: ProductEditViewResponse::class)),
            ),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.products.view` permission (problem details).'),
            new ProblemResponse(404, 'No such product, or the id is not a UUID (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_VIEW)]
    public function __invoke(string $id): JsonResponse
    {
        /** @var ProductEditView $view */
        $view = $this->handle(new GetProductEditView($id));

        return new JsonResponse(ProductEditViewResponse::of($view));
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The size limit of the upload, for the panel to refuse a larger file before sending it: a request above the limit
 * of the proxies is answered without CORS headers, so the browser would show only a connection error (#806).
 */
final readonly class ProductImageLimitsController
{
    public function __construct(#[Autowire('%app.image_upload.max_bytes%')] private int $maxBytes)
    {
    }

    #[Route('/api/v1/admin/product-images/limits', name: 'catalog_product_image_limits', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getProductImageLimits',
        summary: 'Limits of a product image upload',
        description: 'The largest file `POST /api/v1/admin/product-images` accepts. The panel refuses a larger file before sending it. Requires the `catalog.products.manage` permission.',
        tags: ['Catalog'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The limits.',
                content: new OA\JsonContent(ref: new Model(type: ImageUploadLimitsResponse::class)),
            ),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.products.manage` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_MANAGE)]
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(new ImageUploadLimitsResponse($this->maxBytes));
    }
}

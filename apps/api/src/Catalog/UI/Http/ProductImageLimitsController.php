<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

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
    /** Attribute of ProductVoter (Infrastructure): the controller only knows its name. */
    private const string MANAGE_PRODUCTS = 'MANAGE_PRODUCTS';

    public function __construct(#[Autowire('%app.image_upload.max_bytes%')] private int $maxBytes)
    {
    }

    #[Route('/api/v1/admin/product-images/limits', name: 'catalog_product_image_limits', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getProductImageLimits',
        summary: 'Limits of a product image upload',
        description: 'The largest file `POST /api/v1/admin/product-images` accepts. The panel refuses a larger file before sending it. Administrators and marketing only.',
        tags: ['Catalog'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The limits.',
                content: new OA\JsonContent(ref: new Model(type: ImageUploadLimitsResponse::class)),
            ),
            new OA\Response(
                response: 401,
                description: 'Missing or invalid access token (problem details, `WWW-Authenticate: Bearer`).',
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
            new OA\Response(
                response: 403,
                description: 'The staff member is neither an administrator nor in marketing (problem details).',
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
            new OA\Response(
                response: 503,
                description: 'The keys of the token issuer cannot be fetched (problem details without detail).',
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
        ],
    )]
    #[IsGranted(self::MANAGE_PRODUCTS)]
    public function __invoke(): JsonResponse
    {
        $response = new JsonResponse(new ImageUploadLimitsResponse($this->maxBytes));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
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
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_MANAGE)]
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(new ImageUploadLimitsResponse($this->maxBytes));
    }
}

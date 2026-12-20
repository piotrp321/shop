<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Query\GetProductSearchStatus;
use App\Catalog\Application\Query\ProductSearchStatus;
use App\Catalog\Application\Search\SearchUnavailable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ProductSearchStatusController
{
    use HandleTrait;

    /** A UUID in any letter case; anything else matches no route (404), like an unknown product. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    private const int RETRY_AFTER_SECONDS = 2;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/products/{id}/search-status', name: 'catalog_backoffice_product_search_status', requirements: ['id' => self::UUID], methods: ['GET'])]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_VIEW)]
    public function __invoke(string $id, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ProductSearchStatusQuery $query): JsonResponse
    {
        try {
            /** @var ProductSearchStatus $status */
            $status = $this->handle(new GetProductSearchStatus($id, $query->version()));
        } catch (SearchUnavailable $cause) {
            // Only a transient failure of the index is a 503 to retry.
            throw new ServiceUnavailableHttpException(self::RETRY_AFTER_SECONDS, previous: $cause);
        }

        return new JsonResponse(ProductSearchStatusResponse::of($status));
    }
}

<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\CatalogImage;
use App\Ordering\Application\Port\OrderCatalog;
use App\Ordering\Domain\VariantId;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One read of Catalog for all the lines (no read per line). A variant Catalog no longer shows (removed, or its product
 * in a draft) has no image; the lines keep their copy of the name, the label and the SKU. The detail does not depend on
 * Catalog: a failure of the read is logged as a warning and gives no images, never an error of the detail.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetOrderLineImagesHandler
{
    public function __construct(
        private OrderCatalog $catalog,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, CatalogImage> by variant id, only of the variants with an image
     */
    public function __invoke(GetOrderLineImages $query): array
    {
        $ids = [];
        foreach ($query->variantIds as $variantId) {
            $ids[$variantId] = VariantId::fromString($variantId);
        }
        if ([] === $ids) {
            return [];
        }
        try {
            $variants = $this->catalog->variants(array_values($ids));
        } catch (\Throwable $e) {
            $this->logger->warning('The images of the order lines could not be read from Catalog.', ['exception' => $e]);

            return [];
        }

        $images = [];
        foreach ($variants as $variantId => $variant) {
            if (null !== $variant->image) {
                $images[$variantId] = $variant->image;
            }
        }

        return $images;
    }
}

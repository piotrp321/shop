<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Catalog;

use App\Catalog\Application\Query\GetProductLabels;
use App\Catalog\Application\Query\ProductLabel as CatalogProductLabel;
use App\Review\Application\Port\ProductLabel;
use App\Review\Application\Port\ProductLabels;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

final class QueryBusProductLabels implements ProductLabels
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function of(array $productIds, bool $thumbnails = true): array
    {
        $result = [];
        // A page of the export holds more products than one query of Catalog takes.
        foreach (array_chunk(array_values(array_unique($productIds)), GetProductLabels::MAX_PRODUCTS) as $batch) {
            $labels = $this->handle(new GetProductLabels($batch, $thumbnails));
            \assert(\is_array($labels));
            foreach ($labels as $id => $label) {
                \assert($label instanceof CatalogProductLabel);
                $image = $label->thumbnail;
                $result[(string) $id] = new ProductLabel(
                    $label->name,
                    null === $image ? null : ['alt' => $image->alt, 'size' => $image->size, 'aspectRatio' => $image->aspectRatio, 'variants' => $image->variants],
                );
            }
        }

        return $result;
    }
}

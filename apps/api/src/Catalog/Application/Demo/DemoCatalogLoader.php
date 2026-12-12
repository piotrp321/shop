<?php

declare(strict_types=1);

namespace App\Catalog\Application\Demo;

use App\Catalog\Application\Command\CreateCategory;
use App\Catalog\Application\Command\CreateProduct;
use App\Catalog\Application\Port\FilterableParameters;
use App\Catalog\Application\Port\ProductImageStorage;
use App\Catalog\Domain\Product\ProductParameter;
use App\Catalog\Domain\Product\ProductStatus;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Creates a demo catalog through the application commands (the `command.bus`, injected by the parameter name). Its
 * products are published.
 */
final readonly class DemoCatalogLoader
{
    public function __construct(
        private MessageBusInterface $commandBus,
        private ProductImageStorage $imageStorage,
        private FilterableParameters $filterableParameters,
    ) {
    }

    /**
     * Categories first (parents before children), then the photos (each file stored once), the global list of
     * filterable parameters (every parameter name of the demo products: the documents of the products are written
     * from it), then the products.
     */
    public function load(DemoCatalog $catalog): void
    {
        foreach ($catalog->categories as $category) {
            $this->commandBus->dispatch(CreateCategory::bySeed($category->id, $category->name, $category->slug, $category->parentId));
        }

        $keys = [];
        foreach ($catalog->photoPaths as $file => $path) {
            $contents = file_get_contents($path);
            if (false === $contents) {
                throw new \RuntimeException(\sprintf('The demo photo "%s" could not be read.', $path));
            }
            $keys[$file] = $this->imageStorage->store($contents);
        }

        // The names as the products store them (ProductParameter::of() as CreateProduct), so the list holds the same form.
        $names = [];
        foreach ($catalog->products as $product) {
            foreach ($product->parameters as $parameter) {
                $names[] = ProductParameter::of($parameter['name'], $parameter['value'])->name();
            }
        }
        $this->filterableParameters->add(array_values(array_unique($names)));

        foreach ($catalog->products as $product) {
            $this->commandBus->dispatch(new CreateProduct(
                $product->id,
                $product->name,
                $product->shortDescription,
                $product->brand,
                $product->description,
                $product->parameters,
                $product->mainCategoryId,
                $product->additionalCategoryIds,
                $product->taxClass,
                array_map(static fn (array $image): array => ['key' => $keys[$image['file']], 'alt' => $image['alt']], $product->images),
                $product->variantAxes,
                $product->variants,
                // In the storefront from the start (also without images), created by nobody; no ProductChanged.
                ProductStatus::Published,
                null,
            ));
        }
    }
}

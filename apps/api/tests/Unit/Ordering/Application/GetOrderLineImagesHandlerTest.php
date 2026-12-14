<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Application;

use App\Ordering\Application\Port\OrderCatalog;
use App\Ordering\Application\Query\GetOrderLineImages;
use App\Ordering\Application\Query\GetOrderLineImagesHandler;
use App\Tests\Unit\Ordering\SpyLogger;
use PHPUnit\Framework\TestCase;

/**
 * The images of the lines of an order detail never fail the detail: a failure of Catalog gives no images and a warning.
 */
final class GetOrderLineImagesHandlerTest extends TestCase
{
    public function testAFailureOfTheCatalogGivesNoImagesAndAWarning(): void
    {
        $catalog = new class implements OrderCatalog {
            public function variants(array $variantIds): array
            {
                throw new \RuntimeException('Catalog is down.');
            }
        };
        $logger = new SpyLogger();

        $images = new GetOrderLineImagesHandler($catalog, $logger)(new GetOrderLineImages(['0192f0c4-7c1a-7c4e-9a6e-000000000001']));

        self::assertSame([], $images);
        self::assertSame(['warning'], array_column($logger->records, 0));
    }
}

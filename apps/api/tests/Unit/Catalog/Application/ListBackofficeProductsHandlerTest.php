<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Image\ImageFormat;
use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Query\BackofficeProduct;
use App\Catalog\Application\Query\FallbackUsed;
use App\Catalog\Application\Query\ListBackofficeProducts;
use App\Catalog\Application\Query\ListBackofficeProductsHandler;
use App\Catalog\Application\Query\SearchBackofficeProductsHandler;
use App\Tests\Support\InMemory\InMemoryCategoryRepository;
use PHPUnit\Framework\TestCase;

/**
 * A row of the panel's product list: the name and the moment of the last change are those of the page (the search index,
 * docs/features/admin-queries/spec.md, "Zapytanie panelu"), the position of the row in the sort, the rest the summary of the
 * database. A row whose name came from the document and whose moment came from the database would sit where its moment
 * does not belong until the index has the write.
 */
final class ListBackofficeProductsHandlerTest extends TestCase
{
    public function testTheNameAndTheMomentOfARowAreThoseOfThePageNotOfTheDatabase(): void
    {
        $id = '0195f3a0-0000-7000-8000-000000000001';
        $indexed = new \DateTimeImmutable('2026-11-29 19:42:04.000000 UTC');
        $source = new InMemoryBackofficeProductSource([new BackofficeProduct($id, 'KOD', 'Nazwa z indeksu', 'standard', $indexed)]);
        $source->summaries[$id] = [
            'publicId' => 7, 'status' => 'draft', 'mainCategoryId' => 'c-1', 'mainCategoryName' => 'Sport', 'variantCount' => 1,
            'imageKey' => null, 'imageAlt' => null, 'updatedAt' => new \DateTimeImmutable('2026-11-29 19:55:13.000000 UTC'),
        ];
        $handler = new ListBackofficeProductsHandler(
            new SearchBackofficeProductsHandler($source, new InMemoryCategoryRepository(), new FallbackUsed()),
            $source,
            new class implements ImageUrlGenerator {
                public function url(string $imageKey, ImageSize $size, int $width, ImageFormat $format): string
                {
                    return 'https://img.test/'.$imageKey;
                }
            },
        );

        $list = $handler(new ListBackofficeProducts(null, null, null, null, 25));

        self::assertCount(1, $list->items);
        self::assertSame('Nazwa z indeksu', $list->items[0]->name);
        self::assertSame([7, 'nazwa-z-indeksu'], [$list->items[0]->publicId, $list->items[0]->slug]);
        self::assertEquals($indexed, $list->items[0]->updatedAt);
    }
}

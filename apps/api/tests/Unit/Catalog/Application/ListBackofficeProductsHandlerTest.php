<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Image\ImageFormat;
use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Port\ProductOfferFacts;
use App\Catalog\Application\Port\ProductRatingSource;
use App\Catalog\Application\Query\BackofficeProduct;
use App\Catalog\Application\Query\FallbackUsed;
use App\Catalog\Application\Query\IndexedProductRow;
use App\Catalog\Application\Query\ListBackofficeProducts;
use App\Catalog\Application\Query\ListBackofficeProductsHandler;
use App\Catalog\Application\Query\SearchBackofficeProductsHandler;
use App\Catalog\Application\Search\ProductFacts;
use App\Catalog\Application\Search\ProductRatingFacts;
use App\Catalog\Application\Search\VariantFacts;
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
        $source = new InMemoryBackofficeProductSource([new BackofficeProduct($id, 'KOD', 'Nazwa z indeksu', $indexed)]);
        $source->summaries[$id] = [
            'publicId' => 7, 'status' => 'draft', 'mainCategoryId' => 'c-1', 'mainCategoryName' => 'Sport', 'variantCount' => 1,
            'imageKey' => null, 'imageAlt' => null, 'updatedAt' => new \DateTimeImmutable('2026-11-29 19:55:13.000000 UTC'),
            'brand' => null, 'publishedAt' => null,
        ];
        $handler = new ListBackofficeProductsHandler(
            new SearchBackofficeProductsHandler($source, new InMemoryCategoryRepository(), new FallbackUsed()),
            $source,
            self::imageUrls(),
            new CountingOfferFacts([]),
            new CountingRatings([]),
        );

        $list = $handler(new ListBackofficeProducts(null, null, null, null, 25));

        self::assertCount(1, $list->items);
        self::assertSame('Nazwa z indeksu', $list->items[0]->name);
        self::assertSame([7, 'nazwa-z-indeksu'], [$list->items[0]->publicId, $list->items[0]->slug]);
        self::assertEquals($indexed, $list->items[0]->updatedAt);
    }

    public function testAPageIsEnrichedByOneReadOfTheOffersAndOneOfTheRatings(): void
    {
        $first = '0195f3a0-0000-7000-8000-000000000001';
        $second = '0195f3a0-0000-7000-8000-000000000002';
        $moment = new \DateTimeImmutable('2026-12-01 10:00:00 UTC');
        $source = new InMemoryBackofficeProductSource([
            new BackofficeProduct($first, 'A', 'Alfa', $moment),
            new BackofficeProduct($second, 'B', 'Beta', $moment),
        ]);
        foreach ([$first, $second] as $id) {
            $source->summaries[$id] = [
                'publicId' => 1, 'status' => 'draft', 'mainCategoryId' => 'c-1', 'mainCategoryName' => 'Sport', 'variantCount' => 3,
                'imageKey' => null, 'imageAlt' => null, 'updatedAt' => $moment,
                'brand' => 'Halny', 'publishedAt' => null,
            ];
        }
        $offers = new CountingOfferFacts([
            // A buyable variant at 199 and one at 249; a third with a price but out of stock does not count.
            $first => new ProductFacts(19900, ['v1' => new VariantFacts(19900, true), 'v2' => new VariantFacts(24900, true), 'v3' => new VariantFacts(99900, false)]),
            // A price but nothing to buy.
            $second => new ProductFacts(null, ['v4' => new VariantFacts(5000, false)]),
        ]);
        $ratings = new CountingRatings([$first => new ProductRatingFacts(47, 12)]);
        $handler = new ListBackofficeProductsHandler(new SearchBackofficeProductsHandler($source, new InMemoryCategoryRepository(), new FallbackUsed()), $source, self::imageUrls(), $offers, $ratings);

        $list = $handler(new ListBackofficeProducts(null, null, null, null, 25));

        self::assertSame([[$first, $second]], $offers->calls);
        self::assertSame([[$first, $second]], $ratings->calls);
        [$alfa, $beta] = $list->items;
        self::assertSame(['Halny', 19900, 24900, true, 4.7, 12], [$alfa->brand, $alfa->price?->from, $alfa->price?->to, $alfa->purchasable, $alfa->rating?->average, $alfa->rating?->count]);
        self::assertSame([null, false, null], [$beta->price, $beta->purchasable, $beta->rating]);
    }

    public function testAPageOfTheIndexIsListedFromItsHitsWithoutAnyOtherRead(): void
    {
        $id = '0195f3a0-0000-7000-8000-000000000001';
        $moment = new \DateTimeImmutable('2026-12-01 10:00:00 UTC');
        $published = new \DateTimeImmutable('2026-11-01 08:00:00 UTC');
        // The source has no summary of the product: a row that needed one would be missing.
        $source = new InMemoryBackofficeProductSource([new BackofficeProduct($id, 'KOD-1', 'Alfa', $moment, 19900, new IndexedProductRow(
            7, 'published', 'c-1', 'Sport', 3, 'originals/a.jpg', 'Przód', 'Halny', $published, 19900, 24900, new ProductRatingFacts(47, 12),
        ))]);
        $offers = new CountingOfferFacts([]);
        $ratings = new CountingRatings([]);
        $handler = new ListBackofficeProductsHandler(new SearchBackofficeProductsHandler($source, new InMemoryCategoryRepository(), new FallbackUsed()), $source, self::imageUrls(), $offers, $ratings);

        $list = $handler(new ListBackofficeProducts(null, null, null, null, 25));

        self::assertSame([[], []], [$offers->calls, $ratings->calls]);
        self::assertCount(1, $list->items);
        $row = $list->items[0];
        self::assertSame(
            ['KOD-1', 7, 'published', 'c-1', 'Sport', 3, 'Przód', 'Halny', 19900, 24900, true, 4.7, 12],
            [$row->code, $row->publicId, $row->status, $row->mainCategory->id, $row->mainCategory->name, $row->variantCount, $row->image?->alt, $row->brand, $row->price?->from, $row->price?->to, $row->purchasable, $row->rating?->average, $row->rating?->count],
        );
        self::assertEquals($published, $row->publishedAt);
    }

    private static function imageUrls(): ImageUrlGenerator
    {
        return new class implements ImageUrlGenerator {
            public function url(string $imageKey, ImageSize $size, int $width, ImageFormat $format): string
            {
                return 'https://img.test/'.$imageKey;
            }
        };
    }
}

final class CountingOfferFacts implements ProductOfferFacts
{
    /** @var list<list<string>> */
    public array $calls = [];

    /**
     * @param array<string, ProductFacts> $facts
     */
    public function __construct(private readonly array $facts)
    {
    }

    public function of(array $productIds): array
    {
        $this->calls[] = $productIds;

        return array_intersect_key($this->facts, array_flip($productIds));
    }
}

final class CountingRatings implements ProductRatingSource
{
    /** @var list<list<string>> */
    public array $calls = [];

    /**
     * @param array<string, ProductRatingFacts> $ratings
     */
    public function __construct(private readonly array $ratings)
    {
    }

    public function of(array $productIds): array
    {
        $this->calls[] = $productIds;

        return array_intersect_key($this->ratings, array_flip($productIds));
    }
}

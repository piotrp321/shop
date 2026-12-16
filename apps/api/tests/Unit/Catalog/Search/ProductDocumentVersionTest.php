<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Search;

use App\Catalog\Application\Search\ProductDocumentBuilder;
use App\Catalog\Application\Search\ProductFacts;
use App\Catalog\Application\Search\ProductRatingFacts;
use App\Catalog\Application\Search\ProductSearchSnapshot;
use App\Catalog\Application\Search\VariantFacts;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use PHPUnit\Framework\TestCase;

/**
 * The version of the documents (ProductIndexDefinition::DOCUMENT_VERSION): the _source that ProductDocumentBuilder and
 * ProductIndexDefinition::source() write for a reference product is pinned in golden/product-document-v<version>.json.
 * Any change of a document (a field, a token, a derived value) fails here; it takes a new version and a new golden
 * file, so that a rebuild never activates an index written partly by another version of the code
 * (docs/features/async-indexing/spec.md, "Wersja formatu dokumentu").
 *
 * What the golden file pins is what Elasticsearch stores as the _source (ProductDocumentGoldenTest reads it back and
 * compares it with the same file): the document of source() without the fields of the mapping's `_source.excludes`
 * (the sort keys and the tokens and prices to filter by, kept in the index only). The value of an excluded field is pinned by the test of its own
 * (ProductIndexSourceTest, ProductIndexDefinitionTest: the sort by the doc values), and the list of excluded fields by
 * the hash of the definition, so it is not repeated in the golden file.
 */
final class ProductDocumentVersionTest extends TestCase
{
    /**
     * The sha256 of the golden file of every released version. A released file is never edited: the documents of that
     * version are in the indexes already.
     */
    private const array RELEASED = [
        1 => '27336bbf58df276ec257b68b715da714cf666f008409437b27a31a1e2908be6e',
        2 => '5e5e0426e4904a8b3a7cb14205c3dfed43c5e6ee1af63c5b2c5e0874b80f204d',
        3 => '735837db71d52f84fec342ca081dd25612224db42a8f328be2f86fb624ad7a41',
        4 => 'ee9e850f7cd158cbacd24abf83a3d7eae8f528ca07d8d996be6d3f12355ebac5',
        5 => 'b6057473abac58ee55907c4a3b1afb285f96820c3c46e95f58cc0aebc97a8147',
        6 => '2b87d7b6649ae0e25fb47318ebe4e6a5d088b6ba42ff6d7a260bbcccd45df3ca',
        7 => 'c6c5c8a634e657f545131d61b911b511d64dc782859242e70b5891d9fb89e766',
    ];

    public function testTheSourceOfTheReferenceProductIsTheGoldenDocumentOfTheCurrentVersion(): void
    {
        $file = self::golden(ProductIndexDefinition::DOCUMENT_VERSION);
        self::assertFileExists($file, 'The golden document of the current DOCUMENT_VERSION is missing.');
        $golden = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame($golden, self::source(), \sprintf(
            'The _source of a search document changed. Raise ProductIndexDefinition::DOCUMENT_VERSION to %d and add %s (with its sha256 in RELEASED); never edit the file of a released version.',
            ProductIndexDefinition::DOCUMENT_VERSION + 1,
            basename(self::golden(ProductIndexDefinition::DOCUMENT_VERSION + 1)),
        ));
    }

    public function testEveryGoldenDocumentIsAReleasedVersionAndNoneWasEdited(): void
    {
        // The golden file of the current version is read by the test above, so it is one of these files.
        $files = glob(__DIR__.'/golden/product-document-v*.json');
        self::assertNotFalse($files);
        self::assertCount(\count(self::RELEASED), $files);
        foreach (self::RELEASED as $version => $sha) {
            self::assertSame($sha, hash_file('sha256', self::golden($version)), \sprintf('The golden document of the released version %d was edited.', $version));
        }
    }

    private static function golden(int $version): string
    {
        return __DIR__.\sprintf('/golden/product-document-v%d.json', $version);
    }

    /**
     * @return array<string, mixed> the stored _source of the reference product: two axes, a variant without a price, one that
     *                              cannot be bought, additional categories, an image, a brand and two filterable parameters
     */
    private static function source(): array
    {
        $snapshot = new ProductSearchSnapshot(
            '0198a1f0-0000-7000-8000-000000000001',
            'Żel do mycia',
            42,
            'Delikatny żel',
            '00000000-0000-4000-8000-000000000003',
            ['00000000-0000-4000-8000-000000000004', '00000000-0000-4000-8000-000000000005'],
            [
                ['00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000002', '00000000-0000-4000-8000-000000000003'],
                ['00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000004'],
                ['00000000-0000-4000-8000-000000000005'],
            ],
            ['key' => 'originals/abc.jpg', 'alt' => 'Przód'],
            ['Kosmetyki', 'Do ciała', 'Żele', 'Pielęgnacja', 'Promocje'],
            ['Kolor', 'Rozmiar'],
            [
                ['id' => '10000000-0000-4000-8000-000000000001', 'values' => ['czarne', '42']],
                ['id' => '10000000-0000-4000-8000-000000000002', 'values' => ['czarne', '43']],
                ['id' => '10000000-0000-4000-8000-000000000003', 'values' => ['Białe', '42']],
            ],
            ProductStatus::Published,
            // catalog_product.updated_at (2025-11-05 00:26:40 UTC) and catalog_product.version, as ProductDocumentGoldenTest stores them.
            1_762_302_400_000_000,
            1,
            // catalog_product.first_published_at (2025-11-05 00:00:00 UTC), as ProductDocumentGoldenTest stores it.
            1_762_300_800_000_000,
            'Lumi',
            // As DbalProductSearchSource reads them for ProductDocumentGoldenTest: the name of the list, in presentation order.
            [['name' => 'Skład', 'value' => 'aloes z wodą'], ['name' => 'Zapach', 'value' => 'Cytryna']],
            // Stored without a code, as ProductDocumentGoldenTest stores it: the document has the code of its id.
            null,
            'Żele',
            ['ZEL-CZ-42', 'ZEL-CZ-43'],
        );
        $facts = new ProductFacts(19_900, [
            '10000000-0000-4000-8000-000000000001' => new VariantFacts(19_900, true),
            '10000000-0000-4000-8000-000000000002' => new VariantFacts(24_900, false),
        ]);

        $source = ProductIndexDefinition::source(new ProductDocumentBuilder()->build($snapshot, $facts, 1_762_400_000_123_456, new ProductRatingFacts(47, 3)));

        // Elasticsearch drops the excluded fields from the stored _source: pin what it stores, not what is written.
        $mapping = new ProductIndexDefinition(0)->body()['mappings']['_source'] ?? null;
        $excluded = \is_array($mapping) ? ($mapping['excludes'] ?? null) : null;
        self::assertIsArray($excluded);
        self::assertNotSame([], $excluded);
        foreach ($excluded as $field) {
            self::assertArrayHasKey($field, $source, 'A field excluded from the _source is not in the document.');
            unset($source[$field]);
        }

        return $source;
    }
}

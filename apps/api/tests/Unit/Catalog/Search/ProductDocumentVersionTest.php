<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Search;

use App\Catalog\Application\Search\ProductDocumentBuilder;
use App\Catalog\Application\Search\ProductFacts;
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
 */
final class ProductDocumentVersionTest extends TestCase
{
    /**
     * The sha256 of the golden file of every released version. A released file is never edited: the documents of that
     * version are in the indexes already.
     */
    private const array RELEASED = [
        1 => '27336bbf58df276ec257b68b715da714cf666f008409437b27a31a1e2908be6e',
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
     * @return array<string, mixed> the _source of the reference product: two axes, a variant without a price, one that
     *                              cannot be bought, additional categories, an image
     */
    private static function source(): array
    {
        $snapshot = new ProductSearchSnapshot(
            '0198a1f0-0000-7000-8000-000000000001',
            'Żel do mycia',
            'zel-do-mycia',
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
        );
        $facts = new ProductFacts(19_900, [
            '10000000-0000-4000-8000-000000000001' => new VariantFacts(19_900, true),
            '10000000-0000-4000-8000-000000000002' => new VariantFacts(24_900, false),
        ]);

        return ProductIndexDefinition::source(new ProductDocumentBuilder()->build($snapshot, $facts, 1_762_400_000_123_456));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSuggestion;
use App\Catalog\Application\Search\VariantDocument;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ElasticsearchProductSearch;
use App\Tests\Factory\ProductDocumentFactory;
use PHPUnit\Framework\TestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The suggestions while typing (Z8) and the similar products (Z9) of the real Elasticsearch on a temporary index.
 */
final class ProductSuggestSimilarTest extends TestCase
{
    use Factories;
    use UsesTemporarySearchAlias;

    private const string BOOTS = '00000000-0000-4000-8000-0000000000b1';
    private const string JACKETS = '00000000-0000-4000-8000-0000000000b2';

    protected function setUp(): void
    {
        $this->maintenance()->setup();
    }

    public function testEveryWordMustMatchAndTheLastOneIsAPrefix(): void
    {
        $this->index(self::product('Kurtka puchowa'), self::product('Kurtka letnia'), self::product('Plecak'));

        self::assertSame(['Kurtka letnia', 'Kurtka puchowa'], $this->suggested('kurt'));
        self::assertSame(['Kurtka puchowa'], $this->suggested('kurtka puch'));
        // A word before the last is whole, not a prefix; the middle of a word is not a start.
        self::assertSame([], $this->suggested('kurt puch'));
        self::assertSame([], $this->suggested('urtka'));
    }

    public function testPolishLettersAreFoldedAndTheBrandIsMatchedToo(): void
    {
        $this->index(self::product('Śpiwór zimowy'), self::product('Namiot', brand: 'Żbik'));

        self::assertSame(['Śpiwór zimowy'], $this->suggested('spiw'));
        self::assertSame(['Śpiwór zimowy'], $this->suggested('ŚPIW'));
        self::assertSame(['Namiot'], $this->suggested('zbik'));
        self::assertSame(['Namiot'], $this->suggested('namiot zb'));
    }

    public function testOnlyPublishedProductsAreSuggestedAndTheLimitCuts(): void
    {
        $documents = [self::product('Szkic kurtki', status: ProductStatus::Draft)];
        foreach (range(1, 12) as $n) {
            $documents[] = self::product('Kurtka '.$n);
        }
        $this->index(...$documents);

        $suggestions = $this->search()->suggest('kurt', 8);

        self::assertCount(8, $suggestions);
        self::assertSame([], array_filter($suggestions, static fn (ProductSuggestion $s): bool => str_starts_with($s->name, 'Szkic')));
    }

    public function testASuggestionCarriesOnlyItsFields(): void
    {
        $this->index(self::product('Kurtka', brand: 'Nike', image: ['key' => 'k/1', 'alt' => 'Kurtka']));

        $suggestions = $this->search()->suggest('kurt', 8);

        self::assertCount(1, $suggestions);
        self::assertSame('Nike', $suggestions[0]->brand);
        self::assertSame(['key' => 'k/1', 'alt' => 'Kurtka'], $suggestions[0]->mainImage);
        self::assertSame('Kurtka', $suggestions[0]->name);
    }

    public function testSimilarProductsShareTheMainCategoryAndAPriceBandAndArePurchasable(): void
    {
        $this->index(
            self::product('Wzorzec', category: self::JACKETS, price: 10000, id: self::id(1)),
            self::product('W paśmie', category: self::JACKETS, price: 15000, id: self::id(2)),
            self::product('Dolna granica', category: self::JACKETS, price: 5000, id: self::id(3)),
            self::product('Górna granica', category: self::JACKETS, price: 20000, id: self::id(4)),
            self::product('Za tani', category: self::JACKETS, price: 4999, id: self::id(5)),
            self::product('Za drogi', category: self::JACKETS, price: 20001, id: self::id(6)),
            self::product('Inna kategoria', category: self::BOOTS, price: 10000, id: self::id(7)),
            self::product('Niedostępny', category: self::JACKETS, price: 10000, id: self::id(8), purchasable: false),
            self::product('Szkic', category: self::JACKETS, price: 10000, id: self::id(9), status: ProductStatus::Draft),
        );

        $similar = $this->similarNames(self::id(1));

        // Not itself, not a draft, not a product that cannot be bought; the band is 50 to 200% of its "from" price.
        self::assertEqualsCanonicalizing(['W paśmie', 'Dolna granica', 'Górna granica'], $similar);
    }

    public function testTheSameBrandComesFirstThenMoreSharedParameters(): void
    {
        $this->index(
            self::product('Wzorzec', brand: 'Nike', parameters: ['Materiał' => 'skóra', 'Kraj' => 'Polska'], id: self::id(1)),
            self::product('Inna marka, dwa wspólne', brand: 'Puma', parameters: ['Materiał' => 'skóra', 'Kraj' => 'Polska'], id: self::id(2)),
            self::product('Ta sama marka, bez wspólnych', brand: 'Nike', parameters: ['Materiał' => 'len'], id: self::id(3)),
            self::product('Inna marka, jeden wspólny', brand: 'Puma', parameters: ['Materiał' => 'skóra'], id: self::id(4)),
            self::product('Inna marka, żaden', brand: 'Puma', parameters: ['Materiał' => 'len'], id: self::id(5)),
        );

        self::assertSame(
            ['Ta sama marka, bez wspólnych', 'Inna marka, dwa wspólne', 'Inna marka, jeden wspólny', 'Inna marka, żaden'],
            $this->similarNames(self::id(1)),
        );
    }

    public function testAnUnknownUnpublishedOrUnpricedProductHasNoSimilarProducts(): void
    {
        $this->index(
            self::product('Szkic', status: ProductStatus::Draft, id: self::id(1)),
            self::product('Bez ceny', price: null, id: self::id(2)),
            self::product('Inny', id: self::id(3)),
        );

        self::assertSame([], $this->similarNames(self::id(1)));
        self::assertSame([], $this->similarNames(self::id(2)));
        self::assertSame([], $this->similarNames(self::id(99)));
    }

    public function testTheLimitCutsTheSimilarProducts(): void
    {
        $documents = [self::product('Wzorzec', id: self::id(1))];
        foreach (range(2, 12) as $n) {
            $documents[] = self::product('Podobny '.$n, id: self::id($n));
        }
        $this->index(...$documents);

        self::assertCount(8, $this->search()->similar(self::id(1), 8));
    }

    /**
     * @return list<string>
     */
    private function suggested(string $phrase): array
    {
        $names = array_map(static fn (ProductSuggestion $s): string => $s->name, $this->search()->suggest($phrase, 8));
        sort($names);

        return $names;
    }

    /**
     * @return list<string> in the order of the ranking
     */
    private function similarNames(string $id): array
    {
        return array_map(static fn (ProductDocument $d): string => $d->name, $this->search()->similar($id, 8));
    }

    private function search(): ElasticsearchProductSearch
    {
        return new ElasticsearchProductSearch(self::clientFactory()->create(5.0), $this->alias());
    }

    private function index(ProductDocument ...$documents): void
    {
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(5.0), $this->alias());
        foreach ($documents as $document) {
            $indexer->index($document);
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
    }

    private static function id(int $n): string
    {
        return \sprintf('0198a1f0-0000-7000-8000-%012d', $n);
    }

    /**
     * @param array<string, string>                $parameters
     * @param array{key: string, alt: string}|null $image
     */
    private static function product(
        string $name,
        ?string $brand = null,
        array $parameters = [],
        string $category = self::JACKETS,
        ?int $price = 10000,
        bool $purchasable = true,
        ProductStatus $status = ProductStatus::Published,
        ?string $id = null,
        ?array $image = null,
    ): ProductDocument {
        return ProductDocumentFactory::createOne([
            ...(null === $id ? [] : ['id' => $id]),
            'name' => $name,
            'brand' => $brand,
            'mainCategoryId' => $category,
            'mainCategoryPath' => $category,
            'categoryIds' => [$category],
            'categoryAncestorIds' => [$category],
            'mainImage' => $image,
            'filterableParameters' => array_map(
                static fn (string $parameter, string $value): array => ['name' => $parameter, 'value' => $value],
                array_keys($parameters),
                array_values($parameters),
            ),
            'variants' => null === $price ? [new VariantDocument(null, false, [])] : [new VariantDocument($price, $purchasable, [])],
            'fromGross' => null !== $price && $purchasable ? $price : null,
            'status' => $status,
        ]);
    }
}

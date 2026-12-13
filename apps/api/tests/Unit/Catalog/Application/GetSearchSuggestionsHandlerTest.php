<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Image\ImageFormat;
use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Query\GetSearchSuggestions;
use App\Catalog\Application\Query\GetSearchSuggestionsHandler;
use App\Catalog\Application\Query\SearchSuggestions;
use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Category\CategoryId;
use App\Catalog\Domain\Category\CategoryName;
use App\Catalog\Domain\Category\CategorySlug;
use App\Catalog\Domain\Product\ProductStatus;
use App\Tests\Support\InMemory\InMemoryCategoryRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * The products of the suggestions come from the search port; the categories are matched here, on the tree.
 */
final class GetSearchSuggestionsHandlerTest extends TestCase
{
    private InMemoryCategoryRepository $categories;
    private int $next = 0;

    protected function setUp(): void
    {
        $this->categories = new InMemoryCategoryRepository();
    }

    public function testTheProductsComeFromTheIndexWithTheirBrandAndAddress(): void
    {
        $search = new FakeProductSearch(array_map(self::document(...), ['Buty', 'Czapka']));

        $suggestions = $this->handle($search, 'bu');

        self::assertSame('bu', $search->lastPhrase);
        self::assertSame(['Buty', 'Czapka'], array_map(static fn ($p): string => $p->name, $suggestions->products));
        self::assertSame('buty', $suggestions->products[0]->slug);
        self::assertSame('Nike', $suggestions->products[0]->brand);
        self::assertSame(crc32('id-Buty'), $suggestions->products[0]->publicId);
    }

    public function testAtMostEightProductsAreAsked(): void
    {
        $search = new FakeProductSearch(array_map(self::document(...), range('a', 'l')));

        $suggestions = $this->handle($search, 'ab');

        self::assertCount(8, $suggestions->products);
    }

    /**
     * @return iterable<string, array{string, list<string>}> phrase, names of the matching categories
     */
    public static function phrases(): iterable
    {
        yield 'a prefix of a word' => ['bieg', ['Buty do biegania']];
        yield 'every word begins some word, in any order' => ['bieg buty', ['Buty do biegania']];
        yield 'the last word may be a whole word' => ['buty do', ['Buty do biegania']];
        yield 'a word that does not begin any word' => ['buty ieg', []];
        yield 'a word from the middle of a word' => ['egania', []];
        yield 'Polish letters are folded in the phrase' => ['lodz', ['Łódzkie płaszcze']];
        yield 'Polish letters are folded in the name, upper case too' => ['PŁASZ', ['Łódzkie płaszcze']];
        yield 'a phrase of marks only matches nothing' => ['--', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('phrases')]
    public function testCategoriesMatchByWordPrefixesAfterAsciiFolding(string $phrase, array $expected): void
    {
        $this->category('Buty do biegania');
        $this->category('Łódzkie płaszcze');

        $suggestions = $this->handle(new FakeProductSearch(), $phrase);

        self::assertSame($expected, array_map(static fn ($c): string => $c->name, $suggestions->categories));
    }

    public function testCategoriesComeInTreeOrderWithTheirPathAndAtMostFive(): void
    {
        $jackets = $this->category('Kurtki');
        $this->child($jackets, 'Kurtki zimowe');
        $this->child($jackets, 'Kurtki letnie');
        foreach (['Kurtki skórzane', 'Kurtki dziecięce', 'Kurtki puchowe', 'Kurtki sportowe'] as $name) {
            $this->category($name);
        }
        $this->category('Buty');

        $suggestions = $this->handle(new FakeProductSearch(), 'kurt');

        // Roots by name, a category before its children (by name), the sixth match is cut.
        self::assertSame(
            ['Kurtki', 'Kurtki letnie', 'Kurtki zimowe', 'Kurtki dziecięce', 'Kurtki puchowe'],
            array_map(static fn ($c): string => $c->name, $suggestions->categories),
        );
        self::assertSame('kurtki/kurtki-letnie', $suggestions->categories[1]->path);
    }

    private function handle(FakeProductSearch $search, string $phrase): SearchSuggestions
    {
        return (new GetSearchSuggestionsHandler($search, new class implements ImageUrlGenerator {
            public function url(string $imageKey, ImageSize $size, int $width, ImageFormat $format): string
            {
                return 'https://img.test/'.$imageKey;
            }
        }, $this->categories))(new GetSearchSuggestions($phrase));
    }

    private function category(string $name): Category
    {
        $category = Category::createRoot(self::id(++$this->next), CategoryName::of($name), new CategorySlug(self::slug($name)));
        $this->categories->save($category);

        return $category;
    }

    private function child(Category $parent, string $name): void
    {
        $this->categories->save(Category::createChild(self::id(++$this->next), CategoryName::of($name), new CategorySlug(self::slug($name)), $parent));
    }

    private static function id(int $n): CategoryId
    {
        return CategoryId::fromString(\sprintf('00000000-0000-4000-8000-%012d', $n));
    }

    private static function slug(string $name): string
    {
        return (new AsciiSlugger('pl'))->slug($name)->lower()->toString();
    }

    private static function document(string $name): ProductDocument
    {
        $category = '00000000-0000-4000-8000-0000000000a1';

        return new ProductDocument('id-'.$name, 1, $name, crc32('id-'.$name), 'Short', $category, $category, [$category], [$category], null, [], [], null, ProductStatus::Published, brand: 'Nike');
    }
}

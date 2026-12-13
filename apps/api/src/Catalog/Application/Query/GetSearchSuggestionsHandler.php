<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Address\ProductSlug;
use App\Catalog\Application\Image\ListingImage;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\ProductSuggestion;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Category\CategoryRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * The products come from the search index (Z8); the categories from the category tree of the database, without an
 * index (D5): a category matches when every word of the phrase begins a word of its name, both folded the way of the
 * slugs (lower case, Polish letters as ASCII).
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetSearchSuggestionsHandler
{
    private AsciiSlugger $slugger;

    public function __construct(
        private ProductSearch $search,
        private ImageUrlGenerator $imageUrls,
        private CategoryRepository $categories,
    ) {
        $this->slugger = new AsciiSlugger('pl');
    }

    /**
     * @throws SearchUnavailable
     * @throws SearchIndexError
     */
    public function __invoke(GetSearchSuggestions $query): SearchSuggestions
    {
        $products = array_map($this->product(...), $this->search->suggest($query->phrase, GetSearchSuggestions::MAX_PRODUCTS));

        $words = $this->words($query->phrase);
        $categories = [];
        if ([] !== $words) {
            $this->match(CategoryTreeBuilder::build($this->categories->all()), $words, $categories);
        }

        return new SearchSuggestions($products, $categories);
    }

    /**
     * Adds the matching categories in tree order, depth first, up to the limit.
     *
     * @param list<CategoryNode>      $nodes
     * @param list<string>            $words
     * @param list<SuggestedCategory> $found
     */
    private function match(array $nodes, array $words, array &$found): void
    {
        foreach ($nodes as $node) {
            if (\count($found) >= GetSearchSuggestions::MAX_CATEGORIES) {
                return;
            }
            if ($this->matches($this->words($node->name), $words)) {
                $found[] = new SuggestedCategory($node->id, $node->name, $node->slug, $node->path);
            }
            $this->match($node->children, $words, $found);
        }
    }

    /**
     * @param list<string> $nameWords
     * @param list<string> $words
     */
    private function matches(array $nameWords, array $words): bool
    {
        foreach ($words as $word) {
            $begins = false;
            foreach ($nameWords as $nameWord) {
                if (str_starts_with($nameWord, $word)) {
                    $begins = true;
                    break;
                }
            }
            if (!$begins) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function words(string $text): array
    {
        $slug = $this->slugger->slug($text)->lower()->toString();

        return '' === $slug ? [] : explode('-', $slug);
    }

    private function product(ProductSuggestion $suggestion): SuggestedProduct
    {
        return new SuggestedProduct(
            $suggestion->id,
            $suggestion->publicId,
            $suggestion->name,
            ProductSlug::of($suggestion->name),
            $suggestion->brand,
            null === $suggestion->mainImage ? null : ListingImage::view($this->imageUrls, $suggestion->mainImage['key'], $suggestion->mainImage['alt']),
        );
    }
}

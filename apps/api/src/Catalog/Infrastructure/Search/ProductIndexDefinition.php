<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductRatingFacts;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\VariantDocument;
use App\Catalog\Domain\Product\ProductStatus;

/**
 * Settings and mapping of a physical product index. The hash of the definition (mapping, analysis and the sorting of
 * the index, without replicas and the refresh interval) is stored in the index's _meta.definition_hash and the version
 * of its documents in _meta.document_version, so an index built from another definition or by code that writes other
 * documents is detected at setup, before a write of a rebuild and before switching the alias ({@see isCurrent()}). The sorting is a static
 * setting of an index, so changing it takes a rebuild; the refresh interval is dynamic, setup applies it to the index
 * that exists.
 */
final readonly class ProductIndexDefinition
{
    /**
     * The primary shards of every index, set here and nowhere else: four search one index in parallel on the node of
     * eight CPUs of the demo server, and the queries keep the facets exact (terms with a shard size) and the ranking of
     * one index (global term statistics) on them (docs/features/search/spec.md, M3).
     */
    public const int SHARDS = 4;

    /**
     * The version of the format of the documents that {@see source()} and ProductDocumentBuilder write (not the `version`
     * of a document, the time of its read). Raised with every change of a document that the mapping does not show (a
     * field, a token, a derived value), so that a rebuild never activates an index written partly by another version of
     * the code (docs/features/async-indexing/spec.md, "Wersja formatu dokumentu"); ProductDocumentVersionTest pins the
     * _source of each version. It is not part of the hash: an index without _meta.document_version was created before
     * the field existed and holds the documents of version 1, so it is current only for code of version 1.
     * Version 2: the fields of the admin list (name_order, updated_at, has_images, product_version).
     * Version 3: the first publication (published_at).
     * Version 4: the public number of the product (public_id) instead of the stored slug.
     * Version 5: the published ratings of the product (rating).
     * Version 6: the brand and the filterable parameters of the product (brand, attrs; docs/features/es-index/spec.md).
     * Version 7: the prices and the availability of drafts too, the code, the SKUs, the name of the main category and the
     * number of variants (code, skus, main_category_name, variant_count): the panel's product list reads its rows from the
     * hits alone (docs/features/admin-products/spec.md).
     */
    public const int DOCUMENT_VERSION = 7;

    private const string SORT_NORMALIZER = 'sort_normalizer';
    private const string POLISH_TEXT = 'polish_text';
    private const string FOLDED_TEXT = 'folded_text';
    // The analyzers of a phrase: as those of the index, without the Polish stop words ("buty do biegania").
    private const string POLISH_SEARCH = 'polish_search';
    private const string FOLDED_SEARCH = 'folded_search';
    // The substring of a name (docs/features/admin-queries/spec.md, D15): every character is a gram of its own.
    private const string NAME_NGRAM = 'name_ngram';
    // The words of the name and the brand, for the suggestions while typing (docs/features/es-index/spec.md, Z8).
    public const string SUGGEST_FIELD = 'suggest';
    // The words of the fields of the phrase in one field, for the phrase with typos (docs/features/es-index/spec.md, Z5).
    private const string TYPO_FIELD = 'typo';
    // Documents of one category lie next to each other in the segments (spec M3).
    private const string SORT_FIELD = 'sort_path';
    // A whole number with ms or s; \z, not $, which also matches before a final newline.
    private const string REFRESH_INTERVAL_FORMAT = '/\A[1-9][0-9]*(?:ms|s)\z/';

    /**
     * @param int    $replicas        the replicas of every shard
     * @param string $refreshInterval the refresh interval of the index once it is filled, from SEARCH_REFRESH_INTERVAL
     */
    public function __construct(private int $replicas, private string $refreshInterval = '1s')
    {
        if ($replicas < 0) {
            throw new \InvalidArgumentException(\sprintf('The number of replicas of the search index must not be negative, got %d.', $replicas));
        }
        // The container passes the variable as it is, so the format is checked here, when the definition is built.
        if (1 !== preg_match(self::REFRESH_INTERVAL_FORMAT, $refreshInterval)) {
            throw new \InvalidArgumentException(\sprintf('SEARCH_REFRESH_INTERVAL must be a whole number of at least 1 with the unit ms or s (for example 1s or 500ms), got %s.', json_encode($refreshInterval, \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)));
        }
    }

    public function hash(): string
    {
        return self::definitionHash();
    }

    /**
     * Whether the _meta of an index says it was created from this definition for the documents of this version.
     */
    public static function isCurrent(mixed $meta): bool
    {
        return \is_array($meta) && ($meta['definition_hash'] ?? null) === self::definitionHash()
            && self::DOCUMENT_VERSION === self::documentVersionOf($meta);
    }

    /**
     * @return int|null the version of the documents of an index from its _meta: 1 without the field (an index created
     *                  before it existed), null when the field is not a whole number
     */
    public static function documentVersionOf(mixed $meta): ?int
    {
        if (!\is_array($meta)) {
            return null;
        }
        $version = $meta['document_version'] ?? 1;

        return \is_int($version) ? $version : null;
    }

    /**
     * The refresh interval of an index that is filled and in use.
     */
    public function refreshInterval(): string
    {
        return $this->refreshInterval;
    }

    /**
     * The create-index request body, with the definition hash in _meta.
     *
     * @return array{settings: array<string, mixed>, mappings: array<string, mixed>}
     */
    public function body(): array
    {
        return [
            'settings' => [
                'number_of_shards' => self::SHARDS,
                'number_of_replicas' => $this->replicas,
                'refresh_interval' => $this->refreshInterval,
                'analysis' => self::analysis(),
                ...self::sorting(),
            ],
            'mappings' => ['_meta' => ['definition_hash' => $this->hash(), 'document_version' => self::DOCUMENT_VERSION], ...self::mappings()],
        ];
    }

    /**
     * The _source of a document. The fields derived from the variants (the axes of a variant, the tokens, the prices to
     * filter by) and the sort key of the name (name_order), the presence of images (has_images) and the version of the product are written here and
     * never read back by {@see document()}.
     *
     * @return array<string, mixed>
     *
     * @throws SearchIndexError when the product breaks a rule of the facet model ({@see ProductFacetTokens::of()})
     */
    public static function source(ProductDocument $document): array
    {
        // Refuses a product the facet model cannot count correctly, before anything is written.
        $tokens = ProductFacetTokens::of($document);

        return [
            'id' => $document->id,
            ...self::idOrder($document->id),
            'version' => $document->version,
            'name' => $document->name,
            'public_id' => $document->publicId,
            'short_description' => $document->shortDescription,
            'main_category_id' => $document->mainCategoryId,
            self::SORT_FIELD => $document->mainCategoryPath,
            'category_ids' => $document->categoryIds,
            'category_ancestor_ids' => $document->categoryAncestorIds,
            'main_image' => $document->mainImage,
            'category_names' => $document->categoryNames,
            // No brand, no field.
            ...(null === $document->brand ? [] : ['brand' => $document->brand]),
            'attrs' => $tokens->attributes,
            // The fields of the admin list (spec admin-queries, "Lista produktów z indeksu wyszukiwania").
            'name_order' => ProductNameOrder::of($document->name),
            'updated_at' => $document->updatedAt,
            'has_images' => null !== $document->mainImage,
            'product_version' => $document->productVersion,
            'variants' => array_map(static fn (VariantDocument $variant, array $axes): array => [
                // No price: no field, so a price range never matches the variant.
                ...(null === $variant->gross ? [] : ['gross' => $variant->gross]),
                'purchasable' => $variant->purchasable,
                'options' => $variant->options,
                'axes' => $axes,
            ], $document->variants, $tokens->variantAxes),
            'facets' => $tokens->facets,
            'buy_facets' => $tokens->buyFacets,
            'pair_any' => $tokens->pairAny,
            'pair_buy' => $tokens->pairBuy,
            'purchasable' => $tokens->purchasable,
            'buy_prices' => $tokens->buyPrices,
            // No purchasable variant, no field.
            ...(null === $tokens->maxGross ? [] : ['max_gross' => $tokens->maxGross]),
            ...(null === $document->fromGross ? [] : ['from_gross' => $document->fromGross]),
            'status' => $document->status->value,
            // The fields of the panel's product list: its search by the code or a SKU and the columns of a row.
            'code' => $document->code,
            'skus' => $document->skus,
            'main_category_name' => $document->mainCategoryName,
            'variant_count' => \count($document->variants),
            ...(null === $document->publishedAt ? [] : ['published_at' => $document->publishedAt]),
            // No published rating, no field.
            ...(null === $document->rating ? [] : ['rating' => ['average_tenths' => $document->rating->averageTenths, 'count' => $document->rating->count]]),
        ];
    }

    /**
     * @throws SearchIndexError when the _source does not have the shape written by {@see source()}
     */
    public static function document(mixed $source): ProductDocument
    {
        $fromGross = \is_array($source) ? ($source['from_gross'] ?? null) : null;
        $status = \is_array($source) && \is_string($source['status'] ?? null) ? ProductStatus::tryFrom($source['status']) : null;
        if (!\is_array($source) || null === $status
            || !\is_string($source['id'] ?? null) || !\is_int($source['version'] ?? null)
            || !\is_string($source['name'] ?? null) || !\is_int($source['public_id'] ?? null)
            || !\is_string($source['short_description'] ?? null) || !\is_string($source['main_category_id'] ?? null)
            || !\is_string($source[self::SORT_FIELD] ?? null)
            || !self::isStringList($source['category_ids'] ?? null) || !self::isStringList($source['category_ancestor_ids'] ?? null)
            || !self::isStringList($source['category_names'] ?? null) || !\is_array($source['variants'] ?? null)
            || !array_is_list($source['variants']) || !(null === $fromGross || \is_int($fromGross))
        ) {
            throw new SearchIndexError('A search document does not match the index definition.');
        }

        // A document of an index built before the field existed has no update time; nothing of the store reads it.
        $updatedAt = $source['updated_at'] ?? 0;
        $productVersion = $source['product_version'] ?? 0;
        $image = $source['main_image'] ?? null;
        $publishedAt = $source['published_at'] ?? null;
        $rating = $source['rating'] ?? null;
        $brand = $source['brand'] ?? null;
        $mainImage = \is_array($image) && \is_string($image['key'] ?? null) && \is_string($image['alt'] ?? null)
            ? ['key' => $image['key'], 'alt' => $image['alt']]
            : null;

        return new ProductDocument(
            $source['id'],
            $source['version'],
            $source['name'],
            $source['public_id'],
            $source['short_description'],
            $source['main_category_id'],
            $source[self::SORT_FIELD],
            $source['category_ids'],
            $source['category_ancestor_ids'],
            $mainImage,
            $source['category_names'],
            array_map(self::variant(...), $source['variants']),
            $fromGross,
            $status,
            \is_int($updatedAt) ? $updatedAt : 0,
            \is_int($productVersion) ? $productVersion : 0,
            \is_int($publishedAt) ? $publishedAt : null,
            \is_array($rating) && \is_int($rating['average_tenths'] ?? null) && \is_int($rating['count'] ?? null) && $rating['count'] > 0
                ? new ProductRatingFacts($rating['average_tenths'], $rating['count'])
                : null,
            \is_string($brand) ? $brand : null,
        );
    }

    /**
     * @throws SearchIndexError when the variant does not have the shape written by {@see source()}
     */
    private static function variant(mixed $variant): VariantDocument
    {
        $gross = \is_array($variant) ? ($variant['gross'] ?? null) : null;
        if (!\is_array($variant) || !\is_bool($variant['purchasable'] ?? null)
            || !self::isStringList($variant['options'] ?? null)
            || !(null === $gross || \is_int($gross))
        ) {
            throw new SearchIndexError('A search document does not match the index definition.');
        }

        return new VariantDocument($gross, $variant['purchasable'], $variant['options']);
    }

    /**
     * The 16 bytes of the id as two longs whose order is the order of the ids: each half with its sign bit flipped, as
     * Elasticsearch compares longs with a sign. The tie-break of the listing sort compares them instead of the text of
     * the id (spec search, "Zapytanie").
     *
     * @return array{id_hi: int, id_lo: int}
     */
    private static function idOrder(string $id): array
    {
        // Lowercase only: the order of the numbers is the order of the text of the id, which the database keeps lowercase.
        if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id)) {
            throw new SearchIndexError('A search document needs the id of a product as a lowercase UUID.');
        }
        [, $high, $low] = unpack('J2', (string) hex2bin(str_replace('-', '', $id))) ?: throw new SearchIndexError('A search document needs the id of a product as a lowercase UUID.');
        \assert(\is_int($high) && \is_int($low));

        return ['id_hi' => $high ^ \PHP_INT_MIN, 'id_lo' => $low ^ \PHP_INT_MIN];
    }

    /**
     * @phpstan-assert-if-true list<string> $value
     */
    private static function isStringList(mixed $value): bool
    {
        return \is_array($value) && array_is_list($value) && array_all($value, static fn (mixed $item): bool => \is_string($item));
    }

    private static function definitionHash(): string
    {
        return hash('sha256', json_encode([self::analysis(), self::mappings(), self::sorting()], \JSON_THROW_ON_ERROR));
    }

    /**
     * The sorting of the index: a static setting, so part of the definition hash.
     *
     * @return array{'sort.field': string, 'sort.order': string}
     */
    private static function sorting(): array
    {
        return ['sort.field' => self::SORT_FIELD, 'sort.order' => 'asc'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function analysis(): array
    {
        return [
            'analyzer' => [
                // The grams of a name, in lower case like lower() of PostgreSQL: `match_phrase` on them is name ILIKE '%phrase%'.
                self::NAME_NGRAM => ['type' => 'custom', 'tokenizer' => self::NAME_NGRAM, 'filter' => ['lowercase']],
                // Polish inflection: "kurtki" and "kurtka" give the same token (polish_stem of analysis-stempel).
                self::POLISH_TEXT => ['type' => 'custom', 'tokenizer' => 'standard', 'filter' => ['lowercase', 'polish_stem', 'asciifolding']],
                // Without the stemmer: a phrase typed without Polish characters ("spiwor"), and forms the stemmer
                // does not reduce.
                self::FOLDED_TEXT => ['type' => 'custom', 'tokenizer' => 'standard', 'filter' => ['lowercase', 'asciifolding']],
                // The stop words are dropped before the stemmer and the folding, which could turn one into a word not on the list.
                self::POLISH_SEARCH => ['type' => 'custom', 'tokenizer' => 'standard', 'filter' => ['lowercase', 'polish_stop', 'polish_stem', 'asciifolding']],
                self::FOLDED_SEARCH => ['type' => 'custom', 'tokenizer' => 'standard', 'filter' => ['lowercase', 'polish_stop', 'asciifolding']],
            ],
            'tokenizer' => [
                // Every character of the name is a gram of 2 and of 3 characters (token_chars [] keeps letters, digits,
                // spaces and punctuation alike), so a phrase of two characters or more is found as a substring.
                self::NAME_NGRAM => ['type' => 'ngram', 'min_gram' => 2, 'max_gram' => 3, 'token_chars' => []],
            ],
            'normalizer' => [
                // "Żel", "buty", "Ajax" sort as "Ajax", "buty", "Żel".
                self::SORT_NORMALIZER => ['type' => 'custom', 'filter' => ['lowercase', 'asciifolding']],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function mappings(): array
    {
        $keyword = ['type' => 'keyword'];
        $folded = ['folded' => ['type' => 'text', 'analyzer' => self::FOLDED_TEXT, 'search_analyzer' => self::FOLDED_SEARCH]];
        $polish = ['type' => 'text', 'analyzer' => self::POLISH_TEXT, 'search_analyzer' => self::POLISH_SEARCH];

        return [
            'dynamic' => 'strict',
            // Never read back from the _source ({@see document()}), which every hit of the store carries: the sort keys
            // (read from the doc values), the tokens and the prices to filter by. A smaller _source is a smaller index
            // (ES-INDEX, variant S2); the index is only ever rebuilt from the database.
            '_source' => ['excludes' => ['name_order', 'id_hi', 'id_lo', 'facets', 'buy_facets', 'pair_any', 'pair_buy', 'attrs', 'buy_prices', 'skus']],
            'properties' => [
                'id' => $keyword,
                // The id as two numbers in its order ({@see idOrder()}): the tie-break of the listing sort, never searched.
                'id_hi' => ['type' => 'long', 'index' => false],
                'id_lo' => ['type' => 'long', 'index' => false],
                'version' => ['type' => 'long'],
                'name' => [
                    ...$polish,
                    'copy_to' => [self::SUGGEST_FIELD, self::TYPO_FIELD],
                    'fields' => [
                        'sort' => ['type' => 'keyword', 'normalizer' => self::SORT_NORMALIZER],
                        // Positions are needed by the phrase, the lengths of the names are not.
                        'ng' => ['type' => 'text', 'analyzer' => self::NAME_NGRAM, 'norms' => false],
                        ...$folded,
                    ],
                ],
                // The hex of the ICU sort key of the name and of its bytes (see ProductNameOrder): the sort `name` of the admin
                // list, read from the doc values, never searched. Indexed all the same, so that the sort skips the documents
                // that cannot enter the page (ES-INDEX, variant N2).
                'name_order' => $keyword,
                // catalog_product.updated_at in microseconds: the sort `updatedAt` of the admin list.
                'updated_at' => ['type' => 'long'],
                // The product has at least one image: the filter "without images" of the admin list.
                'has_images' => ['type' => 'boolean'],
                // catalog_product.version: read back only from the doc values (docvalue_fields), to tell whether the
                // document holds a given write of the product (spec admin-queries, D12); never searched.
                'product_version' => ['type' => 'long', 'index' => false],
                // catalog_product.public_id: the address of the store page, read from the _source, never searched.
                'public_id' => ['type' => 'long', 'index' => false],
                'short_description' => [...$polish, 'copy_to' => [self::TYPO_FIELD], 'fields' => $folded],
                'main_category_id' => $keyword,
                // The ids of the main category's path from the root joined with "/": the sort key of the index, never
                // searched.
                self::SORT_FIELD => ['type' => 'keyword', 'index' => false],
                // All categories of the product, the main one first.
                'category_ids' => $keyword,
                // The product's categories and all their ancestors; the category filter matches here.
                'category_ancestor_ids' => $keyword,
                // Stored for display only: {key, alt}.
                'main_image' => ['type' => 'object', 'enabled' => false],
                // The names of the product's categories and all their ancestors.
                'category_names' => [...$polish, 'copy_to' => [self::TYPO_FIELD], 'fields' => $folded],
                // The brand exactly as in Catalog (case kept): the filter and the facet of the brand; `folded` for the
                // phrase, as the brand need not be a part of the name. Absent without a brand.
                'brand' => [...$keyword, 'copy_to' => [self::SUGGEST_FIELD, self::TYPO_FIELD], 'fields' => $folded],
                // "<name>" U+001F "<value>" of the filterable parameters of the product (see ProductFacetTokens): the
                // filter and the facets of the parameters.
                'attrs' => $keyword,
                // The words of the name and the brand (copy_to, so never in the _source), the last word of a phrase
                // matched as a prefix of a word by its own prefix field.
                self::SUGGEST_FIELD => ['type' => 'text', 'analyzer' => self::FOLDED_TEXT, 'index_prefixes' => ['min_chars' => 2, 'max_chars' => 5]],
                // The words of the name, the category names, the short description and the brand in one field (copy_to,
                // so never in the _source): the phrase with typos matches its words across these fields (ES-INDEX,
                // variant L2).
                self::TYPO_FIELD => ['type' => 'text', 'analyzer' => self::FOLDED_TEXT, 'search_analyzer' => self::FOLDED_SEARCH],
                // Nested, so conditions on axes, price and availability hold for one and the same variant.
                'variants' => [
                    'type' => 'nested',
                    'properties' => [
                        // Absent without a price.
                        'gross' => ['type' => 'long'],
                        'purchasable' => ['type' => 'boolean'],
                        // "<axis>" U+001F "<value>", as in Catalog (case kept); the variant conditions match here.
                        'options' => $keyword,
                        // The axes of the variant, for the facet of an axis with several values of one axis: read only by a
                        // terms aggregation on its doc values, never searched.
                        'axes' => ['type' => 'keyword', 'index' => false],
                    ],
                ],
                // The code of the product exactly as stored, or that of its id (CSV-TRANSFER, K3): the search of the panel's
                // product list by the code (a term after the rule of the code), shown in its rows; never sorted.
                'code' => ['type' => 'keyword', 'doc_values' => false],
                // The SKUs of the variants exactly as stored: the search of the panel's list by a SKU (a term after the rule of
                // the SKU). Flat, not in `variants`: no condition needs the SKU and another field of one variant; not in the _source.
                'skus' => ['type' => 'keyword', 'doc_values' => false],
                // Shown by the rows of the panel's product list only, from the _source.
                'main_category_name' => ['type' => 'keyword', 'index' => false, 'doc_values' => false],
                'variant_count' => ['type' => 'integer', 'index' => false, 'doc_values' => false],
                // The tokens of the product for conditions and facets in one pass (see ProductFacetTokens): `facets` of
                // all variants, `buy_facets` of the purchasable ones; `pair_*` pair the options of one variant.
                'facets' => $keyword,
                'buy_facets' => $keyword,
                'pair_any' => $keyword,
                'pair_buy' => $keyword,
                // Some variant can be bought.
                'purchasable' => ['type' => 'boolean'],
                // The distinct prices of the purchasable variants; only a range filter reads them.
                'buy_prices' => ['type' => 'long', 'doc_values' => false],
                // The highest price of the purchasable variants; absent without one.
                'max_gross' => ['type' => 'long'],
                // The lowest price of the purchasable variants; absent without one.
                'from_gross' => ['type' => 'long'],
                // `published` or `draft`: every query of the store matches `published` only, a draft stays as a
                // tombstone with its version.
                'status' => $keyword,
                // catalog_product.first_published_at in microseconds: the sort "newest"; absent for a product never published.
                'published_at' => ['type' => 'long'],
                // The published ratings, average in tenths and count, only shown on the tile; absent without one.
                'rating' => ['type' => 'object', 'enabled' => false],
            ],
        ];
    }
}

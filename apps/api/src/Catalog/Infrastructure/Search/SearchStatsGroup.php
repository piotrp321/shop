<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

/**
 * The statistics groups of the searches of the API (the `stats` of a search body): Elasticsearch counts the queries and
 * their time per group, read by `GET <index>/_stats/search?groups=*` (the unit cost of the performance program,
 * docs/features/search/spec.md, "Grupy statystyk"). A small fixed set, one per kind of search, never a value of the data:
 * every name is a key of the statistics of the index for as long as it lives.
 */
enum SearchStatsGroup: string
{
    /** The page of a store listing (the products of the page; the retry with typos too). */
    case StorePage = 'store-page';
    /** The search that counts the matches of a page of a listing (the total, or whether a phrase matches exactly). */
    case StoreCount = 'store-count';
    /** The facets of a store listing (every search of its `_msearch`). */
    case StoreFacets = 'store-facets';
    /** The suggestions while typing. */
    case StoreSuggestions = 'store-suggestions';
    /** The similar products of a product page (the product itself and its similar ones). */
    case StoreSimilar = 'store-similar';
    /** The product list of the panel: its page and its count. */
    case PanelProducts = 'panel-products';
    /** The pages of the point in time of an export of the product list. */
    case PanelExport = 'panel-export';
    /** The version of a product in the index (the panel waiting for its change to be indexed). */
    case IndexStatus = 'index-status';
    /** The products of a category subtree (the reindex after a change of the category). */
    case Subtree = 'subtree';

    /**
     * The search body with this group.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function on(array $body): array
    {
        return $body + ['stats' => [$this->value]];
    }
}

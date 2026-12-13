<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\SearchFacets;
use App\Catalog\Application\Search\SearchResult;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Shared\Infrastructure\Concurrency\ExecutionSlots;
use App\Shared\Infrastructure\Concurrency\NoFreeSlot;
use Psr\Log\LoggerInterface;

/**
 * The searches of the store (listings, facets, suggestions, similar products) in one of the search places of the pod
 * (docs/features/overload-protection/spec.md, R1, R2, R5): without a free place the index is not asked and the search is
 * {@see SearchUnavailable} at once, never queued (D18), so a hanging or slow index holds at most those threads of PHP.
 *
 * Every transient failure of the listing search, the refusal included, is logged once as the event `search_unavailable`
 * with its cause; the API answers it with a 503 that is not reported to Sentry.
 */
final readonly class SlottedProductSearch implements ProductSearch
{
    private const int MAX_REASON_LENGTH = 300;

    public function __construct(
        private ProductSearch $inner,
        private ExecutionSlots $slots,
        private LoggerInterface $logger,
    ) {
    }

    public function search(ProductSearchCriteria $criteria): SearchResult
    {
        return $this->inSlot(fn (): SearchResult => $this->inner->search($criteria));
    }

    public function facets(ProductSearchCriteria $criteria): SearchFacets
    {
        return $this->inSlot(fn (): SearchFacets => $this->inner->facets($criteria));
    }

    public function suggest(string $phrase, int $limit): array
    {
        return $this->inSlot(fn (): array => $this->inner->suggest($phrase, $limit));
    }

    public function similar(string $productId, int $limit): array
    {
        return $this->inSlot(fn (): array => $this->inner->similar($productId, $limit));
    }

    /**
     * @template T
     *
     * @param \Closure(): T $search
     *
     * @return T
     */
    private function inSlot(\Closure $search): mixed
    {
        try {
            return $this->slots->run($search);
        } catch (NoFreeSlot $refusal) {
            throw $this->logged(new SearchUnavailable('No search place of this pod is free.', 0, $refusal));
        } catch (SearchUnavailable $failure) {
            throw $this->logged($failure);
        }
    }

    private function logged(SearchUnavailable $failure): SearchUnavailable
    {
        $this->logger->warning('search_unavailable', [
            'event' => 'search_unavailable',
            'surface' => 'listing',
            'cause' => SearchFailureCause::of($failure),
            'reason' => mb_substr($failure->getMessage(), 0, self::MAX_REASON_LENGTH),
        ]);

        return $failure;
    }
}

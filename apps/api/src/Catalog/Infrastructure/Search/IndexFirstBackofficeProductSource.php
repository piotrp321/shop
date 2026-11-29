<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

use App\Catalog\Application\Port\BackofficeProductSource;
use App\Catalog\Application\Query\FallbackUsed;
use App\Catalog\Application\Query\ProductCursor;
use App\Catalog\Application\Query\ProductSort;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchIndexOutdated;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Domain\Category\CategoryPath;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresFallbackSlots;
use App\Shared\Domain\BoundedCount;
use Psr\Log\LoggerInterface;

/**
 * The port of the product list of the panel (Products, Prices, Stock and the choice of variants of a promotion share it):
 * the search index answers while it can, the database when it cannot (docs/features/admin-queries/spec.md, D14). It cannot
 * when it is unreachable, does not answer within the limit of the client, refuses the query, or its alias points to an index
 * of an older definition, which would answer with silently wrong results. The database is then read by the existing source
 * (the same cursor and semantics), through at most two places at once for the whole API ({@see PostgresFallbackSlots}):
 * without a free place the list is refused (503 with Retry-After), and a query that the time limit of the request cancels
 * ends in 503 the same way; neither is hidden as an answer.
 *
 * The use of the fallback is marked ({@see FallbackUsed}) for the response (`degraded`) and logged as the event
 * `search_unavailable` with its cause; once the index has failed in a request the count of that request goes to the
 * database at once, so the failing index is not asked, and waited for, twice. The rows of a page (`summaries`) are always
 * those of the database.
 */
final class IndexFirstBackofficeProductSource implements BackofficeProductSource
{
    private const int MAX_REASON_LENGTH = 300;

    public function __construct(
        private readonly ElasticsearchBackofficeProductSource $index,
        private readonly BackofficeProductSource $database,
        private readonly PostgresFallbackSlots $slots,
        private readonly FallbackUsed $used,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function page(?string $term, ?CategoryPath $category, ?ProductStatus $status, ?ProductCursor $after, ProductSort $sort, int $limit, bool $withoutImages = false): array
    {
        if (!$this->used->isMarked()) {
            try {
                return $this->index->page($term, $category, $status, $after, $sort, $limit, $withoutImages);
            } catch (SearchUnavailable|SearchIndexError|SearchIndexOutdated $failure) {
                $this->fallBack($failure);
            }
        }

        return $this->slots->run(fn (): array => $this->database->page($term, $category, $status, $after, $sort, $limit, $withoutImages));
    }

    public function count(?string $term, ?CategoryPath $category, ?ProductStatus $status, bool $withoutImages = false, int $limit = 10_000): BoundedCount
    {
        if (!$this->used->isMarked()) {
            try {
                return $this->index->count($term, $category, $status, $withoutImages, $limit);
            } catch (SearchUnavailable|SearchIndexError|SearchIndexOutdated $failure) {
                $this->fallBack($failure);
            }
        }

        return $this->slots->run(fn (): BoundedCount => $this->database->count($term, $category, $status, $withoutImages, $limit));
    }

    public function summaries(array $ids): array
    {
        return $this->database->summaries($ids);
    }

    private function fallBack(\Throwable $failure): void
    {
        $this->used->mark();
        $this->logger->warning('search_unavailable', [
            'event' => 'search_unavailable',
            'surface' => 'admin_products',
            'cause' => self::causeOf($failure),
            'reason' => mb_substr($failure->getMessage(), 0, self::MAX_REASON_LENGTH),
        ]);
    }

    /**
     * @return 'timeout'|'rejected'|'unavailable'|'connection'|'outdated_index'|'error'
     */
    private static function causeOf(\Throwable $failure): string
    {
        if ($failure instanceof SearchIndexOutdated) {
            return 'outdated_index';
        }
        if ($failure instanceof SearchIndexError) {
            return 'error';
        }

        $message = $failure->getMessage();

        return match (true) {
            str_contains($message, 'rejected_execution') || str_contains($message, ': 429 ') => 'rejected',
            1 === preg_match('/: 50[234] /', $message) => 'unavailable',
            1 === preg_match('/time(d)?[ -]?out/i', $message) => 'timeout',
            default => 'connection',
        };
    }
}

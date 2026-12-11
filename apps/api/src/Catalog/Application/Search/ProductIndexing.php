<?php

declare(strict_types=1);

namespace App\Catalog\Application\Search;

use App\Catalog\Application\Port\Clock;
use App\Catalog\Application\Port\ProductIndexer;
use App\Catalog\Application\Port\ProductOfferFacts;
use App\Catalog\Application\Port\ProductRatingSource;
use App\Catalog\Application\Port\ProductSearchSource;

/**
 * Writes the current state of one product to the search index: Catalog's data and the facts of its offer. Only
 * reads the database, so a transaction changes nothing in it: it usually runs outside command.bus, and the batch of
 * the category reindex chain runs it inside the transaction of that bus. Under READ COMMITTED (the default) every read
 * takes a fresh snapshot, so the argument below holds in both.
 *
 * The version of the document is the time, in microseconds, taken before the reads. Of two concurrent handlings
 * the one with the later timestamp wins, and the index rejects the write of the other (Stale). The one with the
 * earlier timestamp may read later and still be rejected, but a read started after a timestamp sees at least the
 * data committed before it, so the final state is current. Clocks of several hosts that drift apart may let an
 * older read through; the next change of the product or a rebuild repairs it.
 */
final readonly class ProductIndexing
{
    public function __construct(
        private ProductSearchSource $source,
        private ProductOfferFacts $offers,
        private ProductIndexer $indexer,
        private ProductDocumentBuilder $documents,
        private Clock $clock,
        private ProductRatingSource $ratings,
    ) {
    }

    /**
     * @param string $productId a UUID, case-insensitive
     *
     * @throws \InvalidArgumentException when $productId is not a UUID
     * @throws OfferFactsUnavailable     the offers could not be read; nothing was written
     * @throws SearchUnavailable         a transient failure of the index
     * @throws SearchIndexError          a permanent failure of the index
     */
    public function reindex(string $productId): ReindexOutcome
    {
        $version = self::version($this->clock->now());
        $snapshot = $this->source->find($productId);
        if (null === $snapshot) {
            return ReindexOutcome::ProductNotFound;
        }
        $facts = $this->offers->of([$snapshot->id])[$snapshot->id] ?? null;
        $rating = $this->ratings->of([$snapshot->id])[$snapshot->id] ?? null;

        return match ($this->indexer->index($this->documents->build($snapshot, $facts, $version, $rating))) {
            IndexOutcome::Indexed => ReindexOutcome::Indexed,
            IndexOutcome::Stale => ReindexOutcome::Stale,
        };
    }

    /**
     * reindex() for many products with one read of the products, one of their offers and one write to the index (the
     * batch of the category reindex), all with one version taken before the reads. A product the database no longer
     * has is passed over.
     *
     * @param list<string> $productIds UUIDs, case-insensitive
     *
     * @throws OfferFactsUnavailable the offers could not be read; nothing was written
     * @throws SearchUnavailable     a transient failure of the index for any product
     * @throws SearchIndexError      a permanent failure of the index for any product
     */
    public function reindexMany(array $productIds): void
    {
        $version = self::version($this->clock->now());
        $snapshots = $this->source->findMany($productIds);
        if ([] === $snapshots) {
            return;
        }
        $ids = array_map(static fn (ProductSearchSnapshot $snapshot): string => $snapshot->id, $snapshots);
        $facts = $this->offers->of($ids);
        $ratings = $this->ratings->of($ids);
        $this->indexer->indexMany(array_map(
            fn (ProductSearchSnapshot $snapshot): ProductDocument => $this->documents->build($snapshot, $facts[$snapshot->id] ?? null, $version, $ratings[$snapshot->id] ?? null),
            $snapshots,
        ));
    }

    /**
     * reindexMany() that tells which products failed permanently instead of failing all of them: a permanent failure of
     * the batch (one document refused by the index fails the whole call) is followed by reindex() product by product,
     * so only the products that fail on their own are returned. A rewrite of a product already written by the batch is
     * harmless: it carries a newer version of the same data.
     *
     * @param list<string> $productIds UUIDs, case-insensitive
     *
     * @return array<string, SearchIndexError> the permanent failure of every product that failed, by its id as given
     *
     * @throws OfferFactsUnavailable the offers could not be read
     * @throws SearchUnavailable     a transient failure of the index; the products may be written in part
     */
    public function reindexEach(array $productIds): array
    {
        try {
            $this->reindexMany($productIds);

            return [];
        } catch (SearchIndexError) {
        }

        $failures = [];
        foreach ($productIds as $productId) {
            try {
                $this->reindex($productId);
            } catch (SearchIndexError $e) {
                $failures[$productId] = $e;
            }
        }

        return $failures;
    }

    /**
     * Microseconds since the epoch: the version of the documents written from reads started at $time.
     */
    public static function version(\DateTimeImmutable $time): int
    {
        return (int) $time->format('Uu');
    }
}

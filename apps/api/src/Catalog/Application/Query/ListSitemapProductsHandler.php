<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\Clock;
use App\Catalog\Application\Port\SitemapCutRequests;
use App\Catalog\Application\Port\SitemapCuts;
use App\Catalog\Application\Port\SitemapProductSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListSitemapProductsHandler
{
    public function __construct(
        private SitemapProductSource $source,
        private SitemapCuts $cuts,
        private SitemapCutRequests $requests,
        private Clock $clock,
        private int $chunkSize,
    ) {
    }

    /**
     * A chunk of the published version that has outgrown the row limit since the cut (G3, docs/features/admin-queries/
     * spec.md) is answered with the products within the limit and asks the worker for a new cut; until the new version is
     * published the endpoints read the old one. Only such a chunk does: the key comes from the caller, so a key made by hand
     * or issued by an older cut must not be able to ask for a cut.
     *
     * @throws InvalidSitemapChunk
     */
    public function __invoke(ListSitemapProducts $query): SitemapProductList
    {
        $chunk = SitemapChunkKey::decode($query->chunk);
        $read = $this->source->publishedInRange($chunk);
        if ($read->overflowed && $this->isAChunkOfThePublishedVersion($chunk)) {
            $this->requests->request($this->clock->now());
        }

        return new SitemapProductList(array_map(
            static fn (array $product): SitemapProduct => new SitemapProduct(
                $product['slug'],
                $product['updatedAt']->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
            ),
            $read->products,
        ));
    }

    private function isAChunkOfThePublishedVersion(SitemapChunkKey $chunk): bool
    {
        $published = $this->cuts->published($this->chunkSize);
        if (null === $published) {
            return false;
        }
        // Chunk i runs from boundary i - 1 to boundary i: the first has no start and the last no end.
        $starts = [null, ...$published->boundaries];
        $ends = [...$published->boundaries, null];
        foreach ($starts as $index => $start) {
            if ($start === $chunk->from && $ends[$index] === $chunk->to) {
                return true;
            }
        }

        return false;
    }
}

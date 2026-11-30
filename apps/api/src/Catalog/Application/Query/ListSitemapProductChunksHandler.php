<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\Clock;
use App\Catalog\Application\Port\SitemapCutRequests;
use App\Catalog\Application\Port\SitemapCuts;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListSitemapProductChunksHandler
{
    public function __construct(
        private SitemapCuts $cuts,
        private SitemapCutRequests $requests,
        private Clock $clock,
        private int $chunkSize,
    ) {
    }

    /**
     * Chunk i runs from boundary i to boundary i + 1 of the published version; the first has no start and the last no
     * end, so a product created after the cut belongs to a chunk whatever its id is. Reads the version and never cuts.
     *
     * @throws SitemapCutNotPublished when no version is published for the chunk size; the worker is asked for a cut
     */
    public function __invoke(ListSitemapProductChunks $query): SitemapChunkList
    {
        $published = $this->cuts->published($this->chunkSize);
        if (null === $published) {
            $this->requests->request($this->clock->now());

            throw new SitemapCutNotPublished();
        }

        $starts = [null, ...$published->boundaries];
        $ends = [...$published->boundaries, null];

        $chunks = [];
        foreach ($starts as $index => $start) {
            $chunks[] = new SitemapChunk(SitemapChunkKey::between($start, $ends[$index])->encode());
        }

        return new SitemapChunkList($chunks);
    }
}

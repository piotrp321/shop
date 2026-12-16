<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\Clock;
use App\Pricing\Application\Port\PromotedVariants;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListPromotedVariantIdsHandler
{
    public function __construct(private PromotedVariants $variants, private Clock $clock)
    {
    }

    /**
     * @return list<string>
     */
    public function __invoke(ListPromotedVariantIds $query): array
    {
        return $this->variants->at($this->clock->now(), min($query->limit, ListPromotedVariantIds::MAX_LIMIT));
    }
}

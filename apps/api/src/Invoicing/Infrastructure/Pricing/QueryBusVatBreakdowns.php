<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Pricing;

use App\Invoicing\Application\Port\VatBreakdowns;
use App\Invoicing\Domain\RateSummary;
use App\Pricing\Application\Query\BreakDownGross;
use App\Pricing\Application\Query\GrossAtRate;
use App\Pricing\Application\Query\GrossBreakdown;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Net and VAT of each rate through Pricing's query BreakDownGross on query.bus: the one rounding of VAT (D6).
 */
final class QueryBusVatBreakdowns implements VatBreakdowns
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function summarize(array $grossByRate): array
    {
        $sums = [];
        foreach ($grossByRate as $rateBp => $gross) {
            $sums[] = new GrossAtRate($rateBp, $gross);
        }
        /** @var list<GrossBreakdown> $breakdowns */
        $breakdowns = $this->handle(new BreakDownGross($sums));

        return array_map(static fn (GrossBreakdown $one): RateSummary => new RateSummary($one->rateBp, $one->gross, $one->net, $one->vat), $breakdowns);
    }
}

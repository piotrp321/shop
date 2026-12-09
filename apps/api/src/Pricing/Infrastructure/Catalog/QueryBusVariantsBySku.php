<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Catalog;

use App\Catalog\Application\Query\GetVariantIdsBySku;
use App\Pricing\Application\Port\VariantsBySku;
use App\Pricing\Domain\Price\VariantId;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

final class QueryBusVariantsBySku implements VariantsBySku
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function of(array $skus): array
    {
        $ids = $this->handle(new GetVariantIdsBySku($skus));
        \assert(\is_array($ids));
        $variants = [];
        foreach ($ids as $sku => $id) {
            \assert(\is_string($id));
            $variants[(string) $sku] = VariantId::fromString($id);
        }

        return $variants;
    }
}

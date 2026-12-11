<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Catalog;

use App\Catalog\Application\Query\GetProductNames;
use App\Review\Application\Port\ProductNames;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

final class QueryBusProductNames implements ProductNames
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function of(array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $names = $this->handle(new GetProductNames($productIds));
        \assert(\is_array($names));
        $result = [];
        foreach ($names as $id => $name) {
            \assert(\is_string($name));
            $result[(string) $id] = $name;
        }

        return $result;
    }
}

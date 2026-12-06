<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Ordering;

use App\Ordering\Application\Query\GetOrderNumbers;
use App\Payment\Application\Port\OrderNumbers;
use App\Payment\Domain\OrderId;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The numbers through Ordering's query GetOrderNumbers on query.bus.
 */
final class QueryBusOrderNumbers implements OrderNumbers
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function numbersOf(array $orderIds): array
    {
        if ([] === $orderIds) {
            return [];
        }
        /** @var array<string, string> $numbers */
        $numbers = $this->handle(new GetOrderNumbers(array_map(static fn (OrderId $id): string => $id->toString(), $orderIds)));

        return $numbers;
    }
}

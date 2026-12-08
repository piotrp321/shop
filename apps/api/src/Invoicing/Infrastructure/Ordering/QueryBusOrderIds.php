<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Ordering;

use App\Invoicing\Application\Port\OrderIds;
use App\Ordering\Application\Query\GetOrderIdByNumber;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The id through Ordering's query GetOrderIdByNumber on query.bus.
 */
final class QueryBusOrderIds implements OrderIds
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function idOf(string $number): ?string
    {
        $id = $this->handle(new GetOrderIdByNumber($number));
        \assert(null === $id || \is_string($id));

        return $id;
    }
}

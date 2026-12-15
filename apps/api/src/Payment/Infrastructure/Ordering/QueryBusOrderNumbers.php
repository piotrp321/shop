<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Ordering;

use App\Ordering\Application\Query\GetOrderNumbers;
use App\Ordering\Application\Query\OrderReference;
use App\Payment\Application\Port\OrderNumbers;
use App\Payment\Application\Port\OrderOfPayment;
use App\Payment\Domain\OrderId;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The numbers and the buyers through Ordering's query GetOrderNumbers on query.bus.
 */
final class QueryBusOrderNumbers implements OrderNumbers
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function ordersOf(array $orderIds): array
    {
        if ([] === $orderIds) {
            return [];
        }
        /** @var array<string, OrderReference> $orders */
        $orders = $this->handle(new GetOrderNumbers(array_map(static fn (OrderId $id): string => $id->toString(), $orderIds)));

        return array_map(static fn (OrderReference $order): OrderOfPayment => new OrderOfPayment($order->number, $order->buyerName, $order->buyerEmail), $orders);
    }
}

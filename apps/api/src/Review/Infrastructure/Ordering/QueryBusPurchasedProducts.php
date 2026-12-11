<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Ordering;

use App\Ordering\Application\Query\HasCustomerReceivedProduct;
use App\Review\Application\Port\PurchasedProducts;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

final class QueryBusPurchasedProducts implements PurchasedProducts
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function received(string $customerId, string $productId): bool
    {
        $received = $this->handle(new HasCustomerReceivedProduct($customerId, $productId));
        \assert(\is_bool($received));

        return $received;
    }
}

<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\ReceivedProducts;
use App\Ordering\Domain\UuidFormat;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class HasCustomerReceivedProductHandler
{
    public function __construct(private ReceivedProducts $products)
    {
    }

    /**
     * @throws \InvalidArgumentException the product id is no UUID
     */
    public function __invoke(HasCustomerReceivedProduct $query): bool
    {
        return $this->products->received($query->customerId, UuidFormat::normalise($query->productId, 'ProductId'));
    }
}

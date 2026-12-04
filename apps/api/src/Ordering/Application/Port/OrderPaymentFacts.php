<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Ordering\Domain\AccessToken;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderOwner;
use App\Ordering\Domain\OrderStatus;

/**
 * What a payment needs of an order, read from its row alone: the owner and the token decide the access (Order::
 * accessGranted), the status and the deadline whether it is payable (Order::payableAt). The total is the gross with
 * the delivery, in grosze.
 */
final readonly class OrderPaymentFacts
{
    public function __construct(
        public OrderId $orderId,
        public string $number,
        public OrderOwner $owner,
        public ?AccessToken $accessToken,
        public OrderStatus $status,
        public int $totalGross,
        public string $currency,
        public \DateTimeImmutable $paymentDeadline,
    ) {
    }
}

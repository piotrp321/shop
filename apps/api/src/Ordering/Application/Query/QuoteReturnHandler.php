<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Application\Port\Clock;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\OrderTransitionNotAllowed;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reads the order as stored, without a lock, and counts the refund of the return as the return itself counts it
 * (Order::returnRefund()); nothing is saved. The order may change before the return is registered, which then
 * counts it again.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class QuoteReturnHandler
{
    public function __construct(
        private OrderRepository $orders,
        private Clock $clock,
    ) {
    }

    /**
     * @throws OrderNotFound             also for an id that is no UUID
     * @throws OrderTransitionNotAllowed the status of the order allows no return
     * @throws InvalidReturnQuantities
     */
    public function __invoke(QuoteReturn $query): ReturnQuote
    {
        try {
            $id = OrderId::fromString($query->orderId);
        } catch (\InvalidArgumentException) {
            throw new OrderNotFound();
        }
        $order = $this->orders->get($id);
        $refund = $order->returnRefund(ReturnLine::quantities($query->lines));

        return new ReturnQuote($refund->amount(), $refund->currency()->value, Order::refundDueAt($this->clock->now()), !$order->contact()->isAnonymized());
    }
}

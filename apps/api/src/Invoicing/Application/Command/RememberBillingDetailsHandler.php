<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

use App\Invoicing\Application\Port\InvoicedOrders;
use App\Invoicing\Domain\BillingProfile;
use App\Invoicing\Domain\BillingProfileRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The order is read from Ordering (its current state, not the event): an order of a customer with other billing
 * details writes them with the moment of its placement, so the last order wins whatever the order of the events and
 * a repeat changes nothing. A guest, an order without other details, one whose personal data were removed and an
 * unknown one remember nothing.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class RememberBillingDetailsHandler
{
    public function __construct(private InvoicedOrders $orders, private BillingProfileRepository $profiles)
    {
    }

    public function __invoke(RememberBillingDetails $command): void
    {
        $order = $this->orders->get($command->orderId);
        $customerId = $order?->reference->customerId;
        $billing = $order?->billing;
        if (null === $order || null === $customerId || null === $billing || $billing->isRemoved()) {
            return;
        }

        $this->profiles->rememberOrder(
            $customerId,
            BillingProfile::stored($billing->type, $billing->name, $billing->nip, $billing->street, $billing->postalCode, $billing->city),
            $order->reference->placedAt,
        );
    }
}

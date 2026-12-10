<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Ordering;

use App\Invoicing\Application\Port\InvoicedOrder;
use App\Invoicing\Application\Port\InvoicedOrders;
use App\Invoicing\Application\Port\InvoicedReturn;
use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\OrderReference;
use App\Ordering\Application\Query\GetOrderForInvoice;
use App\Ordering\Application\Query\OrderForInvoice;
use App\Ordering\Application\Query\OrderForInvoiceDeliveryShare;
use App\Ordering\Application\Query\OrderForInvoiceLine;
use App\Ordering\Application\Query\OrderForInvoiceReturn;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The order through Ordering's query GetOrderForInvoice on query.bus, read in the transaction of the issue after the
 * lock of the order. The line is named after the product and its variant; the delivery is a line per share of its
 * rates (D6). Removed personal data give a removed buyer. A returned line keeps its unit gross: its part of the refund
 * is its gross and the rest of its units its discount, so the correction negates exactly the refund (D7).
 */
final class QueryBusInvoicedOrders implements InvoicedOrders
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function get(string $orderId): ?InvoicedOrder
    {
        /** @var OrderForInvoice|null $order */
        $order = $this->handle(new GetOrderForInvoice($orderId));
        if (null === $order) {
            return null;
        }
        $lines = array_map(
            static fn (OrderForInvoiceLine $line): InvoiceLine => InvoiceLine::of(self::lineName($line), $line->quantity, $line->unitGross, $line->vatRateBp, $line->discount, $line->gross),
            $order->lines,
        );
        foreach ($order->deliveryShares as $share) {
            /** @var OrderForInvoiceDeliveryShare $share */
            $lines[] = InvoiceLine::delivery($order->deliveryMethodName ?? '', $share->vatRateBp, $share->gross);
        }
        $billing = $order->billing;

        return new InvoicedOrder(
            new OrderReference($order->orderId, $order->number, $order->placedAt, $order->customerId, $order->demo, $order->totalGross),
            $order->paidAt,
            $order->shippedAt,
            $order->returnedAt,
            $order->personalDataRemoved ? Buyer::removed() : Buyer::person($order->fullName, $order->street, $order->postalCode, $order->city, $order->country),
            match (true) {
                $order->personalDataRemoved, null === $billing => null,
                null !== $billing->nip => Buyer::company($billing->name, $billing->nip, $billing->street, $billing->postalCode, $billing->city, $billing->country),
                default => Buyer::person($billing->name, $billing->street, $billing->postalCode, $billing->city, $billing->country),
            },
            $order->personalDataRemoved ? null : $order->email,
            $lines,
            array_map(static fn (OrderForInvoiceReturn $return): InvoicedReturn => self::returnOf($order, $return), $order->returns),
        );
    }

    private static function returnOf(OrderForInvoice $order, OrderForInvoiceReturn $return): InvoicedReturn
    {
        $returned = [];
        foreach ($order->lines as $i => $line) {
            $piece = $return->lines[$i] ?? throw new \LogicException('A return has a line for each line of the order.');
            if ($piece->quantity > 0) {
                $units = $line->unitGross * $piece->quantity;
                $returned[] = InvoiceLine::of(self::lineName($line), $piece->quantity, $line->unitGross, $line->vatRateBp, $units - $piece->gross, $piece->gross);
            }
        }
        if ($return->deliveryReturned) {
            foreach ($order->deliveryShares as $share) {
                $returned[] = InvoiceLine::delivery($order->deliveryMethodName ?? '', $share->vatRateBp, $share->gross);
            }
        }

        return new InvoicedReturn($return->sequence, $returned, $return->refundGross);
    }

    private static function lineName(OrderForInvoiceLine $line): string
    {
        return '' === $line->variantLabel ? $line->productName : $line->productName.', '.$line->variantLabel;
    }
}

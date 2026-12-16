<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Query\GetOrderForInvoice;
use App\Ordering\Application\Query\OrderForInvoice;
use App\Ordering\Application\Query\OrderForInvoiceBilling;
use App\Ordering\Application\Query\OrderForInvoiceDeliveryShare;
use App\Ordering\Application\Query\OrderForInvoiceLine;
use App\Ordering\Application\Query\OrderForInvoiceReturn;
use App\Ordering\Application\Query\OrderForInvoiceReturnLine;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderLine;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\OrderReturn;
use App\Ordering\Domain\ShippingAddress;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The order read as the aggregate (its copies of the lines, the delivery and the buyer) and its `demo` flag, which only
 * the row has.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetOrderForInvoiceHandler
{
    public function __construct(private OrderRepository $orders, private Connection $connection)
    {
    }

    public function __invoke(GetOrderForInvoice $query): ?OrderForInvoice
    {
        try {
            $orderId = OrderId::fromString($query->orderId);
        } catch (\InvalidArgumentException) {
            return null;
        }
        try {
            $order = $this->orders->get($orderId);
        } catch (OrderNotFound) {
            return null;
        }
        $removed = $order->contact()->isAnonymized();
        $address = $order->shippingAddress();
        $billing = $removed ? null : $order->billingDetails();
        $delivery = $order->delivery();

        return new OrderForInvoice(
            $order->id()->toString(),
            $order->number()->toString(),
            $order->status()->value,
            true === $this->connection->fetchOne('SELECT demo FROM ordering_order WHERE id = ?', [$query->orderId]),
            $order->owner()->customerId(),
            $order->placedAt(),
            $order->paidAt(),
            $order->shippedAt(),
            $order->returnedAt(),
            $removed,
            $removed ? null : $order->contact()->email()->toString(),
            $removed ? '' : $order->contact()->fullName(),
            // An order to a pickup point has no shipping address: its billing details are required and give the
            // address of the buyer (docs/features/checkout-delivery/spec.md, D12).
            $removed ? '' : $address?->street() ?? $billing?->street() ?? '',
            $removed ? '' : $address?->postalCode() ?? $billing?->postalCode() ?? '',
            $removed ? '' : $address?->city() ?? $billing?->city() ?? '',
            $address?->country() ?? $billing?->country() ?? ShippingAddress::POLAND,
            null === $billing ? null : new OrderForInvoiceBilling($billing->type(), $billing->name(), $billing->nip(), $billing->street(), $billing->postalCode(), $billing->city(), $billing->country()),
            array_map(static fn (OrderLine $line): OrderForInvoiceLine => new OrderForInvoiceLine(
                $line->productName(),
                $line->variantLabel(),
                $line->quantity(),
                $line->unitPrice()->gross()->amount(),
                $line->unitPrice()->vatRateBp(),
                $line->discount()->amount(),
                $line->lineGross()->amount(),
            ), $order->lines()),
            $delivery?->methodName(),
            null === $delivery ? [] : array_map(static fn ($share): OrderForInvoiceDeliveryShare => new OrderForInvoiceDeliveryShare($share->rateBp(), $share->gross()->amount()), $delivery->shares()),
            $order->totals()->gross()->amount(),
            $order->totals()->currency()->value,
            array_map(static fn (OrderReturn $return): OrderForInvoiceReturn => new OrderForInvoiceReturn(
                $return->id()->toString(),
                $return->sequence(),
                array_map(static fn (OrderLine $line): OrderForInvoiceReturnLine => new OrderForInvoiceReturnLine(
                    $return->quantityOf($line->variantId()),
                    $order->returnedGrossOfReturn($line, $return->id()),
                ), $order->lines()),
                $order->isDeliveryReturnedWith($return->id()),
                $return->refund()->amount()->amount(),
            ), $order->returns()),
        );
    }
}

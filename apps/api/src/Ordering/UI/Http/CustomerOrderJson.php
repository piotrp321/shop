<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\CustomerOrderList;
use App\Ordering\Application\Query\CustomerOrderListItem;
use App\Ordering\Application\View\CustomerOrderView;
use App\Ordering\Application\View\OrderLineView;

/**
 * The bodies of the order history endpoints of the store, in the schemas of nelmio_api_doc.yaml (default area):
 * CustomerOrder (with CustomerOrderLine) and CustomerOrderList. Moments in RFC 3339 and UTC.
 */
final class CustomerOrderJson
{
    /**
     * @return array<string, mixed>
     */
    public static function order(CustomerOrderView $order): array
    {
        return [
            'orderId' => $order->orderId,
            'number' => $order->number,
            'status' => $order->status,
            'shippingAddress' => OrderLineJson::shippingAddress($order->shippingAddress),
            'pickupPoint' => OrderLineJson::pickupPoint($order->pickupPoint),
            'lines' => array_map(static fn (OrderLineView $line): array => [
                ...OrderLineJson::line($line),
                'returnedQuantity' => null === $order->returnedQuantities ? null : $order->returnedQuantities[$line->variantId] ?? 0,
                'requestableQuantity' => $order->requestableQuantities[$line->variantId] ?? 0,
            ], $order->lines),
            'discount' => OrderLineJson::discount($order->discount),
            'cartPromotion' => OrderLineJson::cartPromotion($order->cartPromotion),
            'freeDelivery' => OrderLineJson::cartPromotion($order->freeDelivery),
            'delivery' => OrderLineJson::delivery($order->delivery),
            'shipment' => OrderLineJson::shipment($order->shipment),
            'totals' => [
                'net' => $order->totals->net,
                'vat' => $order->totals->vat,
                'gross' => $order->totals->gross,
                'currency' => $order->totals->currency,
            ],
            'placedAt' => self::utc($order->placedAt),
            'paymentDeadline' => self::utc($order->paymentDeadline),
            'paymentDeadlinePassed' => $order->paymentDeadlinePassed,
            'paidAt' => self::utc($order->paidAt),
            'shippedAt' => self::utc($order->shippedAt),
            'deliveredAt' => self::utc($order->deliveredAt),
            'cancelledAt' => self::utc($order->cancelledAt),
            'returnedAt' => self::utc($order->returnedAt),
            'returnRequests' => array_map(ReturnRequestJson::of(...), $order->returnRequests),
            'returnRequestWindow' => null === $order->returnRequestWindow ? null : [
                'withdrawalUntil' => $order->returnRequestWindow->withdrawalUntil,
                'complaintUntil' => $order->returnRequestWindow->complaintUntil,
                'kinds' => $order->returnRequestWindow->kinds,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function list(CustomerOrderList $list): array
    {
        return [
            'items' => array_map(static fn (CustomerOrderListItem $item): array => [
                'orderId' => $item->orderId,
                'number' => $item->number,
                'placedAt' => self::utc($item->placedAt),
                'status' => $item->status,
                'totalGross' => $item->totalGross,
                'currency' => $item->currency,
                'itemCount' => $item->itemCount,
                'paymentDeadline' => self::utc($item->paymentDeadline),
                'paymentDeadlinePassed' => $item->paymentDeadlinePassed,
            ], $list->items),
            'nextCursor' => $list->nextCursor,
        ];
    }

    /**
     * @return ($moment is null ? null : string)
     */
    private static function utc(?\DateTimeImmutable $moment): ?string
    {
        return $moment?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}

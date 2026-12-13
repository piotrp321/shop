<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\View\OrderCartPromotionView;
use App\Ordering\Application\View\OrderDeliveryView;
use App\Ordering\Application\View\OrderDiscountView;
use App\Ordering\Application\View\OrderLineView;
use App\Ordering\Application\View\OrderPickupPointView;
use App\Ordering\Application\View\OrderShipmentView;
use App\Ordering\Application\View\ShippingAddressView;

/**
 * The lines, the discount code, the delivery and the shipment of an order in the bodies of the store and the panel (schemas
 * OrderLine, OrderDiscount, OrderDelivery, BackofficeOrderLine, BackofficeOrderDiscount and BackofficeOrderDelivery of
 * nelmio_api_doc.yaml); only the panel adds the promotion of a line.
 */
final class OrderLineJson
{
    /**
     * @return array<string, mixed>
     */
    public static function line(OrderLineView $line): array
    {
        return [
            'variantId' => $line->variantId,
            'productName' => $line->productName,
            'variantLabel' => $line->variantLabel,
            'quantity' => $line->quantity,
            'unitGross' => $line->unitGross,
            'grossBeforeDiscount' => $line->grossBeforeDiscount,
            'discountGross' => $line->discountGross,
            'lineGross' => $line->lineGross,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    /**
     * @return array<string, mixed>|null
     */
    public static function cartPromotion(?OrderCartPromotionView $promotion): ?array
    {
        return null === $promotion ? null : [
            'name' => $promotion->name,
            'kind' => $promotion->kind,
            'value' => $promotion->value,
            'amountGross' => $promotion->amountGross,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function discount(?OrderDiscountView $discount): ?array
    {
        return null === $discount ? null : [
            'code' => $discount->code,
            'kind' => $discount->kind,
            'value' => $discount->value,
            'amountGross' => $discount->amountGross,
        ];
    }

    /**
     * @return array<string, mixed>|null null for an order placed without a delivery method
     */
    public static function delivery(?OrderDeliveryView $delivery): ?array
    {
        return null === $delivery ? null : [
            'methodName' => $delivery->methodName,
            'gross' => $delivery->gross,
        ];
    }

    /**
     * @return array<string, mixed>|null null for an order without a tracking number
     */
    public static function shipment(?OrderShipmentView $shipment): ?array
    {
        return null === $shipment ? null : [
            'carrier' => $shipment->carrier,
            'trackingNumber' => $shipment->trackingNumber,
            'trackingUrl' => $shipment->trackingUrl,
        ];
    }

    /**
     * @return array{street: string, postalCode: string, city: string, country: string}|null
     */
    public static function shippingAddress(?ShippingAddressView $address): ?array
    {
        return null === $address ? null : ['street' => $address->street, 'postalCode' => $address->postalCode, 'city' => $address->city, 'country' => $address->country];
    }

    /**
     * @return array{code: string, name: string, street: string, postalCode: string, city: string, openingHours: string}|null
     */
    public static function pickupPoint(?OrderPickupPointView $point): ?array
    {
        return null === $point ? null : ['code' => $point->code, 'name' => $point->name, 'street' => $point->street, 'postalCode' => $point->postalCode, 'city' => $point->city, 'openingHours' => $point->openingHours];
    }
}

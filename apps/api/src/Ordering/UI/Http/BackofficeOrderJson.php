<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Port\CatalogImage;
use App\Ordering\Application\Query\BackofficeOrderList;
use App\Ordering\Application\Query\BackofficeOrderListItem;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Application\View\OrderDetailsChangeView;
use App\Ordering\Application\View\OrderLineView;
use App\Ordering\Application\View\OrderNoteView;
use App\Ordering\Application\View\OrderReturnView;
use App\Ordering\Application\View\RefundView;
use App\Ordering\Application\View\ReturnRequestView;
use App\Ordering\Application\View\ReturnRestockView;
use App\Ordering\Application\View\StatusChangeView;
use App\Ordering\Application\View\TransitionEffectsView;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Shared\UI\Http\BoundedCountResponse;

/**
 * The bodies of the order endpoints of the panel, in the schemas of nelmio_api_doc.yaml (area `admin`):
 * BackofficeOrder and BackofficeOrderList. Moments in RFC 3339 and UTC.
 */
final class BackofficeOrderJson
{
    /**
     * @param list<StatusChangeView|OrderNoteView|OrderReturnView|ReturnRestockView|OrderDetailsChangeView> $timeline           the history, the returns, their restocks, the changes of the details and the internal notes, oldest first
     * @param list<string>                                                                                  $allowedTransitions the transitions of the status the staff member may make
     * @param list<ReturnRequestView>                                                                       $returnRequests     the requests of the customer, by their number
     * @param array<string, CatalogImage>                                                                   $images             the images of the products of the lines by variant id
     *
     * @return array<string, mixed>
     */
    public static function order(BackofficeOrderView $order, array $timeline, array $allowedTransitions, bool $canCompleteRefund, bool $canChangeTrackingNumber, bool $canRestockReturn, bool $canEditDetails, array $returnRequests, array $images): array
    {
        $refund = $order->refund;
        $restocked = [];
        foreach ($order->returns as $return) {
            foreach ($return->restock->quantities ?? [] as $variantId => $quantity) {
                $restocked[$variantId] = ($restocked[$variantId] ?? 0) + $quantity;
            }
        }
        $anyRestock = [] !== array_filter($order->returns, static fn (OrderReturnView $return): bool => null !== $return->restock);
        // The pieces of the open requests are not the panel's to return (ReturnRequest::assertNotRequested).
        $requested = [];
        foreach ($returnRequests as $request) {
            if (ReturnRequestStatus::Submitted->value === $request->status) {
                foreach ($request->quantities as $variantId => $quantity) {
                    $requested[$variantId] = ($requested[$variantId] ?? 0) + $quantity;
                }
            }
        }

        return [
            'orderId' => $order->orderId,
            'number' => $order->number,
            'status' => $order->status,
            'version' => $order->version,
            'customerId' => $order->customerId,
            'email' => $order->email,
            'fullName' => $order->fullName,
            'phone' => $order->phone,
            'shippingAddress' => OrderLineJson::shippingAddress($order->shippingAddress),
            'pickupPoint' => OrderLineJson::pickupPoint($order->pickupPoint),
            'billingDetails' => null === $order->billingDetails ? null : [
                'type' => $order->billingDetails->type,
                'name' => $order->billingDetails->name,
                'nip' => $order->billingDetails->nip,
                'street' => $order->billingDetails->street,
                'postalCode' => $order->billingDetails->postalCode,
                'city' => $order->billingDetails->city,
                'country' => $order->billingDetails->country,
            ],
            'lines' => array_map(static fn (OrderLineView $line): array => [
                ...OrderLineJson::line($line),
                'productId' => $line->productId,
                'sku' => $line->sku,
                'image' => isset($images[$line->variantId]) ? ['alt' => $images[$line->variantId]->alt, 'variants' => $images[$line->variantId]->variants] : null,
                'restockedQuantity' => $anyRestock ? $restocked[$line->variantId] ?? 0 : null,
                'returnedQuantity' => null === $order->returnedQuantities ? null : $order->returnedQuantities[$line->variantId] ?? 0,
                'returnableQuantity' => max(0, $line->quantity - ($order->returnedQuantities[$line->variantId] ?? 0) - ($requested[$line->variantId] ?? 0)),
                'promotion' => null === $line->promotion ? null : [
                    'name' => $line->promotion->name,
                    'percentOff' => $line->promotion->percentOff,
                    'amountOff' => $line->promotion->amountOff,
                    'regularUnitGross' => $line->promotion->regularUnitGross,
                ],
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
            'paidAt' => self::utc($order->paidAt),
            'paymentId' => $order->paymentId,
            'shippedAt' => self::utc($order->shippedAt),
            'deliveredAt' => self::utc($order->deliveredAt),
            'cancelledAt' => self::utc($order->cancelledAt),
            'cancellationReason' => $order->cancellationReason,
            'returnedAt' => self::utc($order->returnedAt),
            'history' => array_map(self::change(...), $order->history),
            'refund' => null === $refund ? null : self::refund($refund),
            'returns' => array_map(static fn (OrderReturnView $return): array => [
                'returnId' => $return->returnId,
                'sequence' => $return->sequence,
                'registeredAt' => self::utc($return->registeredAt),
                'staffId' => $return->staffId,
                'staffUsername' => $return->staffUsername,
                'note' => $return->note,
                'lines' => array_map(
                    static fn (string $variantId, int $quantity): array => ['variantId' => $variantId, 'quantity' => $quantity, 'restockedQuantity' => null === $return->restock ? null : $return->restock->quantities[$variantId] ?? 0],
                    array_keys($return->quantities),
                    array_values($return->quantities),
                ),
                'refund' => self::refund($return->refund),
                'restock' => null === $return->restock ? null : self::restock($return->restock),
                'requestId' => $return->requestId,
            ], $order->returns),
            'paymentState' => $order->paymentState,
            'allowedTransitions' => $allowedTransitions,
            // The effects of the allowed transitions only, in their order.
            'transitionEffects' => array_values(array_map(static fn (TransitionEffectsView $effects): array => [
                'transition' => $effects->transition,
                'refund' => null === $effects->refundAmount ? null : [
                    'amount' => $effects->refundAmount,
                    'currency' => $effects->refundCurrency,
                    'dueAt' => self::utc($effects->refundDueAt),
                ],
                'customerNotified' => $effects->customerNotified,
                'stockReleased' => $effects->stockReleased,
                'invoiceIssued' => $effects->invoiceIssued,
                'invoiceCorrected' => $effects->invoiceCorrected,
            ], array_filter($order->transitionEffects, static fn (TransitionEffectsView $effects): bool => \in_array($effects->transition, $allowedTransitions, true)))),
            'canCompleteRefund' => $canCompleteRefund,
            'canChangeTrackingNumber' => $canChangeTrackingNumber,
            'canRestockReturn' => $canRestockReturn,
            'canEditDetails' => $canEditDetails,
            'emailChangeable' => $order->emailChangeable,
            'timeline' => array_map(static fn (StatusChangeView|OrderNoteView|OrderReturnView|ReturnRestockView|OrderDetailsChangeView $entry): array => match (true) {
                $entry instanceof OrderNoteView => [
                    'type' => 'note',
                    'noteId' => $entry->noteId,
                    'text' => $entry->text,
                    'occurredAt' => self::utc($entry->occurredAt),
                    'staffId' => $entry->staffId,
                    'staffUsername' => $entry->staffUsername,
                ],
                $entry instanceof OrderReturnView => [
                    'type' => 'return',
                    'returnId' => $entry->returnId,
                    'sequence' => $entry->sequence,
                    'occurredAt' => self::utc($entry->registeredAt),
                    'staffId' => $entry->staffId,
                    'staffUsername' => $entry->staffUsername,
                    'note' => $entry->note,
                ],
                $entry instanceof OrderDetailsChangeView => [
                    'type' => 'details',
                    'occurredAt' => self::utc($entry->occurredAt),
                    'staffId' => $entry->staffId,
                    'staffUsername' => $entry->staffUsername,
                    'changes' => $entry->changes,
                ],
                $entry instanceof ReturnRestockView => ['type' => 'restock', 'returnId' => $entry->returnId, 'sequence' => $entry->returnSequence, ...self::restock($entry)],
                default => ['type' => 'status', ...self::change($entry)],
            }, $timeline),
            'returnRequests' => BackofficeReturnRequestJson::ofOrder($returnRequests),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function list(BackofficeOrderList $list): array
    {
        return [
            'items' => array_map(static fn (BackofficeOrderListItem $item): array => [
                'orderId' => $item->orderId,
                'number' => $item->number,
                'placedAt' => self::utc($item->placedAt),
                'status' => $item->status,
                'email' => $item->email,
                'fullName' => $item->fullName,
                'totalGross' => $item->totalGross,
                'currency' => $item->currency,
                'itemCount' => $item->itemCount,
                'refund' => null === $item->refund ? null : [
                    'amount' => $item->refund->amount,
                    'dueAt' => self::utc($item->refund->dueAt),
                    'overdue' => $item->refund->overdue,
                ],
                'paymentState' => $item->paymentState,
                'deliveryMethodName' => $item->deliveryMethodName,
                'pickup' => $item->pickup,
            ], $list->items),
            'nextCursor' => $list->nextCursor,
            'total' => BoundedCountResponse::ofNullable($list->total),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function refund(RefundView $refund): array
    {
        return [
            'amount' => $refund->amount,
            'currency' => $refund->currency,
            'dueAt' => self::utc($refund->dueAt),
            'overdue' => $refund->overdue,
            'completedAt' => self::utc($refund->completedAt),
            'completedByStaffId' => $refund->completedByStaffId,
            'completedByUsername' => $refund->completedByUsername,
            'note' => $refund->note,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function restock(ReturnRestockView $restock): array
    {
        return [
            'restockedAt' => self::utc($restock->restockedAt),
            'staffId' => $restock->staffId,
            'staffUsername' => $restock->staffUsername,
            'note' => $restock->note,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function change(StatusChangeView $change): array
    {
        return [
            'from' => $change->from,
            'to' => $change->to,
            'occurredAt' => self::utc($change->occurredAt),
            'actorType' => $change->actorType,
            'staffId' => $change->staffId,
            'staffUsername' => $change->staffUsername,
            'note' => $change->note,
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

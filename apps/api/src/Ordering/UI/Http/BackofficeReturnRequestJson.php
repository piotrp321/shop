<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Port\CatalogImage;
use App\Ordering\Application\Query\BackofficeReturnRequestList;
use App\Ordering\Application\Query\BackofficeReturnRequestListItem;
use App\Ordering\Application\View\BackofficeReturnRequestLineView;
use App\Ordering\Application\View\BackofficeReturnRequestView;
use App\Ordering\Application\View\ReturnRequestView;
use App\Shared\UI\Http\BoundedCountResponse;

/**
 * The bodies of the request endpoints of the panel, in the schemas of nelmio_api_doc.yaml (area `admin`):
 * BackofficeReturnRequest, BackofficeReturnRequestList and the requests of BackofficeOrder. Moments in RFC 3339 and
 * UTC.
 */
final class BackofficeReturnRequestJson
{
    /**
     * @return array<string, mixed>
     */
    public static function request(BackofficeReturnRequestView $request, bool $canDecide): array
    {
        return [
            'id' => $request->id,
            'number' => $request->number,
            'sequence' => $request->sequence,
            'version' => $request->version,
            'orderId' => $request->orderId,
            'orderNumber' => $request->orderNumber,
            'orderStatus' => $request->orderStatus,
            'kind' => $request->kind,
            'reason' => $request->reason,
            'description' => $request->description,
            'lines' => array_map(static fn (BackofficeReturnRequestLineView $line): array => [
                'variantId' => $line->variantId,
                'productName' => $line->productName,
                'variantLabel' => $line->variantLabel,
                'orderedQuantity' => $line->orderedQuantity,
                'returnedQuantity' => $line->returnedQuantity,
                'requestedQuantity' => $line->requestedQuantity,
            ], $request->lines),
            'status' => $request->status,
            'submittedAt' => ReturnRequestJson::utc($request->submittedAt),
            'decidedAt' => ReturnRequestJson::utc($request->decidedAt),
            'decidedBy' => null === $request->decidedBy ? null : ['staffId' => $request->decidedBy->staffId(), 'username' => $request->decidedBy->username()],
            'rejectionReason' => $request->rejectionReason,
            'returnId' => $request->returnId,
            'quoteAmount' => $request->quoteAmount,
            'currency' => $request->currency,
            'canDecide' => $canDecide && $request->open,
            'answerDueOn' => $request->answerDueOn?->format('Y-m-d'),
            'answerOverdue' => $request->answerOverdue,
        ];
    }

    /**
     * @param array<string, CatalogImage> $images the images of the first lines by variant id
     *
     * @return array<string, mixed>
     */
    public static function list(BackofficeReturnRequestList $list, array $images = []): array
    {
        return [
            'items' => array_map(static fn (BackofficeReturnRequestListItem $item): array => [
                'id' => $item->id,
                'number' => $item->number,
                'orderId' => $item->orderId,
                'orderNumber' => $item->orderNumber,
                'kind' => $item->kind,
                'reason' => $item->reason,
                'pieces' => $item->pieces,
                'submittedAt' => ReturnRequestJson::utc($item->submittedAt),
                'status' => $item->status,
                'decidedAt' => null === $item->decidedAt ? null : ReturnRequestJson::utc($item->decidedAt),
                'customer' => ['name' => $item->customerName, 'email' => $item->customerEmail],
                'firstLine' => [
                    'variantId' => $item->firstVariantId,
                    'productName' => $item->firstProductName,
                    'image' => isset($images[$item->firstVariantId]) ? ['alt' => $images[$item->firstVariantId]->alt, 'variants' => $images[$item->firstVariantId]->variants] : null,
                ],
                'lines' => $item->lines,
                'refundAmount' => $item->refundAmount,
                'currency' => $item->currency,
                'answerDueOn' => $item->answerDueOn?->format('Y-m-d'),
                'answerOverdue' => $item->answerOverdue,
            ], $list->items),
            'nextCursor' => $list->nextCursor,
            'total' => BoundedCountResponse::ofNullable($list->total),
        ];
    }

    /**
     * The requests of an order in its detail.
     *
     * @param list<ReturnRequestView> $requests
     *
     * @return list<array<string, mixed>>
     */
    public static function ofOrder(array $requests): array
    {
        return array_map(static fn (ReturnRequestView $request): array => [
            'id' => $request->id,
            'number' => $request->number,
            'kind' => $request->kind,
            'reason' => $request->reason,
            'status' => $request->status,
            'submittedAt' => ReturnRequestJson::utc($request->submittedAt),
            'lines' => ReturnRequestJson::lines($request->quantities),
        ], $requests);
    }
}

<?php

declare(strict_types=1);

namespace App\Payment\UI\Http\Backoffice;

use App\Payment\Application\Query\OrderPaymentView;
use App\Payment\Application\Query\PaymentRefundPage;
use App\Payment\Application\Query\PaymentRefundView;
use App\Payment\Application\Query\RefundCompletionView;
use App\Payment\Application\Query\RefundView;
use App\Shared\UI\Http\BoundedCountResponse;

/**
 * The payments of the panel as JSON of the schemas PaymentRefundList, PaymentRefundCompletion and OrderPayments of
 * openapi-admin.json; moments in RFC 3339, UTC.
 */
final class PaymentJson
{
    /**
     * @return array<string, mixed>
     */
    public static function refunds(PaymentRefundPage $page): array
    {
        return [
            'items' => array_map(static fn (PaymentRefundView $item): array => [
                'paymentId' => $item->paymentId,
                'orderId' => $item->orderId,
                'orderNumber' => $item->orderNumber,
                'provider' => $item->provider,
                'amount' => $item->amount,
                'currency' => $item->currency,
                'executedAt' => self::moment($item->executedAt),
                'refund' => self::refund($item->refund),
                'customer' => null === $item->buyerName || null === $item->buyerEmail ? null : ['name' => $item->buyerName, 'email' => $item->buyerEmail],
            ], $page->items),
            'nextCursor' => $page->nextCursor,
            'total' => BoundedCountResponse::ofNullable($page->total),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function completion(string $paymentId, RefundCompletionView $completion): array
    {
        return ['paymentId' => $paymentId] + self::completionOf($completion);
    }

    /**
     * @param list<OrderPaymentView> $payments
     *
     * @return array<string, mixed>
     */
    public static function orderPayments(array $payments): array
    {
        return [
            'items' => array_map(static fn (OrderPaymentView $payment): array => [
                'paymentId' => $payment->paymentId,
                'provider' => $payment->provider,
                'status' => $payment->status,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'createdAt' => self::moment($payment->createdAt),
                'executedAt' => null === $payment->executedAt ? null : self::moment($payment->executedAt),
                'refund' => null === $payment->refund ? null : self::refund($payment->refund),
            ], $payments),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function refund(RefundView $refund): array
    {
        return [
            'reason' => $refund->reason,
            'requiredAt' => self::moment($refund->requiredAt),
            'completion' => null === $refund->completion ? null : self::completionOf($refund->completion),
        ];
    }

    /**
     * @return array{completedAt: string, staffUsername: string, note: string|null}
     */
    private static function completionOf(RefundCompletionView $completion): array
    {
        return ['completedAt' => self::moment($completion->completedAt), 'staffUsername' => $completion->staffUsername, 'note' => $completion->note];
    }

    private static function moment(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}

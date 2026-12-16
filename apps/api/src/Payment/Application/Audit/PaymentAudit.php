<?php

declare(strict_types=1);

namespace App\Payment\Application\Audit;

use App\Payment\Domain\Payment;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resource of Payment: the refund of a payment the staff transferred outside the shop. Only the amount, the
 * statuses and the id of the order; never the data of the payment itself (docs/features/audit-log/spec.md, D4).
 */
final class PaymentAudit
{
    public const string PAYMENT_REFUND = 'payment_refund';
    public const string REFUND_COMPLETED = 'refund_completed';

    public static function refund(): AuditResource
    {
        return new AuditResource(self::PAYMENT_REFUND, ['orderId', 'amount', 'currency', 'status', 'refundReason', 'refundStatus']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function refundValues(Payment $payment): array
    {
        return [
            'orderId' => $payment->orderId()->toString(),
            'amount' => $payment->amount()->minorUnits(),
            'currency' => $payment->amount()->currency()->value,
            'status' => $payment->status()->value,
            'refundReason' => $payment->refundRequiredReason()?->value,
            'refundStatus' => null === $payment->refundCompletion() ? 'pending' : 'completed',
        ];
    }
}

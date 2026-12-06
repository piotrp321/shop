<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

/**
 * Rows of the contract of texts of the operations of Payment (TextRow): the note of a staff member to the completion
 * of the refund of a payment.
 */
final class PaymentTextRows
{
    /**
     * @return iterable<TextRow>
     */
    public static function all(): iterable
    {
        yield TextRow::optional('POST /api/v1/admin/payment-refunds/{paymentId}/completion', InputCase::STAFF, 'paymentToRefund', 'note', 'Przelew zwrotny wysłany', ['note' => null],
            noValue: null, forbidden: 'Notatka zawiera niedozwolone znaki.', wrongType: 'Notatka musi być tekstem.',
            stored: TextRow::column('SELECT refund_note FROM payment_payment WHERE id = :id', ['id' => '{paymentId}']));
    }
}

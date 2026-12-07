<?php

declare(strict_types=1);

namespace App\Payment\UI\Http\Backoffice;

/**
 * The attributes of PaymentVoter (Infrastructure): the controllers only know their names.
 */
final class PaymentAttributes
{
    public const string MANAGE_PAYMENT_REFUNDS = 'MANAGE_PAYMENT_REFUNDS';
    public const string VIEW_ORDER_PAYMENTS = 'VIEW_ORDER_PAYMENTS';
    public const string EXPORT_PAYMENT_REFUNDS = 'EXPORT_PAYMENT_REFUNDS';
}

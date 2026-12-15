<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Backoffice;

/**
 * The attributes of InvoiceVoter (Infrastructure): the controllers only know their names.
 */
final class InvoiceAttributes
{
    public const string MANAGE_INVOICES = 'MANAGE_INVOICES';
    public const string VIEW_CUSTOMER_BILLING_DETAILS = 'VIEW_CUSTOMER_BILLING_DETAILS';
}

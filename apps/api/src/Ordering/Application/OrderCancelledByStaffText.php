<?php

declare(strict_types=1);

namespace App\Ordering\Application;

use App\Ordering\Application\View\OrderView;

/**
 * The subject and the plain text of the email sent once staff cancelled an order, in Polish. For a paid order it
 * promises the refund without its due date (the panel watches it); an unpaid one has nothing to refund.
 */
final readonly class OrderCancelledByStaffText
{
    public function subject(OrderView $order): string
    {
        return 'Zamówienie '.$order->number.' anulowane';
    }

    public function body(OrderView $order, bool $refundDue): string
    {
        $lines = [
            'Dzień dobry '.$order->fullName.',',
            '',
            'Numer zamówienia: '.$order->number,
            '',
            $refundDue ? 'Anulowaliśmy Twoje zamówienie. Zwrócimy płatność.' : 'Anulowaliśmy Twoje zamówienie.',
        ];

        return implode("\n", $lines)."\n";
    }
}

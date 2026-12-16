<?php

declare(strict_types=1);

namespace App\Ordering\Application;

use App\Ordering\Application\View\OrderView;

/**
 * The subject and the plain text of the email with the link of a guest order sent to its address once staff corrected
 * it (docs/features/order-edit/spec.md, E10), in Polish; the link itself ends the email (OrderStatusLink).
 */
final readonly class AccessLinkText
{
    public function subject(OrderView $order): string
    {
        return 'Link do zamówienia '.$order->number;
    }

    public function body(OrderView $order): string
    {
        $lines = [
            'Dzień dobry '.$order->fullName.',',
            '',
            'poprawiliśmy adres e-mail zamówienia '.$order->number.'. Wcześniejsze linki do zamówienia przestały działać;',
            'aktualny link jest poniżej.',
        ];

        return implode("\n", $lines)."\n";
    }
}

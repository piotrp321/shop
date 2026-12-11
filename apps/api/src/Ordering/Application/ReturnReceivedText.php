<?php

declare(strict_types=1);

namespace App\Ordering\Application;

use App\Ordering\Application\View\OrderView;

/**
 * The subject and the plain text of the email sent once staff registered a return of an order, in Polish. A return of
 * the whole order does not say the customer sent the goods back (a parcel that was never delivered comes back too);
 * a return of a part lists the pieces that came back.
 */
final readonly class ReturnReceivedText
{
    /**
     * @param array<string, int> $quantities the pieces of the return by variant id
     */
    public function subject(OrderView $order, array $quantities): string
    {
        return self::isWhole($order, $quantities)
            ? 'Zamówienie '.$order->number.' wróciło do nas'
            : 'Część zamówienia '.$order->number.' wróciła do nas';
    }

    /**
     * @param array<string, int> $quantities the pieces of the return by variant id
     */
    public function body(OrderView $order, array $quantities): string
    {
        $lines = ['Dzień dobry '.$order->fullName.',', ''];
        if (self::isWhole($order, $quantities)) {
            $lines[] = 'Zamówienie '.$order->number.' wróciło do nas. Zwrócimy płatność.';
        } else {
            $lines[] = 'Z zamówienia '.$order->number.' wróciły do nas:';
            foreach ($order->lines as $line) {
                $pieces = $quantities[$line->variantId] ?? 0;
                if ($pieces > 0) {
                    $lines[] = '- '.('' === $line->variantLabel ? $line->productName : $line->productName.', '.$line->variantLabel).' × '.$pieces;
                }
            }
            $lines[] = '';
            $lines[] = 'Zwrócimy za nie płatność.';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param array<string, int> $quantities
     */
    private static function isWhole(OrderView $order, array $quantities): bool
    {
        foreach ($order->lines as $line) {
            if (($quantities[$line->variantId] ?? 0) !== $line->quantity) {
                return false;
            }
        }

        return true;
    }
}

<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Provider;

/**
 * Amounts of the webhooks of demo-card as decimal text ("123.45") to minor units, by integer arithmetic only (never a
 * float).
 */
final class CardAmount
{
    /**
     * Exactly `^(0|[1-9][0-9]*)\.[0-9]{2}$` and within an int; anything else ("1.5", "-1.00", "01.00") is null.
     */
    public static function parse(string $text): ?int
    {
        if (1 !== preg_match('/\A(0|[1-9][0-9]*)\.([0-9]{2})\z/', $text, $parts)) {
            return null;
        }
        $whole = $parts[1];
        $fraction = (int) $parts[2];
        if ((string) (int) $whole !== $whole || (int) $whole > intdiv(\PHP_INT_MAX - $fraction, 100)) {
            return null;
        }

        return (int) $whole * 100 + $fraction;
    }
}

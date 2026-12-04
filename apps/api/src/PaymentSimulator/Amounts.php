<?php

declare(strict_types=1);

namespace App\PaymentSimulator;

/**
 * Amounts of demo-card as decimal strings ("123.45") from minor units (grosze), by integer arithmetic only.
 */
final class Amounts
{
    public static function format(int $minorUnits): string
    {
        if ($minorUnits < 0) {
            throw new \InvalidArgumentException('An amount is not negative.');
        }

        return \sprintf('%d.%02d', intdiv($minorUnits, 100), $minorUnits % 100);
    }
}

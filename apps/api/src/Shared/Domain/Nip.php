<?php

declare(strict_types=1);

namespace App\Shared\Domain;

/**
 * The local check of a Polish tax identification number (NIP, docs/features/invoicing/spec.md, D12), the one technical
 * piece the contexts share: their value objects of a NIP stay their own (their fields and messages), and call this.
 * Without a registry (GUS, VIES, the white list).
 */
final class Nip
{
    private const array WEIGHTS = [6, 5, 7, 2, 3, 4, 5, 6, 7];

    /**
     * The ten digits of a number as a person types it, with spaces and hyphens anywhere, or null when it is no valid
     * NIP: other characters (also other Unicode digits and spaces), another count of digits, the checksum (the sum of
     * the first nine digits by their weights modulo 11 is the tenth; a sum of 10 has no digit) or only zeros.
     */
    public static function digits(string $typed): ?string
    {
        $digits = str_replace([' ', '-'], '', $typed);
        if (1 !== preg_match('/^[0-9]{10}$/D', $digits) || '0000000000' === $digits) {
            return null;
        }
        $sum = 0;
        foreach (self::WEIGHTS as $position => $weight) {
            $sum += $weight * (int) $digits[$position];
        }

        return $sum % 11 === (int) $digits[9] ? $digits : null;
    }
}

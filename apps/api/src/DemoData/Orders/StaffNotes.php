<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

/**
 * The notes staff leave with a cancellation and with a settled refund: a fixed dictionary, one entry chosen from
 * the order id, so a run with the same anchor writes the same notes.
 */
final class StaffNotes
{
    private const array CANCELLATION = [
        'Anulowano na prośbę klienta.',
        'Brak towaru w magazynie.',
        'Klient zmienił zdanie przed wysyłką.',
        'Zamówienie złożone omyłkowo.',
        'Nie udało się skontaktować z klientem.',
    ];
    private const array REFUND = [
        'Zwrot rozliczony.',
        'Zwrot środków zrealizowany w całości.',
        'Zwrot rozliczony po weryfikacji płatności.',
        'Zwrot zaksięgowany.',
    ];

    private function __construct()
    {
    }

    public static function cancellation(string $orderId): string
    {
        return self::pick(self::CANCELLATION, $orderId);
    }

    public static function refund(string $orderId): string
    {
        return self::pick(self::REFUND, $orderId);
    }

    /**
     * @param non-empty-list<string> $notes
     */
    private static function pick(array $notes, string $orderId): string
    {
        return $notes[crc32($orderId) % \count($notes)];
    }
}

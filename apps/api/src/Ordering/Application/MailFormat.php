<?php

declare(strict_types=1);

namespace App\Ordering\Application;

use App\Ordering\Application\View\OrderView;

/**
 * How the emails of Ordering write amounts and moments. Amounts as `1 234,56 zł` with plain spaces (a plain-text
 * email has no markup to keep the number together, and a no-break space may not survive a mail client); moments in
 * Warsaw time; the destination of an order as its lines.
 */
final class MailFormat
{
    private const string TIME_ZONE = 'Europe/Warsaw';

    public static function amount(int $grosze): string
    {
        return \sprintf('%s,%02d zł', number_format(intdiv($grosze, 100), 0, '', ' '), $grosze % 100);
    }

    /**
     * The heading and the lines of the shipping address or of the pickup point (docs/features/checkout-delivery/spec.md, D9).
     *
     * @return non-empty-list<string>
     */
    public static function destination(OrderView $order): array
    {
        $point = $order->pickupPoint;
        if (null !== $point) {
            return ['Punkt odbioru:', $point->name.' ('.$point->code.')', $point->street, $point->postalCode.' '.$point->city, 'Godziny otwarcia: '.$point->openingHours, 'Odbiera: '.$order->fullName];
        }
        $address = $order->shippingAddress;
        \assert(null !== $address);

        return ['Adres dostawy:', $order->fullName, $address->street, $address->postalCode.' '.$address->city];
    }

    public static function inWarsaw(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTimezone(new \DateTimeZone(self::TIME_ZONE));
    }
}

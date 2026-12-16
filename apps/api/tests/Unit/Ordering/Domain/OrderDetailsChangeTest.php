<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Domain;

use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\Contact;
use App\Ordering\Domain\EmailAddress;
use App\Ordering\Domain\InvalidOrderDetails;
use App\Ordering\Domain\OrderDetailsNotChangeable;
use App\Ordering\Domain\OrderPickupPoint;
use App\Ordering\Domain\ShippingAddress;
use App\Ordering\Domain\StaffActor;
use App\Tests\Unit\Ordering\OrderExamples;
use PHPUnit\Framework\TestCase;

/**
 * The correction of the details of an order by staff (docs/features/order-edit/spec.md, E1, E2, E4, E6): only the
 * changed fields go to the history, in the order of the panel, a correction without a change is none, and the order
 * takes it only before the shipment and with its personal data.
 */
final class OrderDetailsChangeTest extends TestCase
{
    private const string NOW = '2026-11-06 09:00:00+00:00';

    public function testOnlyTheChangedFieldsGoToTheHistoryWithTheirValuesBeforeAndAfter(): void
    {
        $order = OrderExamples::placed();
        $order->changeDetails(self::staff(), self::contact('Jan Nowak'), ShippingAddress::inPoland('Długa 1', '00-950', 'Kraków'), null, BillingDetails::of('person', 'Jan Nowak', null, 'Polna 2', '31-000', 'Kraków'), new \DateTimeImmutable(self::NOW));

        $changed = $order->changeDetails(self::staff(), self::contact('Jan Nowak'), ShippingAddress::inPoland('Długa 1', '00-950', 'Kraków'), null, null, new \DateTimeImmutable(self::NOW));

        self::assertTrue($changed);
        [$first, $second] = $order->detailsHistory();
        self::assertSame(['fullName', 'city', 'billingType', 'billingName', 'billingStreet', 'billingPostalCode', 'billingCity'], array_keys($first->changes()), 'in the order of the panel, without the fields that stayed');
        self::assertSame(['Jan Kowalski', 'Jan Nowak'], $first->changes()['fullName']);
        self::assertSame(['person', null], $second->changes()['billingType'], 'removed billing details have no value after');
        self::assertSame(['kc-staff-1', 'anna', self::NOW], [$second->actor()->staffId(), $second->actor()->username(), $second->occurredAt()->format('Y-m-d H:i:sP')]);
        self::assertNull($order->billingDetails());
        self::assertSame('Kraków', $order->shippingAddress()?->city());
    }

    public function testTheSameDetailsAreNoChange(): void
    {
        $order = OrderExamples::placed();

        $changed = $order->changeDetails(self::staff(), self::contact('Jan Kowalski'), ShippingAddress::inPoland('Długa 1', '00-950', 'Warszawa'), null, null, new \DateTimeImmutable(self::NOW));

        self::assertFalse($changed);
        self::assertSame([], $order->detailsHistory());
    }

    public function testACancelledOrderAndAnOrderWithoutItsPersonalDataTakeNoCorrection(): void
    {
        $cancelled = OrderExamples::placed();
        $cancelled->cancel(self::staff(), 'Brak towaru', new \DateTimeImmutable(self::NOW));
        $anonymized = OrderExamples::placed(anonymized: true);

        self::assertTrue(OrderExamples::placed()->detailsChangeable());
        self::assertFalse($cancelled->detailsChangeable());
        self::assertFalse($anonymized->detailsChangeable());
        foreach ([$cancelled, $anonymized] as $order) {
            try {
                $order->changeDetails(self::staff(), self::contact('Jan Nowak'), ShippingAddress::inPoland('Długa 1', '00-950', 'Kraków'), null, null, new \DateTimeImmutable(self::NOW));
                self::fail('A correction was taken.');
            } catch (OrderDetailsNotChangeable) {
                self::assertSame([], $order->detailsHistory());
            }
        }
    }

    public function testACourierOrderTakesAnAddressAndNoPoint(): void
    {
        $order = OrderExamples::placed();

        self::assertRefused('pickupPointId', static fn (): bool => $order->changeDetails(self::staff(), self::contact('Jan Kowalski'), ShippingAddress::inPoland('Długa 1', '00-950', 'Warszawa'), self::point(), null, new \DateTimeImmutable(self::NOW)));
        self::assertRefused('street', static fn (): bool => $order->changeDetails(self::staff(), self::contact('Jan Kowalski'), null, null, null, new \DateTimeImmutable(self::NOW)));
    }

    private static function assertRefused(string $field, \Closure $change): void
    {
        try {
            $change();
            self::fail('The details were taken.');
        } catch (InvalidOrderDetails $refused) {
            self::assertSame($field, $refused->field);
        }
    }

    private static function staff(): StaffActor
    {
        return StaffActor::of('kc-staff-1', 'anna');
    }

    private static function contact(string $fullName): Contact
    {
        return Contact::of(EmailAddress::fromString('jan@example.com'), $fullName, '600100200');
    }

    private static function point(): OrderPickupPoint
    {
        return OrderPickupPoint::of('KRA001', 'Punkt Kraków Rynek', 'Rynek Główny 1', '31-042', 'Kraków', 'pn–pt 8–20');
    }
}

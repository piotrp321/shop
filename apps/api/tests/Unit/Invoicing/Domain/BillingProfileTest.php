<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Domain;

use App\Invoicing\Domain\BillingProfile;
use App\Invoicing\Domain\InvalidBillingProfile;
use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\InvalidBillingDetails;
use App\Tests\Unit\Ordering\Domain\BillingDetailsTest;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

/**
 * The remembered billing details of a customer (docs/features/invoicing/spec.md, F4) have the rules of the billing
 * details of an order (F1). Each context keeps its own value object, so the cases of Ordering run here against both:
 * a change of one rule set without the other breaks this test.
 */
final class BillingProfileTest extends TestCase
{
    public function testACompanyKeepsItsNipAsTenDigitsAndTheTrimmedTextsLikeAnOrder(): void
    {
        $profile = BillingProfile::of('company', ' Firma Żółw sp. z o.o. ', '526-025-02-74', ' ul. Długa 1 ', ' 00-950 ', ' Warszawa ');
        $order = BillingDetails::of('company', ' Firma Żółw sp. z o.o. ', '526-025-02-74', ' ul. Długa 1 ', ' 00-950 ', ' Warszawa ');

        self::assertSame(
            [$order->type(), $order->name(), $order->nip(), $order->street(), $order->postalCode(), $order->city(), $order->country()],
            [$profile->type, $profile->name, $profile->nip, $profile->street, $profile->postalCode, $profile->city, $profile->country()],
        );
    }

    public function testAPersonHasNoNipAndABlankNipIsNone(): void
    {
        self::assertNull(BillingProfile::of('person', 'Anna Nowak', null, 'Długa 1', '00-950', 'Warszawa')->nip);
        self::assertNull(BillingProfile::of('person', 'Anna Nowak', " \u{A0}", 'Długa 1', '00-950', 'Warszawa')->nip);
    }

    #[DataProviderExternal(BillingDetailsTest::class, 'invalid')]
    public function testTheRulesAreThoseOfTheBillingDetailsOfAnOrder(string $type, string $name, ?string $nip, string $street, string $postalCode, string $city, string $field, string $message): void
    {
        try {
            BillingDetails::of($type, $name, $nip, $street, $postalCode, $city);
            self::fail('Ordering accepts the case.');
        } catch (InvalidBillingDetails $order) {
            self::assertSame([$field, $message], [$order->field, $order->getMessage()]);
        }
        try {
            BillingProfile::of($type, $name, $nip, $street, $postalCode, $city);
            self::fail('Expected InvalidBillingProfile.');
        } catch (InvalidBillingProfile $invalid) {
            self::assertSame([$field, $message], [$invalid->field, $invalid->getMessage()]);
        }
    }

    public function testTheStoredDetailsAreKeptAsTheyAre(): void
    {
        self::assertSame(' Firma ', BillingProfile::stored('company', ' Firma ', '5260250274', 'Długa 1', '00-950', 'Warszawa')->name);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Domain;

use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\Contact;
use App\Ordering\Domain\EmailAddress;
use App\Ordering\Domain\InvalidBillingDetails;
use App\Ordering\Domain\RequestFingerprint;
use App\Ordering\Domain\ShippingAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BillingDetailsTest extends TestCase
{
    public function testACompanyKeepsItsNipAsTenDigitsAndTheTrimmedTexts(): void
    {
        $billing = BillingDetails::of('company', ' Firma Żółw sp. z o.o. ', '526-025-02-74', ' ul. Długa 1 ', ' 00-950 ', ' Warszawa ');

        self::assertSame(BillingDetails::COMPANY, $billing->type());
        self::assertSame('Firma Żółw sp. z o.o.', $billing->name());
        self::assertSame('5260250274', $billing->nip());
        self::assertSame('ul. Długa 1', $billing->street());
        self::assertSame('00-950', $billing->postalCode());
        self::assertSame('Warszawa', $billing->city());
        self::assertSame('PL', $billing->country());
    }

    public function testAPersonHasNoNip(): void
    {
        $billing = BillingDetails::of('person', 'Anna Nowak', null, 'Długa 1', '00-950', 'Warszawa');

        self::assertSame(BillingDetails::PERSON, $billing->type());
        self::assertNull($billing->nip());
        self::assertSame('Anna Nowak', BillingDetails::of('person', 'Anna Nowak', '  ', 'Długa 1', '00-950', 'Warszawa')->name());
    }

    /**
     * @return iterable<string, array{string, string, ?string, string, string, string, string, string}>
     */
    public static function invalid(): iterable
    {
        yield 'unknown type' => ['firm', 'Firma', '5260250274', 'Długa 1', '00-950', 'Warszawa', 'type', 'Wybierz firmę albo osobę prywatną.'];
        yield 'company without a NIP' => ['company', 'Firma', null, 'Długa 1', '00-950', 'Warszawa', 'nip', 'NIP jest wymagany dla firmy.'];
        yield 'company with a blank NIP' => ['company', 'Firma', ' ', 'Długa 1', '00-950', 'Warszawa', 'nip', 'NIP jest wymagany dla firmy.'];
        yield 'NIP of nine digits' => ['company', 'Firma', '526025027', 'Długa 1', '00-950', 'Warszawa', 'nip', 'NIP musi mieć 10 cyfr.'];
        yield 'NIP with a letter' => ['company', 'Firma', '526025027A', 'Długa 1', '00-950', 'Warszawa', 'nip', 'NIP musi mieć 10 cyfr.'];
        yield 'NIP with a wrong checksum' => ['company', 'Firma', '5260250275', 'Długa 1', '00-950', 'Warszawa', 'nip', 'NIP ma niepoprawną sumę kontrolną.'];
        yield 'NIP of zeros' => ['company', 'Firma', '0000000000', 'Długa 1', '00-950', 'Warszawa', 'nip', 'NIP nie może zaczynać się od 0 ani mieć zer na drugiej i trzeciej pozycji.'];
        yield 'NIP with 00 after the first digit and the checksum (the KSeF refuses it)' => ['company', 'Firma', '700-743-56-73', 'Długa 1', '00-950', 'Warszawa', 'nip', 'NIP nie może zaczynać się od 0 ani mieć zer na drugiej i trzeciej pozycji.'];
        yield 'NIP with a 0 first and the checksum' => ['company', 'Firma', '0123456789', 'Długa 1', '00-950', 'Warszawa', 'nip', 'NIP nie może zaczynać się od 0 ani mieć zer na drugiej i trzeciej pozycji.'];
        yield 'NIP with a control character' => ['company', 'Firma', "5260250274\u{0}", 'Długa 1', '00-950', 'Warszawa', 'nip', 'NIP musi mieć 10 cyfr.'];
        yield 'person with a NIP' => ['person', 'Anna Nowak', '5260250274', 'Długa 1', '00-950', 'Warszawa', 'nip', 'Osoba prywatna nie podaje NIP.'];
        yield 'no name' => ['company', " \u{A0} ", '5260250274', 'Długa 1', '00-950', 'Warszawa', 'name', 'Nazwa albo imię i nazwisko są wymagane.'];
        yield 'name too long' => ['company', str_repeat('a', 201), '5260250274', 'Długa 1', '00-950', 'Warszawa', 'name', 'Nazwa albo imię i nazwisko mogą mieć najwyżej 200 znaków.'];
        yield 'name with a control character' => ['person', "Anna\u{2028}Nowak", null, 'Długa 1', '00-950', 'Warszawa', 'name', 'Nazwa albo imię i nazwisko zawierają niedozwolone znaki.'];
        yield 'no street' => ['person', 'Anna Nowak', null, '', '00-950', 'Warszawa', 'street', 'Ulica i numer są wymagane.'];
        yield 'street too long' => ['person', 'Anna Nowak', null, str_repeat('ś', 101), '00-950', 'Warszawa', 'street', 'Ulica i numer mogą mieć najwyżej 100 znaków.'];
        yield 'wrong postal code' => ['person', 'Anna Nowak', null, 'Długa 1', '00950', 'Warszawa', 'postalCode', 'Podaj kod pocztowy w formacie 00-000.'];
        yield 'no postal code' => ['person', 'Anna Nowak', null, 'Długa 1', ' ', 'Warszawa', 'postalCode', 'Kod pocztowy jest wymagany.'];
        yield 'city with a control character' => ['person', 'Anna Nowak', null, 'Długa 1', '00-950', "War\u{1}szawa", 'city', 'Miejscowość zawiera niedozwolone znaki.'];
        yield 'city too long' => ['person', 'Anna Nowak', null, 'Długa 1', '00-950', str_repeat('ł', 61), 'city', 'Miejscowość może mieć najwyżej 60 znaków.'];
    }

    #[DataProvider('invalid')]
    public function testInvalidDetailsAreRefusedAtTheirField(string $type, string $name, ?string $nip, string $street, string $postalCode, string $city, string $field, string $message): void
    {
        try {
            BillingDetails::of($type, $name, $nip, $street, $postalCode, $city);
            self::fail('Expected InvalidBillingDetails.');
        } catch (InvalidBillingDetails $invalid) {
            self::assertSame($field, $invalid->field);
            self::assertSame($message, $invalid->getMessage());
        }
    }

    public function testTheStoredDetailsAreKeptAsTheyAre(): void
    {
        $billing = BillingDetails::stored('company', ' Firma ', '5260250274', 'Długa 1', '00-950', 'Warszawa');

        self::assertSame(' Firma ', $billing->name());
    }

    public function testTheFingerprintTakesTheDetailsOnlyWhenTheRequestHasThem(): void
    {
        $contact = Contact::of(EmailAddress::fromString('ewa@example.com'), 'Ewa Nowak', '600100200');
        $address = ShippingAddress::inPoland('Długa 1', '00-950', 'Kraków');
        $without = RequestFingerprint::of('customer:kc-1', $contact, $address, 1230);
        $company = RequestFingerprint::of('customer:kc-1', $contact, $address, 1230, billingDetails: BillingDetails::of('company', 'Firma', '5260250274', 'Długa 1', '00-950', 'Kraków'));

        // The fingerprint of a request without billing details is the one of the time before them.
        self::assertSame('9f0158a7b6885bdb4b212f3264553fec5a459190bf551e9b57b019e5c60bd54f', $without->toString());
        self::assertFalse($without->equals($company));
        self::assertTrue($company->equals(RequestFingerprint::of('customer:kc-1', $contact, $address, 1230, billingDetails: BillingDetails::of('company', ' Firma ', '526 025 02 74', 'Długa 1', '00-950', 'Kraków'))));
        self::assertFalse($company->equals(RequestFingerprint::of('customer:kc-1', $contact, $address, 1230, billingDetails: BillingDetails::of('company', 'Firma', '1234563218', 'Długa 1', '00-950', 'Kraków'))));
        self::assertFalse($company->equals(RequestFingerprint::of('customer:kc-1', $contact, $address, 1230, billingDetails: BillingDetails::of('person', 'Firma', null, 'Długa 1', '00-950', 'Kraków'))));
    }
}

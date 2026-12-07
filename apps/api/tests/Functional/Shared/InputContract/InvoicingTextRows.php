<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Tests\Support\Security\TestTokenFactory;

/**
 * Rows of the contract of texts of the operations of Invoicing (TextRow): the remembered billing details of the
 * customer (docs/features/invoicing/spec.md, F4), the rules of `billingDetails` of an order (OrderingTextRows).
 */
final class InvoicingTextRows
{
    private const string CHANGE = 'PUT /api/v1/me/billing-details';
    private const string PROFILE = 'SELECT %s FROM invoicing_billing_profile WHERE customer_id = :customer';
    private const string POSTAL_CODE = 'Podaj kod pocztowy w formacie 00-000.';
    private const string NIP = 'NIP musi mieć 10 cyfr.';

    /**
     * @return iterable<TextRow>
     */
    public static function all(): iterable
    {
        $customer = InputCase::CUSTOMER;
        $fixture = InputContractFixtures::NONE;
        $body = ['type' => 'company', 'name' => 'Firma Żółw sp. z o.o.', 'nip' => '5260250274', 'street' => 'ul. Długa 1', 'postalCode' => '00-950', 'city' => 'Kraków'];
        $stored = static fn (string $column): \Closure => TextRow::column(\sprintf(self::PROFILE, $column), ['customer' => TestTokenFactory::CUSTOMER_ID]);

        yield TextRow::required(self::CHANGE, $customer, $fixture, 'name', 'Firma Żółw', $body,
            empty: 'Nazwa albo imię i nazwisko są wymagane.',
            forbidden: 'Nazwa albo imię i nazwisko zawierają niedozwolone znaki.',
            wrongType: 'Nazwa albo imię i nazwisko są wymagane.',
            stored: $stored('name'));
        yield TextRow::required(self::CHANGE, $customer, $fixture, 'street', 'ul. Długa 1', $body,
            empty: 'Ulica i numer są wymagane.',
            forbidden: 'Ulica i numer zawierają niedozwolone znaki.',
            wrongType: 'Ulica i numer są wymagane.',
            stored: $stored('street'));
        yield TextRow::required(self::CHANGE, $customer, $fixture, 'city', 'Kraków', $body,
            empty: 'Miejscowość jest wymagana.',
            forbidden: 'Miejscowość zawiera niedozwolone znaki.',
            wrongType: 'Miejscowość jest wymagana.',
            stored: $stored('city'));
        yield TextRow::format(self::CHANGE, $customer, $fixture, 'postalCode', $body,
            empty: 'Kod pocztowy jest wymagany.',
            forbidden: self::POSTAL_CODE,
            wrongType: self::POSTAL_CODE,
            cases: self::postalCodeCases(),
            stored: $stored('postal_code'));
        yield TextRow::format(self::CHANGE, $customer, $fixture, 'nip', $body,
            empty: 'NIP jest wymagany dla firmy.',
            forbidden: self::NIP,
            wrongType: self::NIP,
            cases: self::nipCases(),
            stored: $stored('nip'));
    }

    /**
     * The NIP of a company: ten digits with the checksum, spaces and hyphens between them removed, the edges trimmed
     * by T2.
     *
     * @return list<array{string, string, int, string}>
     */
    private static function nipCases(): array
    {
        return [
            ['5260250274', '5260250274', 200, '5260250274'],
            ['with hyphens', '526-025-02-74', 200, '5260250274'],
            ['with ASCII spaces', ' 526 025 02 74 ', 200, '5260250274'],
            ['between U+00A0', "\u{A0}5260250274\u{A0}", 200, '5260250274'],
            ['between U+200B', "\u{200B}5260250274\u{200B}", 200, '5260250274'],
            ['wrong checksum', '5260250275', 422, 'NIP ma niepoprawną sumę kontrolną.'],
            ['zeros', '0000000000', 422, 'NIP ma niepoprawną sumę kontrolną.'],
            ['nine digits', '526025027', 422, self::NIP],
            ['PL prefix', 'PL5260250274', 422, self::NIP],
            ['U+00A0 inside', "526\u{A0}0250274", 422, self::NIP],
            ['full-width digit', "\u{FF15}260250274", 422, self::NIP],
        ];
    }

    /**
     * @return list<array{string, string, int, string}>
     */
    private static function postalCodeCases(): array
    {
        $format = self::POSTAL_CODE;

        return [
            ['00-950', '00-950', 200, '00-950'],
            ['00-950 between ASCII spaces', ' 00-950 ', 200, '00-950'],
            ['00-950 between U+00A0', "\u{A0}00-950\u{A0}", 200, '00-950'],
            ['00-950 between U+200B', "\u{200B}00-950\u{200B}", 200, '00-950'],
            ['00-950 after U+FEFF', "\u{FEFF}00-950", 200, '00-950'],
            ['00-, U+00A0, 950', "00-\u{A0}950", 422, $format],
            ['00-, U+009F, 950', "00-\u{9F}950", 422, $format],
            ['00950', '00950', 422, $format],
            ['00 950', '00 950', 422, $format],
            ['00, U+2013, 950', "00\u{2013}950", 422, $format],
            ['00-9500', '00-9500', 422, $format],
        ];
    }
}

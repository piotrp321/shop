<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Tests\Support\Security\TestTokenFactory;

/**
 * Rows of the contract of texts of the operations of Customer (TextRow): the saved addresses of the customer
 * (docs/features/checkout-delivery/spec.md), with the rules of the contact and the address of an order (OrderingTextRows).
 */
final class CustomerTextRows
{
    private const string ADD = 'POST /api/v1/me/addresses';
    private const string CHANGE = 'PUT /api/v1/me/addresses/{addressId}';
    /** The address the operation wrote last: the only one after an addition, the fixture one after a change. */
    private const string NEWEST = 'SELECT %s FROM customer_address WHERE customer_id = :customer ORDER BY created_at DESC, id DESC LIMIT 1';
    private const string PHONE = 'Podaj 9-cyfrowy numer telefonu.';
    private const string POSTAL_CODE = 'Podaj kod pocztowy w formacie 00-000.';

    /**
     * @return iterable<TextRow>
     */
    public static function all(): iterable
    {
        $customer = InputCase::CUSTOMER;
        $body = ['fullName' => 'Jan Kowalski', 'phone' => '600100200', 'street' => 'ul. Długa 5/3', 'postalCode' => '00-950', 'city' => 'Warszawa'];
        $stored = static fn (string $column): \Closure => TextRow::column(\sprintf(self::NEWEST, $column), ['customer' => TestTokenFactory::CUSTOMER_ID]);

        foreach ([self::ADD => InputContractFixtures::NONE, self::CHANGE => 'customerAddress'] as $operation => $fixture) {
            yield TextRow::required($operation, $customer, $fixture, 'fullName', 'Jan Kowalski', $body,
                empty: 'Imię i nazwisko są wymagane.',
                forbidden: 'Imię i nazwisko zawierają niedozwolone znaki.',
                wrongType: 'Imię i nazwisko są wymagane.',
                stored: $stored('full_name'));
            yield TextRow::format($operation, $customer, $fixture, 'phone', $body,
                empty: 'Numer telefonu jest wymagany.',
                forbidden: self::PHONE,
                wrongType: self::PHONE,
                cases: self::answered(OrderingTextRows::phoneCases(), $operation),
                stored: $stored('phone'));
            yield TextRow::required($operation, $customer, $fixture, 'street', 'ul. Długa 5/3', $body,
                empty: 'Ulica i numer są wymagane.',
                forbidden: 'Ulica i numer zawierają niedozwolone znaki.',
                wrongType: 'Ulica i numer są wymagane.',
                stored: $stored('street'));
            yield TextRow::format($operation, $customer, $fixture, 'postalCode', $body,
                empty: 'Kod pocztowy jest wymagany.',
                forbidden: self::POSTAL_CODE,
                wrongType: self::POSTAL_CODE,
                cases: self::answered(OrderingTextRows::postalCodeCases(), $operation),
                stored: $stored('postal_code'));
            yield TextRow::required($operation, $customer, $fixture, 'city', 'Warszawa', $body,
                empty: 'Miejscowość jest wymagana.',
                forbidden: 'Miejscowość zawiera niedozwolone znaki.',
                wrongType: 'Miejscowość jest wymagana.',
                stored: $stored('city'));
        }
    }

    /**
     * The cases of an order (201) as a change answers them (200).
     *
     * @param list<array{string, string, int, string}> $cases
     *
     * @return list<array{string, string, int, string}>
     */
    private static function answered(array $cases, string $operation): array
    {
        return self::CHANGE === $operation
            ? array_map(static fn (array $case): array => [$case[0], $case[1], 201 === $case[2] ? 200 : $case[2], $case[3]], $cases)
            : $cases;
    }
}

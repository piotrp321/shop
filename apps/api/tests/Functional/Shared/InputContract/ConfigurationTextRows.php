<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

/**
 * Rows of the contract of texts of the operations of Configuration (TextRow): the seller of the settings of the shop.
 * The settings are one row at version 1 in every test (the migration creates it, the transaction of the test rolls
 * the change back).
 */
final class ConfigurationTextRows
{
    private const string REVISE = 'PUT /api/v1/admin/shop-settings';
    private const string SETTINGS = 'SELECT %s FROM configuration_shop_settings WHERE id = 1';
    private const string NIP = 'NIP musi mieć 10 cyfr i poprawną sumę kontrolną.';
    private const string TAX_OFFICE_CODE = 'NIP nie może zaczynać się od 0 ani mieć zer na drugiej i trzeciej pozycji.';
    private const string POSTAL_CODE = 'Kod pocztowy musi mieć format 00-000.';

    /**
     * @return iterable<TextRow>
     */
    public static function all(): iterable
    {
        $staff = InputCase::STAFF;
        $fixture = InputContractFixtures::NONE;
        $body = [
            'sellerName' => 'Sklep Żółw sp. z o.o.',
            'sellerNip' => '5260250274',
            'sellerStreet' => 'ul. Długa 5/3',
            'sellerPostalCode' => '00-950',
            'sellerCity' => 'Łódź',
            'ksefEnabled' => true,
            'ksefSimulateRejections' => false,
            'version' => 1,
        ];

        yield TextRow::required(self::REVISE, $staff, $fixture, 'sellerName', 'Sklep Żółw sp. z o.o.', $body,
            empty: 'Nazwa sprzedawcy jest wymagana.',
            forbidden: 'Nazwa sprzedawcy zawiera niedozwolone znaki.',
            wrongType: 'Nazwa sprzedawcy jest wymagana.',
            stored: TextRow::column(\sprintf(self::SETTINGS, 'seller_name'), []));
        yield TextRow::required(self::REVISE, $staff, $fixture, 'sellerStreet', 'ul. Długa 5/3', $body,
            empty: 'Ulica jest wymagana.',
            forbidden: 'Ulica zawiera niedozwolone znaki.',
            wrongType: 'Ulica jest wymagana.',
            stored: TextRow::column(\sprintf(self::SETTINGS, 'seller_street'), []));
        yield TextRow::required(self::REVISE, $staff, $fixture, 'sellerCity', 'Łódź', $body,
            empty: 'Miejscowość jest wymagana.',
            forbidden: 'Miejscowość zawiera niedozwolone znaki.',
            wrongType: 'Miejscowość jest wymagana.',
            stored: TextRow::column(\sprintf(self::SETTINGS, 'seller_city'), []));
        yield TextRow::format(self::REVISE, $staff, $fixture, 'sellerNip', $body,
            empty: self::NIP,
            forbidden: self::NIP,
            wrongType: self::NIP,
            cases: self::nipCases(),
            stored: TextRow::column(\sprintf(self::SETTINGS, 'seller_nip'), []));
        yield TextRow::format(self::REVISE, $staff, $fixture, 'sellerPostalCode', $body,
            empty: self::POSTAL_CODE,
            forbidden: self::POSTAL_CODE,
            wrongType: self::POSTAL_CODE,
            cases: self::postalCodeCases(),
            stored: TextRow::column(\sprintf(self::SETTINGS, 'seller_postal_code'), []));
    }

    /**
     * The NIP: ten digits with the checksum, spaces and hyphens between them removed, the edges trimmed by T2.
     *
     * @return list<array{string, string, int, string}>
     */
    private static function nipCases(): array
    {
        $format = self::NIP;

        return [
            ['5260250274', '5260250274', 200, '5260250274'],
            ['with hyphens', '526-025-02-74', 200, '5260250274'],
            ['with ASCII spaces', ' 526 025 02 74 ', 200, '5260250274'],
            ['between U+00A0', "\u{A0}5260250274\u{A0}", 200, '5260250274'],
            ['between U+200B', "\u{200B}5260250274\u{200B}", 200, '5260250274'],
            ['wrong checksum', '5260250275', 422, $format],
            ['nine digits', '526025027', 422, $format],
            ['PL prefix', 'PL5260250274', 422, $format],
            ['U+00A0 inside', "526\u{A0}0250274", 422, $format],
            ['full-width digit', "\u{FF15}260250274", 422, $format],
            ['zeros', '0000000000', 422, self::TAX_OFFICE_CODE],
            ['no tax office code', '700-743-56-73', 422, self::TAX_OFFICE_CODE],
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
            ['between ASCII spaces', ' 00-950 ', 200, '00-950'],
            ['between U+00A0', "\u{A0}00-950\u{A0}", 200, '00-950'],
            ['00950', '00950', 422, $format],
            ['00, U+2013, 950', "00\u{2013}950", 422, $format],
            ['00-9500', '00-9500', 422, $format],
        ];
    }
}

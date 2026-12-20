<?php

declare(strict_types=1);

namespace App\Tests\Unit\Configuration\Domain;

use App\Configuration\Domain\InvalidShopSettings;
use App\Configuration\Domain\KsefSettings;
use App\Configuration\Domain\SellerDetails;
use App\Configuration\Domain\ShopSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The business settings of the shop (docs/features/invoicing/spec.md, "Configuration" and C1): the seller of the
 * invoices and the settings of the KSeF fake, each value refused with a Polish message at its field.
 */
final class ShopSettingsTest extends TestCase
{
    public function testTheSellerIsTrimmedAndTheNumberIsItsDigits(): void
    {
        $seller = SellerDetails::of("  Sklep Demo sp. z o.o.\u{A0}", '123-456-32-18', ' ul. Prosta 1/2 ', '00-001', "\u{3000}Warszawa ");

        self::assertSame(['Sklep Demo sp. z o.o.', '1234563218', 'ul. Prosta 1/2', '00-001', 'Warszawa', 'PL'], [$seller->name(), $seller->nip(), $seller->street(), $seller->postalCode(), $seller->city(), $seller->country()]);
    }

    /**
     * @return iterable<string, array{array{string, string, string, string, string}, string, string}>
     */
    public static function invalidSellers(): iterable
    {
        $valid = ['Sklep Demo', '1234563218', 'ul. Prosta 1', '00-001', 'Warszawa'];

        yield 'blank name' => [[" \u{A0}", ...\array_slice($valid, 1)], 'sellerName', 'Nazwa sprzedawcy jest wymagana.'];
        yield 'long name' => [[str_repeat('ą', 201), ...\array_slice($valid, 1)], 'sellerName', 'Nazwa sprzedawcy może mieć najwyżej 200 znaków.'];
        yield 'control character in the name' => [["Sklep\u{0}", ...\array_slice($valid, 1)], 'sellerName', 'Nazwa sprzedawcy zawiera niedozwolone znaki.'];
        yield 'line separator in the name' => [["Sklep\u{2028}Demo", ...\array_slice($valid, 1)], 'sellerName', 'Nazwa sprzedawcy zawiera niedozwolone znaki.'];
        yield 'wrong checksum' => [[$valid[0], '1234563219', ...\array_slice($valid, 2)], 'sellerNip', 'NIP musi mieć 10 cyfr i poprawną sumę kontrolną.'];
        yield 'no tax office code, a valid checksum' => [[$valid[0], '7007435673', ...\array_slice($valid, 2)], 'sellerNip', 'NIP nie może zaczynać się od 0 ani mieć zer na drugiej i trzeciej pozycji.'];
        yield 'blank number' => [[$valid[0], ' ', ...\array_slice($valid, 2)], 'sellerNip', 'NIP musi mieć 10 cyfr i poprawną sumę kontrolną.'];
        yield 'blank street' => [[$valid[0], $valid[1], '', $valid[3], $valid[4]], 'sellerStreet', 'Ulica jest wymagana.'];
        yield 'long street' => [[$valid[0], $valid[1], str_repeat('a', 101), $valid[3], $valid[4]], 'sellerStreet', 'Ulica może mieć najwyżej 100 znaków.'];
        yield 'control character in the street' => [[$valid[0], $valid[1], "ul.\u{7}Prosta", $valid[3], $valid[4]], 'sellerStreet', 'Ulica zawiera niedozwolone znaki.'];
        yield 'postal code without hyphen' => [[$valid[0], $valid[1], $valid[2], '00001', $valid[4]], 'sellerPostalCode', 'Kod pocztowy musi mieć format 00-000.'];
        yield 'blank postal code' => [[$valid[0], $valid[1], $valid[2], "\u{A0}", $valid[4]], 'sellerPostalCode', 'Kod pocztowy musi mieć format 00-000.'];
        yield 'full width postal code' => [[$valid[0], $valid[1], $valid[2], '００-００１', $valid[4]], 'sellerPostalCode', 'Kod pocztowy musi mieć format 00-000.'];
        yield 'blank city' => [[$valid[0], $valid[1], $valid[2], $valid[3], "\u{200B}"], 'sellerCity', 'Miejscowość jest wymagana.'];
        yield 'long city' => [[$valid[0], $valid[1], $valid[2], $valid[3], str_repeat('ż', 61)], 'sellerCity', 'Miejscowość może mieć najwyżej 60 znaków.'];
        yield 'control character in the city' => [[$valid[0], $valid[1], $valid[2], $valid[3], "Warszawa\u{85}"], 'sellerCity', 'Miejscowość zawiera niedozwolone znaki.'];
    }

    /**
     * @param array{string, string, string, string, string} $values
     */
    #[DataProvider('invalidSellers')]
    public function testAnInvalidSellerIsRefusedAtItsField(array $values, string $field, string $message): void
    {
        try {
            SellerDetails::of(...$values);
            self::fail('The seller was accepted.');
        } catch (InvalidShopSettings $refused) {
            self::assertSame([$field, $message], [$refused->field, $refused->getMessage()]);
        }
    }

    public function testARevisionChangesTheSettingsAndTheVersion(): void
    {
        $settings = ShopSettings::reconstitute(SellerDetails::of('Sklep Demo', '1234563218', 'ul. Prosta 1', '00-001', 'Warszawa'), new KsefSettings(true, false), 3);
        $seller = SellerDetails::of('Sklep Nowy', '5260250274', 'ul. Krzywa 2', '30-001', 'Kraków');

        $settings->revise($seller, new KsefSettings(false, true));

        self::assertSame($seller, $settings->seller());
        self::assertEquals(new KsefSettings(false, true), $settings->ksef());
        self::assertSame(4, $settings->version());
    }
}

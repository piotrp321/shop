<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\UI\Http\WarehouseBodyRules;

/**
 * Rows of the contract of texts of the operations of Inventory (TextRow): the note of a correction of the stock and of
 * a receipt and of a stock transfer, a text of lines (a tab, a line feed and a carriage return are allowed), the name of a warehouse, and the
 * phrase of the list of stocks.
 */
final class InventoryTextRows
{
    private const string CORRECT = 'POST /api/v1/admin/variants/{variantId}/stock/corrections';
    private const string RECEIVE = 'POST /api/v1/admin/variants/{variantId}/stock/receipts';
    private const string NOTE = 'Notatka nie może zawierać znaków sterujących (poza tabulatorem i końcem wiersza).';
    private const string NOTE_TYPE = 'Notatka musi być tekstem.';
    private const string NOTE_OF_OTHER = 'Przy powodzie „inne” notatka jest wymagana.';
    /** The tab, the line feed and the carriage return of T1 a note allows. */
    private const string ALLOWED = "\t\n\r";
    /** The note a staff member wrote, not the seed receipt of the fixture. */
    private const string CORRECTION_NOTE = "SELECT note FROM inventory_stock_movement WHERE variant_id = :variantId AND type = 'correction'";
    private const string WAREHOUSE_NAME = 'Nazwa magazynu musi mieć od 1 do 100 znaków, bez znaków sterujących.';
    private const array NO_CONTACT = ['street' => null, 'postalCode' => null, 'city' => null, 'contactPerson' => null, 'email' => null, 'phone' => null];
    private const string RECEIPT_NOTE = "SELECT note FROM inventory_stock_movement WHERE variant_id = :variantId AND type = 'receipt' AND source = 'staff'";

    /**
     * @return iterable<TextRow>
     */
    public static function all(): iterable
    {
        $staff = InputCase::STAFF;
        $variant = ['variantId' => '{variantId}'];

        // The fixture `variant` has a stock of 5 units at version 1.
        $correction = ['warehouseId' => Warehouse::MAIN_ID, 'physical' => 7, 'version' => 1, 'reason' => 'damage', 'note' => 'Inwentaryzacja roczna'];

        yield TextRow::optional(self::CORRECT, $staff, 'variant', 'note', 'Inwentaryzacja roczna', $correction,
            noValue: null,
            forbidden: self::NOTE,
            wrongType: self::NOTE_TYPE,
            stored: TextRow::column(self::CORRECTION_NOTE, $variant),
            allowed: self::ALLOWED);
        yield TextRow::required(self::CORRECT, $staff, 'variant', 'note', 'Inwentaryzacja roczna', [...$correction, 'reason' => 'other'],
            empty: self::NOTE_OF_OTHER,
            forbidden: self::NOTE,
            wrongType: self::NOTE_TYPE,
            stored: TextRow::column(self::CORRECTION_NOTE, $variant),
            allowed: self::ALLOWED);
        yield TextRow::optional(self::RECEIVE, $staff, 'variant', 'note', 'Dostawa od Biegam sp. z o.o.', ['warehouseId' => Warehouse::MAIN_ID, 'quantity' => 5, 'note' => 'Dostawa od Biegam sp. z o.o.'],
            noValue: null,
            forbidden: self::NOTE,
            wrongType: self::NOTE_TYPE,
            stored: TextRow::column(self::RECEIPT_NOTE, $variant),
            allowed: self::ALLOWED,
            headers: ['Idempotency-Key' => '{idempotencyKey}']);

        yield TextRow::optional('POST /api/v1/admin/stock-transfers', $staff, 'transfer', 'note', 'Uzupełnienie Gdańska',
            ['sourceWarehouseId' => Warehouse::MAIN_ID, 'destinationWarehouseId' => '{warehouseId}', 'note' => 'Uzupełnienie Gdańska', 'lines' => [['variantId' => '{variantId}', 'quantity' => 1]]],
            noValue: null,
            forbidden: self::NOTE,
            wrongType: self::NOTE_TYPE,
            stored: TextRow::column('SELECT note FROM inventory_stock_transfer WHERE id = :id', ['id' => '{response.transferId}']),
            allowed: self::ALLOWED,
            headers: ['Idempotency-Key' => '{idempotencyKey}']);

        yield TextRow::required('POST /api/v1/admin/warehouses', $staff, InputContractFixtures::NONE, 'name', 'Magazyn Warszawa', ['code' => 'WAW-1', 'name' => null, 'priority' => 10, ...self::NO_CONTACT],
            empty: self::WAREHOUSE_NAME,
            forbidden: self::WAREHOUSE_NAME,
            wrongType: WarehouseBodyRules::NAME,
            stored: TextRow::column('SELECT name FROM inventory_warehouse WHERE id = :id', ['id' => '{response.warehouseId}']));
        yield TextRow::required('PUT /api/v1/admin/warehouses/{id}', $staff, 'warehouse', 'name', 'Magazyn Warszawa', ['name' => null, 'priority' => 10, ...self::NO_CONTACT, 'version' => 1],
            empty: self::WAREHOUSE_NAME,
            forbidden: self::WAREHOUSE_NAME,
            wrongType: WarehouseBodyRules::NAME,
            stored: TextRow::column('SELECT name FROM inventory_warehouse WHERE id = :id', ['id' => '{id}']));

        yield from self::warehouseContacts($staff);

        yield from self::phrases();
    }

    /**
     * The optional address and contact texts of a warehouse (a text empty by T3 is none), on its create and its change.
     *
     * @param InputCase::STAFF $staff
     *
     * @return iterable<TextRow>
     */
    private static function warehouseContacts(string $staff): iterable
    {
        $operations = [
            ['POST /api/v1/admin/warehouses', InputContractFixtures::NONE, ['code' => 'WAW-1', 'name' => 'Magazyn Warszawa', 'priority' => 10, ...self::NO_CONTACT], 'SELECT %s FROM inventory_warehouse WHERE id = :id', '{response.warehouseId}'],
            ['PUT /api/v1/admin/warehouses/{id}', 'warehouse', ['name' => 'Magazyn Warszawa', 'priority' => 10, ...self::NO_CONTACT, 'version' => 1], 'SELECT %s FROM inventory_warehouse WHERE id = :id', '{id}'],
        ];
        // field, column, sample, the message of a forbidden character, the message of a wrong type, whether the common preserved texts fit
        $fields = [
            ['street', 'street', 'ul. Zakopiańska 62', 'Ulica i numer mogą mieć do 200 znaków, bez znaków sterujących.', WarehouseBodyRules::STREET, true],
            ['postalCode', 'postal_code', '30-418', 'Kod pocztowy może mieć do 20 znaków, bez znaków sterujących.', WarehouseBodyRules::POSTAL_CODE, true],
            ['city', 'city', 'Kraków', 'Miejscowość może mieć do 100 znaków, bez znaków sterujących.', WarehouseBodyRules::CITY, true],
            ['contactPerson', 'contact_person', 'Marek Nowicki', 'Osoba kontaktowa może mieć do 100 znaków, bez znaków sterujących.', WarehouseBodyRules::CONTACT_PERSON, true],
            ['email', 'email', 'Magazyn@Sklep.example', 'Adres e-mail musi być poprawnym adresem do 254 znaków.', WarehouseBodyRules::EMAIL, false],
            ['phone', 'phone', '+48 (12) 555-01-02', 'Telefon może mieć do 30 znaków: cyfry, spacje oraz znaki „+”, „-”, „(” i „)”.', WarehouseBodyRules::PHONE, false],
        ];
        foreach ($operations as [$operation, $fixture, $body, $sql, $id]) {
            foreach ($fields as [$field, $column, $sample, $forbidden, $wrongType, $free]) {
                yield TextRow::optional($operation, $staff, $fixture, $field, $sample, $body,
                    noValue: null,
                    forbidden: $forbidden,
                    wrongType: $wrongType,
                    stored: TextRow::column(\sprintf($sql, $column), ['id' => $id]),
                    preserved: $free ? null : []);
            }
        }
    }

    /**
     * @return iterable<TextRow>
     */
    private static function phrases(): iterable
    {
        yield TextRow::phrase('GET /api/v1/admin/stock', InputCase::STAFF, 'indexedProduct', 'namiot', ValidatorRows::tooShort(2), 'Szukana fraza zawiera niedozwolone znaki.',
            phrase: '{productName}', record: '{productId}', items: 'items', id: 'productId', count: 'total');
    }
}

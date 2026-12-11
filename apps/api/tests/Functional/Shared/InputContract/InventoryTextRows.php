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

        yield TextRow::required('POST /api/v1/admin/warehouses', $staff, InputContractFixtures::NONE, 'name', 'Magazyn Warszawa', ['code' => 'WAW-1', 'name' => null, 'priority' => 10],
            empty: self::WAREHOUSE_NAME,
            forbidden: self::WAREHOUSE_NAME,
            wrongType: WarehouseBodyRules::NAME,
            stored: TextRow::column('SELECT name FROM inventory_warehouse WHERE id = :id', ['id' => '{response.warehouseId}']));
        yield TextRow::required('PUT /api/v1/admin/warehouses/{id}', $staff, 'warehouse', 'name', 'Magazyn Warszawa', ['name' => null, 'priority' => 10, 'version' => 1],
            empty: self::WAREHOUSE_NAME,
            forbidden: self::WAREHOUSE_NAME,
            wrongType: WarehouseBodyRules::NAME,
            stored: TextRow::column('SELECT name FROM inventory_warehouse WHERE id = :id', ['id' => '{id}']));

        yield from self::phrases();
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

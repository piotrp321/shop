<?php

declare(strict_types=1);

namespace App\Inventory\Application\Audit;

use App\Inventory\Application\Port\DescribedVariant;
use App\Inventory\Domain\Transfer\StockTransfer;
use App\Inventory\Domain\Transfer\TransferLine;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resources of Inventory (docs/features/audit-log/spec.md, "Zakres audytu (D1)"): a warehouse, the stock of
 * a variant (a receipt or a correction in one warehouse) and a stock transfer. The movements keep their own history.
 */
final class InventoryAudit
{
    public const string WAREHOUSE = 'warehouse';
    public const string VARIANT_STOCK = 'variant_stock';
    public const string STOCK_TRANSFER = 'stock_transfer';

    public const string RECEIVED = 'received';
    public const string CORRECTED = 'corrected';
    public const string STATUS_CHANGED = 'status_changed';

    public static function warehouse(): AuditResource
    {
        return new AuditResource(self::WAREHOUSE, ['code', 'name', 'priority', 'street', 'postalCode', 'city', 'contactPerson', 'email', 'phone']);
    }

    public static function variantStock(): AuditResource
    {
        return new AuditResource(self::VARIANT_STOCK, ['warehouseId', 'quantity', 'reason', 'warehousePhysical', 'physical']);
    }

    public static function stockTransfer(): AuditResource
    {
        return new AuditResource(self::STOCK_TRANSFER, ['sourceWarehouseId', 'destinationWarehouseId', 'status', 'lines', 'totalQuantity']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function warehouseValues(Warehouse $warehouse): array
    {
        $contact = $warehouse->contact();

        return [
            'code' => $warehouse->code()->toString(),
            'name' => $warehouse->name()->toString(),
            'priority' => $warehouse->priority(),
            'street' => $contact->street(),
            'postalCode' => $contact->postalCode(),
            'city' => $contact->city(),
            'contactPerson' => $contact->contactPerson(),
            'email' => $contact->email(),
            'phone' => $contact->phone(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function transferValues(StockTransfer $transfer): array
    {
        return [
            'sourceWarehouseId' => $transfer->source()->toString(),
            'destinationWarehouseId' => $transfer->destination()->toString(),
            'status' => $transfer->status()->value,
            'lines' => array_map(static fn (TransferLine $line): array => ['variantId' => $line->variantId->toString(), 'sku' => $line->sku, 'quantity' => $line->quantity], $transfer->lines()),
            'totalQuantity' => $transfer->totalQuantity(),
        ];
    }

    /**
     * The name of a variant as the entries show it: its SKU, else the product and the values of the variant.
     */
    public static function variantLabel(?DescribedVariant $variant): ?string
    {
        if (null === $variant) {
            return null;
        }
        if ('' !== $variant->sku) {
            return $variant->sku;
        }

        return trim($variant->productName.('' === $variant->label ? '' : ' ('.$variant->label.')'));
    }
}

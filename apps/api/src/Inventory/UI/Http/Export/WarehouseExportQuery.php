<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http\Export;

/**
 * The filters of the export of the warehouses (WarehouseExportSource): none, as the list of the warehouses has neither
 * filters nor a search, so only an empty object of filters is accepted.
 */
final readonly class WarehouseExportQuery
{
}

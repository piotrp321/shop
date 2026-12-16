<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\ListStockTransfers;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/admin/stock-transfers. The violation messages never contain the submitted value.
 */
final class StockTransferListQuery
{
    public const array STATUSES = ['created', 'in_transit', 'received', 'cancelled'];

    public function __construct(
        #[Assert\Choice(choices: self::STATUSES, message: 'Status musi być jednym z: created, in_transit, received, cancelled.')]
        public readonly ?string $status = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Uuid(message: 'Identyfikator magazynu musi być poprawnym UUID.')]
        public readonly ?string $warehouseId = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: '/^[1-9][0-9]{0,15}$/D', message: 'Kursor stronicowania jest nieprawidłowy.')]
        public readonly ?string $after = null,
    ) {
    }

    // Set after the constructor, as ListProductsQuery::$perPage: a value that is no int ("1.5") is a type error at the
    // field, not a raw string handed to an int constructor parameter.
    #[Assert\Range(min: 1, max: ListStockTransfers::MAX_PER_PAGE)]
    public int $perPage = ListStockTransfers::DEFAULT_PER_PAGE;
}

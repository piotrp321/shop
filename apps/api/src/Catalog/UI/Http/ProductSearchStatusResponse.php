<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ProductSearchStatus;

final readonly class ProductSearchStatusResponse
{
    public function __construct(
        public bool $indexed,
    ) {
    }

    public static function of(ProductSearchStatus $status): self
    {
        return new self($status->indexed);
    }
}

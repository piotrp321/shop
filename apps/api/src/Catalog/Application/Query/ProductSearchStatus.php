<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

final readonly class ProductSearchStatus
{
    public function __construct(public bool $indexed)
    {
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ProductParameterView;

final readonly class ProductParameterResponse
{
    public function __construct(
        public string $name,
        public string $value,
    ) {
    }

    public static function of(ProductParameterView $parameter): self
    {
        return new self($parameter->name, $parameter->value);
    }
}

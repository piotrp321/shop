<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\TaxClassView;

final readonly class TaxClassResponse
{
    public function __construct(
        public string $code,
        public string $name,
    ) {
    }

    public static function of(TaxClassView $class): self
    {
        return new self($class->code, $class->name);
    }
}

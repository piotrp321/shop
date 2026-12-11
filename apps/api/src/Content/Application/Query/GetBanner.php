<?php

declare(strict_types=1);

namespace App\Content\Application\Query;

final readonly class GetBanner
{
    public function __construct(public string $id)
    {
    }
}

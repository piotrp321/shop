<?php

declare(strict_types=1);

namespace App\Content\Application\Command;

final readonly class DeleteBanner
{
    public function __construct(public string $id, public int $expectedVersion)
    {
    }
}

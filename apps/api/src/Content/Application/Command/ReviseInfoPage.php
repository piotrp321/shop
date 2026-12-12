<?php

declare(strict_types=1);

namespace App\Content\Application\Command;

final readonly class ReviseInfoPage
{
    public function __construct(public string $slug, public int $expectedVersion, public InfoPageData $page)
    {
    }
}

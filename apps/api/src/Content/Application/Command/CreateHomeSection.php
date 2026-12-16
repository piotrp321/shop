<?php

declare(strict_types=1);

namespace App\Content\Application\Command;

final readonly class CreateHomeSection
{
    public function __construct(public string $id, public HomeSectionData $section)
    {
    }
}

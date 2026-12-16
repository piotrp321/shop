<?php

declare(strict_types=1);

namespace App\Content\Application\Command;

final readonly class InfoPageData
{
    /**
     * @param list<array{heading: string, body: string}> $sections
     */
    public function __construct(public string $title, public string $lead, public array $sections)
    {
    }
}

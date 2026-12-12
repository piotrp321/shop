<?php

declare(strict_types=1);

namespace App\Content\Application\Command;

/**
 * Creates an information page (the demo seed only: the set of pages is fixed).
 */
final readonly class CreateInfoPage
{
    public function __construct(public string $slug, public InfoPageData $page)
    {
    }
}

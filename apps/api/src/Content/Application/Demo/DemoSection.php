<?php

declare(strict_types=1);

namespace App\Content\Application\Demo;

/**
 * A demo section of the home page; the category of the kind `category` is named by its slug path (`turystyka/biwak`).
 */
final readonly class DemoSection
{
    public function __construct(public string $kind, public string $title, public ?string $categorySlugPath, public bool $active = true)
    {
    }
}

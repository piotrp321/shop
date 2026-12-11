<?php

declare(strict_types=1);

namespace App\Content\Application\Port;

/**
 * Removes every banner, section, featured category and page, for content:seed-demo.
 */
interface ContentReset
{
    public function reset(): void;
}

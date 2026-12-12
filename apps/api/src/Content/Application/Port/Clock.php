<?php

declare(strict_types=1);

namespace App\Content\Application\Port;

/**
 * The current time: the moments content is created and changed, and the moment a banner is visible at.
 */
interface Clock
{
    public function now(): \DateTimeImmutable;
}

<?php

declare(strict_types=1);

namespace App\Customer\Application\Port;

interface Clock
{
    public function now(): \DateTimeImmutable;
}

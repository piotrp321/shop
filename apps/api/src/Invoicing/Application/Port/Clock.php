<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

interface Clock
{
    public function now(): \DateTimeImmutable;
}

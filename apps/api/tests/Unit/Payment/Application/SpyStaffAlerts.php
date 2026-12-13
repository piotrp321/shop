<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payment\Application;

use App\Payment\Application\Port\StaffAlerts;

final class SpyStaffAlerts implements StaffAlerts
{
    /** @var list<array{string, \DateTimeImmutable}> */
    public array $calls = [];

    public function refundRequired(string $paymentId, \DateTimeImmutable $requiredAt): void
    {
        $this->calls[] = [$paymentId, $requiredAt];
    }
}

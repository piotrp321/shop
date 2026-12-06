<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Application;

use App\Backoffice\Application\Port\PaymentRefundQueue;
use App\Shared\Domain\BoundedCount;

final class RecordingPaymentRefundQueue implements PaymentRefundQueue
{
    public int $calls = 0;

    public function __construct(private readonly BoundedCount $pending = new BoundedCount(0, false))
    {
    }

    public function pending(): BoundedCount
    {
        ++$this->calls;

        return $this->pending;
    }
}

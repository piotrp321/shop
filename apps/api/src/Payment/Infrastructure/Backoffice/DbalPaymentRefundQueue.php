<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Backoffice;

use App\Backoffice\Application\Port\PaymentRefundQueue;
use App\Payment\Infrastructure\Persistence\Doctrine\ListPaymentRefundsHandler;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;

/**
 * The pending refunds of payments counted up to 1000 with the conditions of their list, so through the same partial
 * index.
 */
final readonly class DbalPaymentRefundQueue implements PaymentRefundQueue
{
    public const int LIMIT = 1000;

    public function __construct(private BoundedCounter $counter)
    {
    }

    public function pending(): BoundedCount
    {
        return $this->counter->count('payment_payment', [ListPaymentRefundsHandler::CONDITIONS['pending']], limit: self::LIMIT);
    }
}

<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Backoffice;

use App\Backoffice\Application\Port\KsefRejectionQueue;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;

/**
 * The documents rejected in KSeF counted up to 1000 through the index of the invoice list by the state in KSeF
 * (docs/features/invoicing/spec.md, „Ekrany panelu”).
 */
final readonly class DbalKsefRejectionQueue implements KsefRejectionQueue
{
    public const int LIMIT = 1000;

    public function __construct(private BoundedCounter $counter)
    {
    }

    public function rejected(): BoundedCount
    {
        return $this->counter->count('invoicing_invoice', ["ksef_status = 'rejected'"], limit: self::LIMIT);
    }
}

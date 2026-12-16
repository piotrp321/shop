<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Application;

use App\Backoffice\Application\Port\KsefRejectionQueue;
use App\Shared\Domain\BoundedCount;

final class RecordingKsefRejectionQueue implements KsefRejectionQueue
{
    public int $calls = 0;

    public function __construct(private readonly BoundedCount $rejected = new BoundedCount(0, false))
    {
    }

    public function rejected(): BoundedCount
    {
        ++$this->calls;

        return $this->rejected;
    }
}

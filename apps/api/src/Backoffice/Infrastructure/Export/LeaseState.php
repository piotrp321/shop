<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Export;

/**
 * What a conditional write of a batch found: its lease still held, the job cancelled under its lease (the batch cleans
 * up), or the lease lost to another copy (the batch stops and leaves everything to it).
 */
enum LeaseState
{
    case Held;
    case Cancelled;
    case Lost;
}

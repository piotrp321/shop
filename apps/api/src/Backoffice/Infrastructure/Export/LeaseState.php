<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Export;

/**
 * What a conditional write of a batch found: its lease still held, the job cancelled under its lease (the batch cleans
 * up), the lease lost to another copy (the batch stops and leaves everything to it), or the size of the file beyond the
 * room of all files (R5; the batch fails the job and cleans up).
 */
enum LeaseState
{
    case Held;
    case Cancelled;
    case Lost;
    case StorageFull;
}

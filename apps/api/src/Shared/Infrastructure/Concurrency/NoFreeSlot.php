<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Concurrency;

/**
 * Every place of a set of {@see ExecutionSlots} of this pod is taken: the work was refused at once, not queued.
 */
final class NoFreeSlot extends \RuntimeException
{
}

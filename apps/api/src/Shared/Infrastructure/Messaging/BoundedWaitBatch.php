<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Messaging;

use Symfony\Component\Clock\Clock;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerTrait;

/**
 * BatchHandlerTrait of Symfony Messenger whose batch waits at most MAX_WAIT_SECONDS from its first message. The
 * idle timeout of Symfony counts from the newest message, so a steady trickle slower than the size of the batch would
 * hold the first message until the batch is full. The worker asks the handler to flush on every message it hands
 * over and after every empty poll (`--sleep`, 1 s by default), so a message waits at most about the sum of both.
 *
 * The class implements BatchHandlerInterface, calls handle() from __invoke(message, ?Acknowledger) and may override
 * getBatchSize() (100 by default).
 */
trait BoundedWaitBatch
{
    use BatchHandlerTrait {
        handle as private queueInBatch;
    }

    private const float MAX_WAIT_SECONDS = 1.0;

    private ?float $firstJobAt = null;

    private function handle(object $message, ?Acknowledger $ack): mixed
    {
        $this->batchClock ??= $ack->clock ?? Clock::get();
        if ([] === $this->jobs) {
            $this->firstJobAt = (float) $this->batchClock->now()->format('U.u');
        }

        return $this->queueInBatch($message, $ack);
    }

    private function shouldFlush(): bool
    {
        if ([] === $this->jobs) {
            return false;
        }
        if (\count($this->jobs) >= $this->getBatchSize()) {
            return true;
        }
        $now = (float) ($this->batchClock ?? Clock::get())->now()->format('U.u');

        return null !== $this->firstJobAt && $now - $this->firstJobAt >= self::MAX_WAIT_SECONDS;
    }

    private function getBatchSize(): int
    {
        return 100;
    }
}

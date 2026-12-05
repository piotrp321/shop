<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Messaging;

use App\Shared\Infrastructure\Messaging\BoundedWaitBatch;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;

/**
 * A batch is processed when it is full or when its oldest message has waited a second, even while new messages keep
 * arriving (the idle timeout of Symfony counts from the newest one).
 */
final class BoundedWaitBatchTest extends TestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-04 12:00:00');
    }

    public function testAFullBatchIsProcessedAtOnce(): void
    {
        $handler = new BoundedWaitBatchHandler();
        foreach (range(1, BoundedWaitBatchHandler::SIZE) as $i) {
            $handler($i, $this->ack());
        }

        self::assertSame([range(1, BoundedWaitBatchHandler::SIZE)], $handler->batches);
    }

    public function testTheOldestMessageWaitsAtMostASecondWhileOthersKeepArriving(): void
    {
        $handler = new BoundedWaitBatchHandler();
        $handler(1, $this->ack());
        $this->clock->sleep(0.6);
        $handler(2, $this->ack());
        $this->clock->sleep(0.3);
        $handler->flush(false);
        self::assertSame([], $handler->batches);

        $this->clock->sleep(0.1);
        $handler->flush(false);

        self::assertSame([[1, 2]], $handler->batches);
    }

    public function testTheWaitOfTheNextBatchStartsAtItsFirstMessage(): void
    {
        $handler = new BoundedWaitBatchHandler();
        $handler(1, $this->ack());
        $this->clock->sleep(1.0);
        $handler->flush(false);
        $this->clock->sleep(5.0);
        $handler(2, $this->ack());
        $handler->flush(false);
        self::assertSame([[1]], $handler->batches);

        $this->clock->sleep(1.0);
        $handler->flush(false);

        self::assertSame([[1], [2]], $handler->batches);
    }

    public function testAnEmptyBatchIsNeverProcessed(): void
    {
        $handler = new BoundedWaitBatchHandler();
        $this->clock->sleep(10.0);
        $handler->flush(false);

        self::assertSame([], $handler->batches);
    }

    private function ack(): Acknowledger
    {
        return new Acknowledger(BoundedWaitBatchHandler::class, null, $this->clock);
    }
}

final class BoundedWaitBatchHandler implements BatchHandlerInterface
{
    use BoundedWaitBatch;

    public const int SIZE = 3;

    /** @var list<list<int>> */
    public array $batches = [];

    public function __invoke(int $message, ?Acknowledger $ack = null): mixed
    {
        return $this->handle(new NumberedMessage($message), $ack);
    }

    /**
     * @param list<array{NumberedMessage, Acknowledger}> $jobs
     */
    private function process(array $jobs): void
    {
        $batch = [];
        foreach ($jobs as [$message, $ack]) {
            $batch[] = $message->n;
            $ack->ack();
        }
        $this->batches[] = $batch;
    }

    private function getBatchSize(): int
    {
        return self::SIZE;
    }
}

final readonly class NumberedMessage
{
    public function __construct(public int $n)
    {
    }
}

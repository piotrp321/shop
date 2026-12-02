<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Concurrency;

use App\Ordering\Application\Query\BackofficeListBusy;
use App\Ordering\Infrastructure\Concurrency\PanelQuerySlots;
use App\Shared\Infrastructure\Concurrency\ExecutionSlots;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

/**
 * The panel places of a pod on the real filesystem (docs/features/overload-protection/spec.md, R4, R5): a query runs in a
 * free place; without one it does not run, the list is busy at once and the refusal is the event `panel_query_refused`.
 */
final class PanelQuerySlotsTest extends TestCase
{
    private string $directory;
    private ExecutionSlots $slots;
    private TestHandler $log;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/panel-slots-test-'.bin2hex(random_bytes(6));
        $this->slots = new ExecutionSlots($this->directory, 1, 'panel');
        $this->log = new TestHandler();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*.lock') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testAQueryInAFreePlaceRunsWithoutAnEvent(): void
    {
        $value = random_int(1, 1000);

        self::assertSame($value, $this->places()->run('orders', static fn (): int => $value));
        self::assertSame([], $this->log->getRecords());
    }

    public function testWithoutAFreePlaceTheQueryDoesNotRunAndTheRefusalIsAnEvent(): void
    {
        $places = $this->places();
        $ran = false;

        $failure = $this->slots->run(static function () use ($places, &$ran): ?\Throwable {
            try {
                $places->run('customers', static function () use (&$ran): void {
                    $ran = true;
                });
            } catch (\Throwable $failure) {
                return $failure;
            }

            return null;
        });

        self::assertInstanceOf(BackofficeListBusy::class, $failure);
        self::assertSame(5, $failure->retryAfterSeconds());
        self::assertFalse($ran, 'the query does not run');
        $records = $this->log->getRecords();
        self::assertCount(1, $records);
        self::assertSame('panel_query_refused', $records[0]->message);
        self::assertSame('WARNING', $records[0]->level->getName());
        self::assertSame(['event' => 'panel_query_refused', 'list' => 'customers', 'cause' => 'no_slot'], $records[0]->context);
    }

    public function testAFailureOfTheQueryPassesThroughAndFreesThePlace(): void
    {
        $places = $this->places();

        $failure = null;
        try {
            $places->run('orders', static fn () => throw new \RuntimeException('statement timeout'));
        } catch (\RuntimeException $thrown) {
            $failure = $thrown;
        }

        self::assertSame('statement timeout', $failure->getMessage(), 'the failure passes through');
        $ran = false;
        $places->run('orders', static function () use (&$ran): void {
            $ran = true;
        });
        self::assertTrue($ran, 'the place is free again');
        self::assertSame([], $this->log->getRecords());
    }

    private function places(): PanelQuerySlots
    {
        return new PanelQuerySlots($this->slots, new Logger('panel_availability', [$this->log]));
    }
}

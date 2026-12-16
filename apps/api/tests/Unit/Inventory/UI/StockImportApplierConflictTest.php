<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\UI;

use App\Inventory\Application\Command\CorrectStock;
use App\Inventory\Application\Query\ImportStock;
use App\Inventory\Application\Query\ImportStockVariant;
use App\Inventory\Domain\Stock\CorrectionBelowReserved;
use App\Inventory\Domain\Stock\StockModifiedConcurrently;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\UI\Http\Import\StockImportApplier;
use App\Shared\Infrastructure\Import\ImportAuthor;
use App\Shared\Infrastructure\Import\ImportRowError;
use App\Shared\Infrastructure\Import\ImportUnit;
use App\Shared\Infrastructure\Import\ImportUnitRejected;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * What the import of stock does with the refusals of CorrectStock that the check, run just before, could not see (the
 * stock changed in between): the exceptions arrive unwrapped from command.bus (unwrap_exceptions).
 */
final class StockImportApplierConflictTest extends TestCase
{
    private const string VARIANT = '0193b222-0000-7000-8000-000000000001';

    public function testAConcurrentChangeOfTheStockIsRetryableAndTheCommandIsBasedOnTheVersionRead(): void
    {
        $commands = [];
        $applier = $this->applier(static function (object $command) use (&$commands): void {
            $commands[] = $command;
            throw new StockModifiedConcurrently();
        });

        try {
            $applier->apply($this->unit(), new ImportAuthor('kc-staff', 'Ewa', 'job-1'));
            self::fail('The conflict was not reported.');
        } catch (ImportUnitRejected $rejected) {
            self::assertTrue($rejected->retryable);
            self::assertEquals([new ImportRowError(2, 'stan_fizyczny', 'Stan został zmieniony w międzyczasie.')], $rejected->errors);
        }
        self::assertEquals([CorrectStock::byStaff(self::VARIANT, Warehouse::MAIN_ID, 3, 4, 'inventory_count', 'Import CSV job-1', 'kc-staff', 'Ewa', audited: false)], $commands);
    }

    public function testACountThatFellBelowTheReservedUnitsInTheMeantimeIsAnErrorNotARetry(): void
    {
        $applier = $this->applier(static function (): void {
            throw new CorrectionBelowReserved(8);
        });

        try {
            $applier->apply($this->unit(), new ImportAuthor('kc-staff', 'Ewa', 'job-1'));
            self::fail('The refusal was not reported.');
        } catch (ImportUnitRejected $rejected) {
            self::assertFalse($rejected->retryable);
            self::assertEquals([new ImportRowError(2, 'stan_fizyczny', 'Stan fizyczny we wszystkich magazynach nie może być niższy niż zarezerwowany (8 szt.).')], $rejected->errors);
        }
    }

    private function unit(): ImportUnit
    {
        return new ImportUnit([2 => ['sku' => 'IMP-A', 'magazyn' => 'GLOWNY', 'stan_fizyczny' => '3']]);
    }

    /**
     * @param \Closure(object): void $onCommand
     */
    private function applier(\Closure $onCommand): StockImportApplier
    {
        $queries = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $stock = new ImportStock(['GLOWNY' => Warehouse::MAIN_ID], ['IMP-A' => new ImportStockVariant('0193b222-0000-7000-8000-000000000001', 4, 10, 0, [Warehouse::MAIN_ID => 10])]);

                return new Envelope($message, [new HandledStamp($stock, 'handler')]);
            }
        };
        $commands = new class($onCommand) implements MessageBusInterface {
            public function __construct(private readonly \Closure $onCommand)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                ($this->onCommand)($message);

                return new Envelope($message);
            }
        };

        return new StockImportApplier($queries, $commands);
    }
}
